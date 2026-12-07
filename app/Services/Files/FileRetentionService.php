<?php

namespace App\Services\Files;

use App\Models\FileObject;
use App\Models\FileVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * REQ-16.04 — version retention, with a dry run that is the DEFAULT.
 *
 * WHAT THE REQUIREMENT ASKS FOR
 * -----------------------------
 * «سیاست نگهداری قابل تنظیم با dry-run پیش‌فرض» — a configurable retention
 * policy whose default mode only REPORTS what it would delete.
 *
 * WHY THE DEFAULT IS NOT A FORMALITY
 * ----------------------------------
 * Deleting a version destroys bytes that cannot be recovered: the storage object
 * is the only copy, and unlike a file (which goes to the recycle bin) there is no
 * undelete for a pruned version. A retention job that runs for real the first
 * time somebody invokes it, on a policy they were still reading, is data loss
 * with no second chance.
 *
 * So `run()` takes `bool $apply = false`. The only way to delete anything is to
 * pass `true` deliberately, and the plan it returns in dry mode is the exact list
 * the real run would act on — computed by the same method, not by a parallel
 * "preview" path that can drift from the one that deletes.
 *
 * WHAT IS NEVER PRUNED
 * --------------------
 *   - the current version, because that is the file;
 *   - the oldest kept version, so history never becomes a single point;
 *   - anything belonging to a soft-deleted file, because the bin is where the
 *     whole history waits for a restore.
 */
final class FileRetentionService
{
    /** How many versions to keep per file when no policy says otherwise. */
    public const DEFAULT_KEEP = 10;

    public function __construct(private readonly FileActivityLogger $activity)
    {
    }

    /**
     * Compute what would be pruned, and optionally prune it.
     *
     * @return array{
     *     applied: bool,
     *     policy: array{keep: int},
     *     files_examined: int,
     *     versions_pruned: list<array{file_uuid: string, version_no: int, size: int, sha256: string}>,
     *     bytes_reclaimed: int
     * }
     */
    public function run(?User $actor, int $keep = self::DEFAULT_KEEP, bool $apply = false): array
    {
        /* A policy that keeps zero versions would delete the file's content and
         * leave the row pointing at nothing. Refusing here means a misconfigured
         * cron cannot empty the workspace. */
        if ($keep < 1) {
            abort(422, 'retention must keep at least one version');
        }

        $plan = [];
        $bytes = 0;
        $examined = 0;

        DB::transaction(function () use ($keep, $apply, $actor, &$plan, &$bytes, &$examined) {
            $files = FileObject::query()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get();

            foreach ($files as $file) {
                $examined++;

                /*
                 * "KEEP THE NEWEST $keep" INCLUDING THE CURRENT VERSION.
                 *
                 * The first version of this query excluded the current version
                 * and then skipped `$keep` rows, so with keep=2 and five versions
                 * it pruned TWO instead of three: the current version had already
                 * been filtered out, so it never occupied one of the two kept
                 * slots. The policy promises the newest N survive, and the
                 * current version is one of them.
                 *
                 * Newest-first, take everything after the first $keep.
                 */
                $victims = FileVersion::query()
                    ->where('file_id', $file->id)
                    ->orderByDesc('version_no')
                    ->skip($keep)
                    ->take(PHP_INT_MAX)
                    ->get()
                    ->reverse()
                    ->values();

                foreach ($victims as $version) {
                    $plan[] = [
                        'file_uuid' => $file->uuid,
                        'version_no' => (int) $version->version_no,
                        'size' => (int) $version->size,
                        'sha256' => (string) $version->sha256,
                    ];

                    $bytes += (int) $version->size;

                    if (! $apply) {
                        continue;
                    }

                    /*
                     * BITS FIRST, ROW SECOND — AND THE BITS HAVE TO ACTUALLY GO.
                     *
                     * The order is right; the check was missing. `Storage::delete()`
                     * CATCHES the underlying exception and returns false — it does
                     * not throw unless `throw` is enabled on the disk. So the call
                     * above silently reported nothing, the row was deleted, and the
                     * bytes stayed. Measured: with the storage directory made
                     * unwritable, a keep=2 run over five versions deleted three
                     * rows and left FIVE files on disk, and the command reported
                     * success. Nobody would ever learn those bytes were there.
                     *
                     * The consequence is not cosmetic: the whole point of a
                     * retention policy is limiting disk on a cPanel host where disk
                     * is the constraint, and a silent failure means the policy
                     * appears to work while the quota fills.
                     *
                     * So the result is inspected. On failure the row is kept — the
                     * next run retries — and the failure is logged with the path so
                     * an operator can see which object is stuck. Refusing to delete
                     * the row is the safe direction: a row with bytes is
                     * recoverable, bytes nobody has a row for are not.
                     */
                    if ($version->storage_path !== '') {
                        $disk = Storage::disk($version->storage_disk);

                        $deleted = $disk->delete($version->storage_path);

                        /*
                         * `delete()` returns true for a path that never existed, so
                         * a `false` here means the disk was reachable and refused.
                         * A file that is already gone is not a failure: the row is
                         * the only thing left to clean up.
                         */
                        if (! $deleted && $disk->exists($version->storage_path)) {
                            $this->logStorageFailure($version, $disk->path($version->storage_path) ?? $version->storage_path);

                            /* Not in the report as pruned, because it was not. */
                            array_pop($plan);
                            $bytes -= (int) $version->size;

                            continue;
                        }
                    }

                    /*
                     * AUDIT AFTER THE BITS ARE GONE, BEFORE THE ROW IS.
                     *
                     * A pruned version leaves no row behind, so this is the only
                     * record that it ever existed. Writing it here — after the
                     * storage deletion succeeded — means the log only ever claims
                     * a prune that really happened. The previous order wrote it
                     * first, and a refused storage delete then left an audit entry
                     * for a version that still existed; nothing in the system would
                     * have contradicted it.
                     *
                     * The residual window is a crash between this write and the row
                     * delete: a log entry for a version that survives. That is the
                     * recoverable direction — the next run logs it again — and it is
                     * strictly better than the opposite.
                     */
                    $this->activity->log(
                        $file,
                        'version_prune',
                        $actor,
                        sprintf('v%d (%d bytes, sha256 %s)', $version->version_no, $version->size, $version->sha256),
                    );

                    $version->delete();
                }
            }
        });

        return [
            'applied' => $apply,
            'policy' => ['keep' => $keep],
            'files_examined' => $examined,
            'versions_pruned' => $plan,
            'bytes_reclaimed' => $bytes,
        ];
    }

    /**
     * Record a storage deletion that the disk refused.
     *
     * Written to the application log rather than the file activity trail on
     * purpose: the activity trail is about the FILE and its versions, and a
     * version that still exists has nothing to report there. This is an
     * operational fault, and an operator reads the log.
     */
    private function logStorageFailure(FileVersion $version, string $path): void
    {
        try {
            logger()->warning('file retention could not delete version bytes; row kept for retry', [
                'file_id' => $version->file_id,
                'version_no' => $version->version_no,
                'disk' => $version->storage_disk,
                'path' => $path,
            ]);
        } catch (\Throwable) {
            error_log("file retention storage delete failed: {$version->storage_disk}:{$path}");
        }
    }
}

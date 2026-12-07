<?php

namespace App\Services\Files;

use App\Models\FileObject;
use App\Models\FileVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * REQ-16.04 / REQ-16.08 — versioned content, hashed on the real bytes.
 *
 * THE FOUR PROPERTIES THE REQUIREMENT ASKS FOR, AND HOW EACH IS KEPT
 * ------------------------------------------------------------------
 * 1. NON-DESTRUCTIVE. Replacing a file's content appends a version. Nothing
 *    overwrites an existing FileVersion row, and FileVersion refuses UPDATE in
 *    its own model. The old bytes stay in storage under their own path.
 *
 * 2. SHA-256 OVER THE ACTUAL CONTENT. The hash is computed from the stored
 *    stream — the same bytes that will be served — not from the upload's
 *    declared name or the client's header. `hash_file` reads the written file
 *    back, so a partial write is detectable rather than assumed away.
 *
 * 3. RESTORE CREATES A NEW VERSION. restore() inserts version N+1 pointing at an
 *    earlier row's storage_path and copies that row's sha256. It never moves the
 *    pointer backwards, so "restore v2" is visible in history as v4 rather than
 *    erasing v3.
 *
 * 4. NO ORPHANS. Storage is written first, the row second, inside a transaction.
 *    If the row fails the file is removed; if the file fails there is no row. A
 *    row pointing at missing bytes is the failure mode PG-5's restore
 *    verification exists to catch, so it must not be producible here.
 */
final class FileVersionService
{
    public function __construct(
        private readonly AttachmentService $storage,
        private readonly FileLockService $locks,
        private readonly FileActivityLogger $activity,
    ) {
    }

    /**
     * Create a file with its first version.
     *
     * @param  array<string, mixed>  $attributes  folder_id, name, attachable_*, is_confidential
     */
    public function create(User $user, int $workspaceId, UploadedFile $upload, array $attributes = []): FileObject
    {
        return DB::transaction(function () use ($user, $workspaceId, $upload, $attributes) {
            /* Reuse the existing private-storage path builder so there is one
             * implementation of "never build a path from the client's filename".
             * The category is a storage bucket, not an access decision. */
            $stored = $this->storage->storeRaw($upload, $attributes['category'] ?? 'workspace');

            try {
                $sha = hash_file('sha256', Storage::disk($stored['disk'])->path($stored['path']));

                if ($sha === false) {
                    throw new RuntimeException('could not hash the stored bytes');
                }

                $file = FileObject::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'workspace_id' => $workspaceId,
                    'folder_id' => $attributes['folder_id'] ?? null,
                    'name' => $attributes['name'] ?? $stored['original_name'],
                    'current_version_no' => 1,
                    'attachable_type' => $attributes['attachable_type'] ?? null,
                    'attachable_id' => $attributes['attachable_id'] ?? null,
                    'mime' => $stored['mime'],
                    'size' => $stored['size'],
                    'sha256' => $sha,
                    'is_confidential' => (bool) ($attributes['is_confidential'] ?? false),
                    'created_by' => $user->id,
                ]);

                FileVersion::query()->create([
                    'file_id' => $file->id,
                    'version_no' => 1,
                    'storage_disk' => $stored['disk'],
                    'storage_path' => $stored['path'],
                    'original_name' => $stored['original_name'],
                    'mime' => $stored['mime'],
                    'size' => $stored['size'],
                    'sha256' => $sha,
                    'note' => $attributes['note'] ?? null,
                    'created_by' => $user->id,
                ]);

                $this->activity->log($file, 'create', $user, "v1 {$stored['size']} bytes");

                return $file;
            } catch (Throwable $e) {
                $this->storage->forget($stored['disk'], $stored['path']);
                throw $e;
            }
        });
    }

    /**
     * Append a new content version.
     *
     * Refuses while another user holds a live lock: the lock is only meaningful
     * if the write path honours it (REQ-16.05).
     */
    public function addVersion(User $user, FileObject $file, UploadedFile $upload, ?string $note = null): FileVersion
    {
        $this->locks->assertWritable($user, $file);

        return DB::transaction(function () use ($user, $file, $upload, $note) {
            /* Re-read under a row lock so two uploads cannot compute the same
             * "next version" number. The unique index is the backstop; this is
             * the polite path that avoids surfacing a constraint error to the
             * second user. */
            $locked = FileObject::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();

            $next = (int) FileVersion::query()
                ->where('file_id', $locked->id)
                ->max('version_no') + 1;

            $stored = $this->storage->storeRaw($upload, 'workspace');

            try {
                $sha = hash_file('sha256', Storage::disk($stored['disk'])->path($stored['path']));

                if ($sha === false) {
                    throw new RuntimeException('could not hash the stored bytes');
                }

                $version = FileVersion::query()->create([
                    'file_id' => $locked->id,
                    'version_no' => $next,
                    'storage_disk' => $stored['disk'],
                    'storage_path' => $stored['path'],
                    'original_name' => $stored['original_name'],
                    'mime' => $stored['mime'],
                    'size' => $stored['size'],
                    'sha256' => $sha,
                    'note' => $note,
                    'created_by' => $user->id,
                ]);

                $locked->forceFill([
                    'current_version_no' => $next,
                    'size' => $stored['size'],
                    'mime' => $stored['mime'],
                    'sha256' => $sha,
                ])->save();

                $this->activity->log($locked, 'version_add', $user, "v{$next} {$stored['size']} bytes");

                return $version;
            } catch (Throwable $e) {
                $this->storage->forget($stored['disk'], $stored['path']);
                throw $e;
            }
        });
    }

    /**
     * Restore an earlier version by creating a new one that shares its bytes.
     */
    public function restore(User $user, FileObject $file, int $versionNo): FileVersion
    {
        $this->locks->assertWritable($user, $file);

        return DB::transaction(function () use ($user, $file, $versionNo) {
            $source = FileVersion::query()
                ->where('file_id', $file->id)
                ->where('version_no', $versionNo)
                ->first();

            if ($source === null) {
                throw new RuntimeException("version {$versionNo} does not exist for this file");
            }

            /* Prove the bytes are still where the row says they are. A restore
             * that creates a version pointing at a deleted object would look
             * successful and serve a 404 later — a silent data loss. */
            if (! Storage::disk($source->storage_disk)->exists($source->storage_path)) {
                throw new RuntimeException(
                    "version {$versionNo} is recorded but its stored content is missing — refusing to restore from it"
                );
            }

            $locked = FileObject::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();

            $next = (int) FileVersion::query()
                ->where('file_id', $locked->id)
                ->max('version_no') + 1;

            $version = FileVersion::query()->create([
                'file_id' => $locked->id,
                'version_no' => $next,
                'storage_disk' => $source->storage_disk,
                'storage_path' => $source->storage_path,
                'original_name' => $source->original_name,
                'mime' => $source->mime,
                'size' => $source->size,
                'sha256' => $source->sha256,
                'note' => "restored from v{$versionNo}",
                'restored_from_version_id' => $source->id,
                'created_by' => $user->id,
            ]);

            $locked->forceFill([
                'current_version_no' => $next,
                'size' => $source->size,
                'mime' => $source->mime,
                'sha256' => $source->sha256,
            ])->save();

            $this->activity->log($locked, 'version_restore', $user, "v{$versionNo} -> v{$next}");

            return $version;
        });
    }

    /**
     * Verify every version's bytes still hash to what the row claims.
     *
     * This is what makes the SHA-256 column meaningful rather than decorative:
     * backup/restore verification (PG-5) and the integrity gate both call it.
     *
     * @return array{ok: bool, checked: int, mismatched: list<int>, missing: list<int>}
     */
    public function verifyIntegrity(FileObject $file): array
    {
        $mismatched = [];
        $missing = [];
        $checked = 0;

        foreach (FileVersion::query()->where('file_id', $file->id)->get() as $version) {
            $checked++;
            $disk = Storage::disk($version->storage_disk);

            if (! $disk->exists($version->storage_path)) {
                $missing[] = $version->version_no;
                continue;
            }

            $actual = hash_file('sha256', $disk->path($version->storage_path));

            if ($actual !== $version->sha256) {
                $mismatched[] = $version->version_no;
            }
        }

        return [
            'ok' => $mismatched === [] && $missing === [],
            'checked' => $checked,
            'mismatched' => $mismatched,
            'missing' => $missing,
        ];
    }

    /**
     * Restore a soft-deleted file, keeping its version history intact.
     */
    public function restoreFromBin(User $user, FileObject $file): void
    {
        $file->restore();
        $this->activity->log($file, 'undelete', $user, 'restored from recycle bin');
    }

    /**
     * Move a file to the recycle bin. Bytes are not removed here — the retention
     * sweep is the only thing that deletes, and it runs on purpose.
     */
    public function moveToBin(User $user, FileObject $file): void
    {
        /* A lock on a file in the bin would block the sweep forever. */
        $file->delete();
        $this->activity->log($file, 'delete', $user, 'moved to recycle bin');
    }
}

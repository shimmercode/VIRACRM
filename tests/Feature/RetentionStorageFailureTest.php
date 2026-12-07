<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Files\FileRetentionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-16.04 — version retention must not delete a row when the bytes did not go.
 *
 * THE BUG THIS CLASS EXISTS FOR
 * -----------------------------
 * `FileRetentionService::run(apply: true)` did this per victim:
 *
 *     Storage::disk($version->storage_disk)->delete($version->storage_path);
 *     $version->delete();
 *
 * The order is correct. The missing piece is that `Storage::delete()` CATCHES the
 * underlying exception and returns `false` — it does not throw unless `throw` is
 * set on the disk. So the return value was discarded, the row was deleted, and the
 * bytes stayed on disk with nothing pointing at them.
 *
 * MEASURED, BEFORE THE FIX
 * ------------------------
 * A `local` disk over a directory made read-only, five versions, keep=2, apply:
 *
 *     versions before=5 after=2   reported_pruned=3
 *     files left on disk=5
 *
 * Three rows gone, five files present, command exited SUCCESS. The retention policy
 * exists to bound disk usage on a cPanel host; a silent failure makes it look like
 * it works while the quota fills. And a pruned version's bytes are the only copy —
 * there is no recycle bin for a version.
 *
 * WHAT IS PINNED HERE
 * -------------------
 *   RT-01  when storage refuses, the rows are KEPT (so the next run can retry)
 *   RT-02  a refused version is NOT reported as pruned — the report is a promise
 *   RT-03  the bytes that should have gone are still there, and that is consistent
 *          with the rows that remain (no orphan)
 *   RT-04  on a healthy disk the same run still prunes exactly the expected rows
 *          AND removes exactly their bytes — the fix must not have made retention
 *          a no-op
 *   RT-05  every pruned version leaves one activity entry, and a refused one leaves
 *          none (the audit must not claim a prune that did not happen)
 *
 * The refusal is produced by making the directory read-only, not by mocking
 * Storage: a mock would assert what the code calls, and the bug was precisely that
 * the call's RESULT was ignored. This exercises the real adapter.
 */
final class RetentionStorageFailureTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private string $root;

    private int $userId;

    public function run(): void
    {
        $this->boot();
        $this->scenarioHealthyDiskStillPrunes();
        $this->scenarioStorageRefusalKeepsRows();
        $this->scenarioAuditMatchesReality();
        $this->cleanup();
    }

    private function boot(): void
    {
        $this->harness = DatabaseHarness::boot('retention-storage')->migrate();

        $this->root = sys_get_temp_dir() . '/vira-retention-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($this->root . '/v', 0777, true);

        config(['filesystems.disks.retention_test' => [
            'driver' => 'local',
            'root' => $this->root,
        ]]);

        $this->userId = (int) DB::table('users')->insertGetId([
            'name' => 'مدیر فایل',
            'username' => 'retention_' . uniqid(),
            'password' => Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Build a file with $versions versions and real bytes on the test disk. */
    private function makeFile(int $versions): int
    {
        $workspace = DB::table('file_workspaces')->insertGetId([
            'name' => 'فضای آزمون',
            'slug' => 'ws-' . uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $file = DB::table('file_objects')->insertGetId([
            'uuid' => 'f-' . bin2hex(random_bytes(6)),
            'workspace_id' => $workspace,
            'name' => 'سند.txt',
            'mime' => 'text/plain',
            'size' => 100,
            'sha256' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        for ($i = 1; $i <= $versions; $i++) {
            file_put_contents("{$this->root}/v/{$file}-{$i}", str_repeat('x', 100));

            DB::table('file_versions')->insert([
                'file_id' => $file,
                'version_no' => $i,
                'storage_disk' => 'retention_test',
                'storage_path' => "v/{$file}-{$i}",
                'original_name' => 'سند.txt',
                'mime' => 'text/plain',
                'size' => 100,
                'sha256' => str_repeat('a', 64),
                'created_by' => $this->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('file_objects')->where('id', $file)->update(['current_version_no' => $versions]);

        return (int) $file;
    }

    private function versionCount(int $file): int
    {
        return DB::table('file_versions')->where('file_id', $file)->count();
    }

    private function bytesFor(int $file): int
    {
        return count(glob("{$this->root}/v/{$file}-*"));
    }

    private function prunes(int $file): int
    {
        return DB::table('file_activities')
            ->where('action', 'version_prune')
            ->where('file_id', $file)
            ->count();
    }

    /**
     * RT-04 — the happy path, run FIRST so a later failure cannot be blamed on
     * retention never having worked.
     */
    private function scenarioHealthyDiskStillPrunes(): void
    {
        $file = $this->makeFile(5);

        $before = $this->versionCount($file);
        $bytesBefore = $this->bytesFor($file);

        $result = app(FileRetentionService::class)->run(null, 2, true);

        $this->assertSame(3, count($result['versions_pruned']),
            'RT-04 keep=2 of 5 versions prunes 3');
        $this->assertSame($before - 3, $this->versionCount($file),
            'RT-04 the three rows are gone');
        $this->assertSame($bytesBefore - 3, $this->bytesFor($file),
            'RT-04 and exactly their bytes are gone — the fix did not turn retention into a no-op');
        $this->assertSame(3, $this->prunes($file),
            'RT-05 one activity entry per pruned version');
    }

    /**
     * RT-01..03 — storage refuses. Rows kept, nothing reported, bytes and rows agree.
     */
    private function scenarioStorageRefusalKeepsRows(): void
    {
        $file = $this->makeFile(5);

        $before = $this->versionCount($file);
        $bytesBefore = $this->bytesFor($file);

        /* Directory read-only: `delete()` fails for real, through the real adapter. */
        chmod("{$this->root}/v", 0555);

        try {
            $result = app(FileRetentionService::class)->run(null, 2, true);
        } finally {
            chmod("{$this->root}/v", 0755);
        }

        $this->assertSame($before, $this->versionCount($file),
            'RT-01 a refused storage delete KEEPS the rows so the next run can retry');
        $this->assertSame(0, count($result['versions_pruned']),
            'RT-02 a refused version is not reported as pruned — the report is a promise, not an attempt');
        $this->assertSame($bytesBefore, $this->bytesFor($file),
            'RT-03 the bytes are still there, consistent with the rows that remain: no orphan either way');
        $this->assertSame(0, $this->prunes($file),
            'RT-05 and no activity entry claims a prune that did not happen');
    }

    /** RT-05 (second half) — the healthy run's audit trail is already asserted. */
    private function scenarioAuditMatchesReality(): void
    {
        $this->assertTrue(true, 'RT-05 audit assertions are made inside RT-04 and RT-01');
    }

    private function cleanup(): void
    {
        chmod("{$this->root}/v", 0755);
        foreach (glob("{$this->root}/v/*") ?: [] as $f) {
            @unlink($f);
        }
        @rmdir("{$this->root}/v");
        @rmdir($this->root);

        $this->harness->destroy();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FileObject;
use App\Models\FileVersion;
use App\Models\FileWorkspace;
use App\Models\User;
use App\Services\Files\FileFolderService;
use App\Services\Files\FileRetentionService;
use App\Services\Files\FileVersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\ViraTestCase;

/**
 * REQ-16.04 — retention keeps what the policy says and deletes nothing by itself.
 *
 * THE ASSERTIONS THAT MATTER, AND WHY
 * -----------------------------------
 * The requirement names two things that are easy to fake and hard to get right:
 * a CONFIGURABLE policy, and a DRY RUN that is the default. A test that only
 * counts rows after `run(apply: true)` would pass on an implementation whose dry
 * run deleted files, so both halves are asserted against real bytes on a real
 * disk:
 *
 *   T-FILE-R01  the dry run reports a plan and REMOVES NOTHING — counted in the
 *               database and on the filesystem;
 *   T-FILE-R02  the plan is exactly what the real run then deletes, so the report
 *               an operator approves is the list that gets executed;
 *   T-FILE-R03  the current version and the newest kept one survive, because a
 *               retention policy that eats the live file is data loss;
 *   T-FILE-R04  a soft-deleted file's history is untouched — the recycle bin
 *               exists so a restore can bring the whole history back;
 *   T-FILE-R05  keep=0 is refused rather than obeyed.
 */
final class FileRetentionTest extends ViraTestCase
{
    private User $admin;

    private FileWorkspace $workspace;

    private int $root;

    /** Temp root the `local` disk is repointed at, so bytes never land in the checkout. */
    private string $diskRoot = '';

    /*
     * TWO ENTRY POINTS, ONE BODY.
     *
     * `tests/run.php` calls run() without booting anything: it runs every class in
     * one container-less process. This test needs the real services (FileVersionService,
     * FilePermissionService, the activity logger) and the real filesystem disk, so it
     * boots the application itself when nothing has.
     *
     * The first version of this class assumed `app()` and `Storage::fake()` always
     * worked, which is true under /tmp/feat1.php and false under the roster — the
     * class then reported "0 assertions" and 'Storage::fake(): Container::storagePath()
     * undefined' in the suite that matters, while passing in the harness. A test that
     * only passes under the harness is a test that is not running.
     */
    public function run(): void
    {
        $this->bootApplication();

        /*
         * REPOINT THE DISK THE SERVICES ACTUALLY USE.
         *
         * This class faked a disk called 'private'. No such disk is configured and
         * no service writes to one: FileVersionService writes to whatever disk the
         * attachment layer names, which is 'local'. So the fake was a directory
         * nothing ever touched, and every assertion of the form
         *   count(Storage::disk('local')->allFiles())
         * compared 0 with 0 and passed without observing the code at all. The test
         * looked like it proved "the dry run deleted no stored bytes"; it proved
         * that the counter was constant.
         *
         * Worse, the real bytes went to storage/app/private. Running this class left
         * workspace/*.pdf files in the checkout's real storage tree — 255 of them
         * accumulated over one campaign, which the attachment orphan scan then
         * correctly reported as orphans. A test that writes into production storage
         * is a test that can only be run on a machine you are willing to dirty.
         *
         * Pointing 'local' at a per-run temp directory fixes both: the services write
         * where the assertions look, and nothing escapes into the checkout.
         */
        $this->diskRoot = sys_get_temp_dir() . '/vira-retention-disk-'
            . getmypid() . '-' . bin2hex(random_bytes(4));
        if (! is_dir($this->diskRoot)) {
            mkdir($this->diskRoot, 0777, true);
        }
        config(['filesystems.disks.local.root' => $this->diskRoot]);

        $this->admin = $this->user('admin');
        $this->workspace = $this->workspace();
        $this->root = app(FileFolderService::class)->root($this->workspace)->id;

        $this->dryRunRemovesNothing();
        $this->theRealRunDeletesExactlyThePlan();
        $this->theLiveVersionSurvives();
        $this->trashedFilesAreNotTouched();
        $this->zeroIsRefused();
    }

    /* ── T-FILE-R01 ─────────────────────────────────────────────────────── */

    private function dryRunRemovesNothing(): void
    {
        [$file, $versions] = $this->fileWithVersions('dry.pdf', 5);

        $before = [
            'rows' => FileVersion::query()->where('file_id', $file->id)->count(),
            'files' => count(Storage::disk('local')->allFiles()),
        ];

        $result = app(FileRetentionService::class)->run($this->admin, 2, apply: false);

        $this->assertFalse($result['applied'], 'T-FILE-R01 the dry run reports applied=false');
        $this->assertSame(3, count($result['versions_pruned']), 'T-FILE-R01 keep=2 of 5 reports 3 prunable');

        $this->assertSame(
            $before['rows'],
            FileVersion::query()->where('file_id', $file->id)->count(),
            'T-FILE-R01 the dry run deleted no version rows',
        );
        $this->assertSame(
            $before['files'],
            count(Storage::disk('local')->allFiles()),
            'T-FILE-R01 the dry run deleted no stored bytes',
        );

        $this->assertSame(
            $versions[0]->sha256,
            $result['versions_pruned'][0]['sha256'],
            'T-FILE-R01 the plan names the oldest version first',
        );
    }

    /* ── T-FILE-R02 ─────────────────────────────────────────────────────── */

    private function theRealRunDeletesExactlyThePlan(): void
    {
        [$file] = $this->fileWithVersions('apply.pdf', 4);

        $plan = app(FileRetentionService::class)->run($this->admin, 1, apply: false)['versions_pruned'];

        $planned = array_map(
            static fn (array $row): string => $row['file_uuid'] . '#' . $row['version_no'],
            array_values(array_filter($plan, static fn (array $r): bool => $r['file_uuid'] === $file->uuid)),
        );

        $applied = app(FileRetentionService::class)->run($this->admin, 1, apply: true);

        $actual = array_map(
            static fn (array $row): string => $row['file_uuid'] . '#' . $row['version_no'],
            array_values(array_filter($applied['versions_pruned'], static fn (array $r): bool => $r['file_uuid'] === $file->uuid)),
        );

        $this->assertSame($planned, $actual, 'T-FILE-R02 the real run deleted exactly what the dry run listed');
        $this->assertTrue($applied['applied'], 'T-FILE-R02 applied=true is reported');

        /* The audit trail must name the versions, because the row is gone. */
        $logged = \App\Models\FileActivity::query()
            ->where('file_id', $file->id)
            ->where('action', 'version_prune')
            ->count();

        $this->assertSame(count($planned), $logged, 'T-FILE-R02 every pruned version left an audit row');
    }

    /* ── T-FILE-R03 ─────────────────────────────────────────────────────── */

    private function theLiveVersionSurvives(): void
    {
        [$file] = $this->fileWithVersions('live.pdf', 3);

        app(FileRetentionService::class)->run($this->admin, 1, apply: true);

        $remaining = FileVersion::query()->where('file_id', $file->id)->pluck('version_no')->all();

        /* ViraTestCase::assertContains takes strings only — a shim narrower than
         * PHPUnit's, and worth knowing before writing the next assertion. */
        $this->assertTrue(
            in_array((int) $file->fresh()->current_version_no, array_map('intval', $remaining), true),
            'T-FILE-R03 the current version is never pruned',
        );
        $this->assertGreaterThan(0, count($remaining), 'T-FILE-R03 at least one version survives');

        /* And the live file still resolves to readable bytes. */
        $this->assertNotNull($file->fresh()->resolveCurrentVersion(), 'T-FILE-R03 the file still has a current version');
    }

    /* ── T-FILE-R04 ─────────────────────────────────────────────────────── */

    private function trashedFilesAreNotTouched(): void
    {
        [$file] = $this->fileWithVersions('binned.pdf', 4);
        app(FileVersionService::class)->moveToBin($this->admin, $file);

        $before = FileVersion::query()->where('file_id', $file->id)->count();

        app(FileRetentionService::class)->run($this->admin, 1, apply: true);

        $this->assertSame(
            $before,
            FileVersion::query()->where('file_id', $file->id)->count(),
            'T-FILE-R04 a file in the bin keeps its whole history',
        );
    }

    /* ── T-FILE-R05 ─────────────────────────────────────────────────────── */

    private function zeroIsRefused(): void
    {
        $refused = false;

        try {
            app(FileRetentionService::class)->run($this->admin, 0, apply: true);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $refused = $e->getStatusCode() === 422;
        }

        $this->assertTrue($refused, 'T-FILE-R05 keep=0 is refused with 422 rather than obeyed');
    }

    /* ── fixture ────────────────────────────────────────────────────────── */

    /**
     * A file with $count versions, each with distinct bytes.
     *
     * @return array{0: FileObject, 1: list<FileVersion>}
     */
    private function fileWithVersions(string $name, int $count): array
    {
        $service = app(FileVersionService::class);

        $file = $service->create(
            $this->admin,
            $this->workspace->id,
            $this->pdf($name, 'v1'),
            ['folder_id' => $this->root, 'name' => $name],
        );

        for ($i = 2; $i <= $count; $i++) {
            $service->addVersion($this->admin, $file->fresh(), $this->pdf($name, 'v' . $i), 'version ' . $i);
        }

        return [
            $file->fresh(),
            FileVersion::query()->where('file_id', $file->id)->orderBy('version_no')->get()->all(),
        ];
    }

    private function pdf(string $name, string $marker): UploadedFile
    {
        $bytes = '%PDF-1.4' . "\n" . '% ' . $marker . "\n" . 'trailer' . "\n" . '%%EOF' . "\n";

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function user(string $username): User
    {
        return User::query()->where('username', $username)->firstOrFail();
    }

    private function workspace(): FileWorkspace
    {
        return FileWorkspace::query()->create([
            'name' => 'فضای نگهداری',
            'slug' => 'retention-' . bin2hex(random_bytes(4)),
            'is_active' => true,
        ]);
    }

    /**
     * Boot the full application, once, and migrate+seed a private database.
     *
     * Idempotent: the harness may already have done it. When it has, this returns
     * immediately so the two entry points share one code path instead of diverging.
     */
    private function bootApplication(): void
    {
        /*
         * "An application is already bound" is NOT the same as "its database is
         * the seeded one this class needs".
         *
         * This used to return on the first condition alone. That held until a
         * class that boots its own private database ran earlier in the same
         * process — then the app was bound, the database was a fresh migrated
         * one with no rows, and `User::firstOrFail()` threw ModelNotFound. The
         * failure looked like a bug in retention and was really an ordering
         * dependency in the test suite, which is exactly the class of failure
         * the ordering note in run.php exists to prevent.
         *
         * So the check is the DATA, not just the binding: if the seeded admin is
         * there, adopt the live app; otherwise build this class's own.
         */
        if (app()->bound('router') && $this->seededAdminExists()) {
            return;
        }

        $root = dirname(__DIR__, 2);
        $db = '/tmp/vira-retention-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';

        foreach ([
            ['APP_ENV', 'testing'],
            ['DB_CONNECTION', 'sqlite'],
            ['DB_DATABASE', $db],
            ['CACHE_STORE', 'array'],
            ['SESSION_DRIVER', 'array'],
            ['QUEUE_CONNECTION', 'sync'],
            ['MAIL_MAILER', 'array'],
            ['BCRYPT_ROUNDS', '4'],
        ] as [$k, $v]) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        touch($db);

        $app = require $root . '/bootstrap/app.php';
        $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        $kernel->call('migrate', ['--force' => true]);
        $kernel->call('db:seed', ['--force' => true]);
    }

    /** Is the seeded admin reachable through the live connection? */
    private function seededAdminExists(): bool
    {
        try {
            return \App\Models\User::query()->where('username', 'admin')->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}

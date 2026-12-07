<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\ViraTestCase;

/**
 * PHASE 4 — the workspace scope on the file routes. A NON-FINDING, pinned.
 *
 * WHY THIS TEST EXISTS EVEN THOUGH THERE WAS NOTHING TO FIX
 * ---------------------------------------------------------
 * Ten file actions are routed as `workspace/{workspace}/files/{file:uuid}/...` and
 * take BOTH models:
 *
 *     download(Request $request, FileWorkspace $workspace, FileObject $file)
 *
 * Not one of them reads `$workspace`. Their authorisation call is
 *
 *     $this->permissions->authorize($user, $file, FileCapability::DOWNLOAD);
 *
 * which inspects the FILE and nothing else. On inspection that looked like a
 * horizontal authorisation hole: address a file under any workspace you like and
 * the controller would serve it, because nothing compares the two.
 *
 * IT IS NOT A HOLE. The comparison happens before the controller is entered.
 * Laravel's implicit child binding resolves the child through the PARENT's
 * relationship — `{file}` under `{workspace}` becomes
 *
 *     FileWorkspace::findOrFail($workspace)->files()->where('uuid', $file)->firstOrFail()
 *
 * so a pair that does not belong together raises ModelNotFoundException and the
 * request never reaches `download()`. Measured: own workspace 200, foreign
 * workspace ModelNotFoundException → 404.
 *
 * So the unused `$workspace` parameter is redundant, not unsafe. Removing it
 * would not change behaviour; keeping it documents the URL's structure. Nothing
 * was changed in the controller for this — and this class exists because "we
 * looked at it and it was fine" is worth no more than any other claim unless a
 * test keeps it true.
 *
 * WHAT WOULD BREAK THIS
 * ---------------------
 * Any of these silently removes the scope, and this test fails:
 *   - renaming `FileWorkspace::files()` (Laravel derives the relationship name
 *     from the singular child type: file → files)
 *   - declaring an explicit `Route::bind('file', ...)` that ignores the parent
 *   - replacing the route with `{file}` bound at top level
 *   - switching the parameter to `{file:id}` while the model's route key is uuid
 */
final class WorkspaceScopeTest extends ViraTestCase
{
    private string $fullDb;

    private string $diskRoot;

    private int $userId;

    private int $workspaceA;

    private int $workspaceB;

    public function run(): void
    {
        try {
            $this->boot();
            $this->scenarioOwnWorkspaceIsServed();
            $this->scenarioCrossWorkspaceIsRefused();
            $this->scenarioChildBindingIsWhatRefusesIt();
        } finally {
            $this->cleanup();
        }
    }

    private function boot(): void
    {
        /*
         * Full application, not the Capsule harness: these are real HTTP requests
         * and need the auth factory, the session, the router and the exception
         * handler. The Capsule harness has none of them.
         */
        $this->fullDb = sys_get_temp_dir() . '/vira-ws-scope-' . getmypid() . '.sqlite';

        foreach ([
            ['APP_ENV', 'testing'],
            ['DB_CONNECTION', 'sqlite'],
            ['DB_DATABASE', $this->fullDb],
            ['CACHE_STORE', 'array'],
            ['SESSION_DRIVER', 'array'],
            ['QUEUE_CONNECTION', 'sync'],
            ['APP_KEY', 'base64:' . base64_encode(hash('sha256', 'ws-scope', true))],
        ] as [$k, $v]) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        touch($this->fullDb);

        $this->diskRoot = sys_get_temp_dir() . '/vira-ws-disk-' . getmypid();
        @mkdir($this->diskRoot, 0777, true);
        file_put_contents($this->diskRoot . '/v1.txt', 'محتوای آزمایشی');

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $console = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        $console->bootstrap();
        $console->call('migrate', ['--force' => true]);

        config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $this->diskRoot]]);

        $this->userId = (int) DB::table('users')->insertGetId([
            'name' => 'مدیر پرونده',
            'username' => 'ws_' . uniqid(),
            'password' => Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->workspaceA = (int) DB::table('file_workspaces')->insertGetId([
            'name' => 'الف', 'slug' => 'ws-a-' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->workspaceB = (int) DB::table('file_workspaces')->insertGetId([
            'name' => 'ب', 'slug' => 'ws-b-' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $file = (int) DB::table('file_objects')->insertGetId([
            'uuid' => 'f-' . bin2hex(random_bytes(6)),
            'workspace_id' => $this->workspaceA,
            'name' => 'سند.txt',
            'mime' => 'text/plain',
            'size' => 10,
            'sha256' => str_repeat('a', 64),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('file_versions')->insert([
            'file_id' => $file,
            'version_no' => 1,
            'storage_disk' => 'local',
            'storage_path' => 'v1.txt',
            'original_name' => 'سند.txt',
            'mime' => 'text/plain',
            'size' => 10,
            'sha256' => str_repeat('a', 64),
            'created_by' => $this->userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        auth()->loginUsingId($this->userId);
    }

    private function fileUuid(): string
    {
        return (string) DB::table('file_objects')->where('workspace_id', $this->workspaceA)->value('uuid');
    }

    /**
     * Dispatch and return the status. A ModelNotFoundException is what the kernel
     * turns into a 404 for a browser; caught here so the assertion can name it.
     */
    private function statusFor(int $workspaceId): array
    {
        try {
            $response = app()->handle(\Illuminate\Http\Request::create(
                "/workspace/{$workspaceId}/files/{$this->fileUuid()}/download",
                'GET',
            ));

            return [$response->getStatusCode(), null];
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return [404, 'ModelNotFoundException'];
        }
    }

    /** The guard must not be a blanket refusal. */
    private function scenarioOwnWorkspaceIsServed(): void
    {
        [$status, $why] = $this->statusFor($this->workspaceA);

        $this->assertSame(200, $status,
            'ID-01 a file addressed under its OWN workspace is served (got ' . $status . ($why ? " via {$why}" : '') . ')');
    }

    /** The actual assertion: crossing workspaces yields the SAME answer as a missing file. */
    private function scenarioCrossWorkspaceIsRefused(): void
    {
        [$status, $why] = $this->statusFor($this->workspaceB);

        $this->assertSame(404, $status,
            'ID-02 the same file under ANOTHER workspace is 404 — indistinguishable from a file '
            . 'that does not exist, which is the correct answer: it is not in this workspace');
        /*
         * The kernel renders ModelNotFoundException as 404 for a browser, so the
         * exception class is not observable here. ID-03 pins the MECHANISM
         * instead, which is the part that could silently regress.
         */
        $this->assertNull($why, 'ID-02 the refusal surfaced as a rendered 404 (the kernel handles it before the test can see the exception)');
    }

    /**
     * Pin the MECHANISM. The refusal is only trustworthy while the route uses child
     * binding; an explicit bind or a top-level {file} would silently drop the scope
     * while the test above could keep passing for an unrelated reason.
     */
    private function scenarioChildBindingIsWhatRefusesIt(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->getName() === 'workspace.files.download');

        $this->assertNotNull($route, 'ID-03 the workspace file route is still registered under its name');
        $this->assertSame('workspace/{workspace}/files/{file}/download', $route->uri(),
            'ID-03 the route still nests {file} inside {workspace}');
        $this->assertSame(['file' => 'uuid'], $route->bindingFields(),
            'ID-03 {file} is still bound by uuid (not an enumerable id)');

        /*
         * And the relationship Laravel derives the child binding from must exist —
         * `Str::plural(Str::camel('file'))` = 'files'.
         */
        $workspace = \App\Models\FileWorkspace::query()->findOrFail($this->workspaceA);

        $this->assertTrue(
            method_exists($workspace, 'files'),
            'ID-03 FileWorkspace::files() exists, which is what implicit child binding uses',
        );

        $scoped = $workspace->files()->where('uuid', $this->fileUuid())->exists();
        $this->assertTrue($scoped, 'ID-03 the file is reachable through the parent relationship');
    }

    private function cleanup(): void
    {
        foreach (glob($this->diskRoot . '/*') ?: [] as $f) {
            @unlink($f);
        }

        @rmdir($this->diskRoot);
        @unlink($this->fullDb);
    }
}

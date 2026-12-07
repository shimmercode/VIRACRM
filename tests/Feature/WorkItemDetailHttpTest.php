<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\ViraTestCase;

/**
 * REGRESSION — `/work-items/{id}` returned HTTP 500 on every row.
 *
 * WHAT BROKE
 * ----------
 * Commit 866237c ("make the reminder reach the screen, and let a due date
 * move") added this to resources/views/work-items/show.blade.php:212:
 *
 *     JalaliDate::fromGregorian(...)->format('Y/m/d')
 *
 * `JalaliDate` has formatAscii(), formatPersian() and formatLongPersian().
 * It has never had `format()`. The ternary guard meant nothing was rendered
 * while `due_date` was null — and `work_items.due_date` is NOT NULL, so the
 * guard could never fire on a real row:
 *
 *     $table->date('due_date')->index();    // 2026_01_01_000400:140
 *
 * Every existing work item therefore crashed the detail page. The 63-page
 * visual review recorded the page as REVIEWED_NO_KNOWN_DEFECT because the
 * captures predate 866237c, and the whole suite missed it because no test in
 * this repository issued a single HTTP request — every assertion was made
 * against database rows.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * It is the first HTTP test in tests/Feature. It renders the real page through
 * the real HTTP kernel against a real database, so a Blade error is a failure
 * rather than an invisible hole. The calendar assertions double as the
 * contract for the replacement method: the input value must be the ASCII
 * Jalali date the form expects, not a locale-formatted one.
 *
 * T-WI-HTTP-01  the detail page renders for every work item, no 500
 * T-WI-HTTP-02  the `due_date` input carries the correct Jalali date
 * T-WI-HTTP-03  a missing work item is 404, not 500
 * T-WI-HTTP-04  the rendered date rejects the removed `format()` contract
 */
final class WorkItemDetailHttpTest extends ViraTestCase
{
    private ?string $db = null;

    public function run(): void
    {
        $this->bootDatabase();

        try {
            $this->everyWorkItemRenders();
            $this->dueDateIsJalaliAscii();
            $this->missingItemIsNotFound();
            $this->rendererCannotRegressToFormat();
        } finally {
            $this->dropDatabase();
        }
    }

    /* ── fixtures ──────────────────────────────────────────────────────── */

    private function bootDatabase(): void
    {
        $this->db = sys_get_temp_dir() . '/vira-wihttp-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
        touch($this->db);

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $this->db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $this->db;

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $kernel = $app->make(ConsoleKernel::class);
        $kernel->bootstrap();

        if ($kernel->call('migrate', ['--force' => true]) !== 0) {
            throw new \RuntimeException('migrate failed: ' . $kernel->output());
        }
        if ($kernel->call('db:seed', ['--force' => true]) !== 0) {
            throw new \RuntimeException('seed failed: ' . $kernel->output());
        }

        /*
         * The seeded admin is created with must_change_password = true, and
         * EnsurePasswordChanged is appended to the web group — so every request
         * from a fresh admin is redirected to /password before it reaches a
         * controller. That is correct product behaviour and it must not be
         * weakened for a test.
         *
         * Clearing the flag is what a real administrator does once: choose a
         * password. The test asserts the work-item page, not the password flow.
         */
        DB::table("users")->where("id", 1)->update([
            'must_change_password' => false,
            'password_changed_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function dropDatabase(): void
    {
        DB::disconnect();

        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if ($this->db !== null && is_file($this->db . $suffix)) {
                @unlink($this->db . $suffix);
            }
        }
    }

    /** A project is required: work_items.project_id has a foreign key. */
    private function seedWorkItems(): array
    {
        $projectId = (int) DB::table('projects')->insertGetId([
            'customer_id' => DB::table('customers')->insertGetId([
                'company_name' => 'مشتری آزمون تاریخ',
                'type' => 'legal',
                'status' => 'active',
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ]),
            'title' => 'پروژه آزمون تاریخ',
            'type' => 'seo',
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $ids = [];

        /* Gregorian due dates whose Jalali form is fixed by JalaliDateTest's
         * golden pairs, plus a leap-year boundary and a year boundary.
         *
         * `period` differs per row on purpose: work_items carries a UNIQUE
         * constraint on (project_id, kind, period), so three obligations for one
         * project in one period cannot coexist. That constraint is a product
         * guarantee — it is what stops the same invoice being scheduled twice —
         * so the fixture works with it rather than around it. */
        $cases = [
            '2026-11-27' => ['1405/09/06', '1405-09'],
            '2027-03-20' => ['1405/12/29', '1405-12'],
            '2027-03-21' => ['1406/01/01', '1406-01'],
        ];

        foreach ($cases as $gregorian => [$jalali, $period]) {
            $ids[] = [
                'id' => (int) DB::table('work_items')->insertGetId([
                    'project_id' => $projectId,
                    'kind' => 'invoice',
                    'due_date' => $gregorian . ' 00:00:00',
                    'period' => $period,
                    'state' => 'pending',
                    'created_at' => '2026-01-01 00:00:00',
                    'updated_at' => '2026-01-01 00:00:00',
                ]),
                'jalali' => $jalali,
                'gregorian' => $gregorian,
            ];
        }

        return $ids;
    }

    /* ── the request under test ────────────────────────────────────────── */

    /**
     * Render through the real HTTP kernel, authenticated as the seeded admin.
     *
     * THE HARD PART IS THE SESSION, NOT THE GUARD.
     *
     * `Auth::login()` only writes the user id into the session that is current
     * for this process. The HTTP kernel builds its own request and runs the
     * session middleware, which starts a *fresh* store keyed by the request's
     * cookie. Setting the guard without handing the kernel a session whose id
     * matches that cookie produces a 302 to /login — which is exactly what the
     * first version of this test did (18 assertions, all redirects).
     *
     * So the session is built here, given a fixed id, saved through the
     * configured driver (database), and the encrypted cookie for that id is
     * attached to the request. The kernel then resolves the same session and
     * finds the authenticated user in it. This is the same round trip a real
     * browser makes, minus the network.
     */
    private function get(string $uri): array
    {
        $app = app();

        $user = \App\Models\User::query()->orderBy('id')->firstOrFail();

        $session = $app['session']->driver();
        $session->setId(hash('sha1', $uri . getmypid() . random_bytes(8)));
        $session->start();
        $session->put(Auth::guard()->getName(), $user->getAuthIdentifier());
        $session->save();

        $cookieName = (string) config('session.cookie');
        $cookieValue = \Illuminate\Support\Facades\Crypt::encrypt($session->getId());

        $request = Request::create($uri, 'GET', [], [$cookieName => $cookieValue]);
        $request->setLaravelSession($session);

        $response = $app->make(HttpKernel::class)->handle($request);

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent()];
    }

    /* ── T-WI-HTTP-01 ──────────────────────────────────────────────────── */

    private function everyWorkItemRenders(): void
    {
        foreach ($this->seedWorkItems() as $row) {
            $res = $this->get('/work-items/' . $row['id']);

            $this->assertSame(
                200,
                $res['status'],
                "GET /work-items/{$row['id']} must be 200 — this is the exact route that returned 500"
            );

            $this->assertGreaterThan(
                5000,
                strlen($res['body']),
                "GET /work-items/{$row['id']} must return a full page, not an error page"
            );
        }
    }

    /* ── T-WI-HTTP-02 ──────────────────────────────────────────────────── */

    private function dueDateIsJalaliAscii(): void
    {
        foreach ($this->seedWorkItems() as $row) {
            $res = $this->get('/work-items/' . $row['id']);

            $this->assertMatches(
                '/id="due_date"[^>]*value="\d{4}\/\d{2}\/\d{2}"/s',
                $res['body'],
                "the due date input for {$row['id']} must carry a Y/m/d value"
            );

            $this->assertContains(
                'value="' . $row['jalali'] . '"',
                $res['body'],
                "{$row['gregorian']} must render as {$row['jalali']} — the Jalali ASCII form the form round-trips"
            );
        }
    }

    /* ── T-WI-HTTP-03 ──────────────────────────────────────────────────── */

    private function missingItemIsNotFound(): void
    {
        $res = $this->get('/work-items/999999');

        $this->assertSame(404, $res['status'], 'an absent work item must be 404, never 500');
    }

    /* ── T-WI-HTTP-04 ──────────────────────────────────────────────────── */

    /**
     * The removed contract, asserted directly: the render target must expose
     * the three format methods and must NOT expose the one that never existed.
     *
     * This is the assertion that would have caught 866237c before merge. A
     * Blade file cannot be type-checked, but the class it calls can.
     */
    private function rendererCannotRegressToFormat(): void
    {
        $class = new \ReflectionClass(\App\Support\JalaliDate::class);

        foreach (['formatAscii', 'formatPersian', 'formatLongPersian'] as $method) {
            $this->assertTrue(
                $class->hasMethod($method),
                "JalaliDate::{$method}() must exist — it is the sanctioned formatter"
            );
        }

        $this->assertFalse(
            $class->hasMethod('format'),
            'JalaliDate::format() must not exist; calling it is what broke /work-items/{id}. '
            . 'If a format() is ever added, this test is the place that decision becomes visible.'
        );

        /*
         * And the view must not call an unsanctioned formatter either, whatever
         * the class happens to offer today.
         *
         * A previous version of this assertion stripped the three sanctioned
         * names out of the source and then looked for `JalaliDate::fromGregorian`
         * — which is the *factory*, not a formatter. It never could have failed
         * for the right reason. What the regression actually needs is: every
         * `->method(` chained onto a JalaliDate expression in this view must be
         * one of the sanctioned three.
         */
        $view = (string) file_get_contents(
            dirname(__DIR__, 2) . '/resources/views/work-items/show.blade.php'
        );

        preg_match_all(
            '/JalaliDate::from\w+\((?:[^()]|\([^()]*\))*\)\s*->\s*(\w+)\s*\(/',
            $view,
            $calls
        );

        $this->assertGreaterThan(
            0,
            count($calls[1]),
            'show.blade.php is expected to format at least one Jalali date; '
            . 'if that changed, this regression test must be updated deliberately'
        );

        foreach ($calls[1] as $method) {
            $this->assertTrue(
                in_array($method, ['formatAscii', 'formatPersian', 'formatLongPersian'], true),
                "show.blade.php chains ->{$method}() onto a JalaliDate — "
                . 'only the three sanctioned formatters may be used'
            );
        }
    }
}

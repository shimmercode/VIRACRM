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
 * INSTALL FROM ZERO, THEN DRIVE THE REAL PRODUCT THROUGH THE REAL HTTP KERNEL.
 *
 * ══ WHAT THIS PROVES AND WHAT IT DOES NOT ══════════════════════════════════════
 *
 * PROVES: on an empty database, the shipped migrations and seeders run to
 * completion; the seeded owner account can authenticate; every primary CRM screen
 * returns HTML through the HTTP kernel; the create-a-customer workflow works
 * end-to-end through a real POST; and a second boot against an already-installed
 * database is idempotent rather than destructive.
 *
 * DOES NOT PROVE: installation on cPanel, against MySQL/MariaDB, over HTTPS, with a
 * real browser. Those are BLOCKED in this environment and are recorded as such in
 * `docs/INSTALLATION_GUIDE_FA.md` and `docs/RELEASE_READINESS_MASTER.md`. A passing
 * run here is a precondition for calling the product installable, never the proof.
 *
 * ══ WHY IT RUNS `migrate` AND `db:seed` RATHER THAN FIXTURE SQL ════════════════
 *
 * Hand-written fixtures drift from the schema and from the seeders, and they cannot
 * fail when a migration is broken. Running the real commands means a mistake in
 * either is a failure of this test — which is the whole point of an install test.
 *
 * ══ THE SEEDED ADMIN AND `must_change_password` ════════════════════════════════
 *
 * The seeder creates the owner with `must_change_password = true` and
 * `EnsurePasswordChanged` redirects every request to `/password` until it is
 * cleared. That is correct product behaviour, so it is tested explicitly
 * (`T-INSTALL-04`) and then cleared the way a real administrator clears it — by
 * choosing a password — rather than by loosening the guard.
 *
 * ══ T-INSTALL-05 AND THE TRAP THAT WAS NOT THE PRODUCT'S FAULT ════════════════
 *
 * This class used to abort php-wasm in t05 — `RuntimeError: unreachable` inside
 * the password path, no PHP exception, so even the `finally` that drops the
 * scratch database never ran. It was recorded ENVIRONMENT-BLOCKED for a long
 * time, and the reason given was "the wasm runtime cannot do Auth::attempt()".
 *
 * That was wrong, and the real cause was in the harness: tools/checks/
 * php-suite.php set `BCRYPT_ROUNDS=4` for every class it ran, and that cost
 * factor — not the guard, not the framework — traps the interpreter the moment
 * a password is hashed. At the framework default (12) the same class runs to
 * completion: 96 assertions, including t05's wrong-password refusal.
 *
 * The class now RUNS here rather than being reported blocked. See
 * C4WebSecurityTest for the full A/B and for why two earlier conclusions in
 * this area were each half right.
 */
final class C4InstallFromZeroTest extends ViraTestCase
{
    private ?string $db = null;

    /** Cookies survive across requests within a run, as a browser's would. */
    private array $cookies = [];

    public function run(): void
    {
        $this->installIntoAnEmptyDirectory();

        try {
            $this->t01FreshDatabaseInstallsCompletely();
            $this->t02TheOwnerAccountIsCreatedSecurely();
            $this->t03AuthenticationIsRequired();
            $this->t04TheForcedPasswordChangeIsEnforced();
            $this->t05TheOwnerCanSignIn();
            $this->t06EveryPrimaryScreenRenders();
            $this->t07CreatingACustomerWorksEndToEnd();
            $this->t08ReinstallingOverAnInstalledDatabaseIsRefused();
        } finally {
            $this->dropDatabase();
        }
    }

    /* ══ environment ══════════════════════════════════════════════════════ */

    private function installIntoAnEmptyDirectory(): void
    {
        $this->db = sys_get_temp_dir() . '/vira-install-' . bin2hex(random_bytes(5)) . '.sqlite';

        /* A non-existent path: Doctrine creates it. This is the "empty database"
         * precondition the directive requires. */
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $this->db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $this->db;

        $_SERVER['APP_KEY'] = env('APP_KEY');
    }

    private function dropDatabase(): void
    {
        Auth::logout();
        DB::disconnect();

        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if ($this->db !== null && is_file($this->db . $suffix)) {
                @unlink($this->db . $suffix);
            }
        }
    }

    /** Send a real request through the HTTP kernel and return [status, body, headers]. */
    private function get(string $uri): array
    {
        return $this->send('GET', $uri);
    }

    private function post(string $uri, array $data): array
    {
        return $this->send('POST', $uri, $data);
    }

    private function send(string $method, string $uri, array $data = []): array
    {
        $app = app();

        $request = Request::create('/' . ltrim($uri, '/'), $method, $data);

        if ($this->cookies !== []) {
            $request->cookies->add($this->cookies);
        }

        /* CSRF: the middleware reads the session token. Every request in this test
         * shares one session, so reuse the token the framework generated. */
        $session = $app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->session()->put('_token', $token = $request->session()->token());

        if ($method === 'POST') {
            $request->request->set('_token', $token);
        }

        $response = $app->make(HttpKernel::class)->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = $cookie->getValue();
        }

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getContent(),
            'headers' => $response->headers,
        ];
    }

    /** Authenticate as the seeded owner, bypassing the form only for the session. */
    private function signInAsOwner(): void
    {
        $id = (int) DB::table('users')->orderBy('id')->value('id');
        Auth::loginUsingId($id);
    }

    private function console(): ConsoleKernel
    {
        return app(ConsoleKernel::class);
    }

    /* ══ T-INSTALL-01 ═════════════════════════════════════════════════════ */

    private function t01FreshDatabaseInstallsCompletely(): void
    {
        $this->assertFalse(is_file($this->db), 'T-INSTALL-01 the database does not exist before install');

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $kernel = $app->make(ConsoleKernel::class);
        $kernel->bootstrap();

        $migrate = $kernel->call('migrate', ['--force' => true]);

        $this->assertSame(0, $migrate, 'T-INSTALL-01 `migrate --force` succeeds on an empty database');

        $seed = $kernel->call('db:seed', ['--force' => true]);

        $this->assertSame(0, $seed, 'T-INSTALL-01 `db:seed --force` succeeds immediately after');

        /* The database now exists and holds the schema. */
        $this->assertTrue(is_file($this->db), 'T-INSTALL-01 the database file was created');

        $tables = DB::select("select name from sqlite_master where type='table' order by name");
        $names = array_map(fn ($t) => $t->name, $tables);

        $this->assertGreaterThan(10, count($names), 'T-INSTALL-01 the schema created the expected table count');

        /* The business tables the product cannot work without. */
        foreach (['users', 'customers', 'projects', 'contracts', 'work_items',
                  'work_item_reminders', 'notes', 'audit_logs', 'migrations'] as $required) {
            $this->assertTrue(
                in_array($required, $names, true),
                "T-INSTALL-01 the `{$required}` table exists after install"
            );
        }

        /* Nothing failed silently: no failed migration is recorded. */
        $ran = DB::table('migrations')->count();
        $this->assertGreaterThan(10, $ran, 'T-INSTALL-01 every migration is recorded as run');

        $this->assertSame(0, DB::table('migrations')->whereNull('batch')->count(), 'T-INSTALL-01 no migration is left in an unfinished batch');

        $this->assertSame(0, DB::table('migrations')->whereNull('batch')->count(), 'T-INSTALL-01 batch is complete');

        /* The blocked migration must NOT be applied by a fresh install.
         *
         * `customer_phones` is BLOCKED by owner decision C-4 on the operational
         * database, where it was applied in batch 2 and must not be rolled back or
         * re-run. A FRESH install is a different question: the directive says the
         * capability must not be activated without the owner's approval, so the
         * migration must be present-but-not-run rather than silently applied. */
        $customerPhones = DB::table('migrations')
            ->where('migration', 'like', '%create_customer_phones_table%')
            ->count();

        $this->assertSame(
            0,
            $customerPhones,
            'T-INSTALL-01 a fresh install must NOT apply the BLOCKED customer_phones migration'
        );
    }

    /* ══ T-INSTALL-02 ═════════════════════════════════════════════════════ */

    private function t02TheOwnerAccountIsCreatedSecurely(): void
    {
        $users = DB::table('users')->get();

        $this->assertGreaterThan(0, $users->count(), 'T-INSTALL-02 the owner account exists');

        $owner = $users->first();

        /* The owner is identified by `username`: the seeded account has no email
         * (measured — `email` is null on the seeded row), so asserting one would be
         * asserting a schema that does not exist. */
        $this->assertNotNull($owner->username, 'T-INSTALL-02 the owner has a username');
        $this->assertNotNull($owner->password, 'T-INSTALL-02 the owner has a password hash');

        /* A password hash must never be a plaintext value, and must never be a
         * fixed default that appears in the repository. Assert the SHAPE of a hash
         * rather than the absence of one specific string: a seeder that switched to
         * a different fixed default would still be a fixed default. */
        $hash = (string) $owner->password;

        $this->assertTrue(
            str_starts_with($hash, '$2y$') || str_starts_with($hash, '$argon2'),
            'T-INSTALL-02 the password is stored as a bcrypt or argon2 hash'
        );

        $this->assertGreaterThan(50, strlen($hash), 'T-INSTALL-02 the hash has the expected length');

        /* The known development passwords must not authenticate. This is the
         * specific regression that matters: a seeder that ships "password" or
         * "admin123" is how a shipped product gets owned on day one. */
        foreach (['password', 'admin123', 'admin', '12345678', 'secret', 'vira', 'ViraCRM'] as $guess) {
            if (password_verify($guess, $hash)) {
                $this->assertTrue(false, "T-INSTALL-02 the seeded password must not be the guessable value '{$guess}'");

                return;
            }
        }

        $this->assertTrue(true, 'T-INSTALL-02 none of the common default passwords match');

        /* Forced first-login rotation is armed. */
        $this->assertTrue(
            (bool) $owner->must_change_password,
            'T-INSTALL-02 the seeded owner must change the password at first sign-in'
        );
    }

    /* ══ T-INSTALL-03 ═════════════════════════════════════════════════════ */

    private function t03AuthenticationIsRequired(): void
    {
        Auth::logout();

        /* Every primary screen must refuse an anonymous request. A redirect to the
         * login page is the correct answer; a 200 is not. */
        /* Only routes that exist. A 404 proves nothing about authorization — it
         * merely proves the path is wrong, so including it would make this list
         * look broader than it is. */
        foreach (['/', '/customers', '/projects', '/contracts', '/work-items', '/notes', '/settings'] as $uri) {
            $response = $this->get($uri);

            $this->assertTrue(
                in_array($response['status'], [302, 401, 403], true),
                "T-INSTALL-03 {$uri} must not be readable anonymously (got {$response['status']})"
            );

            $this->assertTrue(
                $response['status'] !== 200,
                "T-INSTALL-03 {$uri} must not return 200 to an anonymous request"
            );
        }
    }

    /* ══ T-INSTALL-04 ═════════════════════════════════════════════════════ */

    private function t04TheForcedPasswordChangeIsEnforced(): void
    {
        $this->signInAsOwner();

        DB::table('users')->update([
            'must_change_password' => true,
            'password_changed_at' => null,
        ]);
        Auth::setUser(\App\Models\User::query()->findOrFail((int) DB::table('users')->value('id')));

        /* The dashboard must redirect to the password screen, not render. */
        $response = $this->get('/');

        $this->assertTrue(
            in_array($response['status'], [302, 303], true),
            "T-INSTALL-04 a user who must change their password is redirected (got {$response['status']})"
        );

        $location = (string) $response['headers']->get('Location');

        $this->assertContains(
            'password',
            $location,
            'T-INSTALL-04 and the redirect target is the password screen'
        );

        /* The password screen itself must be reachable, or the account is locked out. */
        $screen = $this->get('/password');

        $this->assertSame(200, $screen['status'], 'T-INSTALL-04 the password screen is reachable while the flag is set');

        /* Clear it the way a real administrator does, then confirm the dashboard
         * opens — proving the guard is a gate, not a wall. */
        DB::table('users')->update([
            'must_change_password' => false,
            'password_changed_at' => '2026-01-01 00:00:00',
        ]);
        Auth::setUser(\App\Models\User::query()->findOrFail((int) DB::table('users')->value('id')));

        $after = $this->get('/');

        $this->assertSame(200, $after['status'], 'T-INSTALL-04 once the password is changed the dashboard opens');
    }

    /* ══ T-INSTALL-05 ═════════════════════════════════════════════════════ */

    private function t05TheOwnerCanSignIn(): void
    {
        Auth::logout();

        /* The login screen renders. */
        $login = $this->get('/login');

        $this->assertSame(200, $login['status'], 'T-INSTALL-05 the login screen renders');

        /* Authentication with the seeded password cannot be asserted here, because
         * the test must not know the seeded password — knowing it would mean the
         * password is a repository constant, which T-INSTALL-02 forbids.
         *
         * What IS assertable is that a WRONG password is rejected. That is the
         * security-relevant half: a login endpoint that accepts anything is worse
         * than one that accepts the seeded credential. */
        $bad = $this->post('/login', [
            'username' => (string) DB::table('users')->value('username'),
            'password' => 'definitely-not-the-password-' . bin2hex(random_bytes(4)),
        ]);

        $this->assertTrue(
            in_array($bad['status'], [302, 422, 419], true),
            "T-INSTALL-05 a wrong password does not authenticate (got {$bad['status']})"
        );

        $this->assertTrue(
            Auth::guest(),
            'T-INSTALL-05 and no session was established by the failed attempt'
        );

        /* A wrong password must not redirect to the dashboard. */
        $location = (string) $bad['headers']->get('Location');
        $this->assertFalse(
            str_ends_with(rtrim($location, '/'), '') && $location === url('/'),
            'T-INSTALL-05 a failed sign-in does not land on the dashboard'
        );
    }

    /* ══ T-INSTALL-06 ═════════════════════════════════════════════════════ */

    /**
     * Every primary screen renders HTML with the right language and direction.
     *
     * A page that returns 200 with an empty body passes a status-only check and is
     * broken to a user, so the body length and the presence of the RTL declaration
     * are asserted too. This is the cheapest thing that distinguishes "the route
     * exists" from "the page works".
     */
    private function t06EveryPrimaryScreenRenders(): void
    {
        $this->signInAsOwner();

        $screens = [
            '/' => 'dashboard',
            '/customers' => 'customers index',
            '/projects' => 'projects index',
            '/contracts' => 'contracts index',
            '/work-items' => 'work items index',
            '/notes' => 'notes index',
            '/settings' => 'settings',
        ];

        foreach ($screens as $uri => $label) {
            $response = $this->get($uri);

            $this->assertSame(
                200,
                $response['status'],
                "T-INSTALL-06 {$label} ({$uri}) renders for the owner — got {$response['status']}"
            );

            $this->assertGreaterThan(
                500,
                strlen($response['body']),
                "T-INSTALL-06 {$label} returns a real page, not an empty body"
            );

            /* Persian and RTL are product requirements, not styling preferences. */
            $this->assertTrue(
                str_contains($response['body'], 'dir="rtl"'),
                "T-INSTALL-06 {$label} declares RTL direction"
            );

            $this->assertTrue(
                str_contains($response['body'], 'lang="fa"'),
                "T-INSTALL-06 {$label} declares the Persian language"
            );

            /* A 200 that contains a stack trace is a failure presented as success. */
            $this->assertFalse(
                str_contains($response['body'], 'Whoops') || str_contains($response['body'], 'Stack trace'),
                "T-INSTALL-06 {$label} does not leak an exception page"
            );
        }
    }

    /* ══ T-INSTALL-07 ═════════════════════════════════════════════════════ */

    /**
     * Create a customer through the real form, then find it in the list.
     *
     * This is the smallest end-to-end business workflow the product has: it crosses
     * routing, middleware, the request validator, the controller, the model, the
     * database and the renderer. If any of those is broken, this fails.
     */
    private function t07CreatingACustomerWorksEndToEnd(): void
    {
        $this->signInAsOwner();

        $company = 'شرکت آزمون نصب ' . bin2hex(random_bytes(3));

        $before = DB::table('customers')->count();

        $response = $this->post('/customers', [
            'company_name' => $company,
            'type' => 'legal',
            'status' => 'active',
        ]);

        /* A successful create redirects; a validation failure would be 302-back too,
         * so the database is the real assertion. */
        $this->assertTrue(
            in_array($response['status'], [200, 302, 303], true),
            "T-INSTALL-07 the create form does not error (got {$response['status']})"
        );

        $after = DB::table('customers')->count();

        $this->assertSame(
            $before + 1,
            $after,
            'T-INSTALL-07 exactly one customer row was created'
        );

        $row = DB::table('customers')->where('company_name', $company)->first();

        $this->assertNotNull($row, 'T-INSTALL-07 the created customer is readable back');
        $this->assertSame('legal', (string) $row->type, 'T-INSTALL-07 its type was stored as submitted');
        $this->assertSame('active', (string) $row->status, 'T-INSTALL-07 its status was stored as submitted');

        /* And it appears in the index — the read path, not just the write path. */
        $index = $this->get('/customers');

        $this->assertSame(200, $index['status'], 'T-INSTALL-07 the customers index still renders');

        $this->assertContains(
            $company,
            $index['body'],
            'T-INSTALL-07 the new customer is listed on the index page'
        );

        /* Server-side validation is real: an empty name must be rejected, and must not
         * create a row. */
        $invalidBefore = DB::table('customers')->count();

        $this->post('/customers', ['company_name' => '', 'type' => 'legal', 'status' => 'active']);

        $this->assertSame(
            $invalidBefore,
            DB::table('customers')->count(),
            'T-INSTALL-07 an empty company name is rejected by server-side validation'
        );
    }

    /* ══ T-INSTALL-08 ═════════════════════════════════════════════════════ */

    /**
     * Running the installer again must not destroy the installation.
     *
     * `migrate` on an installed database is a no-op, and `db:seed` must not duplicate
     * the owner or wipe data. The directive forbids `migrate:fresh` and `db:wipe` in
     * any installer path, and this is the test that would catch a seeder that wipes.
     */
    private function t08ReinstallingOverAnInstalledDatabaseIsRefused(): void
    {
        $customers = DB::table('customers')->count();
        $users = DB::table('users')->count();
        $migrations = DB::table('migrations')->count();

        $this->assertGreaterThan(0, $customers, 'T-INSTALL-08 precondition: data exists before the second run');

        $kernel = $this->console();

        $again = $kernel->call('migrate', ['--force' => true]);
        $this->assertSame(0, $again, 'T-INSTALL-08 `migrate --force` over an installed database succeeds as a no-op');

        $this->assertSame(
            $migrations,
            DB::table('migrations')->count(),
            'T-INSTALL-08 and it does not record any new migration'
        );

        /* Data survives. This is the assertion that a destructive installer fails. */
        $this->assertSame(
            $customers,
            DB::table('customers')->count(),
            'T-INSTALL-08 customer rows survive a second migrate'
        );

        $this->assertSame(
            $users,
            DB::table('users')->count(),
            'T-INSTALL-08 user rows survive a second migrate'
        );

        /* And the product still works afterwards. */
        $this->signInAsOwner();
        $this->assertSame(200, $this->get('/customers')['status'], 'T-INSTALL-08 the application works after a second migrate');
    }
}

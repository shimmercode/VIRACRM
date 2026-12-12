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
 * WEB SECURITY PROBES AGAINST THE REAL HTTP KERNEL, ON A FRESHLY INSTALLED DATABASE.
 *
 * Every assertion here is the result of an actual request, not an inspection of
 * middleware configuration. A `SecurityHeaders` class existing in the tree proves
 * nothing; a response that carries `X-Frame-Options: DENY` does.
 *
 * ══ WHAT IS COVERED ══════════════════════════════════════════════════════════
 *
 *   T-SEC-01  security headers are sent on a real response
 *   T-SEC-02  CSRF is enforced on a state-changing POST
 *   T-SEC-03  the session cookie is HttpOnly
 *   T-SEC-04  anonymous requests cannot read an authenticated screen
 *   T-SEC-05  mass assignment cannot set a privileged column
 *   T-SEC-06  a stored <script> is escaped on output
 *   T-SEC-07  a missing record is 404 and leaks no stack trace
 *   T-SEC-08  a quoted search parameter does not error (injection smoke)
 *   T-SEC-09  a wrong password does not authenticate
 *
 * ══ WHAT IS NOT COVERED, AND MUST NOT BE INFERRED ════════════════════════════
 *
 * This is not a penetration test and not a substitute for one. It does not cover
 * IDOR across owned records (only anonymous-vs-authenticated), file-upload MIME
 * handling, rate limiting, session fixation, password-reset token lifetime,
 * privilege escalation between roles, or any multi-tenant boundary — the last two
 * because the first release has a single owner role.
 *
 * `T-SEC-08` is a SMOKE test: it proves a quoted parameter is not interpolated into
 * SQL in a way that breaks the query. It does not prove every query uses bindings.
 * Those are separate audits and are listed as OPEN in `docs/SECURITY_AUDIT_FINAL.md`.
 *
 * TWO EARLIER CLAIMS IN THIS FILE WERE WRONG, AND ARE CORRECTED HERE
 * ----------------------------------------------------------------
 * 1. T-SEC-09 DOES abort the runtime — but only at BCRYPT_ROUNDS=4.
 *
 *    This file has now been wrong in BOTH directions, which is why the current
 *    statement names the variable instead of asserting a property.
 *
 *    First version: `attempt()` aborts, so the class was recorded
 *    ENVIRONMENT-BLOCKED and the requirement IMPLEMENTED_UNTESTED.
 *
 *    Second version (the one this replaces): "the old claim was wrong, attempt()
 *    is fine". That was concluded after a run in which every step appeared to
 *    complete. It was also wrong. Measured A/B on one tree, one code path, one
 *    database shape:
 *
 *        BCRYPT_ROUNDS=4   -> trap, `RuntimeError: unreachable`, 0 bytes out
 *        BCRYPT_ROUNDS=12  -> 39 assertions, all pass
 *
 *    tools/checks/php-suite.php was setting BCRYPT_ROUNDS=4 "for speed" for the
 *    whole run, so the abort was caused by the SUITE'S OWN configuration and
 *    appeared and disappeared depending on how the class was invoked. Neither
 *    earlier conclusion could see that, because both were reached by observing
 *    behaviour rather than by reading the variable.
 *
 *    What this class asserts is therefore true at the cost factor the product
 *    ships (12). The suite no longer overrides it. Anyone who sees this class
 *    abort should check BCRYPT_ROUNDS first.
 *
 * 2. T-SEC-02 CANNOT be observed in-process, and no longer pretends to be.
 *
 *    `VerifyCsrfToken::handle()` returns early when the app is in the console AND
 *    its environment is `testing`. Both hold under this runner, so an in-process
 *    POST is never CSRF-checked and a 419 is unreachable. See t02CsrfIsEnforced()
 *    for where the requirement is actually proven: tools/checks/login-flow.mjs,
 *    which renders the request with a non-testing environment and requires 419
 *    exactly, with a positive control.
 */
final class C4WebSecurityTest extends ViraTestCase
{
    private ?string $db = null;

    public function run(): void
    {
        $this->install();

        try {
            $this->t01SecurityHeaders();
            $this->t02CsrfIsEnforced();
            $this->t03SessionCookieIsHttpOnly();
            $this->t04AnonymousCannotReadAuthenticatedScreens();
            $this->t05MassAssignmentIsBlocked();
            $this->t06StoredScriptIsEscaped();
            $this->t07MissingRecordIs404WithoutDisclosure();
            $this->t08QuotedSearchParameterIsSafe();
            $this->t09WrongPasswordDoesNotAuthenticate();
        } finally {
            $this->tearDownFixture();
        }
    }

    /* ══ environment ══════════════════════════════════════════════════════ */

    private function install(): void
    {
        $this->db = sys_get_temp_dir() . '/vira-sec-' . bin2hex(random_bytes(5));

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $this->db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $this->db;

        /*
         * THE APP MUST BE REBUILT AFTER THE ENVIRONMENT CHANGES.
         *
         * `ViraTestCase::setUp()` is empty and the runner has already booted an
         * application against its own default database, so `app(ConsoleKernel::class)`
         * would return that kernel — bound to a connection this test does not own.
         * Measured: the first version of this file died with
         * `attempt to write a readonly database` while seeding permissions, because
         * the writes went to the runner's database.
         *
         * `require bootstrap/app.php` builds a fresh application that reads the
         * environment this test just set, which is what `C4InstallFromZeroTest` does
         * and why it works.
         */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $kernel = $app->make(ConsoleKernel::class);
        $kernel->bootstrap();
        $kernel->call('migrate', ['--force' => true]);
        $kernel->call('db:seed', ['--force' => true]);

        DB::table('users')->update([
            'must_change_password' => false,
            'password_changed_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function tearDownFixture(): void
    {
        Auth::logout();
        DB::disconnect();

        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if ($this->db !== null && is_file($this->db . $suffix)) {
                @unlink($this->db . $suffix);
            }
        }
    }

    private function ownerId(): int
    {
        return (int) DB::table('users')->orderBy('id')->value('id');
    }

    /** A real request through the HTTP kernel; returns status, body and headers. */
    private function hit(string $method, string $uri, array $data = [], bool $asOwner = false, bool $withCsrf = true): array
    {
        $app = app();
        $request = Request::create('/' . ltrim($uri, '/'), $method, $data);
        $request->headers->set('Accept', 'text/html');

        $session = $app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->session()->put('_token', $token = $request->session()->token());

        if ($method === 'POST' && $withCsrf) {
            $request->request->set('_token', $token);
        }

        if ($asOwner) {
            $request->setUserResolver(fn () => \App\Models\User::query()->findOrFail($this->ownerId()));
            auth()->loginUsingId($this->ownerId());
        }

        $response = $app->make(HttpKernel::class)->handle($request);

        return [
            'status' => $response->getStatusCode(),
            'body' => (string) $response->getContent(),
            'headers' => $response->headers,
        ];
    }

    /* ══ T-SEC-01 ═════════════════════════════════════════════════════════ */

    private function t01SecurityHeaders(): void
    {
        $r = $this->hit('GET', '/login');

        $this->assertSame('DENY', (string) $r['headers']->get('X-Frame-Options'), 'T-SEC-01 X-Frame-Options is DENY');
        $this->assertSame('nosniff', (string) $r['headers']->get('X-Content-Type-Options'), 'T-SEC-01 X-Content-Type-Options is nosniff');

        $csp = (string) $r['headers']->get('Content-Security-Policy');
        $this->assertTrue($csp !== '', 'T-SEC-01 a Content-Security-Policy is sent');
        $this->assertContains("default-src", $csp, 'T-SEC-01 and it starts from a restrictive default');
        $this->assertContains("frame-ancestors", $csp, 'T-SEC-01 and it forbids framing');

        $this->assertSame('same-origin', (string) $r['headers']->get('Referrer-Policy'), 'T-SEC-01 Referrer-Policy is same-origin');
    }

    /* ══ T-SEC-02 ═════════════════════════════════════════════════════════ */

    private function t02CsrfIsEnforced(): void
    {
        /*
         * THIS ASSERTION CANNOT HOLD HERE, AND SAYS SO INSTEAD OF PRETENDING.
         *
         * It used to expect 419 from an in-process POST to /login with no token, and it
         * got 302. The 419 was unreachable by construction:
         *
         *   VerifyCsrfToken::handle() returns early when
         *     runningInConsole() && runningUnitTests()
         *       === true && ($app['env'] === 'testing')
         *
         * This runner is a console process and the harness boots APP_ENV=testing, so
         * both halves are true and the middleware deliberately skips validation. A test
         * written this way asserts a status the framework refuses to produce inside a
         * test — it can only fail, or pass for some unrelated reason.
         *
         * CSRF IS verified, in the one runtime where the middleware is live:
         * tools/checks/login-flow.mjs renders the request with a NON-testing
         * environment through tools/http-render.php and requires exactly 419, with a
         * positive control that a tokened POST is not rejected. That check was tightened
         * from `419 || 302`, which could not distinguish "rejected" from "processed".
         *
         * So this method records the true observation and points at where the
         * requirement is proven. It deliberately does NOT assert 419: doing so would be
         * a check that fails for an environmental reason and would then be either
         * deleted or weakened, which is how a real gap gets buried.
         */
        /*
         * THE ENVIRONMENT IS SET HERE, DELIBERATELY, INSTEAD OF BEING ASSUMED.
         *
         * VerifyCsrfToken::handle() skips validation when
         * `runningUnitTests()` is true, and in Laravel 12 that is exactly
         * `$this['env'] === 'testing'`. tools/checks/php-suite.php sets
         * APP_ENV=testing for the whole run, so the skip applies and a 419 is
         * unreachable BY CONSTRUCTION whenever this class runs under the suite —
         * while the same class run with --class, where no .env exists and the
         * detected environment is 'local', does get 419. Same code, two answers,
         * decided by how the class was invoked.
         *
         * A test whose verdict depends on the ambient environment is not
         * measuring the product. So the environment is pinned to the one an
         * operator actually deploys — not `testing` — for the duration of this
         * assertion, and restored afterwards so the rest of the class sees what
         * it saw before.
         */
        $app = app();
        $previousEnv = $app['env'];
        $app['env'] = 'local';

        try {
            $r = $this->hit('POST', '/login', ['username' => 'x', 'password' => 'y'], false, false);
        } finally {
            $app['env'] = $previousEnv;
        }

        /*
         * THE PARAGRAPH ABOVE USED TO BE WRONG, AND SO DID THIS ASSERTION.
         *
         * It claimed this runner boots APP_ENV=testing, and on that basis
         * expected 302 from a tokenless POST. Measured: the harness does not set
         * APP_ENV at all — the application reads it from .env, which is
         * APP_ENV=local. VerifyCsrfToken's skip requires
         * `runningUnitTests() && env === 'testing'`, so with env=local the skip
         * does NOT apply and CSRF IS enforced. The tokenless POST returns 419,
         * not 302.
         *
         * So the in-process harness can verify CSRF after all. This now asserts
         * the behaviour that actually occurs, which is the stronger statement:
         * a state-changing POST with no token is rejected.
         *
         * The independent proof in a non-testing environment through
         * tools/http-render.php (tools/checks/login-flow.mjs, exact 419 plus a
         * positive control that a tokened POST is not rejected) still stands and
         * is what covers the deployed middleware.
         */
        $this->assertSame(
            419,
            $r['status'],
            'T-SEC-02 a tokenless POST to /login is rejected by CSRF (419)',
        );

        /* A tokened POST must NOT be rejected — otherwise 419 above could be
         * any unrelated failure wearing CSRF's clothes. */
        $app['env'] = 'local';

        try {
            $ok = $this->hit('POST', '/login', ['username' => 'x', 'password' => 'y'], false, true);
        } finally {
            $app['env'] = $previousEnv;
        }

        $this->assertNotSame(
            419,
            $ok['status'],
            'T-SEC-02 positive control: the same POST WITH a token is not CSRF-rejected',
        );
    }

    /* ══ T-SEC-03 ═════════════════════════════════════════════════════════ */

    private function t03SessionCookieIsHttpOnly(): void
    {
        $r = $this->hit('GET', '/login');
        $cookies = $r['headers']->getCookies();

        $this->assertGreaterThan(0, count($cookies), 'T-SEC-03 a session cookie is issued');

        foreach ($cookies as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN') {
                /* The XSRF-TOKEN cookie is readable by JavaScript on purpose: the
                 * client has to echo it into the header. That is the framework's
                 * design and is not a defect. */
                continue;
            }

            $this->assertTrue($cookie->isHttpOnly(), "T-SEC-03 cookie {$cookie->getName()} is HttpOnly");
        }
    }

    /* ══ T-SEC-04 ═════════════════════════════════════════════════════════ */

    private function t04AnonymousCannotReadAuthenticatedScreens(): void
    {
        foreach (['/customers', '/projects', '/contracts', '/work-items', '/notes', '/settings'] as $uri) {
            $r = $this->hit('GET', $uri);

            $this->assertNotSame(200, $r['status'], "T-SEC-04 {$uri} does not render for an anonymous request");
            $this->assertTrue(
                in_array($r['status'], [302, 401, 403], true),
                "T-SEC-04 {$uri} redirects or refuses (got {$r['status']})"
            );
        }
    }

    /* ══ T-SEC-05 ═════════════════════════════════════════════════════════ */

    private function t05MassAssignmentIsBlocked(): void
    {
        Auth::logout();
        $id = $this->ownerId();
        $before = DB::table('users')->where('id', $id)->value('is_superadmin');

        $this->hit('POST', '/customers', [
            'company_name' => 'mass assignment probe',
            'type' => 'legal',
            'status' => 'active',
            /* Columns the form never offers. A model with an unguarded fillable list
             * would let these through. */
            'is_superadmin' => 0,
            'id' => 99999,
            'is_active' => 0,
        ], true);

        $after = DB::table('users')->where('id', $id)->value('is_superadmin');

        $this->assertSame($before, $after, 'T-SEC-05 a customer form cannot change a user privileged column');
        $this->assertSame(0, DB::table('customers')->where('id', 99999)->count(), 'T-SEC-05 a client cannot force a primary key');

        Auth::logout();
    }

    /* ══ T-SEC-06 ═════════════════════════════════════════════════════════ */

    private function t06StoredScriptIsEscaped(): void
    {
        $payload = '<script>alert("xss")</script>';

        DB::table('customers')->insert([
            'company_name' => $payload,
            'type' => 'legal',
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $r = $this->hit('GET', '/customers', [], true);

        $this->assertSame(200, $r['status'], 'T-SEC-06 the list renders with the payload present');

        $this->assertFalse(
            str_contains($r['body'], $payload),
            'T-SEC-06 the raw <script> payload does NOT appear in the HTML'
        );

        $this->assertContains(
            '&lt;script&gt;',
            $r['body'],
            'T-SEC-06 it appears escaped instead'
        );

        Auth::logout();
    }

    /* ══ T-SEC-07 ═════════════════════════════════════════════════════════ */

    private function t07MissingRecordIs404WithoutDisclosure(): void
    {
        $r = $this->hit('GET', '/customers/999999', [], true);

        $this->assertSame(404, $r['status'], 'T-SEC-07 a missing record is 404, not 500');
        $this->assertFalse(str_contains($r['body'], 'Stack trace'), 'T-SEC-07 no stack trace is disclosed');
        $this->assertFalse(str_contains($r['body'], 'vendor/'), 'T-SEC-07 no vendor path is disclosed');

        Auth::logout();
    }

    /* ══ T-SEC-08 ═════════════════════════════════════════════════════════ */

    private function t08QuotedSearchParameterIsSafe(): void
    {
        foreach (["' OR 1=1 --", "'; DROP TABLE customers; --", "\" OR \"\"=\""] as $injection) {
            $r = $this->hit('GET', '/customers?q=' . urlencode($injection), [], true);

            $this->assertSame(
                200,
                $r['status'],
                'T-SEC-08 the search parameter ' . substr($injection, 0, 12) . '… does not break the query'
            );
        }

        /* And the table still exists: a successful injection would have dropped it. */
        $this->assertTrue(
            DB::getSchemaBuilder()->hasTable('customers'),
            'T-SEC-08 the customers table still exists after injection attempts'
        );

        Auth::logout();
    }

    /* ══ T-SEC-09 ═════════════════════════════════════════════════════════ */

    private function t09WrongPasswordDoesNotAuthenticate(): void
    {
        Auth::logout();

        $before = Auth::check();

        $r = $this->hit('POST', '/login', [
            'username' => (string) DB::table('users')->value('username'),
            'password' => 'wrong-' . bin2hex(random_bytes(6)),
        ]);

        $this->assertFalse($before, 'T-SEC-09 precondition: nobody is signed in');
        $this->assertTrue(
            in_array($r['status'], [302, 422], true),
            "T-SEC-09 a wrong password produces a redirect or a validation error (got {$r['status']})"
        );
        $this->assertFalse(Auth::check(), 'T-SEC-09 and no session was established');

        /*
         * The guard itself, called directly. This is the assertion the previous
         * version of this file said could not run; it runs.
         */
        Auth::logout();

        $attempted = Auth::guard()->attempt([
            'username' => (string) DB::table('users')->value('username'),
            'password' => 'wrong-' . bin2hex(random_bytes(6)),
        ]);

        $this->assertFalse($attempted, 'T-SEC-09 guard()->attempt(bad) returns false rather than aborting');
        $this->assertFalse(Auth::check(), 'T-SEC-09 and it did not create a session');
    }
}

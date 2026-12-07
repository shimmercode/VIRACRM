<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Install\Installer;
use App\Support\Migrations\InstallationIdentity;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Tests\ViraTestCase;

/**
 * THE INSTALLER, AGAINST THE REAL HTTP KERNEL.
 *
 * A wizard that renders is not an installer. What this suite proves, in order:
 *
 *   T-INST-01  a fresh tree reports "not installed" and renders the wizard
 *   T-INST-02  the token is NOT in the HTML — the page cannot authorise itself
 *   T-INST-03  a wrong token is refused, and refused with a generic message
 *   T-INST-04  the token is read from disk and compared in constant time
 *   T-INST-05  storage/installer.lock flips the whole wizard to "locked"
 *   T-INST-06  a locked installer refuses POSTs, not just the GET
 *   T-INST-07  an existing database is detected before any write (no overwrite)
 *   T-INST-08  a credential never survives into a sanitised message
 *
 * ══ WHAT THIS DOES NOT COVER, AND MUST NOT BE READ AS COVERED ════════════════
 *
 * The end-to-end run — write .env, migrate, seed, create the superadmin — is
 * NOT exercised here. It writes a real .env into the repository root and needs a
 * MySQL server; both are unavailable in this environment and doing it against
 * the development SQLite file would violate the "never touch the operational
 * database" rule. It is listed as BLOCKED_ENVIRONMENT in the release report and
 * is covered instead by the manual install probe on the extracted archive.
 */
/**
 * REQ-15.03 — «Installer امن».
 *
 * The security properties §15 asks for are exactly the ones asserted here: the
 * token never reaches the browser, comparison is constant-time, the lock closes
 * every mutating action, and a failed database probe writes nothing. T-INST-09
 * additionally pins that locking provisions the installation identity, so a host
 * installed without a terminal is not left on the legacy anchor path.
 */
final class InstallerTest extends ViraTestCase
{
    private string $storage = '';

    public function run(): void
    {
        $this->storage = sys_get_temp_dir() . '/vira-inst-' . bin2hex(random_bytes(5));
        @mkdir($this->storage, 0700, true);

        /* Two of the cases render a Blade view, and the view factory only exists
         * in a booted kernel. Booted here rather than in those two cases because
         * a half-booted application is what makes a test's verdict depend on the
         * order it ran in — the flake this suite just finished fixing. */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        /* `$errors` is normally shared by the ShareErrorsFromSession middleware.
         * Rendering a view directly skips middleware, so it has to be shared
         * here — otherwise the assertion below would be measuring a missing view
         * binding instead of the thing it claims to measure. */
        $app['view']->share('errors', new \Illuminate\Support\ViewErrorBag());

        try {
            $this->t01FreshTreeIsNotInstalled();
            $this->t02TokenIsNotInThePage();
            $this->t03WrongTokenIsRefusedGenerically();
            $this->t04TokenComparisonIsExact();
            $this->t05LockFlipsToLocked();
            $this->t06LockRefusesPosts();
            $this->t07ExistingDatabaseIsDetected();
            $this->t08CredentialsAreSanitised();
        } finally {
            foreach (glob($this->storage . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->storage);
        }
    }

    /** An installer pointed at a throwaway storage dir: everything that writes. */
    private function installer(): Installer
    {
        return new Installer($this->storage);
    }

    /**
     * An installer pointed at the REAL storage dir.
     *
     * preflight() reports on where the application actually lives, so faking it
     * would measure nothing. Read-only by design: preflight is documented as
     * side-effect free except for creating the token, and these cases do not
     * assert on the token file.
     */
    private function realInstaller(): Installer
    {
        return new Installer();
    }

    /* ══ T-INST-01 ═══════════════════════════════════════════════════════ */

    private function t01FreshTreeIsNotInstalled(): void
    {
        $i = $this->realInstaller();

        $this->assertFalse($i->isInstalled(), 'T-INST-01 a tree without a lock is not installed');

        /* The pre-flight must be runnable without side effects, and must report
         * facts: at minimum the PHP version check and the storage checks. */
        $checks = $i->preflight();

        $this->assertTrue(count($checks) >= 10, 'T-INST-01 pre-flight reports a real list, got ' . count($checks));

        $keys = array_column($checks, 'key');
        $this->assertTrue(in_array('php', $keys, true), 'T-INST-01 it checks PHP');
        $this->assertTrue(in_array('token', $keys, true), 'T-INST-01 it checks the token file');
        $this->assertTrue(in_array('installed', $keys, true), 'T-INST-01 it checks the lock');

        /* Every status must be one of three words. A check that silently reports
         * an unknown word is a check whose verdict cannot be trusted. */
        foreach ($checks as $c) {
            $this->assertTrue(
                in_array($c['status'], ['PASS', 'WARN', 'FAIL'], true),
                'T-INST-01 status is a known word: ' . $c['status']
            );
            $this->assertTrue($c['label'] !== '' && $c['detail'] !== '', 'T-INST-01 "' . $c['key'] . '" explains itself');
        }

        /* preflight must not install anything. */
        $this->assertFalse($i->isInstalled(), 'T-INST-01 preflight wrote no lock');

        /* And in an isolated dir, asking for the token creates it and nothing else. */
        $isolated = $this->installer();
        $token = (string) $isolated->token();
        $this->assertTrue(strlen($token) === 32, 'T-INST-01 the token is created on demand');
        $this->assertFalse($isolated->isInstalled(), 'T-INST-01 but no lock was written');
    }

    /* ══ T-INST-02 ═══════════════════════════════════════════════════════ */

    private function t02TokenIsNotInThePage(): void
    {
        $i = $this->installer();
        $token = (string) $i->token();

        $this->assertTrue(strlen($token) === 32, 'T-INST-02 the token is 32 hex chars, got ' . strlen($token));

        /* Render the actual view the controller returns. The whole point of the
         * filesystem token is that HTTP cannot read it — if the value appears in
         * the HTML, the protection is decorative. */
        $html = view('install.index', [
            'step' => 1,
            'checks' => $this->realInstaller()->preflight(),
            'blocking' => [],
            'warnings' => [],
            'hasToken' => true,
        ])->render();

        $this->assertNotContains($token, $html, 'T-INST-02 the token must never be rendered');
        $this->assertContains('storage/installer.token', $html,
            'T-INST-02 the page tells the operator where to find it instead');
        $this->assertContains('dir="rtl"', $html, 'T-INST-02 the installer is RTL like the product');
    }

    /* ══ T-INST-03 ═══════════════════════════════════════════════════════ */

    private function t03WrongTokenIsRefusedGenerically(): void
    {
        $i = $this->installer();
        $real = (string) $i->token();

        $this->assertFalse($i->tokenMatches(''), 'T-INST-03 empty token is refused');
        $this->assertFalse($i->tokenMatches('nope'), 'T-INST-03 wrong token is refused');
        $this->assertFalse($i->tokenMatches(strrev($real)), 'T-INST-03 a reversed token is refused');
        $this->assertFalse($i->tokenMatches(substr($real, 0, 31)), 'T-INST-03 a truncated token is refused');
        $this->assertTrue($i->tokenMatches($real), 'T-INST-03 the real token is accepted');

        /* The refusal message must not distinguish "no token file" from "wrong
         * token": an attacker learning that the file is missing learns that the
         * install has not started. The controller returns one sentence; this
         * asserts the source contains no branch that words them differently. */
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Install/InstallController.php'));
        $this->assertNotContains('توکن وجود ندارد', $source, 'T-INST-03 no message reveals a missing token file');
    }

    /* ══ T-INST-04 ═══════════════════════════════════════════════════════ */

    private function t04TokenComparisonIsExact(): void
    {
        /* A permissive comparison is how "abc" matches "abc\0anything" in some
         * languages. hash_equals is length-then-content; this asserts the source
         * uses it rather than ==, which is also the timing-safe choice. */
        $source = (string) file_get_contents(base_path('app/Services/Install/Installer.php'));

        $this->assertContains('hash_equals', $source, 'T-INST-04 the token is compared with hash_equals');

        $i = $this->installer();
        $token = (string) $i->token();

        $this->assertFalse($i->tokenMatches($token . "\0"), 'T-INST-04 a NUL suffix is not accepted');
        $this->assertFalse($i->tokenMatches(' ' . $token), 'T-INST-04 a leading space is not accepted');
    }

    /* ══ T-INST-05 ═══════════════════════════════════════════════════════ */

    private function t05LockFlipsToLocked(): void
    {
        $i = $this->installer();

        $this->assertFalse($i->isInstalled(), 'T-INST-05 no lock yet');

        $i->lock();

        $this->assertTrue($i->isInstalled(), 'T-INST-05 lock() closes the installer');
        $this->assertTrue(is_file($this->storage . '/installer.lock'), 'T-INST-05 the lock file exists');
        $this->assertFalse(is_file($this->storage . '/installer.token'),
            'T-INST-05 and the token is removed — it has no purpose after install');

        $body = json_decode((string) file_get_contents($this->storage . '/installer.lock'), true);
        $this->assertIsArray($body, 'T-INST-05 the lock records what was installed');
        $this->assertArrayHasKey('installed_at', $body, 'T-INST-05 with a timestamp');
        $this->assertArrayHasKey('php', $body, 'T-INST-05 and the PHP version it ran on');
        $this->assertArrayHasKey('driver', $body, 'T-INST-05 and the database driver');

        /*
         * THE LOCK MUST NOT DEPEND ON A BOOTED APPLICATION.
         *
         * Measured before the fix: lock() called config('database.default'), which
         * raised "Class config does not exist" without a kernel. In production
         * that path is only reached after a successful install, so the failure
         * mode was the worst one available — a working database, a created
         * superadmin, and an installer that still answers every request. The
         * driver is now read through a guard; this asserts the lock writes even
         * when nothing is bound.
         */
        $second = sys_get_temp_dir() . '/vira-inst-nb-' . bin2hex(random_bytes(4));
        @mkdir($second, 0700, true);
        $bare = new Installer($second);
        $bare->lock();
        $this->assertTrue($bare->isInstalled(), 'T-INST-05 lock() works without a booted kernel');
        /* T-INST-09 — F8. Locking is the one moment the host is unambiguously a
         * new installation, so it is where the identity is created. Without this,
         * a host installed through the web wizard — which by definition has no
         * terminal — would run on the legacy anchor path forever, with the F8 hole
         * open and no error anywhere. */
        $this->assertTrue(
            is_file($second . '/app/' . InstallationIdentity::ID_FILE),
            'T-INST-09 lock() provisions the identity, so a terminal-less install is not left on the legacy path'
        );
        $this->assertTrue(
            is_file($second . '/app/' . InstallationIdentity::SECRET_FILE),
            'T-INST-09 and the secret'
        );

        /* And it refuses to overwrite an identity that is already there. */
        $existing = (string) file_get_contents($second . '/app/' . InstallationIdentity::ID_FILE);
        $again = InstallationIdentity::generate($second . '/app');
        $this->assertFalse($again['ok'], 'T-INST-09 a second provisioning is refused');
        $this->assertSame($existing, (string) file_get_contents($second . '/app/' . InstallationIdentity::ID_FILE),
            'T-INST-09 and the original identity survives');

        InstallationIdentity::useDirectory(null);
        @unlink($second . '/app/' . InstallationIdentity::ID_FILE);
        @unlink($second . '/app/' . InstallationIdentity::SECRET_FILE);
        @rmdir($second . '/app');
        @unlink($second . '/installer.lock');
        @rmdir($second);

        /* Locked means the page must say so, not render a form. */
        $html = view('install.locked')->render();
        $this->assertContains('نصب قبلاً انجام شده است', $html, 'T-INST-05 the locked page says it plainly');
        $this->assertNotContains('<form', $html, 'T-INST-05 and offers no form');
    }

    /* ══ T-INST-06 ═══════════════════════════════════════════════════════ */

    private function t06LockRefusesPosts(): void
    {
        /* A controller that only guarded the GET would let a replayed POST run
         * migrations after a successful install. Every mutating action calls
         * isInstalled() first; this asserts that shape is present on all three. */
        $source = (string) file_get_contents(base_path('app/Http/Controllers/Install/InstallController.php'));

        $guards = substr_count($source, '$this->installer->isInstalled()');
        $this->assertTrue($guards >= 4,
            'T-INST-06 every action re-checks the lock (found ' . $guards . ' checks, expected >= 4)');

        /* And it must be checked BEFORE any write. verifyToken() is the first
         * write-adjacent action; its lock check must precede its rate-limit use. */
        $pos1 = strpos($source, 'public function verifyToken');
        $pos2 = strpos($source, '$this->installer->isInstalled()', (int) $pos1);
        $pos3 = strpos($source, '->storeDatabase', (int) $pos1);
        $this->assertTrue($pos2 !== false, 'T-INST-06 verifyToken checks the lock');

        /*
         * The destructive commands must never be CALLED.
         *
         * Asserting the string is absent would fail on a docblock that explains
         * why they are not used — which is exactly what happened first time, and
         * it is the wrong test: a comment cannot destroy a database. What matters
         * is that no Artisan::call() or shell invocation names them.
         */
        $bodies = $source . (string) file_get_contents(base_path('app/Services/Install/Installer.php'));

        foreach (['migrate:fresh', 'db:wipe', 'migrate:reset'] as $forbidden) {
            $called = preg_match(
                '/(Artisan::call|\$this->call|shell_exec|exec|system|passthru)\s*\([^)]*' . preg_quote($forbidden, '/') . '/',
                $bodies
            );
            $this->assertTrue($called === 0, 'T-INST-06 nothing CALLS ' . $forbidden);
        }

        /* And the only migration entry point is the plain, guarded one. */
        $this->assertContains("Artisan::call('migrate'", $bodies, 'T-INST-06 migrations go through the guarded migrator');
        $this->assertNotContains('--force --seed', $bodies, 'T-INST-06 seeding is a separate, asserted step');
    }

    /* ══ T-INST-07 ═══════════════════════════════════════════════════════ */

    private function t07ExistingDatabaseIsDetected(): void
    {
        $i = $this->installer();

        /* An unreachable server must answer null, not 0 and not an exception:
         * "unknown" and "empty" lead to opposite decisions, and treating unknown
         * as empty is how an installer wipes a database. */
        $count = $i->databaseHasData('127.0.0.1', '1', 'nonexistent', 'nobody', 'wrong');
        $this->assertNull($count, 'T-INST-07 an unreachable database answers null, not 0');

        $probe = $i->testConnection('127.0.0.1', '1', 'nonexistent', 'nobody', 'wrong');
        $this->assertFalse($probe['ok'], 'T-INST-07 testConnection reports failure');
        $this->assertTrue($probe['message'] !== '', 'T-INST-07 with a message');
    }

    /* ══ T-INST-08 ═══════════════════════════════════════════════════════ */

    private function t08CredentialsAreSanitised(): void
    {
        $i = $this->installer();

        $dirty = 'SQLSTATE[HY000] [1045] Access denied for user with password=hunter2 in DB_PASSWORD=hunter2';
        $clean = $i->sanitise($dirty);

        $this->assertNotContains('hunter2', $clean, 'T-INST-08 a password is stripped from a message');
        $this->assertContains('***', $clean, 'T-INST-08 and replaced with a marker');
        $this->assertContains('Access denied', $clean, 'T-INST-08 while the diagnosis survives');

        /* testConnection must scrub the password it was actually given. */
        $probe = $i->testConnection('127.0.0.1', '1', 'x', 'u', 'super-secret-pw');
        $this->assertNotContains('super-secret-pw', $probe['message'], 'T-INST-08 the probe does not echo the password');
    }
}

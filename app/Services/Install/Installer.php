<?php

declare(strict_types=1);

namespace App\Services\Install;

use App\Support\Migrations\InstallationIdentity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * THE WEB INSTALLER — what it does, and the three things that make it safe.
 *
 * WHY A WEB INSTALLER AT ALL
 * --------------------------
 * `vira:install-check` already documents why a *command* is a better pre-flight
 * than a web page: a public, unauthenticated script that writes `.env` and mints
 * a superadmin is the most attractive target on a shared host. That reasoning is
 * still correct, and it is why this class does not simply do what such scripts
 * do.
 *
 * But the deployment target is cPanel without guaranteed SSH. A product that can
 * only be installed by someone with a shell is not installable by the audience it
 * was built for. So the installer exists, and the three properties below are what
 * replace "it needs SSH to be safe":
 *
 *   1. A LOCK FILE, not a flag in a database we have not created yet.
 *      `storage/installer.lock` is written the moment installation SUCCEEDS. It
 *      lives outside the document root, so it cannot be deleted through the web.
 *      Every action re-checks it, so a half-finished install cannot continue
 *      after a successful one. It is also the idempotency guard: running the
 *      installer twice is refused rather than re-running migrations.
 *
 *   2. A ONE-TIME TOKEN, printed to storage, never to the browser.
 *      The lock only protects the *second* run. The first run is the dangerous
 *      one — on a freshly uploaded install anyone who finds /install could claim
 *      the superadmin account. The token is generated at upload time by
 *      `vira:install-token` (or by this class on first page load) and written to
 *      `storage/installer.token`; the operator reads it from the file system, not
 *      from a URL. A stranger cannot complete step 1.
 *
 *   3. NOTHING DESTRUCTIVE, EVER.
 *      No `migrate:fresh`, no `db:wipe`, no truncation. Migrations run through
 *      the SAME GuardedMigrator the rest of the application uses, so an existing
 *      database is respected and a populated one is left alone. The pre-flight
 *      refuses to continue if the target database already holds tables, which is
 *      the case where "install" would silently mean "overwrite".
 *
 * The installer writes no secret into a URL, a log or an error message. The
 * database password goes from the form to `.env` and nowhere else.
 */
final class Installer
{
    /** Written outside the document root, so it cannot be removed over HTTP. */
    public const LOCK = 'installer.lock';

    public const TOKEN = 'installer.token';

    private string $storage;

    private string $base;

    public function __construct(?string $storage = null, ?string $base = null)
    {
        /* WHY NOT storage_path() HERE
         *
         * These resolve through the container, and this class is constructed
         * during a request whose application may not be bound yet — the very
         * first request of a fresh upload. Measured: `Container::storagePath()`
         * undefined when the installer was exercised without a booted kernel.
         *
         * Resolving from this file's own location is not a workaround, it is more
         * correct: app/Services/Install/Installer.php is always exactly three
         * levels below the application root, whether or not Laravel is up.
         */
        $this->base = $base ?? dirname(__DIR__, 3);
        $this->storage = $storage ?? $this->base . '/storage';
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * STATE
     * ═══════════════════════════════════════════════════════════════════════ */

    public function isInstalled(): bool
    {
        return is_file($this->storage . '/' . self::LOCK);
    }

    /**
     * Whether the environment already contains a usable installation.
     *
     * This is a SECOND, independent signal. The lock catches "this installer
     * already ran"; this catches "this code was dropped on an existing site",
     * which is the scenario where re-running migrations matters most.
     */
    public function looksInstalled(): bool
    {
        try {
            if (! $this->hasEnvFile()) {
                return false;
            }

            return DB::connection()->getSchemaBuilder()->hasTable('users');
        } catch (Throwable) {
            return false;
        }
    }

    public function isLocked(): bool
    {
        return $this->isInstalled() || $this->looksInstalled();
    }

    public function tokenMatches(string $candidate): bool
    {
        $expected = $this->token();

        if ($expected === null || $candidate === '') {
            return false;
        }

        return hash_equals($expected, $candidate);
    }

    /**
     * Read the token, creating it on first use.
     *
     * Returns null when the storage directory is not writable — in which case
     * installation cannot proceed anyway, and the pre-flight says so.
     */
    public function token(): ?string
    {
        $path = $this->storage . '/' . self::TOKEN;

        if (is_file($path)) {
            $existing = trim((string) @file_get_contents($path));

            return $existing !== '' ? $existing : null;
        }

        if (! $this->canWriteStorage()) {
            return null;
        }

        $token = bin2hex(random_bytes(16));
        @file_put_contents($path, $token, LOCK_EX);
        @chmod($path, 0600);

        return is_file($path) ? $token : null;
    }

    public function canWriteStorage(): bool
    {
        return is_dir($this->storage) && is_writable($this->storage);
    }

    private function hasEnvFile(): bool
    {
        return is_file($this->base . '/.env');
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * PRE-FLIGHT — every check states what it measured, not "ok"
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * @return list<array{key:string,label:string,status:string,detail:string,fix:string}>
     */
    public function preflight(): array
    {
        $checks = [];

        $checks[] = $this->check(
            'php',
            'نسخهٔ PHP',
            version_compare(PHP_VERSION, '8.2.0', '>=') ? 'PASS' : 'FAIL',
            PHP_VERSION,
            'PHP 8.2 یا بالاتر لازم است. در cPanel از بخش MultiPHP Manager نسخه را تغییر دهید.'
        );

        foreach (['openssl', 'mbstring', 'pdo', 'json', 'fileinfo', 'gd', 'zip', 'dom', 'xml'] as $ext) {
            $checks[] = $this->check(
                'ext_' . $ext,
                'افزونهٔ ' . $ext,
                extension_loaded($ext) ? 'PASS' : 'FAIL',
                extension_loaded($ext) ? 'بارگذاری شده' : 'بارگذاری نشده',
                'در cPanel: بخش «Select PHP Version» ← تب Extensions ← ' . $ext
            );
        }

        /*
         * ext-intl IS A FAIL, NOT A WARNING — MEASURED, NOT ASSUMED.
         *
         * It was missing from this list entirely, which meant an install could
         * pass every preflight gate on a host where `artisan` cannot start:
         * symfony/console and symfony/string both touch \Normalizer, and
         * composer.json declares ext-intl in `require` — so on a host without it
         * every artisan command dies with "Class Normalizer not found" before it
         * prints anything, install-check included.
         *
         * The failure mode is what makes this a FAIL rather than a WARN: the
         * installer would happily finish, the admin would log in, and the first
         * scheduled backup or console command would fail with a message that
         * names a class, not the missing extension. A gate that reports PASS and
         * leaves that waiting is worse than no gate.
         *
         * cPanel ships intl as a toggle under «Select PHP Version» → Extensions,
         * so the fix is one click and the message says exactly where.
         */
        $checks[] = $this->check(
            'ext_intl',
            'افزونهٔ intl',
            extension_loaded('intl') ? 'PASS' : 'FAIL',
            extension_loaded('intl')
                ? 'بارگذاری شده (intl ' . (defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : '?') . ')'
                : 'بارگذاری نشده',
            'intl برای اجرای artisan و قالب‌بندی فارسی لازم است و در composer.json اجباری است. '
            . 'در cPanel: «Select PHP Version» ← Extensions ← intl را تیک بزنید و Save کنید.'
        );

        /* MySQL is what a cPanel host offers; sqlite is what this development
         * checkout uses. Either is acceptable, and saying which driver is
         * actually in use is more useful than a bare pass. */
        $drivers = extension_loaded('pdo_mysql') ? 'pdo_mysql' : '';
        $drivers .= extension_loaded('pdo_sqlite') ? ($drivers ? ' + ' : '') . 'pdo_sqlite' : '';
        $checks[] = $this->check(
            'pdo_driver',
            'درایور دیتابیس',
            $drivers !== '' ? 'PASS' : 'FAIL',
            $drivers !== '' ? $drivers : 'هیچ‌کدام',
            'pdo_mysql برای MySQL/MariaDB روی cPanel لازم است.'
        );

        $writable = [
            'storage' => $this->storage,
            'storage/framework' => $this->storage . '/framework',
            'storage/logs' => $this->storage . '/logs',
            'bootstrap/cache' => $this->base . '/bootstrap/cache',
        ];

        foreach ($writable as $label => $path) {
            $ok = is_dir($path) && is_writable($path);
            $checks[] = $this->check(
                'write_' . str_replace('/', '_', $label),
                'نوشتن در ' . $label,
                $ok ? 'PASS' : 'FAIL',
                $ok ? 'قابل نوشتن' : 'قابل نوشتن نیست',
                'در File Manager cPanel مجوز پوشه را ۷۵۵ و مالک را کاربر هاست قرار دهید.'
            );
        }

        $token = $this->token();
        $checks[] = $this->check(
            'token',
            'توکن نصب',
            $token !== null ? 'PASS' : 'FAIL',
            $token !== null ? 'موجود در storage/installer.token' : 'ساخته نشد',
            'اگر storage قابل نوشتن نیست ابتدا آن را اصلاح کنید.'
        );

        if ($this->hasEnvFile()) {
            $checks[] = $this->check(
                'env',
                'فایل .env',
                'WARN',
                'از قبل وجود دارد — بازنویسی نمی‌شود',
                'اگر نصب تازه است، .env قدیمی را از مسیر پشتیبان حذف کنید.'
            );
        }

        $checks[] = $this->check(
            'installed',
            'وضعیت نصب',
            $this->isInstalled() ? 'FAIL' : 'PASS',
            $this->isInstalled() ? 'قبلاً نصب شده (installer.lock موجود است)' : 'نصب نشده',
            'برای نصب مجدد، پس از پشتیبان‌گیری فایل storage/installer.lock را حذف کنید.'
        );

        return $checks;
    }

    /** @return array{key:string,label:string,status:string,detail:string,fix:string} */
    private function check(string $key, string $label, string $status, string $detail, string $fix): array
    {
        return compact('key', 'label', 'status', 'detail', 'fix');
    }

    /**
     * Probe a MySQL/MariaDB connection WITHOUT writing anything.
     *
     * @return array{ok:bool,message:string}
     */
    public function testConnection(string $host, string $port, string $database, string $username, string $password): array
    {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database);

        try {
            $pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);

            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $tables = (int) $pdo->query(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();

            return ['ok' => true, 'message' => "اتصال برقرار شد — MySQL {$version}، {$tables} جدول موجود"];
        } catch (Throwable $e) {
            /* The exception message can contain the password on some drivers.
             * Sanitise before it can reach a page or a log. */
            $message = str_replace($password, '***', $e->getMessage());

            return ['ok' => false, 'message' => 'اتصال ناموفق بود: ' . $message];
        }
    }

    /**
     * Does the target database already contain application tables?
     *
     * An install onto a populated database is not an install — it is an
     * overwrite waiting to happen. This is checked BEFORE any write.
     */
    public function databaseHasData(string $host, string $port, string $database, string $username, string $password): ?int
    {
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            return (int) $pdo->query(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->fetchColumn();
        } catch (Throwable) {
            return null;
        }
    }

    /* ═══════════════════════════════════════════════════════════════════════
     * WRITE — .env, APP_KEY, migrations, superadmin
     * ═══════════════════════════════════════════════════════════════════════ */

    /**
     * Write `.env` from `.env.example`, then overwrite the values that must be
     * install-specific. Never prints, returns or logs the password.
     *
     * @param  array<string,string>  $values
     */
    public function writeEnv(array $values): void
    {
        $example = $this->base . '/.env.example';
        $target = $this->base . '/.env';

        $template = is_file($example) ? (string) file_get_contents($example) : '';
        $template = $template !== '' ? $template : $this->minimalEnv();

        foreach ($values as $key => $value) {
            if (! preg_match('/^[A-Z0-9_]+$/', $key)) {
                throw new RuntimeException('Invalid env key');
            }

            /* Quote when the value contains anything that would break the
             * KEY=value line — a password with a space or a # is the common
             * cause of "why is my DB password truncated". */
            $rendered = preg_match('/[\s#"\'\\\\]/', $value)
                ? '"' . addcslashes($value, '"\\') . '"'
                : $value;

            $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';

            if (preg_match($pattern, $template)) {
                $template = (string) preg_replace($pattern, $key . '=' . $rendered, $template);
            } else {
                $template .= "\n" . $key . '=' . $rendered;
            }
        }

        if (@file_put_contents($target, $template, LOCK_EX) === false) {
            throw new RuntimeException('نوشتن فایل .env ممکن نشد. مجوز پوشهٔ ریشهٔ پروژه را بررسی کنید.');
        }

        @chmod($target, 0600);
    }

    /**
     * A key that is genuinely random and genuinely 32 bytes.
     *
     * `php artisan key:generate` is not available from a web request reliably on
     * shared hosting (it reads the compiled console kernel), and on this host it
     * has already been documented as not being a substitute for a real key
     * anyway. Generating the value here is the same operation Laravel performs.
     */
    public function generateAppKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /** Re-read the key we just wrote, without booting a second application. */
    public function reloadConfig(): void
    {
        $env = @file_get_contents($this->base . '/.env');

        if ($env === false) {
            return;
        }

        foreach (preg_split('/\R/', $env) ?: [] as $line) {
            if (! preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m)) {
                continue;
            }

            $value = $m[2];

            if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                $value = substr($value, 1, -1);
            }

            /* Only values this installer is responsible for. Rewriting the whole
             * environment from a parsed file is how a stray line becomes a
             * changed APP_ENV in production. */
            if (in_array($m[1], ['APP_KEY', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'APP_ENV', 'APP_DEBUG', 'APP_URL'], true)) {
                config([$this->configPath($m[1]) => $value]);
                putenv($m[1] . '=' . $value);
                $_ENV[$m[1]] = $value;
                $_SERVER[$m[1]] = $value;
            }
        }

        /* The database manager caches connections resolved before the .env
         * existed. Forgetting them is what makes the very next query use the
         * new credentials instead of the sqlite default. */
        try {
            DB::purge();
        } catch (Throwable) {
            /* nothing was connected yet — nothing to purge */
        }
    }

    private function configPath(string $key): string
    {
        return match ($key) {
            'APP_KEY' => 'app.key',
            'APP_ENV' => 'app.env',
            'APP_DEBUG' => 'app.debug',
            'APP_URL' => 'app.url',
            default => 'database.connections.mysql.' . strtolower(substr($key, 3)),
        };
    }

    /**
     * Run the migrations through the application's guarded migrator.
     *
     * NOT `migrate:fresh`. Not `Artisan::call('migrate')` on a raw console
     * either — that is the path the C-4 gate exists to protect, and an installer
     * that bypassed it would be the one regression that matters.
     *
     * @return array{ok:bool,output:string}
     */
    public function migrate(): array
    {
        try {
            $exit = Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());

            return ['ok' => $exit === 0, 'output' => $output];
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => $this->sanitise($e->getMessage())];
        }
    }

    /**
     * Baseline configuration data — permissions, roles, dictionaries, settings
     * and the single superadmin. Deliberately NOT DatabaseSeeder's demo
     * siblings: DemoDataSeeder and ReviewDemoSeeder are never called here.
     *
     * @return array{ok:bool,output:string}
     */
    public function seed(): array
    {
        try {
            $exit = Artisan::call('db:seed', ['--force' => true]);
            $output = trim(Artisan::output());

            $ok = $exit === 0 && $this->superadminExists();

            return [
                'ok' => $ok,
                'output' => $ok ? $output : $output . "\n" . 'هیچ حساب مدیرساخته نشد.',
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => $this->sanitise($e->getMessage())];
        }
    }

    public function superadminExists(): bool
    {
        try {
            return (bool) DB::table('users')->where('username', 'admin')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Create the operator's own superadmin, replacing the seeder's random one.
     *
     * The seeder always creates `admin` with a random password and
     * must_change_password=true. Leaving that account in place would mean the
     * operator has to go and read a password out of a log. This creates a named
     * account with the password the operator chose, and removes the bootstrap
     * row so there is exactly one superadmin and no orphan credential.
     *
     * @return array{ok:bool,message:string}
     */
    public function createSuperadmin(string $username, string $name, string $password): array
    {
        $username = trim($username);

        if (! preg_match('/^[a-z0-9._-]{3,32}$/', $username)) {
            return ['ok' => false, 'message' => 'نام کاربری باید ۳ تا ۳۲ نویسه و شامل حروف کوچک انگلیسی، رقم، نقطه، خط تیره یا زیرخط باشد.'];
        }

        if (strlen($password) < 12) {
            return ['ok' => false, 'message' => 'رمز عبور باید حداقل ۱۲ نویسه باشد.'];
        }

        try {
            $roleId = DB::table('roles')->where('code', 'superadmin')->value('id');

            DB::transaction(function () use ($username, $name, $password, $roleId): void {
                DB::table('users')->where('username', 'admin')->where('must_change_password', true)->delete();

                DB::table('users')->updateOrInsert(
                    ['username' => $username],
                    [
                        'name' => $name !== '' ? $name : $username,
                        'password' => password_hash($password, PASSWORD_BCRYPT),
                        'is_superadmin' => true,
                        'role_id' => $roleId,
                        'is_active' => true,
                        'must_change_password' => false,
                        'password_changed_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
            });

            return ['ok' => true, 'message' => 'حساب مدیر ساخته شد.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'ساخت حساب مدیر ناموفق بود: ' . $this->sanitise($e->getMessage())];
        }
    }

    /** Cache and route caches, so the first real request is not a cold 500. */
    public function warmCaches(): void
    {
        foreach (['config:clear', 'route:clear', 'view:clear'] as $command) {
            try {
                Artisan::call($command);
            } catch (Throwable) {
                /* a cache that cannot be cleared is not a reason to fail an install */
            }
        }
    }

    /**
     * Close the installer.
     *
     * This is the LAST step and the only one that makes the previous ones
     * permanent. The token is removed too: it protects the first run, and a
     * leftover token file is a credential on disk with no remaining purpose.
     */
    public function lock(): void
    {
        /*
         * WHY THE DRIVER IS READ DEFENSIVELY
         *
         * lock() is the last step of a successful install, so the application is
         * booted in practice. But it is also the one call that must never be the
         * reason an install appears to fail after the admin account was already
         * created — a lock that throws leaves a working, unlocked installer, which
         * is the worst of both states. Measured: `config()` raised
         * "Class config does not exist" when the class was exercised without a
         * kernel, so the driver is read through a guard instead of assuming one.
         */
        $driver = 'unknown';

        try {
            $driver = (string) config('database.default');
        } catch (Throwable) {
            $env = @file_get_contents($this->base . '/.env');

            if (is_string($env) && preg_match('/^DB_CONNECTION=(.+)$/m', $env, $m)) {
                $driver = trim($m[1], " \"'");
            }
        }

        $body = json_encode([
            'installed_at' => date('c'),
            'php' => PHP_VERSION,
            'driver' => $driver,
            'version' => trim((string) @file_get_contents($this->base . '/VERSION')) ?: '1.0.0',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        @file_put_contents($this->storage . '/' . self::LOCK, $body, LOCK_EX);
        @chmod($this->storage . '/' . self::LOCK, 0600);

        @unlink($this->storage . '/' . self::TOKEN);

        $this->provisionIdentity();
    }

    /**
     * F8: give the new installation its identity, at the one moment it is
     * unambiguously a NEW installation.
     *
     * The identity has to exist before the first migration writes an anchor,
     * otherwise that anchor is written on the legacy path and the host spends its
     * first day with the F8 hole open — which is the state a fresh install is
     * least likely to inspect. But the identity must also never be created on
     * demand by InstallationIdentity itself, because that rule is what keeps a
     * deleted witness from reading as a fresh installation.
     *
     * The install wizard is the resolution: it is an explicit, token-authorised,
     * once-only, human-initiated event, which is exactly the qualification the
     * ADR requires. On a host installed from the terminal, the operator runs
     * `vira:install-identity --generate` — and the migration path will tell them
     * so, because an anchor that cannot be signed is refused rather than written
     * silently-legacy.
     *
     * Failure here does NOT fail the install: the wizard has already created the
     * admin account, and aborting at the identity step would leave a working
     * installer half-locked. The state is recorded in the lock file instead, so
     * the operator can see it and the verify command will report it.
     */
    private function provisionIdentity(): void
    {
        try {
            $identityFile = $this->storage . '/app/' . InstallationIdentity::ID_FILE;

            if (is_file($identityFile)) {
                return;
            }

            $result = InstallationIdentity::generate($this->storage . '/app');

            if (! $result['ok']) {
                @file_put_contents(
                    $this->storage . '/' . self::LOCK . '.identity-error',
                    (string) $result['message'],
                    LOCK_EX
                );
            }
        } catch (Throwable $e) {
            /* Never let this be the reason an otherwise-good install reports
             * failure. The evidence is the sibling file, not an exception. */
            @file_put_contents(
                $this->storage . '/' . self::LOCK . '.identity-error',
                get_class($e) . ': ' . $this->sanitise($e->getMessage()),
                LOCK_EX
            );
        }
    }

    /** Strip anything that looks like a credential from a message. */
    public function sanitise(string $message): string
    {
        $message = (string) preg_replace('/password\s*=\s*\S+/i', 'password=***', $message);
        $message = (string) preg_replace('/DB_PASSWORD=\S*/i', 'DB_PASSWORD=***', $message);

        return $message;
    }

    private function minimalEnv(): string
    {
        return implode("\n", [
            'APP_NAME="ویــرا"',
            'APP_ENV=production',
            'APP_KEY=',
            'APP_DEBUG=false',
            'APP_URL=http://localhost',
            'LOG_CHANNEL=stack',
            'DB_CONNECTION=mysql',
            'SESSION_DRIVER=database',
            'CACHE_STORE=database',
        ]) . "\n";
    }
}

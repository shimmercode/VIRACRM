<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `vira:install-check` — CAN THIS HOST RUN VIRA CRM, AND IS IT ALREADY INSTALLED?
 *
 * This is the pre-flight half of installation. It is deliberately a COMMAND and not
 * a web page:
 *
 *   - a web installer is an unauthenticated, publicly reachable script that writes
 *     `.env` and creates a superadmin. On shared hosting it is the most attractive
 *     target on the site, it must be locked after use, and a lock that is a file in
 *     the document root can be deleted by anyone who can upload. Every one of those
 *     properties is a liability, and none of them is required: the checklist below
 *     is exactly what an installer would verify, and SSH access to run it is a
 *     one-time requirement, not an ongoing one.
 *   - a command produces an EXIT CODE, so it can gate a deploy script instead of
 *     asking a human to read a green tick.
 *
 * The documented cPanel procedure (`docs/INSTALLATION_GUIDE_FA.md`) uses this command
 * plus `migrate` plus `db:seed`. Nothing here executes a migration, writes a file, or
 * touches data: it only looks. That is deliberate — a check that changes state cannot
 * be run safely to find out whether it is safe to run.
 *
 * EXIT CODES
 *   0  every check passed
 *   1  at least one check FAILED (a real blocker)
 *   2  at least one check WARNED (installable, but read the note)
 */
final class InstallCheckCommand extends Command
{
    protected $signature = 'vira:install-check
                            {--json : Emit the result as JSON instead of a table}';

    protected $description = 'Verify that this host is ready for Vira CRM, and report whether it is already installed';

    /** @var list<array{check:string,status:string,detail:string}> */
    private array $results = [];

    public function handle(): int
    {
        $this->results = [];

        $this->checkPhp();
        $this->checkExtensions();
        $this->checkDirectories();
        $this->checkEnv();
        $this->checkKeys();
        $this->checkDatabase();
        $this->checkInstallState();
        $this->checkAssets();

        $failed = count(array_filter($this->results, fn ($r) => $r['status'] === 'FAIL'));
        $warned = count(array_filter($this->results, fn ($r) => $r['status'] === 'WARN'));

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'php' => PHP_VERSION,
                'app_version' => $this->appVersion(),
                'failed' => $failed,
                'warned' => $warned,
                'results' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render();
        }

        if ($failed > 0) {
            return 1;
        }

        return $warned > 0 ? 2 : 0;
    }

    /* ══ individual checks ════════════════════════════════════════════════ */

    private function record(string $check, string $status, string $detail): void
    {
        $this->results[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    private function checkPhp(): void
    {
        $ok = version_compare(PHP_VERSION, '8.2.0', '>=');

        $this->record(
            'PHP version',
            $ok ? 'PASS' : 'FAIL',
            PHP_VERSION . ($ok ? ' (>= 8.2)' : ' — Vira CRM requires PHP 8.2 or newer; 8.3 is the target')
        );
    }

    private function checkExtensions(): void
    {
        /* required => why it matters. A missing extension is a hard failure: the
         * application will fatal at some request, not at install time, which makes
         * it much harder to diagnose later. */
        $required = [
            'pdo' => 'database access',
            'mbstring' => 'Persian text handling',
            'openssl' => 'encryption and MACs',
            'json' => 'request and response bodies',
            'ctype' => 'validation',
            'fileinfo' => 'upload MIME detection',
            'tokenizer' => 'framework internals',
        ];

        $missing = [];

        foreach ($required as $ext => $why) {
            if (! extension_loaded($ext)) {
                $missing[] = "{$ext} ({$why})";
            }
        }

        $this->record(
            'PHP extensions',
            $missing === [] ? 'PASS' : 'FAIL',
            $missing === [] ? implode(', ', array_keys($required)) . ' all loaded' : 'missing: ' . implode(', ', $missing)
        );

        /*
         * `zip` IS REQUIRED, AND THIS CHECK WAS MISSING.
         *
         * BackupBuilder:114 and XlsxWriter:77 both call `new ZipArchive()` with no
         * guard. On a host without ext-zip that is a fatal error at the moment a
         * manager takes a backup or exports Excel — not at install time, which is
         * exactly the failure mode this command exists to catch early. It stayed
         * invisible because the development runtime happens to have the extension.
         *
         * Checked here as a hard FAIL, separately from the list above, so the
         * message names the two features that stop working.
         */
        $this->record(
            'Extension zip',
            extension_loaded('zip') ? 'PASS' : 'FAIL',
            extension_loaded('zip')
                ? 'ZipArchive available — backups and Excel export can write containers'
                : 'missing — `vira:backup` and every Excel export will fatal: '
                    . 'ZipArchive is constructed unguarded in BackupBuilder and XlsxWriter'
        );

        /* The database driver is a separate question from PDO itself. */
        $driver = (string) config('database.default');
        $needs = match ($driver) {
            'mysql', 'mariadb' => 'pdo_mysql',
            'pgsql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite',
            default => null,
        };

        if ($needs !== null) {
            $this->record(
                'Database driver',
                extension_loaded($needs) ? 'PASS' : 'FAIL',
                "{$driver} requires {$needs}" . (extension_loaded($needs) ? ' — loaded' : ' — NOT loaded')
            );
        }

        /*
         * `intl` is a hard requirement, not a recommendation.
         *
         * symfony/string declares `public const NFC = \Normalizer::NFC;`, and PHP
         * evaluates a class constant the moment the class loads. On a PHP build
         * without ext-intl that is a fatal the first time Symfony Console formats
         * anything — which every artisan command does. Measured: without intl,
         * `artisan key:generate`, `vira:install-check` and `artisan migrate` all
         * die with 'Class "Normalizer" not found'.
         *
         * Reporting it as WARN let a host satisfy every PASS in this command's
         * own output and still be unable to run the install commands that follow.
         * It is declared in composer.json `require` for the same reason.
         *
         * NOTE: this command cannot report a missing intl itself, because Symfony
         * Console has already failed before the command body runs. The FAIL below
         * is therefore only reachable when the check is driven from PHPUnit or
         * from a direct call — the operator-facing signal is composer install
         * refusing to complete.
         */
        foreach (['intl' => 'required: every artisan command fatals without it', 'gd' => 'PDF rendering falls back'] as $ext => $why) {
            if (! extension_loaded($ext)) {
                $status = $ext === 'intl' ? 'FAIL' : 'WARN';
                $this->record("Extension {$ext}", $status, $why);
            }
        }
    }

    private function checkDirectories(): void
    {
        foreach ([
            'storage/framework/cache' => storage_path('framework/cache'),
            'storage/framework/sessions' => storage_path('framework/sessions'),
            'storage/framework/views' => storage_path('framework/views'),
            'storage/logs' => storage_path('logs'),
            'storage/app' => storage_path('app'),
            'bootstrap/cache' => base_path('bootstrap/cache'),
        ] as $label => $path) {
            $exists = is_dir($path);
            $writable = $exists && is_writable($path);

            $this->record(
                "Writable: {$label}",
                $writable ? 'PASS' : 'FAIL',
                $writable
                    ? $path
                    : ($exists ? "{$path} is not writable by PHP" : "{$path} does not exist")
            );
        }
    }

    private function checkEnv(): void
    {
        $envPath = base_path('.env');

        $this->record(
            '.env file',
            is_file($envPath) ? 'PASS' : 'FAIL',
            is_file($envPath) ? $envPath : 'missing — copy .env.example and fill it in (`php artisan key:generate`)'
        );

        $this->record(
            'APP_ENV',
            app()->environment('production') ? 'PASS' : 'WARN',
            (string) config('app.env') . (app()->environment('production') ? '' : ' — production is recommended for a live host')
        );

        $this->record(
            'APP_DEBUG',
            config('app.debug') === false ? 'PASS' : 'FAIL',
            config('app.debug') === true
                ? 'APP_DEBUG is ON — a stack trace with environment values will be shown to visitors'
                : 'off'
        );
    }

    /**
     * APP_KEY MUST BE CHECKED FOR VALIDITY, NOT ONLY FOR PRESENCE.
     *
     * Measured: a `.env` that contained an EMPTY `APP_KEY=` line and a filled one
     * further down boots fine, passes a presence check, and then answers every
     * page with
     *
     *     Unsupported cipher or incorrect key length.
     *
     * because PHP's env parser keeps the FIRST occurrence and Laravel reads the
     * empty one. `/up` still returns 200 — the health route does not touch the
     * encrypter — so an operator monitoring only `/up` sees a healthy site that
     * cannot render a single page.
     *
     * This duplicates a decision the application already makes elsewhere (see
     * `C4KeyPolicyTest` and the ledger's fail-closed key policy). Duplicating it
     * here is deliberate: the whole point is to say so BEFORE installation, in a
     * message that names the fix, instead of on the first request.
     */
    private function checkKeys(): void
    {
        $appKey = (string) config('app.key');

        /* Duplicates are reported FIRST and regardless of whether the effective key
         * looks usable: an empty `APP_KEY=` followed by a filled one yields an empty
         * effective key, and the message must point at the duplicate rather than
         * telling the operator to generate a key they already generated. */
        $dupes = $this->duplicateKeyLines();

        if ($dupes > 1) {
            $this->record(
                'APP_KEY duplicates',
                'FAIL',
                "the .env file declares APP_KEY {$dupes} times. PHP keeps the FIRST occurrence; "
                    . 'if that line is empty every page fails with "Unsupported cipher or incorrect '
                    . 'key length" while /up still answers 200. Keep exactly one APP_KEY line.'
            );
        }

        if ($appKey === '') {
            $this->record(
                'APP_KEY',
                'FAIL',
                'missing — run `php artisan key:generate`. Without it no migration grant can be signed.'
            );
        } else {
            /* Laravel's key is `base64:` + 32 bytes, or a raw 32-char string.
             * Anything else throws only when something first encrypts. */
            $raw = str_starts_with($appKey, 'base64:')
                ? base64_decode(substr($appKey, 7), true)
                : $appKey;

            $length = is_string($raw) ? strlen($raw) : -1;
            $valid  = in_array($length, [16, 32], true);

            if ($valid) {
                $this->record('APP_KEY', 'PASS', 'present and valid (32-byte key; value never printed)');
            } else {
                $this->record(
                    'APP_KEY',
                    'FAIL',
                    'present but INVALID: decodes to ' . ($length < 0 ? 'nothing' : $length . ' bytes')
                        . ', expected 16 or 32. Every page will fail with "Unsupported cipher or incorrect '
                        . 'key length". Re-run `php artisan key:generate` and make sure .env has exactly '
                        . 'one APP_KEY line.'
                );
            }
        }

        /* The three feature keys are optional, but the feature that needs each one is
         * disabled rather than broken when it is absent — so this is a WARN. */
        foreach ([
            'credential_key' => 'the credential vault',
            'backup_key' => 'encrypted backups',
            'pdf_key' => 'encrypted PDFs',
        ] as $configKey => $feature) {
            $present = (string) config("vira.{$configKey}") !== '';

            if (! $present) {
                $this->record("Key: {$configKey}", 'WARN', "absent — {$feature} will refuse to operate rather than store unprotected data");
            }
        }
    }

    private function checkDatabase(): void
    {
        $driver = (string) config('database.default');

        /*
         * A NON-EXISTENT SQLITE FILE IS THE NORMAL FRESH-INSTALL STATE, NOT A FAILURE.
         *
         * Measured: on a clean host the first version of this command reported
         * `FAIL Database connection — Database file at path […sqlite] does not exist`
         * and exited 1, which would tell an operator that a perfectly fine empty host
         * is not installable. On SQLite the file is CREATED by the first migration, so
         * "absent" means "empty database", exactly like an empty MySQL schema.
         *
         * The check distinguishes the two cases instead of collapsing them:
         *   - file absent            -> PASS, "empty, will be created"
         *   - file absent, uncreatable-> FAIL, naming the directory that is not writable
         *   - connection error       -> FAIL
         */
        if ($driver === 'sqlite') {
            $path = (string) config('database.connections.sqlite.database');

            if (! is_file($path)) {
                $dir = dirname($path);
                $creatable = is_dir($dir) && is_writable($dir);

                $this->record(
                    'Database connection',
                    $creatable ? 'PASS' : 'FAIL',
                    $creatable
                        ? "sqlite: {$path} does not exist yet — it is created by `php artisan migrate` (empty database)"
                        : "sqlite: {$path} does not exist and {$dir} is not writable"
                );

                $this->record('Database version', 'PASS', 'sqlite (no server; file-backed)');
                $this->record('Database charset', 'PASS', 'sqlite stores UTF-8 natively');

                return;
            }
        }

        try {
            DB::connection()->getPdo();

            $this->record('Database connection', 'PASS', $driver . ' connected');

            /* Version, because MySQL 5.6 and MariaDB 10.1 both silently ignore
             * things this schema relies on. */
            try {
                $version = (string) DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            } catch (\Throwable) {
                $version = '(unknown)';
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $modern = version_compare(preg_replace('/[^0-9.].*$/', '', $version) ?: '0', '5.7.0', '>=');
                $this->record(
                    'Database version',
                    $modern ? 'PASS' : 'FAIL',
                    $version . ' — MySQL 5.7+ / MariaDB 10.2.7+ required (utf8mb4 and index limits)'
                );
            } else {
                $this->record('Database version', 'PASS', $driver . ' ' . $version);
            }

            /* utf8mb4 is not optional: Persian text plus emoji in a note column will
             * be truncated or replaced under utf8. Only meaningful on MySQL. */
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $charset = (string) (config('database.connections.' . $driver . '.charset') ?? '');
                $this->record(
                    'Database charset',
                    str_contains($charset, 'utf8mb4') ? 'PASS' : 'FAIL',
                    $charset . ' — utf8mb4 is required for Persian text and emoji'
                );
            }
        } catch (\Throwable $e) {
            $this->record('Database connection', 'FAIL', $driver . ': ' . $this->redact($e->getMessage()));
        }
    }

    /**
     * Report whether the database is already installed — WITHOUT running anything.
     *
     * A pre-existing installation is not an error: it is the normal state of a live
     * host. What matters is that an operator can tell the two apart before deciding
     * which command to run, because `db:seed` on a live database is a different
     * decision from `db:seed` on an empty one.
     */
    private function checkInstallState(): void
    {
        /* On SQLite, a database file that does not exist cannot hold any tables —
         * asking the schema builder would open (and create) the file as a side
         * effect, which a read-only check must never do. */
        if ((string) config('database.default') === 'sqlite') {
            $path = (string) config('database.connections.sqlite.database');

            if (! is_file($path)) {
                $this->record('Installation state', 'PASS', 'NOT INSTALLED — the database does not exist yet');

                return;
            }
        }

        try {
            if (! Schema::hasTable('migrations')) {
                $this->record('Installation state', 'PASS', 'NOT INSTALLED — the migrations table does not exist');

                return;
            }

            $ran = DB::table('migrations')->count();

            if ($ran === 0) {
                $this->record('Installation state', 'PASS', 'NOT INSTALLED — the migrations table is empty');

                return;
            }

            $usersTable = Schema::hasTable('users');
            $users = $usersTable ? DB::table('users')->count() : 0;

            $this->record(
                'Installation state',
                'WARN',
                "ALREADY INSTALLED — {$ran} migration(s) applied, {$users} user(s). "
                    . 'Do NOT run `db:seed` again on this database: it creates a second owner. '
                    . 'Use `php artisan migrate` (no-op) for upgrades only.'
            );

            /* The blocked migration, reported explicitly rather than silently. */
            if (Schema::hasTable('migrations')) {
                $blockedRan = DB::table('migrations')
                    ->where('migration', 'like', '%create_customer_phones_table%')
                    ->count() > 0;

                $this->record(
                    'Blocked migration: customer_phones',
                    $blockedRan ? 'WARN' : 'PASS',
                    $blockedRan
                        ? 'applied on THIS database. Owner decision C-4 keeps it BLOCKED: do not roll it back, '
                            . 'do not re-run it, and do not activate the feature it enables without the owner.'
                        : 'not applied — correct for a fresh install'
                );
            }
        } catch (\Throwable $e) {
            $this->record('Installation state', 'WARN', 'could not be determined: ' . $this->redact($e->getMessage()));
        }
    }

    private function checkAssets(): void
    {
        $css = public_path('build/css/app.css');
        $js = public_path('build/js/app.js');

        $this->record(
            'Compiled assets',
            is_file($css) && is_file($js) ? 'PASS' : 'FAIL',
            is_file($css) && is_file($js)
                ? 'build/css/app.css and build/js/app.js present'
                : 'missing — the release package ships them; a source checkout needs `npm run build`'
        );

        $font = public_path('build/fonts/Vazirmatn-Regular.woff2');

        $this->record(
            'Persian font',
            is_file($font) ? 'PASS' : 'FAIL',
            is_file($font) ? 'Vazirmatn present' : 'missing — the interface will fall back to a system font'
        );

        /* The storage symlink is only needed when attachments are served through
         * the web. Its absence is a WARN, not a FAIL. */
        $link = public_path('storage');
        $this->record(
            'Storage symlink',
            is_link($link) || is_dir($link) ? 'PASS' : 'WARN',
            is_link($link) || is_dir($link)
                ? 'public/storage exists'
                : 'absent — run `php artisan storage:link` if attachments must be downloadable'
        );
    }

    /* ══ output ═══════════════════════════════════════════════════════════ */

    /** Strip anything that looks like a credential before printing a driver message. */
    private function redact(string $message): string
    {
        $message = preg_replace('/password=\S+/i', 'password=***', $message) ?? $message;
        $message = preg_replace('/BASE64:[A-Za-z0-9+\/=]+/i', 'BASE64:***', $message) ?? $message;

        return mb_substr($message, 0, 200);
    }

    /** How many non-commented APP_KEY lines the .env file declares, or 0 when unreadable. */
    private function duplicateKeyLines(): int
    {
        $env = base_path('.env');

        if (! is_file($env)) {
            return 0;
        }

        $count = 0;
        foreach (file($env, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*APP_KEY\s*=/', $line) === 1) {
                $count++;
            }
        }

        return $count;
    }

    private function appVersion(): string
    {
        $file = base_path('VERSION');

        return is_file($file) ? trim((string) file_get_contents($file)) : '(unknown)';
    }

    private function render(): void
    {
        $this->newLine();
        $this->line('  <options=bold>Vira CRM — host readiness</>');
        $this->line('  version ' . $this->appVersion() . '   ·   PHP ' . PHP_VERSION . '   ·   ' . config('database.default'));
        $this->newLine();

        foreach ($this->results as $r) {
            $badge = match ($r['status']) {
                'PASS' => '<fg=green>PASS</>',
                'WARN' => '<fg=yellow>WARN</>',
                default => '<fg=red>FAIL</>',
            };

            $this->line(sprintf('  %s  %-34s %s', $badge, $r['check'], $r['detail']));
        }

        $failed = count(array_filter($this->results, fn ($r) => $r['status'] === 'FAIL'));
        $warned = count(array_filter($this->results, fn ($r) => $r['status'] === 'WARN'));

        $this->newLine();
        $this->line(sprintf('  %d check(s): %d failed, %d warned', count($this->results), $failed, $warned));

        if ($failed > 0) {
            $this->error('  NOT READY — fix the FAIL lines above before installing.');
        } elseif ($warned > 0) {
            $this->warn('  READY, with notes — review the WARN lines.');
        } else {
            $this->info('  READY — every check passed.');
        }

        $this->newLine();
    }
}

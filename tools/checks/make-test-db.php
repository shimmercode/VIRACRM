<?php
/**
 * Build the database the PHP suites run against.
 *
 * A throwaway sqlite file under /tmp, migrated from database/migrations and
 * seeded with the real seeders. Two constraints it must respect:
 *
 *  1. It never writes to database/database.sqlite. That file is the project's
 *     own database; a regression run that mutates it cannot be trusted to
 *     report what it measured.
 *  2. Owner decision C-4 forbids running the customer_phones migration, so it
 *     is skipped by name rather than by moving the file — moving it is what
 *     left a migration stranded in /tmp once already.
 *
 * Usage:  VIRA_TEST_DB=/tmp/x.sqlite php tools/checks/make-test-db.php
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__, 2);
$DB = getenv('VIRA_TEST_DB') ?: '/tmp/vira-regression.sqlite';

/* Compare normalised PATHS, not realpath(): neither file need exist yet, and
 * realpath() returns false for a missing path — comparing two falses made this
 * guard reject every path, including its own default. */
$target = str_replace('\\', '/', (string) preg_replace('#/\./#', '/', $DB));
$projectDb = $ROOT . '/database/database.sqlite';

if ($target === $projectDb || str_ends_with($target, '/database/database.sqlite')) {
    fwrite(STDERR, "refusing to build over the project's own database: {$DB}\n");
    exit(1);
}

@unlink($DB);
touch($DB);

foreach ([
    ['APP_ENV', 'testing'],
    ['APP_KEY', 'base64:' . base64_encode('vira-testing-only-key-32-bytes!!!')],
    ['DB_CONNECTION', 'sqlite'],
    ['DB_DATABASE', $DB],
    ['CACHE_STORE', 'array'],
    ['SESSION_DRIVER', 'array'],
    ['QUEUE_CONNECTION', 'sync'],
] as [$k, $v]) {
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

require $ROOT . '/vendor/autoload.php';

$app = require $ROOT . '/bootstrap/app.php';
$console = $app->make(Illuminate\Contracts\Console\Kernel::class);
$console->bootstrap();

/*
 * THE POLICY IS NOT DEFINED HERE.
 *
 * This file used to carry its own `$forbidden` list. Four other tools carried
 * four other lists and one of them drifted, so the blocked migration ran on the
 * real database. The verdict now comes from App\Support\Migrations\MigrationPolicy
 * and nowhere else: a migration that is not UNRESTRICTED is not applied by a
 * tool that is only preparing a scratch database.
 */
$skipped = 0;

foreach (glob($ROOT . '/database/migrations/*.php') ?: [] as $file) {
    $state = \App\Support\Migrations\MigrationPolicy::for(basename($file, '.php'));

    if ($state !== \App\Support\Migrations\MigrationPolicy::UNRESTRICTED) {
        $skipped++;
        continue;
    }
    $code = $console->call('migrate', [
        '--force' => true,
        '--no-interaction' => true,
        '--path' => 'database/migrations/' . basename($file),
    ]);
    if ($code !== 0) {
        fwrite(STDERR, "migration failed: " . basename($file) . "\n");
        exit(1);
    }
}

$console->call('db:seed', ['--force' => true]);

/*
 * VIRA_TEST_DEMO=1 — additionally run the demo data seeder.
 *
 * DatabaseSeeder seeds configuration only (roles, permissions, dictionaries,
 * the superadmin) — deliberately, so a production install never ships sample
 * customers. The search suite, however, asserts against real seeded rows
 * (دیبا, mehregan.example.com, national id 903809) and reads them from the
 * database before asserting, so it needs DemoDataSeeder present.
 *
 * Adding those rows here, behind an explicit flag, keeps DatabaseSeeder's
 * production contract intact while giving the suites that need demo records a
 * database that actually has them.
 */
if (getenv('VIRA_TEST_DEMO') === '1') {
    $code = $console->call('db:seed', [
        '--force' => true,
        '--class' => 'Database\\Seeders\\DemoDataSeeder',
    ]);
    echo "  demo data: " . ($code === 0 ? 'loaded' : 'FAILED') . "\n";
    if ($code !== 0) {
        exit(1);
    }
}

$tables = count(Illuminate\Support\Facades\DB::select(
    "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
));
$phones = count(Illuminate\Support\Facades\DB::select(
    "SELECT name FROM sqlite_master WHERE type='table' AND name='customer_phones'"
));

echo "built {$DB}\n";
echo "  tables: {$tables}\n";
echo "  skipped for C-4: {$skipped}\n";
echo "  customer_phones present: " . ($phones > 0 ? 'YES — C-4 VIOLATED' : 'no') . "\n";

exit($phones > 0 ? 1 : 0);

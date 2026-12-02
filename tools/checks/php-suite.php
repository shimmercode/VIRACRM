<?php
/**
 * The 43 PHP tests, run under a real Laravel kernel and a real database.
 *
 * WHY THIS IS A SUITE AND NOT A NOTE IN A DOCUMENT
 * ------------------------------------------------
 * These tests were reported BLOCKED for the entire project: no vendor/, no
 * seeded database. The blocker turned out to be two bugs in the vendor
 * resolver, not an absence of dependencies — Packagist is unreachable, but
 * every package including PHPUnit resolves from GitHub. With that fixed, the
 * suite runs.
 *
 * The database is built here, from migrations, on every run: a throwaway file
 * under /tmp, never the shared one. Owner decision C-4 forbids running the
 * customer_phones migration, and DatabaseHarness enforces that itself — no file
 * is moved, because php-wasm can terminate without running a finally block and
 * one such termination left a migration stranded outside the repository.
 *
 * WHAT THIS DOES NOT PROVE
 * ------------------------
 * These are not HTTP tests. They exercise models, services and policies
 * directly. A route that forgets its permission middleware still passes here;
 * only the flow-* suites can catch that, and they remain blocked on a running
 * server.
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__, 2);
$DB = '/tmp/vira-suite-' . getmypid() . '.sqlite';

/* Anything already in the environment would silently take precedence. */
foreach ([
    ['APP_ENV', 'testing'],
    ['DB_CONNECTION', 'sqlite'],
    ['DB_DATABASE', $DB],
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

@unlink($DB);
touch($DB);

require $ROOT . '/vendor/autoload.php';

/*
 * C-4: the customer_phones migration may not run.
 *
 * The earlier version moved the migration file aside and restored it in a
 * finally block. That is unsafe here: php-wasm can terminate without running
 * finally, and it did — the file was left in /tmp and the next commit staged a
 * deletion of a migration the owner requires to stay in the repository.
 *
 * The migration is now never touched. DatabaseHarness knows which migrations
 * C-4 forbids and skips them itself; this comment exists so the next person
 * does not reintroduce the parking.
 */

$exitCode = 1;

try {
    $app = require $ROOT . '/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();

    $migrate = $kernel->call('migrate', ['--force' => true]);
    if ($migrate !== 0) {
        echo "FAIL  T-PHP-migrate  migrate exited $migrate\n";
        echo $kernel->output();
        throw new RuntimeException('migration failed');
    }

    $seed = $kernel->call('db:seed', ['--force' => true]);
    if ($seed !== 0) {
        echo "FAIL  T-PHP-seed  db:seed exited $seed\n";
        throw new RuntimeException('seeding failed');
    }

    $tableCount = count(Illuminate\Support\Facades\DB::select(
        "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
    ));
    echo "PASS  T-PHP-schema  $tableCount tables created by the real migrations\n";

    /* The migration that must NOT have run. */
    $hasPhones = count(Illuminate\Support\Facades\DB::select(
        "SELECT name FROM sqlite_master WHERE type='table' AND name='customer_phones'"
    )) > 0;
    echo ($hasPhones ? 'FAIL' : 'PASS') . "  T-PHP-c4-boundary  customer_phones "
        . ($hasPhones ? 'EXISTS — C-4 violated' : 'absent, as owner decision C-4 requires') . "\n";
    if ($hasPhones) {
        $exitCode = 1;
    }

    /* Exactly one suite per process: tests/run.php calls exit(), and
     * spawning a child PHP from inside php-wasm hangs because PHP_BINARY is a
     * shim rather than a real interpreter. The caller picks the suite. */
    $suite = getenv('VIRA_SUITE') ?: 'Unit';
    if (! in_array($suite, ['Unit', 'Feature'], true)) {
        echo "FAIL  T-PHP-suite  unknown suite '$suite'\n";
        throw new RuntimeException('unknown suite');
    }
    $_SERVER['argv'] = ['run.php', $suite];
    $_SERVER['argc'] = 2;
    $GLOBALS['argv'] = $_SERVER['argv'];
    $GLOBALS['argc'] = 2;
    require $ROOT . '/tests/run.php';

    $exitCode = $ok ? 0 : 1;
} catch (Throwable $e) {
    echo 'FAIL  T-PHP-run  ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    $exitCode = 1;
} finally {
    @unlink($DB);
    @unlink($DB . '-wal');
    @unlink($DB . '-shm');
}

exit($exitCode);

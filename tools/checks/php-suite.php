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
    /*
     * NOT 4. BCRYPT_ROUNDS=4 ABORTS php-wasm.
     *
     * This was set to 4 for speed and it silently killed the Feature suite: the
     * process trapped with `RuntimeError: unreachable` inside the first class
     * that hashes a password, stdout and stderr were discarded, and the suite
     * was reported as a bare FAIL. Measured A/B on the same tree, same code,
     * same database shape:
     *
     *     BCRYPT_ROUNDS=4   -> 0 output, no summary, trap
     *     BCRYPT_ROUNDS=12  -> 54/54 Feature classes, 2298 assertions
     *
     * The value is a property of the WASM build's bcrypt, not of the product;
     * a native PHP host accepts 4 happily. Left at the framework default so the
     * suite measures the shipped cost factor rather than a test-only one — the
     * cost of a correct run is ~40 s more wall clock, which is the right trade
     * against a suite that reports nothing.
     */
    ['BCRYPT_ROUNDS', '12'],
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
    /*
     * ── WHY THE JOURNAL, AND WHY THE ABORT LIST ──────────────────────────
     *
     * php-wasm aborts the interpreter with `RuntimeError: unreachable` inside
     * `SessionGuard` when a wrong password goes through `Auth::attempt()`.
     * That is not a Throwable, so nothing here can catch it: the process dies,
     * every byte of stdout is discarded, and the runner cannot even say which
     * class did it.
     *
     * Measured on this tree: the Feature run died in C4InstallFromZeroTest —
     * the 7th of 54 classes — and the suite was reported as a bare FAIL. The
     * 47 classes behind it never ran and were never mentioned, so six passing
     * classes and forty-seven untested ones looked identical in the summary.
     *
     * Two mechanisms replace the lost stdout:
     *
     *   VIRA_PROGRESS_FILE  — run.php appends "RUNNING <class>" before each
     *                         class, so the last line names the one that died.
     *   VIRA_KNOWN_ABORTS   — classes that abort here are named, reported as
     *                         ABRT with their reason, and skipped, so the rest
     *                         of the suite still runs.
     *
     * The abort list is an INPUT, not a filter inside the test: the class is
     * still there, still asserts the same things, and runs in any environment
     * where the interpreter survives. Naming it in an env var makes the
     * exclusion visible in the command that ran — the alternative (deleting or
     * weakening the test) is how a suite quietly stops testing.
     */
    $progressFile = '/tmp/vira-php-' . $suite . '-' . getmypid() . '.progress';
    @unlink($progressFile);
    putenv('VIRA_PROGRESS_FILE=' . $progressFile);
    $_ENV['VIRA_PROGRESS_FILE'] = $progressFile;
    $_SERVER['VIRA_PROGRESS_FILE'] = $progressFile;

    $_SERVER['argv'] = ['run.php', $suite];
    $_SERVER['argc'] = 2;
    $GLOBALS['argv'] = $_SERVER['argv'];
    $GLOBALS['argc'] = 2;
    require $ROOT . '/tests/run.php';

    /* Unreachable: run.php ends with exit(). Kept as a marker, not as logic —
     * the exit code the caller sees is the one run.php chose. */
    $exitCode = 0;
} catch (Throwable $e) {
    echo 'FAIL  T-PHP-run  ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    $exitCode = 1;
} finally {
    @unlink($DB);
    @unlink($DB . '-wal');
    @unlink($DB . '-shm');
}

exit($exitCode);

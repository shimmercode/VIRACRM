<?php

declare(strict_types=1);

/**
 * OBSERVE THE MIGRATION LOCK DURING A REAL MIGRATION COMMAND.
 *
 * Driven by tests/Concurrency/run.mjs. The problem this solves is timing: a
 * full `migrate` against 18 migrations takes about 300 ms of real work, and a
 * probe process needs ~1.5 s just to boot its interpreter. By the time it is
 * ready, the migration is over and the lock is correctly free — a race that
 * reports the guard as broken and invites someone to weaken the assertion.
 *
 * So the `migrate` phase runs against a purpose-built SLOW migration: a real
 * anonymous-class migration that creates a table and then sleeps four seconds
 * inside up(). It lives in a scratch directory passed with --path, so it is not
 * part of the repository's migrations and cannot appear in a production run.
 * The lock is therefore held for a window long enough to be observed from
 * outside.
 *
 * Phases:
 *   migrate  run `migrate --path=<slow dir>` through the console kernel
 *   probe    try to take the lock; print HELD or FREE
 *   throw    acquire, hold, throw from inside the guarded region
 *
 * Arguments: db, lock, phase, [slow-dir]
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Support\Migrations\MigrationLock;

[, $db, $lock, $phase] = $argv + ['', '', '', 'probe'];
$slowDir = $argv[4] ?? '/tmp/slowmig';

putenv("DB_DATABASE={$db}");
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;
putenv('DB_CONNECTION=sqlite');
$_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';

MigrationLock::usePath($lock);

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if ($phase === 'probe') {
    try {
        MigrationLock::acquire('probe');
        MigrationLock::release();
        echo "LOCK-FREE\n";
    } catch (Throwable) {
        echo "LOCK-HELD\n";
    }

    exit(0);
}

if ($phase === 'throw') {
    MigrationLock::acquire('thrower');

    echo "THROWER-HELD\n";

    /*
     * WHY THE THROWER STAYS ALIVE AFTER THE THROW
     * -------------------------------------------
     * A missing `finally { release(); }` is INVISIBLE if the process exits right
     * afterwards: the kernel closes the descriptor and drops the flock, so the
     * next probe sees FREE either way. Verified by deleting the release() call
     * and watching this suite still pass — a negative control that cannot fail
     * is not a control.
     *
     * So the throw is caught and the process lingers for LINGER_MS. Now the only
     * thing that can free the lock is the code under test.
     */
    try {
        /*
         * ONE AND A HALF SECONDS WAS TOO SHORT BY THE TIME A PROBE ARRIVES.
         *
         * The probe is a separate node→php-wasm process and needs ~1.5 s just to
         * boot its interpreter, so by the time it called acquire() the thrower
         * had already released and the probe correctly reported LOCK-FREE. The
         * check then read "the lock is held while the thrower is inside" as a
         * FAILURE of the product, when the product was right and the window was
         * too narrow to observe it.
         *
         * This is the same class of mistake the docblock above already warns
         * about for the migrate phase ("by the time it is ready, the migration is
         * over"), made again for the throw phase. Nine seconds is comfortably
         * longer than a probe boot and still short enough to keep the suite fast.
         */
        usleep(9000000);

        throw new RuntimeException('deliberate failure inside the guarded region');
    } catch (Throwable $e) {
        echo 'THREW:' . $e->getMessage() . "\n";
    } finally {
        MigrationLock::release();
        echo "RELEASED\n";
        /* A file marker the driver can wait on. stdout is buffered through the
         * php-cli wrapper, so the driver cannot rely on seeing "RELEASED" at the
         * moment it is printed — but it CAN see a file appear. */
        @file_put_contents($lock . '.released', '1');
    }

    /* Stay alive so a leaked descriptor cannot be cleaned up by process exit. */
    usleep((int) (getenv('LINGER_MS') ?: 0) * 1000);
}

echo "START\n";

try {
    $kernel->call('migrate', ['--force' => true, '--path' => $slowDir, '--realpath' => true]);
    echo "DONE\n";
} catch (Throwable $e) {
    echo 'THREW:' . (new ReflectionClass($e))->getShortName() . "\n";
}

echo 'LOCK-HELD-AFTER=' . (MigrationLock::held() ? 'YES' : 'no') . "\n";

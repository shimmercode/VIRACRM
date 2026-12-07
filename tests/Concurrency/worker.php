<?php

declare(strict_types=1);

/**
 * ONE PROCESS OF THE CONCURRENCY PROOF. Driven by tests/Concurrency/run.mjs.
 *
 * Both copies wait for a barrier file so they enter the critical region at the
 * same instant; then both try to take the migration lock and consume a grant.
 *
 * Arguments: ledger, lock, nonce, tag, barrier, mode
 *   mode = consume  → race for the lock, then consume
 *   mode = verify   → read the ledger and report whether it still verifies
 *
 * The WORD printed is the verdict, not the exit code: a worker killed by a fatal
 * error prints nothing, and the runner reads that as a failure, which is correct
 * — a crashed process cannot be said to have been refused.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationLock;

[, $ledgerPath, $lockPath, $nonce, $tag, $barrier, $mode] = $argv + ['', '', '', '', '', '', 'consume'];

MigrationGrantLedger::usePath($ledgerPath);
MigrationLock::usePath($lockPath);

/*
 * THIS WORKER MUST BOOT THE APPLICATION, LIKE ANY REAL CONSUMER OF THIS CLASS.
 *
 * It used to call `consumeOnce()` with no container at all. That worked only
 * because a missing container meant a missing APP_KEY, which meant v1 (unsigned)
 * records and an unsigned anchor — so the concurrency proof was measuring a
 * degraded mode that production never runs in.
 *
 * Since C-4 critical F4 an anchor cannot be written without a key: the write is
 * refused rather than produced unsigned. That is the correct behaviour, and it
 * exposed the test's shortcut. Booting is what a real `artisan migrate` does, so
 * the race is now proven on the real code path — with a real key, real MACs and a
 * signed anchor — instead of on a fallback.
 *
 * The bootstrap happens AFTER the path overrides on purpose: those are the seams
 * that decide which files this process touches, and they must be in place before
 * anything can read or write them.
 */
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if ($mode === 'verify') {
    try {
        echo 'VERIFIED records=' . count(MigrationGrantLedger::entries()) . "\n";
    } catch (Throwable $e) {
        echo 'INTEGRITY-FAILED ' . (new ReflectionClass($e))->getShortName() . ': ' . $e->getMessage() . "\n";
    }

    exit(0);
}

$deadline = microtime(true) + 25;

while (! is_file($barrier) && microtime(true) < $deadline) {
    usleep(2000);
}

try {
    /* Non-blocking: the second process throws rather than queueing. A blocking
     * lock would let both proceed one after the other, which is precisely the
     * behaviour this scenario exists to rule out. */
    MigrationLock::acquire($tag);

    /* Hold long enough that the overlap is guaranteed and not luck. */
    usleep(400000);

    MigrationGrantLedger::consumeOnce('customer_phones', 'up', $nonce);

    MigrationLock::release();

    echo "CONSUMED\n";
} catch (Throwable $e) {
    echo 'REFUSED ' . (new ReflectionClass($e))->getShortName() . "\n";
}

exit(0);

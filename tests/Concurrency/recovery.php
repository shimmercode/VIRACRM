<?php

declare(strict_types=1);

/**
 * R13 / R14 — RECOVERY UNDER CONCURRENCY, DRIVEN AS TWO OS PROCESSES.
 *
 * Phases:
 *
 *   hold     take the migration lock, announce it, wait for a release marker,
 *            then let go. Used to simulate "a migration is running".
 *   recover  run the REAL `vira:migration-ledger-recover --force` through the
 *            console kernel against a ledger that is one record ahead, and print
 *            the exit code. Two of these at once is R13.
 *   migrate  run a real `migrate --path` against a slow migration, so the lock is
 *            genuinely held while the other process tries to recover. R14.
 *
 * Arguments: dir, phase, [worker id]
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationLock;

[, $dir, $phase] = $argv + ['', '', ''];
$id = $argv[3] ?? 'w';

$db = $dir . '/db-' . $id . '.sqlite';

putenv("DB_DATABASE={$db}");
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;
putenv('DB_CONNECTION=sqlite');
$_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';

MigrationLock::usePath($dir . '/migration.lock');
MigrationGrantLedger::usePath($dir . '/grants.log');
MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

/*
 * PHASE `build` — construct the LEDGER_AHEAD fixture with the REAL class.
 *
 * THE FIXTURE USED TO BE HAND-WRITTEN IN NODE AS A V1 CHAIN.
 * ----------------------------------------------------------------------
 * `recovery-run.mjs` built three records with plain sha256 self-hashes and an
 * anchor `{count: 2, head: 'x'}`, i.e. a *legacy v1* chain, and the recovery
 * command repaired it. R13/R14 therefore measured "recovery of an unsigned chain",
 * which is a state a production host with APP_KEY never has — and which F11.a now
 * correctly refuses, because no honest anchor can be written for records that
 * carry no MAC.
 *
 * The fixture now asks the production code to build the state instead:
 *
 *   1. `consumeOnce()` N times with APP_KEY set  -> N genuinely signed v2 records
 *   2. `simulateInterruptedAnchorForTests(N-1)`  -> the anchor lags by one, which is
 *                                                   exactly what a crash between the
 *                                                   append and the anchor write leaves
 *
 * So the fixture is the real crash shape, produced by the real code, and it cannot
 * drift from production behaviour. This is a STRONGER test than the hand-written
 * one, not a weaker one: it now fails if `consumeOnce` stops producing v2 records,
 * and it exercises the signed repair path rather than the legacy one.
 */
if ($phase === 'build') {
    $records = (int) ($argv[4] ?? 3);

    if (MigrationGrantLedger::canIssueSignedGrants() === false) {
        fwrite(STDERR, "build phase needs APP_KEY: refusing to create a v1 fixture\n");
        exit(2);
    }

    for ($i = 1; $i <= $records; $i++) {
        MigrationGrantLedger::consumeOnce('t', 'up', 'r' . $i);
    }

    /* Leave the anchor describing everything but the last record. */
    MigrationGrantLedger::simulateInterruptedAnchorForTests($records - 1);

    $diag = MigrationGrantLedger::diagnose();
    echo 'BUILT=' . $diag['state'] . ' records=' . $diag['records']
        . ' anchor=' . $diag['anchor_count'] . "\n";

    exit($diag['state'] === 'LEDGER_AHEAD' ? 0 : 1);
}

if ($phase === 'hold') {
    MigrationLock::acquire('simulated-migration');
    touch($dir . '/held');
    echo "HELD\n";
    flush();

    while (! file_exists($dir . '/go')) {
        usleep(1000);
    }

    MigrationLock::release();
    echo "RELEASED\n";

    exit(0);
}

if ($phase === 'recover') {
    /* R13 needs both recoveries to start together, so it writes a `ready` marker.
     * R14 does not — there the point is to run while the lock is held — so the
     * wait is skipped when no marker is expected. */
    if (file_exists($dir . '/expect-ready')) {
        while (! file_exists($dir . '/ready')) {
            usleep(1000);
        }
    }

    /* Snapshot the anchor BEFORE, so the runner can tell "this process repaired
     * the ledger" from "this process found nothing to do". Without that, R13's
     * only allowed outcomes (0 or 4) include TWO zeros with no repair at all —
     * which is the ledger silently staying broken while the test passes. */
    /* Compare the SEMANTIC content, not the bytes: the anchor carries a `ts`
     * field that changes on every write, so a byte comparison calls a no-op
     * rewrite a repair. What matters is whether the count/head actually moved. */
    $semantic = static function (?string $json): string {
        $data = json_decode((string) $json, true);

        return is_array($data)
            ? json_encode([$data['count'] ?? null, $data['head'] ?? null, $data['v'] ?? null])
            : '<unreadable>';
    };

    $anchorBefore = $semantic(@file_get_contents($dir . '/anchor.json'));

    $exit = $kernel->call('vira:migration-ledger-recover', ['--force' => true]);

    $anchorAfter = $semantic(@file_get_contents($dir . '/anchor.json'));
    $repaired = $anchorBefore !== $anchorAfter;

    echo 'EXIT=' . $exit . "\n";
    echo 'REPAIRED=' . ($repaired ? '1' : '0') . "\n";
    flush();

    exit(0);
}

if ($phase === 'migrate') {
    touch($dir . '/held');
    echo "HELD\n";
    flush();

    $exit = $kernel->call('migrate', ['--force' => true, '--path' => $dir . '/slow', '--realpath' => true]);

    echo 'EXIT=' . $exit . "\n";
    flush();

    exit(0);
}

echo "unknown phase\n";
exit(1);

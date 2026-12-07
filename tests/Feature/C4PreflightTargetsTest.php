<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationPolicy;
use App\Support\Migrations\MigrationPreflight;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Tests\ViraTestCase;

/**
 * THE PREFLIGHT TARGET SET, AGAINST A REAL DATABASE AND THE REAL MIGRATOR.
 *
 * C4MigrationGuardTest proves the policy decisions using a stubbed repository,
 * so it can run with no database at all. That leaves one question open: is the
 * target set this preflight computes the same set Laravel would actually undo?
 * If those two drift, the guard checks the wrong migrations and the whole thing
 * is theatre.
 *
 * So this test builds a real isolated database, runs the real migrations, then
 * asks both the Migrator's own repository and MigrationPreflight for the same
 * command, and compares.
 *
 * T-C4-T01  rollback --step=N: preflight targets == repository->getMigrations(N)
 * T-C4-T02  rollback default:    preflight targets == repository->getLast()
 * T-C4-T03  rollback --batch=B:  preflight targets == repository->getMigrationsByBatch(B)
 * T-C4-T04  reset/refresh:       preflight targets == array_reverse(getRan())
 * T-C4-T05  a partial rollback stops BEFORE any down() runs
 * T-C4-T06  the blocked migration in position 2 is found before position 1 runs
 *
 * Every case runs on a throwaway file under /tmp. Nothing here may touch
 * database/database.sqlite, and the guard in DatabaseHarness/flow-harness that
 * refuses the shared file is deliberately not bypassed.
 */
final class C4PreflightTargetsTest extends ViraTestCase
{
    private ?string $db = null;

    public function run(): void
    {
        $this->db = sys_get_temp_dir() . '/vira-pf-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
        touch($this->db);

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $this->db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $this->db;

        $scratch = sys_get_temp_dir() . '/vira-pf-logs-' . getmypid();
        @mkdir($scratch, 0775, true);
        MigrationGrantLedger::usePath($scratch . '/grants.log');
        MigrationGrantLedger::truncate();

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $kernel = $app->make(ConsoleKernel::class);
            $kernel->bootstrap();

            /* Migrate with a grant so customer_phones lands in the ledger and
             * the dangerous ordering can actually be reproduced. */
            $original = $_SERVER['argv'] ?? [];
            $_SERVER['argv'] = ['artisan', 'migrate', '--allow-migration=customer_phones:up', '--allow-nonce=abcdef0123456789'];

            /*
             * RESET BEFORE MIGRATE, NOT AFTER.
             *
             * `MigrationGate` caches the parsed argv in a static (`self::$grants`)
             * on first use. The runner bootstraps the application before this
             * test starts, and something during that bootstrap already asked the
             * gate a question — so the cache held a grant list parsed from an
             * argv that had no `--allow-migration` in it. Setting $_SERVER['argv']
             * afterwards changed nothing: `parsed()` returned the memoised answer,
             * customer_phones was refused, and the test failed at "setup:
             * customer_phones must exist" while blaming the schema.
             *
             * `reset()` was being called in the finally block — i.e. after the
             * migrate it was supposed to enable. Moving it here is the whole fix.
             */
            \App\Support\Migrations\MigrationGate::reset();

            try {
                $this->assertSame(0, $kernel->call('migrate', ['--force' => true]), 'setup migrate failed: ' . $kernel->output());
            } finally {
                $_SERVER['argv'] = $original;
                \App\Support\Migrations\MigrationGate::reset();
            }

            $this->assertTrue(
                $this->tableExists('customer_phones'),
                'setup: customer_phones must exist for the ordering tests to mean anything'
            );

            $this->targetSetMatchesMigrator();
            $this->partialRollbackStopsFirst();
            $this->blockedInPositionTwoIsFoundFirst();

            /* Leave the scratch database in a known state for the teardown. */
        } finally {
            @unlink($this->db);
            @unlink($this->db . '-wal');
            @unlink($this->db . '-shm');
            foreach (glob($scratch . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($scratch);
            MigrationGrantLedger::usePath(null);
        }
    }

    private function tableExists(string $name): bool
    {
        foreach (DB::select("select name from sqlite_master where type='table' and name = ?", [$name]) as $row) {
            unset($row);

            return true;
        }

        return false;
    }

    private function repository()
    {
        return app(Migrator::class)->getRepository();
    }

    /* ── T-C4-T01/02/03/04 ─────────────────────────────────────────────── */

    private function targetSetMatchesMigrator(): void
    {
        $repo = $this->repository();

        /* --step=N */
        foreach ([1, 2, 3] as $steps) {
            $expected = array_map(
                static fn ($r) => is_object($r) ? (string) $r->migration : (string) $r['migration'],
                $repo->getMigrations($steps)
            );

            $actual = MigrationPreflight::targets('migrate:rollback', ['--step' => $steps]);

            $this->assertSame(
                $expected,
                $actual,
                "rollback --step={$steps} must target exactly what the Migrator's own repository returns"
            );
        }

        /* default → getLast() */
        $expectedLast = array_map(
            static fn ($r) => is_object($r) ? (string) $r->migration : (string) $r['migration'],
            $repo->getLast()
        );
        $this->assertSame(
            $expectedLast,
            MigrationPreflight::targets('migrate:rollback', []),
            'rollback with no options must target the last batch, as getLast() does'
        );

        /* --batch=B */
        $lastBatch = (int) $repo->getLastBatchNumber();
        $expectedBatch = array_map(
            static fn ($r) => is_object($r) ? (string) $r->migration : (string) $r['migration'],
            $repo->getMigrationsByBatch($lastBatch)
        );
        $this->assertSame(
            $expectedBatch,
            MigrationPreflight::targets('migrate:rollback', ['--batch' => $lastBatch]),
            'rollback --batch must target that batch'
        );

        /* reset / refresh → array_reverse(getRan()) */
        $expectedReset = array_reverse($repo->getRan());
        $this->assertSame(
            $expectedReset,
            MigrationPreflight::targets('migrate:reset', []),
            'reset must target every ran migration, newest first'
        );
        $this->assertSame(
            $expectedReset,
            MigrationPreflight::targets('migrate:refresh', []),
            'refresh resets first, so it must target the same set'
        );
    }

    /* ── T-C4-T05 ──────────────────────────────────────────────────────── */

    /**
     * The dangerous ordering, reproduced deliberately.
     *
     * A rollback of the last few migrations would undo them newest-first, and if
     * the blocked one is not the newest, an unguarded rollback runs the `down()`
     * of a migration ahead of it before discovering the problem. The schema is
     * already wrong by then; "we refused the blocked one" is no comfort.
     *
     * THIS ASSUMED THE BLOCKED MIGRATION WAS SECOND-TO-LAST.
     *
     * It was written when `work_item_reminders` was the newest migration and
     * customer_phones sat immediately before it, so `--step=2` always selected
     * exactly {reminders, phones} and the ordering claim had a fixed shape. Adding
     * the REQ-16 workspace migration — a normal, additive change — moved phones to
     * third-from-last and the test failed with "expected 1, got 0": the two
     * newest migrations are both unrestricted, so no blocked target was in range.
     *
     * The guarantee is not about two specific files. It is: WHENEVER the selection
     * contains the blocked migration and at least one migration newer than it, the
     * refusal targets the blocked one and leaves the newer ones untouched. So the
     * step is now chosen to construct exactly that situation from whatever the
     * tree happens to contain.
     */
    private function partialRollbackStopsFirst(): void
    {
        \App\Support\Migrations\MigrationGate::reset();

        /*
         * Pick a step that puts the blocked migration inside the selection with at
         * least one newer migration ahead of it. Derived from the repository rather
         * than assumed, so a future migration does not silently empty the test.
         */
        /* getRan() returns migration names, not rows. */
        $ran = array_map('strval', $this->repository()->getRan());

        $blockedFromTop = null;
        foreach (array_reverse($ran) as $offset => $name) {
            if (MigrationPolicy::for($name) === MigrationPolicy::BLOCKED) {
                $blockedFromTop = $offset;   // 0 = newest

                break;
            }
        }

        $this->assertNotNull(
            $blockedFromTop,
            'the blocked migration must have been migrated for this ordering test to exist',
        );

        /* One more than its distance from the top, so the selection reaches it
         * while still containing everything newer. */
        $step = $blockedFromTop + 1;

        $targets = MigrationPreflight::targets('migrate:rollback', ['--step' => $step]);

        $this->assertSame($step, count($targets), "step={$step} must select {$step} migrations");

        $blocked = array_values(array_filter(
            $targets,
            static fn (string $m): bool => MigrationPolicy::for($m) === MigrationPolicy::BLOCKED
        ));

        $this->assertSame(1, count($blocked), 'exactly one of the selected migrations is BLOCKED');

        /* It must NOT be the first one undone — that is what makes this a real
         * test of ordering rather than a test of "the only one". A rollback list
         * is ordered newest-first, so index 0 is the first `down()` that would
         * run. */
        $this->assertNotSame(
            $targets[0],
            $blocked[0],
            'the blocked migration must not be the FIRST one undone; if it moved, this '
            . 'test no longer proves that a newer migration is protected',
        );

        $before = [
            'tables' => $this->tableList(),
            'ledger' => $this->ledger(),
        ];

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationPreflight::assertSafe('migrate:rollback', ['--step' => $step]),
            "step={$step} must be refused before anything runs"
        );

        $this->assertSame($before['tables'], $this->tableList(), 'no table may be created or dropped');
        $this->assertSame($before['ledger'], $this->ledger(), 'no ledger row may be added or removed');
    }

    /* ── T-C4-T06 ──────────────────────────────────────────────────────── */

    private function blockedInPositionTwoIsFoundFirst(): void
    {
        \App\Support\Migrations\MigrationGate::reset();

        /* The full reset touches everything, including the blocked migration
         * somewhere in the middle of an 18-entry list. */
        $targets = MigrationPreflight::targets('migrate:reset', []);

        $positions = [];

        foreach ($targets as $index => $migration) {
            if (MigrationPolicy::for($migration) === MigrationPolicy::BLOCKED) {
                $positions[] = $index;
            }
        }

        $this->assertSame(1, count($positions), 'the blocked migration must appear exactly once in the reset set');

        $this->assertGreaterThan(
            0,
            $positions[0],
            'the blocked migration must not be first in the reset order — otherwise this '
            . 'test would pass without proving anything about earlier migrations'
        );

        $before = $this->tableList();

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationPreflight::assertSafe('migrate:reset', []),
            'reset must be refused'
        );

        $this->assertSame($before, $this->tableList(), 'reset must not have dropped any table');
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function tableList(): array
    {
        $names = [];

        foreach (DB::select("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name") as $row) {
            $names[] = $row->name;
        }

        return $names;
    }

    private function ledger(): array
    {
        $rows = [];

        foreach (DB::select('select migration, batch from migrations order by id') as $row) {
            $rows[] = $row->migration . '#' . $row->batch;
        }

        return $rows;
    }
}

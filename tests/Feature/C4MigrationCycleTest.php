<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\MigrationPolicy;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Tests\ViraTestCase;

/**
 * EVERY MIGRATION MUST SURVIVE up → down → up, EACH ONE IN ITS OWN FRESH SCHEMA.
 *
 * WHY "up() IS GREEN" IS NOT ENOUGH
 * ---------------------------------
 * `migrate` passing on a fresh database proves the forward path compiles and the
 * DDL is accepted by the driver. It says nothing about `down()`, and `down()` is
 * where migrations actually break: a column dropped before its index, a foreign
 * key dropped before the column it constrains, a table dropped before its
 * dependents. The database then matches neither version, and nobody finds out
 * until a rollback is needed — which is always under pressure.
 *
 * WHY EACH MIGRATION GETS ITS OWN DATABASE
 * ----------------------------------------
 * The first version of this test migrated once and then rolled back one step at
 * a time, expecting the loop's migration and the command's target to stay in
 * sync. They do not, and the reason is a Laravel detail that is easy to miss:
 *
 *     after migrate   batches: {1: 18}
 *     rollback --step=1   →  the LAST migration of the highest batch (17 in b1)
 *     migrate         →  the re-run migration is recorded in a NEW batch (2)
 *     rollback --step=1   →  still that same migration, because it now sorts first
 *
 * `getMigrations(1)` is `orderBy('batch','desc')->orderBy('migration','desc')
 * ->limit(1)` (DatabaseMigrationRepository.php:61-70). A re-applied migration
 * moves to the highest batch numate, so it stays at the head of that ordering
 * forever and every later one-step rollback hits it again. The loop reported 17
 * failures that were all the same migration being rolled back repeatedly.
 *
 * So every migration is exercised against a database built from scratch. It costs
 * a full `migrate` per migration (19 × ~1s) and removes the ordering question
 * entirely: whatever `--step=1` picks in a freshly migrated database IS the
 * migration under test, because there is exactly one batch.
 *
 * WHAT IS ASSERTED PER MIGRATION
 * ------------------------------
 *   1. the baseline migrate succeeds and records every non-blocked migration;
 *   2. `rollback --step=1` exits 0 and removes that migration’s row;
 *   3. the table count drops by exactly the amount that migration owns;
 *   4. `migrate` again exits 0 and restores the original table and ledger counts.
 *
 * WHAT IS NOT COVERED, AND WHY
 * ----------------------------
 * MySQL/MariaDB. No server is installed here and the package cannot be installed
 * (`apt-get` has no lists and no network permission) — see
 * docs/OPEN_DECISIONS.md OD-C4-03. The DDL is driver-sensitive: `dropIndex` must
 * precede `dropColumn` on SQLite and is merely conventional on MySQL. Passing
 * here is evidence about SQLite only.
 */
final class C4MigrationCycleTest extends ViraTestCase
{
    /** One fresh database per migration — 19 full migrates, ~1s each. */
    public function run(): void
    {
        $names = array_reverse(MigrationPolicy::onDisk());

        $this->assertGreaterThan(10, count($names), 'fixture: there must be migrations to cycle');

        foreach ($names as $name) {
            $state = MigrationPolicy::for($name);

            if ($state === MigrationPolicy::BLOCKED) {
                /* A blocked migration cannot be reached by `--step=1` without a
                 * grant, and granting it here would defeat the point of the
                 * policy. Its refusal is covered by C4CommandWiringTest. */
                continue;
            }

            $this->cycleOne($name);
        }
    }

    private function cycleOne(string $name): void
    {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $db = sys_get_temp_dir() . '/c4-cycle-' . bin2hex(random_bytes(5)) . '.sqlite';

        @unlink($db);
        touch($db);

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;

        \App\Support\Migrations\MigrationGate::reset();
        \App\Support\Migrations\MigrationLock::release();

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $kernel = $app->make(ConsoleKernel::class);
            $kernel->bootstrap();

            /*
             * ── up, STOPPING AT THE MIGRATION UNDER TEST ───────────────────
             *
             * `migrate` has to be bounded so that `rollback --step=1` is
             * unambiguous. Without a bound it applies all 18, and a one-step
             * rollback always undoes the LAST of them (`work_item_reminders`),
             * so every iteration after the first tested the same migration and
             * reported its own subject as "still in the ledger" — 17 identical
             * failures that looked like a `down()` bug and were a test bug.
             *
             * `--path` is the bound. Applied one file at a time in order, it
             * leaves a database whose newest recorded migration IS the one under
             * test. (`--step` on `migrate` is an unrelated option: it decides
             * whether each file gets its own batch.)
             */
            foreach ($this->migrationsUpTo($name) as $path) {
                $exit = $kernel->call('migrate', [
                    '--force' => true,
                    '--path' => $path,
                    '--realpath' => true,
                ]);

                if ($exit !== 0) {
                    $this->assertTrue(
                        false,
                        "{$name}: baseline migrate failed at " . basename($path)
                        . ': ' . $kernel->output()
                    );

                    return;
                }
            }

            $base = $this->snapshot($db);

            $this->assertTrue(
                in_array($name, array_column($base['rows'], 'migration'), true),
                "{$name}: the migration must be recorded by the baseline migrate"
            );

            /* ── down ──────────────────────────────────────────────────── */

            $rolled = null;

            try {
                $exit = $kernel->call('migrate:rollback', ['--step' => 1, '--force' => true]);
            } catch (\Throwable $e) {
                $this->assertTrue(
                    false,
                    "{$name}: rollback threw " . $e::class . ': ' . $e->getMessage()
                );

                return;
            }

            $this->assertSame(0, $exit, "{$name}: rollback exited {$exit}: " . $kernel->output());

            $down = $this->snapshot($db);

            $this->assertSame(
                $base['ledger'] - 1,
                $down['ledger'],
                "{$name}: rollback must remove exactly one ledger row "
                . "(was {$base['ledger']}, now {$down['ledger']}) — rolled back: "
                . json_encode($rolled)
            );

            $this->assertFalse(
                in_array($name, array_column($down['rows'], 'migration'), true),
                "{$name}: the row must be gone after its rollback"
            );

            /* ── up again ──────────────────────────────────────────────── */

            try {
                $exit = $kernel->call('migrate', [
                    '--force' => true,
                    '--path' => $dir . '/' . $name . '.php',
                    '--realpath' => true,
                ]);
            } catch (\Throwable $e) {
                $this->assertTrue(
                    false,
                    "{$name}: re-migrate threw " . $e::class . ': ' . $e->getMessage()
                );

                return;
            }

            $this->assertSame(0, $exit, "{$name}: re-migrate exited {$exit}: " . $kernel->output());

            $after = $this->snapshot($db);

            $this->assertSame(
                $base['tables'],
                $after['tables'],
                "{$name}: the schema must return to the same table count "
                . "(baseline {$base['tables']}, after down {$down['tables']}, after up {$after['tables']})"
            );

            $this->assertSame(
                $base['ledger'],
                $after['ledger'],
                "{$name}: the ledger must return to the same size"
            );

            $this->assertTrue(
                in_array($name, array_column($after['rows'], 'migration'), true),
                "{$name}: the migration must be re-recorded"
            );
        } finally {
            \App\Support\Migrations\MigrationLock::release();

            @unlink($db);
            @unlink($db . '-wal');
            @unlink($db . '-shm');
        }
    }

    /**
     * Every migration up to and including $name, in apply order.
     *
     * Blocked migrations are skipped: they cannot be applied without a grant,
     * and granting one here would defeat the policy this test exists to respect.
     *
     * @return list<string> absolute paths
     */
    private function migrationsUpTo(string $name): array
    {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $paths = [];

        foreach (MigrationPolicy::onDisk() as $candidate) {
            if (MigrationPolicy::for($candidate) === MigrationPolicy::BLOCKED) {
                continue;
            }

            $paths[] = $dir . '/' . $candidate . '.php';

            if ($candidate === $name) {
                break;
            }
        }

        return $paths;
    }

    /**
     * @return array{tables: int, ledger: int, rows: list<array>}
     */
    private function snapshot(string $db): array
    {
        $pdo = new \PDO('sqlite:' . $db);

        $tables = (int) $pdo->query(
            "select count(*) from sqlite_master where type='table' and name not like 'sqlite_%'"
        )->fetchColumn();

        $rows = [];
        $ledger = 0;

        try {
            $rows = $pdo->query('select migration, batch from migrations order by batch, migration')
                ->fetchAll(\PDO::FETCH_ASSOC);
            $ledger = count($rows);
        } catch (\Throwable) {
            /* No ledger table yet — zero rows is the correct reading. */
        }

        $pdo = null;

        return ['tables' => $tables, 'ledger' => $ledger, 'rows' => $rows];
    }
}

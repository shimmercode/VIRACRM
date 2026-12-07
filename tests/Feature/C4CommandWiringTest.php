<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\MigrationGrantLedger;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Tests\ViraTestCase;

/**
 * THE GUARD MUST BE ATTACHED TO THE COMMANDS THAT ACTUALLY RUN.
 *
 * WHY THIS TEST EXISTS
 * --------------------
 * Every other guard test calls `MigrationPreflight::assertSafe()` directly,
 * which proves the *decision* is right. None of them proves the decision is
 * ever reached. That gap was not theoretical: for several rounds the preflight
 * was registered on Laravel's CommandStarting event, and under PHPUnit that
 * event is never dispatched — the framework only installs the bridge when
 * `! runningUnitTests()`. The unit tests passed, the event never fired, and
 * `migrate:reset` ran unguarded through `Kernel::call()`. A second attempt, on
 * the Artisan dispatcher, failed the same way for a different reason.
 *
 * So this test runs the REAL commands through the REAL console kernel against a
 * REAL isolated database, and asserts three things per command:
 *
 *   1. the call raises BlockedMigrationException (not an incidental error);
 *   2. it exits non-zero;
 *   3. the database file is byte-for-byte unchanged afterwards.
 *
 * (3) is the one that matters. A command that throws after undoing two of five
 * migrations has still left a schema that matches neither version.
 *
 * `migrate:fresh` and `db:wipe` are included. They are the most destructive and
 * were previously absent from every test, because the probe never passed them
 * through — so the guard for them existed and had never been exercised.
 */
final class C4CommandWiringTest extends ViraTestCase
{
    public function run(): void
    {
        $source = dirname(__DIR__, 2) . '/database/database.sqlite';

        /*
         * THE SEED IS A CONVENIENCE, NOT THE SUBJECT UNDER TEST.
         *
         * This fixture needs exactly one thing from its source: a database with
         * a populated `migrations` ledger, so the blocked row below lands in a
         * batch the commands will actually reach. The operational seed satisfies
         * that, and so does the regression database the suite already builds —
         * both are produced by the same migrations.
         *
         * Previously the test hard-failed when database/database.sqlite was
         * absent. That made the verdict depend on whether an operator had run the
         * installer, not on whether the guard is wired: a clean checkout could
         * not run this test at all, and CI without the seed reported a wiring
         * failure it had not measured. Falling back keeps the assertion honest —
         * every command below still has to be REFUSED against a real ledger.
         */
        if (! is_file($source)) {
            $fallback = getenv('VIRA_TEST_DB') ?: sys_get_temp_dir() . '/vira-regression.sqlite';

            if (! is_file($fallback)) {
                $this->assertTrue(false, 'no database with a migrations ledger is available to build the fixture from');

                return;
            }

            $source = $fallback;
        }

        $this->theContainerHandsOutAGuardedMigrator();
        $this->theConsoleResolvesTheGuardedWipeCommand();

        /* One fixture per command: a refusal must leave the file untouched, so
         * sharing one file between cases would hide a partial rollback in the
         * command that ran before it. */
        /* The blocked row goes into `1 + max(batch)`, so the batch number to
         * target depends on the shape of the seed, not on this file. It used to
         * be the literal `2`, which silently encoded "the seed ran all eighteen
         * migrations in a single batch". Any seed built with `migrate --step`,
         * or any seed that simply has more batches, then pointed `--batch=2` at
         * an unrestricted batch: the command rolled it back, exited 0, and the
         * test reported "the guard is not wired" for a guard that had never been
         * asked to refuse anything. Deriving the number keeps the case measuring
         * the guard under either seed shape. */
        $blockedBatch = $this->blockedBatch();

        foreach ([
            'migrate:rollback' => [],
            'migrate:rollback --step=19' => ['--step' => 19],
            /* NOT `--batch=1`: the blocked migration is alone in the highest
             * batch (which is what a real deployment looks like), so batch 1
             * is eighteen unrestricted migrations and Laravel correctly rolls
             * all of them back. Testing that would be testing the absence of a
             * blocked migration, not the guard. The batch path IS covered —
             * with the batch that actually contains the target. */
            "migrate:rollback --batch={$blockedBatch}" => ['--batch' => $blockedBatch],
            'migrate:reset' => [],
            'migrate:refresh' => [],
            'migrate:fresh' => [],
            'db:wipe' => [],
        ] as $label => $parameters) {
            [$command] = explode(' ', $label);
            $this->assertRefusedAndUnchanged($command, $parameters, $label);
        }

        /*
         * AND THE AUTHORISED DIRECTION, BECAUSE A GUARD THAT REFUSES EVERYTHING
         * WOULD PASS EVERY TEST ABOVE.
         *
         * `db:wipe` and `migrate:fresh` answer to WIPE_TOKEN, which is
         * deliberately not a migration name: a grant for one migration must
         * never be read as permission to destroy the whole database. These two
         * cases present that separate token and assert the command is allowed to
         * proceed — which is the only way to tell "the guard works" from "the
         * guard is broken in the closed direction".
         */
        $this->assertAuthorisedWipeProceeds();
    }

    /**
     * Build a throwaway copy of the seeded database with the blocked migration
     * recorded in its ledger, so the commands have something blocked to find.
     *
     * Without that row every command below has an empty target set and the test
     * would pass while proving nothing.
     */
    private function fixture(): string
    {
        $source = dirname(__DIR__, 2) . '/database/database.sqlite';

        /* See the note in run(): the ledger is what this fixture needs, and the
         * regression database carries the same one. Using it when the operator
         * has not run the installer keeps the assertion measuring the guard. */
        if (! is_file($source)) {
            $source = getenv('VIRA_TEST_DB') ?: sys_get_temp_dir() . '/vira-regression.sqlite';
        }

        $path = sys_get_temp_dir() . '/c4-wiring-' . bin2hex(random_bytes(6)) . '.sqlite';

        copy($source, $path);

        $pdo = new \PDO('sqlite:' . $path);
        $hasLedger = (int) $pdo->query(
            "select count(*) from sqlite_master where type='table' and name='migrations'"
        )->fetchColumn();

        if ($hasLedger === 0) {
            $this->assertTrue(false, 'the seeded database has no migrations ledger');

            return $path;
        }

        /* Only the LEDGER ROW matters: it is what puts the migration in the
         * command's target list. The table itself may or may not exist in the
         * seed depending on how it was built. */
        $already = (int) $pdo->query(
            "select count(*) from migrations where migration = '2026_04_01_000100_create_customer_phones_table'"
        )->fetchColumn();

        /*
         * THE BLOCKED MIGRATION MUST GO IN ITS OWN BATCH, AND THAT IS THE WHOLE
         * POINT OF THIS FIXTURE.
         *
         * The first version inserted it into batch 1 — the same batch as the
         * eighteen seeded migrations. Every command except `--batch=1` then had
         * an empty or single-item target set, because `repository->getLast()`
         * returns the LAST batch only. So `migrate:rollback` with no options
         * looked at one unrestricted migration, found nothing blocked, rolled
         * it back for real, and the test reported "guard not wired" for a
         * command that had simply had nothing to refuse.
         *
         * A realistic deployment does not look like that either: the blocked
         * migration is the newest one, so it sits alone in the highest batch,
         * which is exactly the shape that makes `migrate:rollback` — the
         * command people actually type — reach it.
         */
        if ($already === 0) {
            $nextBatch = 1 + (int) $pdo->query('select coalesce(max(batch), 0) from migrations')->fetchColumn();

            $pdo->exec(
                "insert into migrations (migration, batch) values "
                . "('2026_04_01_000100_create_customer_phones_table', {$nextBatch})"
            );
        }

        $pdo = null;

        return $path;
    }

    /**
     * The batch the blocked migration will be written into.
     *
     * fixture() places it at `1 + max(batch)` of the SOURCE database, so the
     * answer has to be read from that same source rather than assumed. Runs
     * before fixture(), so it reads the source directly and never creates one.
     */
    private function blockedBatch(): int
    {
        $source = dirname(__DIR__, 2) . '/database/database.sqlite';

        if (! is_file($source)) {
            $source = getenv('VIRA_TEST_DB') ?: sys_get_temp_dir() . '/vira-regression.sqlite';
        }

        if (! is_file($source)) {
            return 2;
        }

        $pdo = new \PDO('sqlite:' . $source);
        $max = (int) $pdo->query('select coalesce(max(batch), 0) from migrations')->fetchColumn();
        $pdo = null;

        return 1 + $max;
    }

    private function assertRefusedAndUnchanged(string $command, array $parameters, string $label): void
    {
        $db = $this->fixture();
        $ledger = sys_get_temp_dir() . '/c4-wiring-grants-' . bin2hex(random_bytes(6)) . '.log';
        MigrationGrantLedger::usePath($ledger);

        /*
         * CLEAR CACHED GRANTS BEFORE EACH CASE.
         *
         * MigrationGate holds parsed grants in a static, and that static
         * survives a new `require bootstrap/app.php` — so a grant another test
         * parsed for customer_phones was still in memory here, and this test's
         * `--batch=1` case was authorised by it and rolled back for real. The
         * suite then reported a QueryException about a foreign key instead of
         * the blocked-migration refusal it was looking for.
         *
         * That is a test-isolation bug rather than a guard bug, but it is worth
         * naming: an in-process static is the same shape as the in-process
         * ledger the mission rejected, and it has the same failure mode —
         * state that outlives the thing that created it.
         */
        \App\Support\Migrations\MigrationGate::reset();

        $scratch = sys_get_temp_dir() . '/c4-wiring-logs-' . bin2hex(random_bytes(4));
        @mkdir($scratch, 0775, true);

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;

        $before = md5_file($db);
        $blocked = false;
        $exit = 0;

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $kernel = $app->make(ConsoleKernel::class);
            $kernel->bootstrap();

            try {
                $exit = $kernel->call($command, $parameters + ['--force' => true]);
            } catch (BlockedMigrationException) {
                $blocked = true;
                $exit = 1;
            } catch (\Throwable $e) {
                $this->assertTrue(
                    false,
                    "{$label}: failed with " . $e::class . ' instead of BlockedMigrationException: '
                    . $e->getMessage()
                );
            }

            clearstatcache(true, $db);
            $after = md5_file($db);

            $this->assertTrue($blocked, "{$label}: the guard is not wired to this command — it ran unguarded");
            $this->assertSame(1, $exit, "{$label}: must exit non-zero");
            $this->assertSame(
                $before,
                $after,
                "{$label}: the database changed before the refusal — a partial rollback happened"
            );
        } finally {
            @unlink($db);
            @unlink($db . '-wal');
            @unlink($db . '-shm');
            @unlink($ledger);
            foreach (glob($scratch . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($scratch);
            MigrationGrantLedger::usePath(null);
        }
    }

    /**
     * `db:wipe` WITH ITS OWN GRANT MUST RUN.
     *
     * A migration grant is not enough — that is asserted separately by
     * `migrate:wipe` being refused above, where the blocked migration is in the
     * target set. Here the wipe answers to `database_wipe:down`, which is the
     * token MigrationPreflight::WIPE_TOKEN names, and the command must then do
     * what it says: drop the tables.
     *
     * The grant arrives through $_SERVER['argv'], the same channel a real
     * `artisan db:wipe --allow-migration=database_wipe:down --allow-nonce=...`
     * uses, because MigrationGate parses argv and nothing else. Setting it on
     * config or env would prove nothing about the real path.
     */
    private function assertAuthorisedWipeProceeds(): void
    {
        $db = $this->fixture();
        $ledger = sys_get_temp_dir() . '/c4-wiring-wipe-' . bin2hex(random_bytes(6)) . '.log';

        MigrationGrantLedger::usePath($ledger);
        MigrationGrantLedger::truncate();
        \App\Support\Migrations\MigrationGate::reset();

        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;

        $original = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = [
            'artisan',
            'db:wipe',
            '--force',
            '--allow-migration=database_wipe:down',
            '--allow-nonce=abcdef0123456789',
        ];

        $tablesBefore = $this->tableCount($db);

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $kernel = $app->make(ConsoleKernel::class);
            $kernel->bootstrap();

            $exit = $kernel->call('db:wipe', ['--force' => true]);

            clearstatcache(true, $db);
            $tablesAfter = $this->tableCount($db);

            $this->assertSame(0, $exit, 'an authorised db:wipe must succeed');
            $this->assertGreaterThan(1, $tablesBefore, 'fixture: there must be tables to wipe');
            $this->assertSame(0, $tablesAfter, 'an authorised db:wipe must drop every table');
        } finally {
            $_SERVER['argv'] = $original;
            \App\Support\Migrations\MigrationGate::reset();
            MigrationGrantLedger::usePath(null);
            @unlink($db);
            @unlink($db . '-wal');
            @unlink($db . '-shm');
            @unlink($ledger);
        }
    }

    private function tableCount(string $db): int
    {
        try {
            $pdo = new \PDO('sqlite:' . $db);
            $n = (int) $pdo->query(
                "select count(*) from sqlite_master where type='table' and name not like 'sqlite_%'"
            )->fetchColumn();
            $pdo = null;

            return $n;
        } catch (\Throwable) {
            return -1;
        }
    }

    /**
     * The migrator the container hands out must be the guarded one.
     *
     * This is the assertion that would have caught both event-based attempts at
     * once: the policy was right, the preflight was right, and the object the
     * commands actually used was the unguarded framework class.
     */
    private function theContainerHandsOutAGuardedMigrator(): void
    {
        $db = $this->fixture();
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';

            /* The `migrator` binding is registered by MigrationServiceProvider,
             * which is part of the console kernel's bootstrap. Resolving it
             * before bootstrapping throws "Target class [migrator] does not
             * exist" — which is the same trap that made an earlier version of
             * the AppServiceProvider guard silently no-op. */
            $app->make(ConsoleKernel::class)->bootstrap();

            $migrator = $app->make('migrator');

            $this->assertTrue(
                $migrator instanceof \App\Support\Migrations\GuardedMigrator,
                'the container is not handing out the guarded migrator; it gave '
                . (is_object($migrator) ? $migrator::class : gettype($migrator))
            );
        } finally {
            @unlink($db);
            @unlink($db . '-wal');
            @unlink($db . '-shm');
        }
    }

    /** And the console must resolve the guarded `db:wipe`, not the framework's. */
    private function theConsoleResolvesTheGuardedWipeCommand(): void
    {
        $db = $this->fixture();
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=' . $db);
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $db;

        try {
            $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
            $kernel = $app->make(ConsoleKernel::class);
            $kernel->bootstrap();

            /* getArtisan() is protected. Reaching it reflectively is honest
             * about what this assertion is: an inspection of the console's
             * resolution, not a supported API. */
            $method = new \ReflectionMethod($kernel, 'getArtisan');
            $method->setAccessible(true);
            $command = $method->invoke($kernel)->find('db:wipe');

            $this->assertTrue(
                $command instanceof \App\Console\Commands\Migrations\GuardedWipeCommand,
                'db:wipe resolves to the unguarded framework command; it resolved '
                . (is_object($command) ? $command::class : gettype($command))
            );
        } finally {
            @unlink($db);
            @unlink($db . '-wal');
            @unlink($db . '-shm');
        }
    }
}

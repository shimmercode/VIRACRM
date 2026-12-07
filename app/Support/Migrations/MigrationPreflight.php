<?php

declare(strict_types=1);

namespace App\Support\Migrations;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Migrations\Migrator;

/**
 * EVERY DESTRUCTIVE MIGRATION COMMAND IS CHECKED BEFORE IT CHANGES ANYTHING.
 *
 * WHY A GUARD PER MIGRATION IS NOT ENOUGH
 * ---------------------------------------
 * `migrate:rollback --batch=2` walks its target list one migration at a time.
 * If the third of five is BLOCKED, a guard that only fires when that migration
 * is reached has already run two `down()` calls. The database is then in a state
 * that matches neither the old version nor the new one, and the operator has to
 * work out how to put it back.
 *
 * So the whole target set is computed up front, from the same repository the
 * Migrator itself consults, and every member is checked before the first change.
 *
 * COMPUTING THE TARGET SET — MIRRORED FROM THE INSTALLED SOURCE
 * -------------------------------------------------------------
 *   getMigrationsForRollback()  Migrator.php:292-303  (protected)
 *       step  > 0  → repository->getMigrations($steps)        :61
 *       batch > 0  → repository->getMigrationsByBatch($batch) :78
 *       otherwise  → repository->getLast()                    :92
 *   reset()/refresh()  Migrator::reset() → array_reverse(repository->getRan())
 *   fresh()/db:wipe    SQLiteBuilder::dropAllTables() → refreshDatabaseFile()
 *
 * `getMigrationsForRollback` is protected, so it cannot be called from here.
 * The repository methods it delegates to are public, and this class calls those
 * with the same arguments and the same ordering. That duplication is a real
 * maintenance risk and is covered by a test that compares this computation
 * against what the command actually does.
 *
 * THE SQLITE DETAIL THAT MATTERS
 * ------------------------------
 * `SQLiteBuilder::dropAllTables()` (SQLiteBuilder.php:97-118) does not drop
 * tables one by one. For a file-backed database it calls
 * `refreshDatabaseFile()`, which is `file_put_contents($path, '')` — it truncates
 * the database FILE to zero bytes. Every table, every row, and the `migrations`
 * ledger itself are gone in one call. There is nothing left to inspect
 * afterwards, so the check has to happen before, and the ledger has to be read
 * before.
 */
final class MigrationPreflight
{
    /** Commands that can change or destroy schema. */
    public const DESTRUCTIVE = [
        'migrate:rollback',
        'migrate:reset',
        'migrate:refresh',
        'migrate:fresh',
        'db:wipe',
    ];

    /**
     * Commands that destroy the entire database, ledger included.
     *
     * These need a GRANT OF THEIR OWN. A migration grant authorises one
     * migration; it must never be read as permission to delete every row the
     * product has accumulated. `db:wipe` on SQLite truncates the file
     * (SQLiteBuilder::refreshDatabaseFile → file_put_contents($path, '')) and
     * there is no undo short of a restore.
     */
    public const TOTAL = ['migrate:fresh', 'db:wipe'];

    /** The grant token these commands answer to. Deliberately not a migration name. */
    public const WIPE_TOKEN = 'database_wipe';

    /**
     * Test seam. Production always uses the real Migrator's repository.
     *
     * Without this, proving a policy decision needs a live database connection,
     * which turns a pure-logic assertion into an integration test and makes it
     * fail for the wrong reason when the container has no Migrator bound.
     */
    private static ?object $repositoryOverride = null;

    public static function setRepositoryOverrideForTesting(?object $repository): void
    {
        self::$repositoryOverride = $repository;
    }

    private static function repository(): object
    {
        return self::$repositoryOverride ?? app(Migrator::class)->getRepository();
    }

    /**
     * Entry point, wired to CommandStarting in AppServiceProvider.
     */
    public static function handle(CommandStarting $event): void
    {
        if (! in_array($event->command, self::DESTRUCTIVE, true)) {
            return;
        }

        self::assertSafe($event->command, $event->input);
    }

    /**
     * The whole check. Throws before anything is changed.
     */
    public static function assertSafe(string $command, $input): void
    {
        /*
         * FIRST: IS THE POLICY ITSELF TRUSTWORTHY?
         *
         * A target set computed from a policy that disagrees with the disk is
         * not a safety property — it is a guess. So the manifest check runs
         * before anything is read, counted or decided. On an inconsistent tree
         * every migration command stops, including `migrate` for an unrelated
         * file, because "which migrations exist" is exactly what cannot be
         * answered at that moment.
         *
         * `db:wipe` included: it does not depend on the policy for its own
         * decision (it answers to WIPE_TOKEN), but a tree where the policy is
         * wrong is not a tree to run a destructive command in.
         */
        MigrationPolicy::assertIntegrity();

        /*
         * Total-destruction commands are checked FIRST and independently.
         *
         * Checking only the migrations the ledger happens to name was wrong: on
         * a database where the blocked migration had not run, `db:wipe` sailed
         * through and destroyed every table anyway. The danger these commands
         * carry does not depend on which migrations are recorded — it is the
         * whole database.
         */
        if (in_array($command, self::TOTAL, true)) {
            if (! MigrationGate::peek(self::WIPE_TOKEN, 'down')) {
                throw new BlockedMigrationException(
                    "{$command} is disabled by default: it destroys every table and every row, "
                    . 'including the migrations ledger, and there is no undo short of a restore. '
                    . 'If this is genuinely intended, grant it explicitly with '
                    . '--allow-migration=' . self::WIPE_TOKEN . ':down --allow-nonce=<hex>. '
                    . 'A migration grant does not cover this.'
                );
            }

            MigrationGate::consume(self::WIPE_TOKEN, 'down');

            MigrationAudit::record('grant_consumed', self::WIPE_TOKEN, 'down', null, self::WIPE_TOKEN, [
                'command' => $command,
            ]);

            /*
             * AND THAT IS THE WHOLE CHECK FOR THESE TWO COMMANDS.
             *
             * `migrate:fresh` and `db:wipe` remove every table regardless of
             * which migrations are recorded. Asking per-migration policy about
             * them is therefore incoherent in BOTH directions:
             *
             *   - if a blocked migration is in the ledger and no grant was
             *     given, the wipe is refused with a message about that one
             *     migration, even though the wipe would delete eight unrelated
             *     tables that the owner never restricted;
             *
             *   - if a grant WAS given for the wipe, the same per-migration
             *     check then refuses anyway, making the wipe token unusable and
             *     the authorised path impossible to exercise.
             *
             * The second case was live: an authorised `db:wipe` was refused by
             * the blocked-migration check, so the guard had no way to be shown
             * working in the open direction. That is why this returns here.
             *
             * What still protects the operation: the manifest integrity check
             * above, a grant of its own (never a migration grant), a one-shot
             * nonce, a mandatory audit line, and the migration lock taken by the
             * command wrapper. Nothing here is "unrestricted"; it is authorised
             * by a different token, deliberately.
             */
            return;
        }

        $targets = self::targets($command, $input);

        if ($targets === []) {
            return;   /* nothing to do — the command will report that itself */
        }

        foreach ($targets as $migration) {
            $state = MigrationPolicy::for($migration);

            if ($state === MigrationPolicy::UNKNOWN) {
                throw new BlockedMigrationException(
                    "{$command} aborted before any change: '{$migration}' is recorded as "
                    . "having run but has no policy entry. An undeclared migration is not "
                    . 'authorised by default.'
                );
            }

            if ($state === MigrationPolicy::BLOCKED) {
                throw new BlockedMigrationException(
                    "{$command} aborted before any change: '{$migration}' is blocked by "
                    . 'owner decision ' . (MigrationPolicy::decisionFor($migration) ?? '(unrecorded)')
                    . ' and no grant was supplied for the down direction.'
                );
            }
        }
    }

    /**
     * The exact set of migrations this command would act on, in the order it
     * would act on them.
     *
     * @return list<string>
     */
    public static function targets(string $command, $input): array
    {
        /* Total-destruction commands act on everything that exists. */
        if (in_array($command, self::TOTAL, true)) {
            return self::allRan();
        }

        $repo = self::repository();

        if (! $repo->repositoryExists()) {
            return [];
        }

        return match ($command) {
            'migrate:rollback' => self::rollbackTargets($repo, $input),
            'migrate:reset', 'migrate:refresh' => array_reverse($repo->getRan()),
            default => [],
        };
    }

    /**
     * Mirror of Migrator::getMigrationsForRollback() using the public
     * repository API. Order matters: the last entry is the one Laravel undoes
     * first, and a partial failure must never happen at all.
     *
     * @return list<string>
     */
    private static function rollbackTargets($repo, $input): array
    {
        $step  = self::option((int) self::rawOption($input, 'step'));
        $batch = self::option((int) self::rawOption($input, 'batch'));

        $rows = match (true) {
            $step  > 0 => $repo->getMigrations($step),
            $batch > 0 => $repo->getMigrationsByBatch($batch),
            default    => $repo->getLast(),
        };

        $names = [];

        foreach ($rows as $row) {
            $names[] = is_object($row) ? (string) $row->migration : (string) ($row['migration'] ?? '');
        }

        return array_values(array_filter($names, static fn (string $n): bool => $n !== ''));
    }

    private static function option(int $value): int
    {
        return $value > 0 ? $value : 0;
    }

    /**
     * `$input` may be a Symfony InputInterface or an array, depending on how
     * the command was started (`artisan migrate:rollback` vs
     * `Artisan::call('migrate:rollback', ['--step' => 1])`). Both are accepted.
     */
    private static function rawOption($input, string $name): mixed
    {
        if (is_array($input)) {
            return $input['--' . $name] ?? $input[$name] ?? null;
        }

        if (method_exists($input, 'getOption')) {
            try {
                return $input->getOption($name);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /** Everything the ledger says has run. */
    private static function allRan(): array
    {
        $repo = self::repository();

        if (! $repo->repositoryExists()) {
            return [];
        }

        return array_values($repo->getRan());
    }
}

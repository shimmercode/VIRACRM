<?php

declare(strict_types=1);

namespace App\Support\Migrations;

use Illuminate\Database\Migrations\Migrator;

/**
 * THE GUARD SITS ON THE MIGRATOR, WHICH EVERY MIGRATION COMMAND GOES THROUGH.
 *
 * WHY NOT ON EVENTS — TWO ATTEMPTS, BOTH DEFEATED WITHOUT AN ERROR
 * ----------------------------------------------------------------
 * 1. Laravel's CommandStarting event is bridged from Symfony's COMMAND event
 *    by `Kernel::rerouteSymfonyCommandEvents()`, and that bridge is only
 *    installed when `! $this->app->runningUnitTests()` (Kernel.php:145). Under
 *    PHPUnit it is never installed, so the preflight never ran — in the one
 *    environment where it was being tested.
 *
 * 2. Registering on the Artisan application's dispatcher failed for the same
 *    reason: `Kernel::getArtisan()` only calls `setDispatcher()` when
 *    `$this->symfonyDispatcher` is non-null, and it is null in the same code
 *    path, so Artisan builds a dispatcher the listener is not attached to.
 *
 * WHY NOT BY REBINDING THE COMMAND CLASSES
 * ----------------------------------------
 * Rebinding `RollbackCommand::class` and friends looked workable, but this
 * provider registers before `MigrationServiceProvider`, so the framework's own
 * binding overwrote it — verified by reading the binding's defining file. The
 * ordering is not something this application controls, and code whose
 * correctness depends on provider order is the same class of fragility as
 * code that depends on an optional event bridge.
 *
 * WHAT THIS CLASS ADDS BEYOND THE PREFLIGHT
 * -----------------------------------------
 * The preflight answers "may this set of migrations be touched?". This class
 * also answers "is anyone else touching it right now?" and "will there be a
 * durable record of what happened?" — for EVERY migration, not only the one
 * that happens to extend ViraMigration.
 *
 * That distinction matters: 18 of the 19 migrations in this repository extend
 * the framework's `Migration` directly. `ViraMigration` covers exactly one
 * (`customer_phones`, the blocked one), so a design that relied on it would
 * give **no** concurrency protection and **no** audit trail to the other 18 —
 * including `work_item_reminders`, which is active production functionality.
 *
 * The lock is taken for the duration of `run()`, `rollback()` and `reset()`,
 * released in a finally. The audit records one line per command rather than one
 * per migration, so the trail is complete without pretending to be a per-file
 * journal for files whose classes know nothing about this subsystem.
 */
final class GuardedMigrator extends Migrator
{
    /**
     * Wrap a call in the migration lock and write the audit lines.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function guarded(string $command, string $direction, callable $operation)
    {
        /*
         * THE LOCK IS TAKEN BEFORE ANY TARGET IS COMPUTED.
         *
         * Computing targets reads the migrations table; doing it outside the
         * lock means two processes could both read the same "nothing has run"
         * state and both decide to proceed. `acquire()` is non-blocking and
         * throws, which is the fail-closed direction: a second migration is
         * refused rather than queued, because a queued migration would apply
         * stale decisions made before the first one finished.
         */
        MigrationLock::acquire($command);

        try {
            /*
             * The audit line is mandatory. If it cannot be written the migration
             * does not run — an operation that changes the schema without a
             * durable record of having been authorised is exactly what C-4
             * forbids. `record()` throws on any write failure.
             */
            MigrationAudit::record(
                'command_started',
                $command,
                $direction,
                MigrationGate::nonce(),
                null,
                [
                    'database' => (string) $this->resolver->getDefaultConnection(),
                ],
            );

            try {
                $result = $operation();
            } catch (\Throwable $e) {
                /*
                 * Record the failure, then rethrow. The original exception is
                 * what matters; if the audit write fails too, that failure is
                 * more important than the schema error (it means the trail is
                 * broken), so it replaces the original — and it is itself a
                 * BlockedMigrationException, so the command still stops.
                 */
                try {
                    MigrationAudit::record(
                        'command_failed',
                        $command,
                        $direction,
                        MigrationGate::nonce(),
                        null,
                        ['error' => $e::class . ': ' . $e->getMessage()],
                    );
                } catch (\Throwable $auditFailure) {
                    throw new BlockedMigrationException(
                        "the command failed ({$e->getMessage()}) AND the failure could not be "
                        . "recorded ({$auditFailure->getMessage()}). Both matter: the trail is "
                        . 'broken, so nothing further may run.',
                        0,
                        $e,
                    );
                }

                throw $e;
            }

            MigrationAudit::record(
                'command_succeeded',
                $command,
                $direction,
                MigrationGate::nonce(),
                null,
            );

            return $result;
        } finally {
            MigrationLock::release();
        }
    }

    public function run($paths = [], array $options = [])
    {
        MigrationPreflight::assertSafe('migrate', $options);

        return $this->guarded('migrate', 'up', fn () => parent::run($paths, $options));
    }

    public function rollback($paths = [], array $options = [])
    {
        MigrationPreflight::assertSafe('migrate:rollback', $options);

        return $this->guarded('migrate:rollback', 'down', fn () => parent::rollback($paths, $options));
    }

    public function reset($paths = [], $pretend = false)
    {
        MigrationPreflight::assertSafe('migrate:reset', ['pretend' => $pretend]);

        return $this->guarded('migrate:reset', 'down', fn () => parent::reset($paths, $pretend));
    }

    /**
     * `--pretend` DOES NOT REACH `run()`'s GUARD IN EVERY CASE.
     *
     * `Migrator::runUp()` returns early when `pretend` is set (Migrator.php:239)
     * before `shouldRun()` is consulted, and `pretendToRun()` then calls
     * `getQueries()` → `runMethod()` → `$migration->up()`. For `customer_phones`
     * that is still caught, because its `up()` is final and asserts. The other
     * 18 migrations extend the framework class, so a pretend run would print DDL
     * with no check at all.
     *
     * A pretend run executes no SQL, so it cannot damage a database. It is still
     * refused, for a reason that is about truth rather than safety: a successful
     * `--pretend` on a blocked migration tells the operator "this would work",
     * and it would not. The refusal names the decision, so the operator learns
     * what the real run will do.
     *
     * NOTE THE SIGNATURE: `pretendToRun($migration, $method)` takes ONE migration,
     * not a list. An earlier version of this override assumed a collection and
     * iterated it, which would have thrown on the first `->getMigrationName ?? ''`
     * — a guard that crashes instead of refusing is still a guard, but a
     * confusing one.
     */
    protected function pretendToRun($migration, $method)
    {
        $name = get_class($migration);

        $reflection = new \ReflectionClass($migration);

        if ($reflection->isAnonymous()) {
            $name = $this->getMigrationName($reflection->getFileName());
        }

        $policy = MigrationPolicy::for($name);
        $direction = $method === 'down' ? 'down' : 'up';

        if ($policy === MigrationPolicy::BLOCKED && ! MigrationGate::peek($name, $direction)) {
            throw new BlockedMigrationException(
                "refusing to pretend-run '{$name}' ({$direction}): it is blocked by owner "
                . 'decision ' . (MigrationPolicy::decisionFor($name) ?? '(unrecorded)')
                . '. --pretend executes no SQL, but a pretend run that succeeds claims the '
                . 'real run would succeed, and it would not.'
            );
        }

        return parent::pretendToRun($migration, $method);
    }
}

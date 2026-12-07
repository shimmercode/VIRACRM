<?php

declare(strict_types=1);

namespace App\Support\Migrations;

use Illuminate\Database\Migrations\Migration;

/**
 * THE ONLY GATE EVERY MIGRATION PATH IS FORCED THROUGH.
 *
 * `Migrator::runUp()` (Migrator.php:230-257) offers `shouldRun()`, and a guard
 * placed only there would be enough for `artisan migrate`. It is not enough for
 * this repository, for three reasons taken from the installed source:
 *
 *   1. `--pretend` returns from `runUp()` at line 239 BEFORE `shouldRun()` is
 *      consulted. `pretendToRun()` then calls `getQueries()`, which calls
 *      `runMethod()`, which calls `$migration->up()` (Migrator.php:492-495).
 *      Anything placed in `shouldRun()` alone is bypassed here — but anything
 *      placed at the top of `up()` is not, because `up()` is what runs.
 *
 *   2. `runDown()` (Migrator.php:401-420) never calls `shouldRun()` at all.
 *      It calls `runMigration($instance, 'down')` directly.
 *
 *   3. `tools/migrate.php` does not use the Migrator. It requires the file and
 *      calls `$migration->up()` itself (tools/migrate.php:194), so no Laravel
 *      hook exists to guard it. Only code inside `up()` can stop it.
 *
 * So the guard lives at the top of both methods, and both are `final` so a
 * subclass cannot override the guard away without deleting it visibly.
 *
 *        ┌─ shouldRun() ──────────────── artisan migrate reports Skipped
 *   up() ┼─ assertMayRun('up')  ◄──────── pretend, direct up(), tools/migrate.php
 *        └─ upGuarded()   ◄──────────── the actual DDL
 *
 *   down() ─ assertMayRun('down') ─ downGuarded()
 */
abstract class ViraMigration extends Migration
{
    /**
     * Short token this migration is granted by, e.g. 'customer_phones'.
     * Must match the token used in `--allow-migration=<token>:<direction>`.
     */
    abstract public function gateToken(): string;

    /** The DDL. Named so `up()` cannot be overridden by accident without a guard. */
    abstract protected function upGuarded(): void;

    /** The reverse DDL. */
    abstract protected function downGuarded(): void;

    /** Policy state for this migration, from the single source of truth. */
    public function policyState(): string
    {
        return MigrationPolicy::for($this->migrationName());
    }

    /** The name Laravel uses in the ledger, `migrate:status` and rollback targets. */
    public function migrationName(): string
    {
        return str_replace('.php', '', basename((new \ReflectionClass($this))->getFileName()));
    }

    /* ── the two guarded entry points ─────────────────────────────────── */

    final public function up(): void
    {
        $this->runGuarded('up');
    }

    final public function down(): void
    {
        $this->runGuarded('down');
    }

    /**
     * Secondary signal for `artisan migrate` only.
     *
     * Returning false here yields a "Skipped" line and no ledger row, which is
     * the right outcome for a BLOCKED migration the operator did not authorise.
     * It is NOT the primary guard: see the class docblock for the paths that
     * never reach this method.
     */
    public function shouldRun(): bool
    {
        return match ($this->policyState()) {
            MigrationPolicy::UNKNOWN      => true,   /* up() will throw — let it */
            MigrationPolicy::UNRESTRICTED,
            MigrationPolicy::AUTHORIZED   => true,
            default                       => MigrationGate::peek($this->gateToken(), 'up'),
        };
    }

    /* ── the guard ────────────────────────────────────────────────────── */

    private function runGuarded(string $direction): void
    {
        $name  = $this->migrationName();
        $state = MigrationPolicy::for($name);

        if ($state === MigrationPolicy::UNKNOWN) {
            throw new BlockedMigrationException(
                "migration '{$name}' has no entry in " . MigrationPolicy::class . '. '
                . 'An undeclared migration is not authorised by default — add it to the '
                . 'policy in the same commit that adds the file.'
            );
        }

        if ($state === MigrationPolicy::UNRESTRICTED || $state === MigrationPolicy::AUTHORIZED) {
            MigrationAudit::record('migration_started', $name, $direction);

            try {
                $this->dispatchGuarded($direction);
                MigrationAudit::record('migration_succeeded', $name, $direction);
            } catch (\Throwable $e) {
                MigrationAudit::record('migration_failed', $name, $direction, null, null, [
                    'error' => $e->getMessage(),
                    'class' => $e::class,
                ]);

                throw $e;
            }

            return;
        }

        /* BLOCKED from here down. */
        $token = $this->gateToken();

        MigrationLock::acquire($name);

        try {
            MigrationGate::consume($token, $direction);

            MigrationAudit::record(
                'grant_consumed',
                $name,
                $direction,
                MigrationGate::consumed()[$token . ':' . $direction] ?? null,
                $token
            );

            MigrationAudit::record('migration_started', $name, $direction, null, $token, [
                'decision' => MigrationPolicy::decisionFor($name),
            ]);

            try {
                $this->dispatchGuarded($direction);
                MigrationAudit::record('migration_succeeded', $name, $direction, null, $token);
            } catch (\Throwable $e) {
                /* The schema may now be part-way through. Recorded, not assumed. */
                MigrationAudit::record('migration_failed', $name, $direction, null, $token, [
                    'error' => $e->getMessage(),
                    'class' => $e::class,
                ]);

                throw $e;
            }
        } finally {
            MigrationLock::release();
        }
    }

    /** Dispatch to the abstract DDL method without exposing it publicly. */
    private function dispatchGuarded(string $direction): void
    {
        if ($direction === 'up') {
            $this->upGuarded();

            return;
        }

        $this->downGuarded();
    }
}

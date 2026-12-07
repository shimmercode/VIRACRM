<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * Thrown when a migration is stopped by policy.
 *
 * Deliberately NOT a subclass of anything Laravel catches and turns into a
 * skipped step: the whole point is that the command stops. `Migrator::runUp`
 * (Migrator.php:243) would turn a `shouldRun(): false` into a quiet "Skipped"
 * line, which is why the guard throws from inside `up()` instead of relying on
 * that hook alone.
 *
 * NOT FINAL: LedgerIntegrityError extends it, so `catch (BlockedMigrationException)`
 * continues to catch every refusal — including "the ledger cannot be trusted" —
 * and callers that predate the distinction keep working. The distinction still
 * exists for diagnostics and for the tests that assert the right failure mode.
 */
class BlockedMigrationException extends \RuntimeException
{
}

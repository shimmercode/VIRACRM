<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * The grant ledger cannot be trusted. Fail closed: no schema change proceeds.
 *
 * A subclass of BlockedMigrationException so every existing `catch` still stops
 * the operation, but a separate class so a test can prove the refusal came from
 * integrity verification rather than from policy. The difference matters: a
 * policy refusal means "you are not allowed", an integrity error means "nobody
 * can tell what has already happened", and the second is worse.
 */
final class LedgerIntegrityError extends BlockedMigrationException
{
}

<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * THE POLICY FOR EVERY MIGRATION IN THIS REPOSITORY.
 *
 * WHY THIS EXISTS
 * ---------------
 * Owner decision C-4 approves the `customer_phones` DESIGN and forbids its
 * migration from running without a separate, recorded authorization. That rule
 * used to live in three separate hand-maintained lists:
 *
 *   - tools/migrate.php            → C4_GATED_MIGRATIONS (by class/file token)
 *   - tools/checks/make-test-db.php → $forbidden (by file name)
 *   - tools/checks/query-performance.php → $forbidden (by file name)
 *   - tools/checks/lib/flow-harness.mjs → absence from PENDING_MIGRATIONS
 *
 * Four lists, four chances to drift. On 2026-12-04 they did: a `preview-migrate`
 * run applied `create_customer_phones_table` to the real database because that
 * tool had none of the four.
 *
 * This class is the single source of truth. Every runtime guard reads it, and
 * tests refuse to pass unless it matches the files on disk exactly.
 *
 * THE FOUR STATES — AND WHY UNKNOWN IS LAST
 * -----------------------------------------
 *   UNRESTRICTED  explicitly declared safe; no grant needed
 *   BLOCKED       an owner decision forbids it without a grant
 *   AUTHORIZED    a recorded owner decision permits it
 *   UNKNOWN       not declared at all
 *
 * UNKNOWN is NOT unrestricted. A migration file that lands without a line here
 * stops the operation at runtime — it cannot rely on CI alone, because CI does
 * not run on the owner's server.
 *
 * The alternative — defaulting to unrestricted — was rejected: it would mean
 * every future migration is authorised by the act of being written, which is
 * precisely the failure mode C-4 exists to prevent.
 */
final class MigrationPolicy
{
    public const UNRESTRICTED = 'unrestricted';
    public const BLOCKED      = 'blocked';
    public const AUTHORIZED   = 'authorized';
    public const UNKNOWN      = 'unknown';

    /**
     * Migration name (basename without .php) => state.
     *
     * `Migrator::getMigrationName()` (Migrator.php:605) derives the name this
     * way, so every Laravel surface — the ledger, `migrate:status`, the
     * rollback target list — uses the same string. Matching on anything else
     * (class name, file path) would work until the first anonymous-class
     * migration; all of these happen to be anonymous classes.
     *
     * WHEN ADDING A MIGRATION: add a line here in the same commit. The
     * integrity test fails otherwise, and so does every migration command.
     */
    private const DECLARED = [
        /* ── framework scaffolding ─────────────────────────────────────── */
        '0001_01_01_000001_create_cache_table'                          => self::UNRESTRICTED,
        '0001_01_01_000002_create_jobs_table'                           => self::UNRESTRICTED,

        /* ── the original schema, 2026_01_01 ───────────────────────────── */
        '2026_01_01_000100_create_users_and_access_tables'              => self::UNRESTRICTED,
        '2026_01_01_000200_create_customer_tables'                      => self::UNRESTRICTED,
        '2026_01_01_000300_create_contract_tables'                      => self::UNRESTRICTED,
        '2026_01_01_000400_create_project_tables'                       => self::UNRESTRICTED,
        '2026_01_01_000500_create_credential_and_file_tables'           => self::UNRESTRICTED,
        '2026_01_01_000600_create_personnel_and_payroll_tables'         => self::UNRESTRICTED,
        '2026_01_01_000700_create_notes_and_settings_tables'            => self::UNRESTRICTED,
        '2026_01_01_000800_add_work_item_and_note_indexes'              => self::UNRESTRICTED,
        '2026_01_01_000900_create_accounting_tables'                    => self::UNRESTRICTED,
        '2026_01_01_001000_create_invoice_tables'                       => self::UNRESTRICTED,
        '2026_01_01_001100_add_payroll_item_direction'                  => self::UNRESTRICTED,
        '2026_01_01_001200_add_organization_dimensions_to_employees'    => self::UNRESTRICTED,

        /* ── later additions ───────────────────────────────────────────── */
        '2026_02_01_000100_add_domain_check_constraints'                => self::UNRESTRICTED,
        '2026_02_02_000100_add_website_url_to_seo_project_details'      => self::UNRESTRICTED,
        '2026_03_01_000100_add_invoice_and_report_dates_to_seo_project_details' => self::UNRESTRICTED,

        /*
         * OWNER DECISION C-4 — design approved, migration forbidden.
         *
         * The feature is fully built: app/Models/Customer.php::extraPhonesAvailable()
         * probes the table and every caller degrades to the two contact columns
         * when it is absent. So a host that never runs this migration works.
         *
         * On 2026-12-04 it ran anyway, twice: once via
         * `tools/preview-migrate.php` (no guard at all) and once because that
         * tool has no C-4 awareness. The row is now in the ledger of the
         * development database. Fixing that is an owner decision, not a code
         * change — see docs/OPEN_DECISIONS.md.
         */
        '2026_04_01_000100_create_customer_phones_table'                => self::BLOCKED,

        /*
         * CR-05-25 reminders. C-4 does not cover this one. It is declared here
         * because "unrestricted" must be an explicit act, not a default — the
         * list is only a source of truth if it is exhaustive.
         */
        '2026_05_01_000100_create_work_item_reminders_table'            => self::UNRESTRICTED,

        /*
         * REQ-16 — the organisational file workspace.
         *
         * Seven new tables, all additive: no existing table is altered and no
         * existing row is touched, so a host that has not run this migration
         * keeps working exactly as it does today. The workspace is a new domain,
         * not a change to the attachment path that contract, invoice and payroll
         * files already use.
         */
        '2026_06_01_000100_create_file_workspace_tables'                => self::UNRESTRICTED,

        /*
         * REQ-04 — the one-default-template-per-type invariant.
         *
         * Additive and reversible: it creates two indexes on SQLite (or a
         * generated column and one index on MySQL) and changes no row. It refuses
         * to run at all if the data already violates the rule, naming the
         * offending types, so the worst outcome on a live host is "you must
         * choose which template is the default" rather than a half-applied
         * constraint. `down()` removes exactly what `up()` added.
         */
        '2026_07_01_000100_enforce_one_default_contract_template'       => self::UNRESTRICTED,

        /*
         * PHASE 2 — three missing foreign keys on relations that already exist in
         * the models. Additive and reversible; aborts without changing a row when
         * the data already contains orphans, and is a deliberate no-op on engines
         * that cannot ALTER TABLE ADD FOREIGN KEY (SQLite).
         */
        '2026_07_01_000200_add_missing_foreign_keys'                   => self::UNRESTRICTED,
    ];

    /**
     * The decision reference each BLOCKED/AUTHORIZED migration answers to.
     * Kept separate from DECLARED so the state can change without losing why.
     */
    /** Cached integrity result per directory — see integrityProblems(). */
    private static array $integrityCache = [];

    private const DECISIONS = [
        '2026_04_01_000100_create_customer_phones_table' => 'C-4',
    ];

    /* ── reads ─────────────────────────────────────────────────────────── */

    /** The state of one migration. An undeclared name is UNKNOWN, never open. */
    public static function for(string $migration): string
    {
        return self::DECLARED[$migration] ?? self::UNKNOWN;
    }

    public static function isDeclared(string $migration): bool
    {
        return isset(self::DECLARED[$migration]);
    }

    public static function stateFor(string $migration): string
    {
        return self::for($migration);
    }

    public static function decisionFor(string $migration): ?string
    {
        return self::DECISIONS[$migration] ?? null;
    }

    /** True when running this migration without a grant is a decision violation. */
    public static function isBlocked(string $migration): bool
    {
        return self::for($migration) === self::BLOCKED;
    }

    /** True when the migration may not run until a human decides (BLOCKED or UNKNOWN). */
    public static function requiresGrant(string $migration): bool
    {
        $state = self::for($migration);

        return $state === self::BLOCKED || $state === self::UNKNOWN;
    }

    /** True when this state stops an operation outright rather than needing a grant. */
    public static function stopsTheCommand(string $migration): bool
    {
        return self::for($migration) === self::UNKNOWN;
    }

    /* ── enumerations used by guards and tests ─────────────────────────── */

    /** @return array<string,string> every declared migration and its state */
    public static function declared(): array
    {
        return self::DECLARED;
    }

    /** @return list<string> */
    public static function declaredNames(): array
    {
        return array_keys(self::DECLARED);
    }

    /** @return list<string> */
    public static function namesInState(string $state): array
    {
        return array_keys(array_filter(
            self::DECLARED,
            static fn (string $s): bool => $s === $state
        ));
    }

    /** @return list<string> */
    public static function blockedNames(): array
    {
        return self::namesInState(self::BLOCKED);
    }

    /** @return list<string> */
    public static function authorizedNames(): array
    {
        return self::namesInState(self::AUTHORIZED);
    }

    /** @return list<string> every decision reference recorded */
    public static function decisions(): array
    {
        return self::DECISIONS;
    }

    public static function hasDecision(string $reference): bool
    {
        return in_array($reference, self::DECISIONS, true);
    }

    /**
     * Every migration in this repository's migrations directory.
     *
     * Sorted, because `Migrator::getMigrationFiles()` sorts by name
     * (Migrator.php:575) and the rollback target list depends on that order.
     *
     * @return list<string>
     */
    public static function onDisk(?string $directory = null): array
    {
        $dir = $directory ?? dirname(__DIR__, 3) . '/database/migrations';

        $files = glob($dir . '/*_*.php') ?: [];

        $names = array_map(
            static fn (string $path): string => str_replace('.php', '', basename($path)),
            $files
        );

        sort($names);

        return array_values($names);
    }

    /* ── integrity ─────────────────────────────────────────────────────── */

    /**
     * EVERY MIGRATION ON DISK MUST HAVE EXACTLY ONE DECLARATION, AND EVERY
     * DECLARATION MUST HAVE A FILE. CHECKED AT RUNTIME, NOT ONLY IN TESTS.
     *
     * WHY AT RUNTIME
     * --------------
     * A test that runs in CI proves the tree was consistent when the test ran.
     * It does not prove anything about the machine that is `artisan migrate`-ing
     * at 03:00, which may have a half-merged branch, a partially applied deploy,
     * or a file someone copied in by hand. The guard's whole job is to refuse in
     * exactly those situations, so the check has to be where the command runs.
     *
     * THE FOUR FAILURES THIS CATCHES
     * ------------------------------
     *   a migration file with no declaration        → undeclared, refuse
     *   a declaration with no file                  → stale policy, refuse
     *   a migration name that appears twice on disk → ambiguous, refuse
     *                                                     (glob cannot produce
     *                                                     this, but a case-only
     *                                                     difference or a copied
     *                                                     file can)
     *   a state that is not one of the four         → refuse
     *
     * COST
     * ----
     * One glob plus a count. Measured in microseconds against a migration that
     * runs DDL; the check happens once per command because the result is cached
     * in a static keyed by directory.
     *
     * @return list<string> human-readable problems; empty means consistent
     */
    public static function integrityProblems(?string $directory = null): array
    {
        $key = $directory ?? '(default)';

        if (isset(self::$integrityCache[$key])) {
            return self::$integrityCache[$key];
        }

        $problems = [];
        $onDisk = self::onDisk($directory);

        $seen = [];

        foreach ($onDisk as $name) {
            if (isset($seen[$name])) {
                $problems[] = "migration '{$name}' appears more than once";
            }

            $seen[$name] = true;

            if (! self::isDeclared($name)) {
                $problems[] = "migration '{$name}' has no policy declaration";
            }
        }

        foreach (array_keys(self::DECLARED) as $declared) {
            if (! in_array($declared, $onDisk, true)) {
                $problems[] = "policy declares '{$declared}' but no such migration file exists";
            }
        }

        foreach (self::DECLARED as $name => $state) {
            if (! in_array($state, [self::UNRESTRICTED, self::BLOCKED, self::AUTHORIZED], true)) {
                $problems[] = "migration '{$name}' has an invalid state '{$state}'";
            }
        }

        return self::$integrityCache[$key] = $problems;
    }

    /**
     * Refuse the command when the policy and the disk disagree.
     *
     * Called from MigrationPreflight before anything else, so a migration
     * command on an inconsistent tree stops before it computes a target set —
     * because a target set built from an inconsistent policy is meaningless.
     */
    public static function assertIntegrity(?string $directory = null): void
    {
        $problems = self::integrityProblems($directory);

        if ($problems === []) {
            return;
        }

        throw new BlockedMigrationException(
            'the migration policy does not match the migrations on disk, so no command can be '
            . 'trusted to decide what is allowed: '
            . implode('; ', $problems)
            . '. Fix the policy in the same commit as the migration file.'
        );
    }

    /** Tests only: forget the cached integrity result. */
    public static function forgetIntegrityCache(): void
    {
        self::$integrityCache = [];
    }
}

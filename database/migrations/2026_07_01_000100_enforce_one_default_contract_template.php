<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * REQ-04 — make "one default contract template per contract type" a fact the
 * database enforces, instead of a rule the controller is trusted to remember.
 *
 * THE BUG THIS CLOSES
 * -------------------
 * `ContractTemplateController::store()` did this, in two autocommitted statements:
 *
 *     ContractTemplate::query()
 *         ->where('contract_type_id', $id)->update(['is_default' => false]);
 *     ContractTemplate::create([... 'is_default' => true ...]);
 *
 * Statement one runs in its own transaction and commits. If statement two never
 * happens — disk full on the audit insert, a deadlock retry that gives up, the
 * worker killed between them — the contract type is left with ZERO defaults. The
 * code comment above the update says two defaults would make "which body did it
 * use?" depend on row order; zero defaults is the same problem with a different
 * symptom, and nothing detected either state.
 *
 * Wrapping the pair in a transaction fixes the crash case. It does NOT fix the
 * concurrent case: two requests both read "no default yet" inside their own
 * transactions and both commit. Only the database can refuse the second row.
 *
 * WHY A PARTIAL INDEX AND NOT A PLAIN UNIQUE
 * ------------------------------------------
 * A plain `UNIQUE (contract_type_id)` would allow exactly one template per type —
 * which is wrong, a type holds a live template, a replacement and an archive. The
 * rule is conditional: at most one row *where is_default is true*. That is a
 * partial index. MySQL has no partial indexes, so the two engines get different
 * mechanisms for the same rule, and the difference is stated here rather than
 * discovered on the host.
 *
 *   SQLite   partial unique index on (contract_type_id) WHERE is_default = 1
 *            plus a second one on the NULL group, because in SQLite NULLs are
 *            distinct in a unique index and would otherwise never collide.
 *            `IS NULL` measures the null group directly and sidesteps that.
 *
 *   MySQL    no partial index. A generated column holds a constant-ish key when
 *            the row is a default and NULL otherwise; NULLs do not collide in a
 *            MySQL unique index, so the constraint applies to defaults only.
 *            STORED, so the index can be built on it.
 *
 * WHAT IS NOT COVERED, STATED PLAINLY
 * -----------------------------------
 * `is_default` is a boolean, not a "default version" pointer, and this migration
 * does not stop an administrator demoting every template. It stops two at once
 * and it stops the crash leaving zero — it does not invent a rule that "a type
 * must always have a default", because the app treats a missing default as
 * "resolve from the only active template" and making that impossible would change
 * behaviour the client relies on.
 *
 * SAFETY ON A LIVE DATABASE
 * -------------------------
 * Creating a unique index over data that already violates it fails. A host could
 * already hold two defaults from the very bug being fixed. So the offending rows
 * are found BEFORE the index is created and the migration aborts with them named.
 * An operator decides which one is the real default; the migration does not guess
 * and does not silently delete a contract template.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contract_templates')) {
            return;
        }

        $duplicates = DB::table('contract_templates')
            ->select('contract_type_id', DB::raw('COUNT(*) as c'))
            ->where('is_default', true)
            ->groupBy('contract_type_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $named = $duplicates->map(fn ($r) => $r->contract_type_id === null
                ? 'بدون نوع: ' . $r->c . ' قالب پیش‌فرض'
                : 'نوع ' . $r->contract_type_id . ': ' . $r->c . ' قالب پیش‌فرض')
                ->implode('؛ ');

            throw new RuntimeException(
                'contract_templates has more than one default per type, so the uniqueness '
                . 'constraint cannot be created: ' . $named
                . '. Choose the real default for each type (UPDATE contract_templates SET is_default = 0 WHERE ...) '
                . 'and run the migration again. No row was changed.'
            );
        }

        $driver = DB::connection()->getDriverName();

        match ($driver) {
            'sqlite' => $this->createSqliteIndexes(),
            'mysql', 'mariadb' => $this->createMysqlConstraints(),
            default => null, // pgsql gets a partial index too; handle it when it is a target
        };
    }

    /**
     * SQLite: two partial unique indexes.
     *
     * The second one is not redundant. A unique index treats NULLs as distinct in
     * SQLite, so `UNIQUE (contract_type_id) WHERE is_default = 1` would let any
     * number of type-less default templates coexist — the same hole one column
     * over. An index whose key is the constant 1 over the null group closes it.
     */
    private function createSqliteIndexes(): void
    {
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS contract_templates_one_default_per_type '
            . 'ON contract_templates (contract_type_id) WHERE is_default = 1 AND contract_type_id IS NOT NULL'
        );

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS contract_templates_one_default_untyped '
            . 'ON contract_templates ((1)) WHERE is_default = 1 AND contract_type_id IS NULL'
        );
    }

    /**
     * MySQL/MariaDB: a STORED generated column plus a unique index on it.
     *
     * When the row is a default the column holds the contract type (or 0 for the
     * untyped group, which is a real value and therefore collides correctly).
     * When it is not a default the column is NULL, and MySQL permits any number of
     * NULLs in a unique index. The rule ends up identical to the SQLite partial
     * index without needing a feature MySQL does not have.
     */
    private function createMysqlConstraints(): void
    {
        $has = DB::selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contract_templates'
               AND COLUMN_NAME = 'default_slot'"
        );

        if ((int) ($has->c ?? 0) === 0) {
            DB::statement(
                'ALTER TABLE contract_templates ADD COLUMN default_slot BIGINT UNSIGNED '
                . 'GENERATED ALWAYS AS (CASE WHEN is_default = 1 THEN COALESCE(contract_type_id, 0) ELSE NULL END) STORED'
            );
        }

        $indexed = DB::selectOne(
            "SELECT COUNT(*) AS c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contract_templates'
               AND INDEX_NAME = 'contract_templates_default_slot_unique'"
        );

        if ((int) ($indexed->c ?? 0) === 0) {
            DB::statement(
                'ALTER TABLE contract_templates ADD UNIQUE INDEX contract_templates_default_slot_unique (default_slot)'
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('contract_templates')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS contract_templates_one_default_per_type');
            DB::statement('DROP INDEX IF EXISTS contract_templates_one_default_untyped');

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $indexed = DB::selectOne(
                "SELECT COUNT(*) AS c FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contract_templates'
                   AND INDEX_NAME = 'contract_templates_default_slot_unique'"
            );

            if ((int) ($indexed->c ?? 0) > 0) {
                DB::statement('ALTER TABLE contract_templates DROP INDEX contract_templates_default_slot_unique');
            }

            $has = DB::selectOne(
                "SELECT COUNT(*) AS c FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contract_templates'
                   AND COLUMN_NAME = 'default_slot'"
            );

            if ((int) ($has->c ?? 0) > 0) {
                DB::statement('ALTER TABLE contract_templates DROP COLUMN default_slot');
            }
        }
    }
};

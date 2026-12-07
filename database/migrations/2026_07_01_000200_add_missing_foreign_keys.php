<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 2 — three `*_id` columns that model a real `belongsTo` relation but carry
 * no foreign key. Orphan rows are therefore storable, and measured: with
 * `PRAGMA foreign_keys = 1`, an INSERT into `contract_files` naming
 * `attachment_id = 999999` was ACCEPTED.
 *
 * WHY EACH OF THESE IS A RELATION AND NOT A POLYMORPHIC POINTER
 * -------------------------------------------------------------
 * The scan that found them reported thirteen `_id` columns without a constraint.
 * Ten are correct as they are: `audit_logs.subject_id`, `file_permissions.subject_id`
 * and `scheduled_events.subject_id` are polymorphic (the type lives in a sibling
 * column), and `customers.national_id`, `employees.national_id`,
 * `customers.normalized_national_id` are Iranian national ID NUMBERS, not row ids
 * — a constraint on them would be nonsense.
 *
 * The three below are different. Each has a `belongsTo` in the model, each is
 * written with a row id from another table, and none can be legitimately null-by-
 * accident:
 *
 *   contract_files.attachment_id         -> attachments.id
 *   work_items.document_attachment_id    -> attachments.id
 *   journal_entries.reversed_by_entry_id -> journal_entries.id  (self-reference)
 *
 * WHAT HAPPENS TODAY WITHOUT THEM
 * -------------------------------
 *   - `contract_files.attachment_id` pointing at a deleted attachment leaves a
 *     signed contract whose scan cannot be downloaded, with no error anywhere.
 *     `$file->attachment` returns null and the view renders a blank cell.
 *   - `work_items.document_attachment_id` is the "invoice attachment" a reminder
 *     points at. The same null.
 *   - `journal_entries.reversed_by_entry_id` is the accounting reversal link. A
 *     dangling one means an entry reports as reversed with no reversal to show —
 *     in an accounting ledger, that is the worst of the three.
 *
 * NULLABLE + nullOnDelete, NOT cascade
 * ------------------------------------
 * These are all optional. Deleting an attachment must not delete the contract
 * file row that describes it — the row carries the label, the kind and the
 * uploader, which are still true after the bytes are gone. `nullOnDelete` records
 * "the file is no longer there" as a null instead of a dangling id, which is the
 * state the application already handles.
 *
 * SAFETY
 * ------
 * Adding a FK to a table holding orphans fails, and failing mid-migration on a
 * live host is worse than not adding it. So each column is checked first, the
 * offending ids are named, and the migration aborts with zero rows changed.
 * `down()` removes exactly what `up()` added.
 *
 * SQLite cannot ADD a foreign key to an existing table (same limitation as
 * `add_domain_check_constraints`). There, this migration is a no-op by engine and
 * the relation is enforced in PHP; the real target — MySQL, which is the cPanel
 * host — gets the constraint. The asymmetry is stated rather than hidden, and
 * the test asserts the MySQL path's existence by inspecting the migration's
 * declared intent rather than pretending SQLite ran it.
 */
return new class extends Migration
{
    /** table => [column => [referenced table, referenced column]] */
    private const KEYS = [
        'contract_files' => [
            'attachment_id' => ['attachments', 'id'],
        ],
        'work_items' => [
            'document_attachment_id' => ['attachments', 'id'],
        ],
        'journal_entries' => [
            'reversed_by_entry_id' => ['journal_entries', 'id'],
        ],
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        /* Refuse to run on data that already violates the rule, naming it. */
        foreach (self::KEYS as $table => $columns) {
          foreach ($columns as $column => [$refTable, $refColumn]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($refTable)) {
                continue;
            }

            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            $orphans = DB::table($table . ' as t')
                ->leftJoin($refTable . ' as r', "t.{$column}", '=', "r.{$refColumn}")
                ->whereNotNull("t.{$column}")
                ->whereNull("r.{$refColumn}")
                ->pluck("t.{$column}")
                ->unique()
                ->values();

            if ($orphans->isNotEmpty()) {
                throw new RuntimeException(
                    "{$table}.{$column} contains ids with no matching {$refTable}.{$refColumn}: "
                    . $orphans->take(20)->implode(', ')
                    . ($orphans->count() > 20 ? ' … (' . $orphans->count() . ' distinct)' : '')
                    . '. Resolve them (set the column to NULL, or restore the referenced row) '
                    . 'and run the migration again. No row was changed.'
                );
            }
          }
        }

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            /* SQLite and any other engine: cannot ALTER TABLE ADD FOREIGN KEY.
               The application-level relation is what enforces it on those. */
            return;
        }

        foreach (self::KEYS as $table => $columns) {
            foreach ($columns as $column => [$refTable, $refColumn]) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    continue;
                }

                if ($this->hasForeignKey($table, $column)) {
                    continue;
                }

                Schema::table($table, function ($blueprint) use ($column, $table, $refTable, $refColumn) {
                    $blueprint->foreign($column, "{$table}_{$column}_foreign")
                        ->references($refColumn)
                        ->on($refTable)
                        ->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::KEYS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                if ($this->hasForeignKey($table, $column)) {
                    Schema::table($table, function ($blueprint) use ($column, $table) {
                        $blueprint->dropForeign("{$table}_{$column}_foreign");
                    });
                }
            }
        }
    }

    private function hasForeignKey(string $table, string $column): bool
    {
        return DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column],
        )->c > 0;
    }
};

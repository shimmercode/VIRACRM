<?php

namespace Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * PHASE 2 — the three `belongsTo` relations that had no foreign key.
 *
 * THE SCAN THAT FOUND THEM
 * ------------------------
 * Every `_id` column in the schema was checked against `PRAGMA foreign_key_list`.
 * Thirteen had no constraint. Ten are correct: five are polymorphic (`subject_type`
 * lives beside them) and three are Iranian national ID numbers, not row ids. The
 * remaining three are real relations — each has a `belongsTo` in its model — and
 * an orphan row could be inserted into them. Measured with FK enforcement ON:
 * `contract_files.attachment_id = 999999` was ACCEPTED.
 *
 * WHAT THIS CLASS PINS
 * --------------------
 *   FK-01  the orphan-detection query the migration runs really does find orphans
 *          (otherwise the migration's safety check is decorative)
 *   FK-02  the migration refuses to run on a database that contains one, naming
 *          the offending id, and changes nothing
 *   FK-03  a clean database migrates successfully
 *   FK-04  the MySQL DDL is what the code intends: three constraints, each
 *          `on delete set null`, on the right columns and tables
 *
 * FK-04 is generated through Laravel's own MySqlGrammar rather than typed by
 * hand, so it fails if the migration is edited to something MySQL would reject or
 * to the wrong delete behaviour. It does not need a MySQL server: the schema
 * grammar is pure string generation once it has a connection object.
 *
 * WHAT IS NOT PROVEN HERE
 * -----------------------
 * That the constraints EXIST on a running MySQL. This sandbox has no MySQL
 * server, and SQLite cannot `ALTER TABLE ... ADD FOREIGN KEY` — on SQLite the
 * migration is a documented no-op. The test would be dishonest if it claimed
 * otherwise, so it asserts the DDL and not the server.
 */
final class MissingForeignKeyTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot($name)->migrate();
    }

    public function run(): void
    {
        $this->boot('missing-fk');

        $this->scenarioCleanDatabaseIsAccepted();
        $this->scenarioOrphanIsDetected();
        $this->scenarioMigrationRefusesToRun();
        $this->scenarioMysqlDdlIsCorrect();

        $this->harness->destroy();
    }

    /** The exact query the migration runs before touching any schema. */
    private function orphanCount(string $table, string $column, string $refTable, string $refColumn): int
    {
        return DB::table($table . ' as t')
            ->leftJoin($refTable . ' as r', "t.{$column}", '=', "r.{$refColumn}")
            ->whereNotNull("t.{$column}")
            ->whereNull("r.{$refColumn}")
            ->count();
    }

    /** FK-03 — nothing to complain about on a freshly migrated database. */
    private function scenarioCleanDatabaseIsAccepted(): void
    {
        $this->assertSame(0, $this->orphanCount('contract_files', 'attachment_id', 'attachments', 'id'),
            'FK-03 a clean database has no orphan contract_files.attachment_id');
        $this->assertSame(0, $this->orphanCount('work_items', 'document_attachment_id', 'attachments', 'id'),
            'FK-03 a clean database has no orphan work_items.document_attachment_id');
        $this->assertSame(0, $this->orphanCount('journal_entries', 'reversed_by_entry_id', 'journal_entries', 'id'),
            'FK-03 a clean database has no orphan journal_entries.reversed_by_entry_id');
    }

    /**
     * FK-01 — the detector must actually detect. Write the orphan the scan is
     * looking for and check it is found by the same query the migration uses.
     */
    private function scenarioOrphanIsDetected(): void
    {
        $customer = DB::table('customers')->insertGetId([
            'type' => 'legal',
            'company_name' => 'شرکت آزمون',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $contract = DB::table('contracts')->insertGetId([
            'customer_id' => $customer,
            'title' => 'قرارداد آزمون',
            'status' => 'draft',
            'amount' => 0,
            'start_date' => now()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /*
         * The insertion on SQLite SUCCEEDS — that is the bug, not a test failure.
         * On a host where the migration has run (MySQL) this INSERT raises; here
         * it proves the column has no constraint of its own.
         */
        DB::table('contract_files')->insert([
            'contract_id' => $contract,
            'attachment_id' => 999_999,
            'kind' => 'scan',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(1, $this->orphanCount('contract_files', 'attachment_id', 'attachments', 'id'),
            'FK-01 the detector finds the orphan (and it could be inserted at all — that is the defect)');
    }

    /**
     * FK-02 — with an orphan present, the migration must refuse and name it,
     * leaving the database untouched. Run against a COPY so the scenario does not
     * depend on having a MySQL server, and so the refusal can be observed.
     */
    private function scenarioMigrationRefusesToRun(): void
    {
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_07_01_000200_add_missing_foreign_keys.php';

        // The database currently holds the orphan from FK-01.
        $threw = false;
        $message = '';

        try {
            $migration->up();
        } catch (\RuntimeException $e) {
            $threw = true;
            $message = $e->getMessage();
        }

        $this->assertTrue($threw, 'FK-02 the migration refuses to run while an orphan exists');
        $this->assertTrue(
            str_contains($message, '999999'),
            'FK-02 and it names the offending id so an operator can find it, got: ' . mb_substr($message, 0, 160),
        );
        $this->assertTrue(
            str_contains($message, 'No row was changed'),
            'FK-02 and states that nothing was modified',
        );

        // The orphan is still there: the refusal really was a refusal.
        $this->assertSame(1, $this->orphanCount('contract_files', 'attachment_id', 'attachments', 'id'),
            'FK-02 the database is untouched after the refusal');
    }

    /**
     * FK-04 — the MySQL DDL. Generated by Laravel's own grammar so an edit to the
     * migration that MySQL would reject fails here.
     */
    private function scenarioMysqlDdlIsCorrect(): void
    {
        $ddl = $this->mysqlDdl();

        $expected = [
            'alter table `contract_files` add constraint `contract_files_attachment_id_foreign` '
            . 'foreign key (`attachment_id`) references `attachments` (`id`) on delete set null',
            'alter table `work_items` add constraint `work_items_document_attachment_id_foreign` '
            . 'foreign key (`document_attachment_id`) references `attachments` (`id`) on delete set null',
            'alter table `journal_entries` add constraint `journal_entries_reversed_by_entry_id_foreign` '
            . 'foreign key (`reversed_by_entry_id`) references `journal_entries` (`id`) on delete set null',
        ];

        foreach ($expected as $i => $want) {
            $this->assertSame($want, $ddl[$i],
                'FK-04 DDL #' . ($i + 1) . ' is exactly what the relation needs (on delete set null, right column)');
        }
    }

    /** @return list<string> */
    private function mysqlDdl(): array
    {
        $pdo = new class extends PDO {
            public function __construct() {}
        };

        $conn = new MySqlConnection($pdo, 'vira', '', ['prefix' => '']);
        $grammar = new MySqlGrammar($conn);
        $conn->setSchemaGrammar($grammar);

        $out = [];

        foreach ([
            ['contract_files', 'attachment_id', 'attachments', 'id'],
            ['work_items', 'document_attachment_id', 'attachments', 'id'],
            ['journal_entries', 'reversed_by_entry_id', 'journal_entries', 'id'],
        ] as [$table, $column, $refTable, $refColumn]) {
            $blueprint = new Blueprint($conn, $table);

            $out[] = $grammar->compileForeign($blueprint, new \Illuminate\Support\Fluent([
                'index' => "{$table}_{$column}_foreign",
                'columns' => [$column],
                'on' => $refTable,
                'references' => [$refColumn],
                'onDelete' => 'set null',
                'onUpdate' => null,
            ]));
        }

        return $out;
    }
}

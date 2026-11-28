<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * REQ-05.08 / REQ-05.15 / REQ-05.26 — the two dates §5-2 requires on the project.
 *
 * THE GAP THIS CLOSES
 * -------------------
 * §5-2, first clause:
 *   «هنگام تعریف یا ویرایش پروژه، مدیر بتواند تاریخ‌های برنامه‌ریزی‌شدهٔ
 *    صدور/ارسال فاکتور و تهیه/ارسال گزارش را ثبت کند.»
 *
 * Before this migration the ONLY way to produce a work item was to open
 * /work-items and create one by hand, per project, per month. The project form
 * had no date field at all. So a manager who defined a project had nowhere to
 * say "the invoice goes out on the 25th and the report on the 5th" — the two
 * facts the whole کارتابل exists to remind them about.
 *
 * WHY THE PROJECT ROW AND NOT A WORK ITEMS ROW
 * -------------------------------------------
 * The dates are a property of the retainer, not of one period's obligation.
 * They are the *seed* from which periods are generated; the generated item
 * carries its own due_date (see SeoWorkItemGenerator). Storing the seed here
 * means changing the schedule next year does not rewrite the history of what
 * was due last year.
 *
 * SEPARATE FROM `start_date` / `end_date`
 * --------------------------------------
 * The contract period is a range (start..end). These are recurring *day-of-
 * period* schedules inside that range. They answer different questions and are
 * deliberately not derived from each other: a retainer can start on 1405/01/15
 * while the first invoice is due 1405/01/25.
 *
 * BACKWARD COMPATIBILITY
 * ----------------------
 * Both columns are nullable with no default, so:
 *   - every existing `seo_project_details` row survives and reads back NULL;
 *   - NULL means "no schedule defined", which is a different statement from a
 *     date, and the generator skips such projects rather than inventing a date;
 *   - no row is rewritten by this migration.
 *
 * Both directions are guarded with hasTable/hasColumn so the migration is
 * idempotent: replaying it against a freshly copied flow database is a no-op
 * rather than a fatal.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seo_project_details')) {
            return;
        }

        if (! Schema::hasColumn('seo_project_details', 'invoice_due_date')) {
            Schema::table('seo_project_details', function (Blueprint $table): void {
                // A future date on which the next invoice is scheduled. NULL is
                // "not scheduled", never "today".
                $table->date('invoice_due_date')->nullable()->after('reminder_offset_days');
            });
        }

        if (! Schema::hasColumn('seo_project_details', 'report_due_date')) {
            Schema::table('seo_project_details', function (Blueprint $table): void {
                $table->date('report_due_date')->nullable()->after('invoice_due_date');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('seo_project_details')) {
            return;
        }

        // Guarded per column so a half-applied up can still be rolled back.
        foreach (['report_due_date', 'invoice_due_date'] as $column) {
            if (Schema::hasColumn('seo_project_details', $column)) {
                Schema::table('seo_project_details', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};

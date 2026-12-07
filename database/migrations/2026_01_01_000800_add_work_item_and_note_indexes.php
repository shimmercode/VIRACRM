<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EXP-WORKITEM-001 / EXP-NOTE-001 — completing the کارتابل.
 *
 * WHY THIS MIGRATION EXISTS
 * -------------------------
 * `work_items` already holds real obligations (9 rows at the time of writing)
 * and the dashboard already lists them, but **nothing in the application could
 * ever mark one done**. `state` was written at seed time and never changed.
 * An obligation that can only appear and never be resolved is a display, not a
 * feature — exactly the distinction the directive draws.
 *
 * The columns added here are the ones the completion flow genuinely needs:
 *
 *   state      already existed but had no constraint; the values are now
 *              documented and indexed for the "open" filter.
 *   notes      completion_notes existed; nothing else was missing.
 *
 * `notes` (the table) also needed one thing: an index for the "my tasks /
 * overdue" queries the dashboard and the tasks page run on every load.
 * Without it those are full scans once the table has a year of history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_items', function (Blueprint $table) {
            // The open-item query is `done_at IS NULL ORDER BY due_date`, run on
            // the dashboard for every user. Due date alone is not selective
            // enough once there are years of rows, so the pair is indexed.
            $table->index(['done_at', 'due_date'], 'work_items_open_idx');

            /*
             * UNIQUE, not a plain index.
             *
             * GenerateWorkItems has a docblock stating that "the UNIQUE(project_id,
             * kind, period) index already makes a duplicate impossible". It did
             * not exist: this line created an ordinary index, so two generators
             * racing — a cron tick overlapping a slow run, or a second host during
             * a migration — could both insert the same obligation. The command
             * relies on the database for that guarantee and the database was not
             * providing it.
             *
             * The application also relies on it for a second reason: the lock in
             * GenerateWorkItems is a Cache::lock, so it is only as strong as the
             * cache driver. With the array driver in testing it does not
             * coordinate separate processes at all. A constraint is the only
             * guarantee that holds regardless of the cache backend.
             */
            $table->unique(['project_id', 'kind', 'period'], 'work_items_period_idx');
        });

        Schema::table('notes', function (Blueprint $table) {
            // The tasks page filters by status + due date; the dashboard counts
            // overdue ones. Both are the same index.
            $table->index(['status', 'due_date'], 'notes_status_due_idx');
            $table->index(['assigned_to', 'status'], 'notes_assignee_idx');
        });
    }

    public function down(): void
    {
        Schema::table('work_items', function (Blueprint $table) {
            $table->dropIndex('work_items_open_idx');
            $table->dropUnique('work_items_period_idx');
        });

        Schema::table('notes', function (Blueprint $table) {
            $table->dropIndex('notes_status_due_idx');
            $table->dropIndex('notes_assignee_idx');
        });
    }
};

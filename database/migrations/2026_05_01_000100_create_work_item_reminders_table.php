<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CR-05-25 — the automatic reminder as an EVENT, not a visibility rule.
 *
 * THE GAP THIS CLOSES
 * -------------------
 * §5-2 says: «سیستم باید دو روز تقویمی پیش از تاریخ ثبت‌شده فاکتور، یک یادآوری
 * در کارتابل اصلی و داشبورد مدیر **ایجاد کند**» — create a reminder.
 *
 * What existed was a window: `WorkItem::isInReminderWindow()` decides whether a
 * row is inside D-2, and the dashboard groups open items into overdue / today /
 * reminder / scheduled. That is a filter over a list, evaluated fresh on every
 * page load. There was no event, nothing was created, and nothing recorded that a
 * reminder had happened.
 *
 * The distinction is not pedantry. Three things the client asks for are
 * impossible without a row:
 *
 *   «اگر تاریخ فاکتور یا گزارش تغییر کرد، زمان یادآوری نیز به‌صورت خودکار بر
 *    اساس تاریخ جدید محاسبه شود»
 *       — recompute on date change. A filter recomputes automatically, but there
 *         is nothing to say a reminder was superseded; the history of "this was
 *         reminded for the 15th and is now for the 20th" does not exist.
 *
 *   «یادآوری‌های انجام‌نشده باید تا زمان تعیین وضعیت ... باقی بمانند»
 *       — an unactioned reminder persists. A filter persists by accident, and
 *         cannot distinguish "reminded on D-2, nobody acted" from "never
 *         reminded".
 *
 *   An auditable reminder is one somebody can point at afterwards. A window
 *   leaves no trace on the day it opened.
 *
 * WHY A SEPARATE TABLE AND NOT A COLUMN ON work_items
 * ---------------------------------------------------
 * A work item has ONE due date but may legitimately produce SEVERAL reminders over
 * its life — the due date moves, and each move is a new reminder event with its own
 * fire date. A `reminded_at` column could hold only the most recent one, so the
 * history the client asks to be preserved would be overwritten by the correction.
 *
 * The table is also what makes deduplication provable rather than asserted: the
 * unique index on `dedupe_key` is the guarantee, not a query that hopes.
 *
 * THE KEY
 * -------
 * `dedupe_key` is derived from (work item, period, fire date, offset). Same due
 * date on the same day yields the same key and is refused by the index; a moved
 * due date yields a different fire date, so a new reminder is allowed while the
 * superseded one keeps its row and its reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_item_reminders', function (Blueprint $table) {
            $table->id();

            // Which obligation is being reminded. Cascade because a reminder has no
            // meaning without its work item, and an orphan would be a row nobody
            // can act on.
            $table->foreignId('work_item_id')->constrained('work_items')->cascadeOnDelete();

            // Denormalised on purpose: the dashboard counts reminders per project
            // and per kind without joining, and the value cannot drift because a
            // work item's project never changes (a different project is a
            // different obligation).
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();

            // 'invoice' | 'report', copied from the work item at creation so a
            // reminder can still be read correctly if the constants change later.
            $table->string('kind', 20);

            // The period this reminder is for, e.g. 1403-05. Copied for the same
            // reason.
            $table->string('period', 20)->nullable();

            // The due date the reminder was computed FROM. Stored because it is the
            // whole point of a reminder: "you were told on the 13th that the 15th
            // was coming". Recomputing it later from a changed due date would
            // rewrite history.
            $table->date('due_date');

            // The calendar day the reminder becomes due — D-2 by default. A DATE,
            // not a timestamp: the rule is in calendar days and a timestamp would
            // invite a timezone argument about when "the day" starts.
            $table->date('fire_date');

            // The offset used, so a future change to the rule does not
            // retroactively reinterpret old rows.
            $table->unsignedSmallInteger('offset_days')->default(2);

            /*
             * Lifecycle.
             *
             *   pending     created, waiting for its fire date
             *   active      fire date reached, awaiting action — this is what the
             *               manager sees as a reminder
             *   superseded  the due date moved; a newer reminder took over. Kept,
             *               NOT deleted, because «زمان یادآوری ... بر اساس تاریخ
             *               جدید محاسبه شود» implies the old computation is
             *               replaced, and replacing something means knowing what
             *               was replaced.
             *   resolved    the work item reached done
             *   cancelled   the work item was cancelled
             *
             * A reminder never deletes itself. The reason it stopped being
             * relevant is data.
             */
            $table->string('state', 20)->default('pending');

            /*
             * The deduplication guarantee.
             *
             * Unique, so a scheduler that runs twice — or a hundred times — cannot
             * produce a second row for the same (work item, period, fire date,
             * offset). The application checks first for a clean error message; this
             * index is what makes the guarantee true under concurrency.
             */
            $table->string('dedupe_key', 64)->unique();

            // When the reminder actually became active. Null while pending.
            // Set by the sweep, and the difference between this and fire_date is
            // how you can tell a sweep ran late.
            $table->timestamp('activated_at')->nullable();

            // When and why it stopped being active.
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 40)->nullable();

            $table->timestamps();

            // The sweep query: "which pending reminders have reached their fire
            // date". Without this it is a full scan every run.
            $table->index(['state', 'fire_date']);

            // The dashboard query: "active reminders for these projects".
            $table->index(['work_item_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_item_reminders');
    }
};

<?php

namespace App\Services\Reminders;

use App\Models\AuditLog;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Security\AuditRecorder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * CR-05-25 — creates, supersedes and closes reminders as rows.
 *
 * THE THREE ENTRY POINTS
 * ----------------------
 *   ensureFor()       called whenever a work item is created or edited. Creates
 *                     the pending reminder for its due date, or supersedes the old
 *                     one and creates the new when the date moved.
 *   activateDue()     called by the scheduler. Turns pending reminders whose fire
 *                     date has arrived into active ones.
 *   closeFor()        called when a work item is completed or cancelled.
 *
 * WHY ensureFor() IS CALLED ON WRITE AND NOT ONLY BY THE SCHEDULER
 * ----------------------------------------------------------------
 * «اگر تاریخ فاکتور یا گزارش تغییر کرد، زمان یادآوری نیز به‌صورت خودکار بر اساس
 * تاریخ جدید محاسبه شود» — the reminder must follow the change. If pre-computation
 * waited for a nightly sweep, the window between an edit at 09:00 and the sweep at
 * 02:00 would hold a reminder pointing at a date that no longer exists. Computing on
 * write makes the row correct the moment the edit commits.
 *
 * The scheduler is still needed, because a reminder must become ACTIVE on its fire
 * date and no user action happens that day. The two paths do different jobs:
 * write-time keeps the set of pending reminders correct, the sweep promotes them.
 *
 * IDEMPOTENCY IS ENFORCED BY THE DATABASE, NOT BY THIS CODE
 * ---------------------------------------------------------
 * The guard is the unique index on `dedupe_key`. The code checks first only to
 * produce a clean no-op instead of an exception; the correctness of "no duplicate
 * reminder" is the index, because two concurrent requests both passing an
 * application-level check is exactly how duplicates get created.
 */
final class ReminderService
{
    /** Audit events this service emits. Named so callers and tests cannot typo them. */
    public const EVENT_REMINDER_CREATED = 'reminder_created';
    public const EVENT_REMINDER_SUPERSEDED = 'reminder_superseded';
    public const EVENT_REMINDER_ACTIVATED = 'reminder_activated';
    public const EVENT_REMINDER_CLOSED = 'reminder_closed';

    public function __construct(
        private readonly ReminderSchedule $schedule = new ReminderSchedule,
    ) {
    }

    /**
     * Make the reminder set for one work item match its current due date.
     *
     * Returns the reminder that is now authoritative (pending or active), or null
     * when the item is in a state that needs no reminder (done/cancelled) or has no
     * due date.
     *
     * Idempotent: calling it twice with unchanged data creates nothing the second
     * time and writes no audit row.
     */
    public function ensureFor(WorkItem $item, ?CarbonInterface $today = null): ?WorkItemReminder
    {
        $today = $today === null
            ? CarbonImmutable::now()
            : CarbonImmutable::parse($today);

        /*
         * A done or cancelled obligation needs no reminder, and an existing open
         * one must not survive it. This is the «وضعیت Done و Cancelled دست‌نخورده
         * بماند» requirement: completing an item closes its reminders rather than
         * leaving a stale one to fire later.
         */
        if ($item->done_at !== null || $item->state === 'cancelled') {
            $reason = $item->state === 'cancelled'
                ? WorkItemReminder::CANCELLED
                : WorkItemReminder::RESOLVED;

            $this->closeOpenFor($item, $reason);

            return null;
        }

        if ($item->due_date === null) {
            return null;
        }

        $dueDate = CarbonImmutable::parse($item->due_date)->startOfDay();

        /*
         * One reminder per offset. The default schedule has a single offset of 2,
         * so in practice this is one iteration; the loop exists because
         * ReminderSchedule legitimately supports several and a caller that
         * configures [7, 2] should get two reminders rather than a silent surprise.
         */
        $authoritative = null;

        foreach ($this->schedule->offsets() as $offset) {
            $fireDate = $dueDate->subDays($offset);
            $key = $this->schedule->idempotencyKey(
                $item->kind,
                $item->getKey(),
                (string) $item->period,
                $dueDate,
                $offset,
            );

            $existing = WorkItemReminder::query()->where('dedupe_key', $key)->first();

            if ($existing !== null) {
                // Already recorded for this exact (item, period, due date, offset).
                // Nothing to do — but if it had been closed because a previous date
                // moved it back here, reopening is wrong: the customer's history
                // says it was superseded once. A new row cannot be created for the
                // same key either, so the honest answer is to leave it closed and
                // report the current authoritative reminder below.
                if ($existing->isOpen()) {
                    $authoritative ??= $existing;
                }

                continue;
            }

            /*
             * The due date moved, or this is the first reminder. Either way, close
             * any OPEN reminder for this work item whose fire date no longer
             * matches the current schedule — it points at a date the manager no
             * longer needs to act on.
             *
             * Superseded, not deleted: «تغییر موعد باعث به‌روزرسانی یادآوری Pending
             * شود» is an update to the pending set, and knowing what it was updated
             * FROM is the difference between an audit trail and a guess.
             */
            $this->supersedeStaleFor($item, $fireDate);

            try {
                $reminder = DB::transaction(function () use ($item, $dueDate, $fireDate, $offset, $key, $today) {
                    $reminder = WorkItemReminder::create([
                        'work_item_id' => $item->getKey(),
                        'project_id' => $item->project_id,
                        'kind' => $item->kind,
                        'period' => $item->period,
                        'due_date' => $dueDate->toDateString(),
                        'fire_date' => $fireDate->toDateString(),
                        'offset_days' => $offset,
                        'state' => WorkItemReminder::PENDING,
                        'dedupe_key' => $key,
                        // A reminder created on or after its fire date is already
                        // due — created late, but active, rather than invisible
                        // until the next sweep.
                        'activated_at' => $fireDate->lte($today->startOfDay()) ? now() : null,
                    ]);

                    if ($fireDate->lte($today->startOfDay())) {
                        $reminder->state = WorkItemReminder::ACTIVE;
                        $reminder->save();
                    }

                    return $reminder;
                });
            } catch (UniqueConstraintViolationException) {
                /*
                 * Another request won the race and created the same key between the
                 * check above and this insert. That is a correct outcome, not an
                 * error: fetch the winner and continue.
                 */
                $reminder = WorkItemReminder::query()->where('dedupe_key', $key)->firstOrFail();
            }

            AuditRecorder::record(
                self::EVENT_REMINDER_CREATED,
                $reminder,
                sprintf(
                    'یادآوری %s برای دورهٔ %s در %s ایجاد شد (موعد %s، %d روز قبل)',
                    $item->kind === 'invoice' ? 'فاکتور' : 'گزارش',
                    (string) $item->period,
                    $fireDate->toDateString(),
                    $dueDate->toDateString(),
                    $offset,
                ),
                [
                    'reminder_id' => $reminder->getKey(),
                    'work_item_id' => $item->getKey(),
                    'fire_date' => $fireDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'offset_days' => $offset,
                    'state' => $reminder->state,
                ],
            );

            $authoritative ??= $reminder;
        }

        return $authoritative;
    }

    /**
     * Promote every pending reminder whose fire date has arrived.
     *
     * Returns the reminders that changed state, so the caller — the scheduler — can
     * report how many it activated instead of claiming success blindly.
     *
     * Which reminders are promoted is decided from fire_date, not from the sweep
     * having run every day: a sweep that was missed for a week activates everything
     * it should have activated on the day it finally runs. That property is what
     * makes the cron gate (PG-3) a deployment concern rather than a data-integrity
     * one.
     */
    public function activateDue(?CarbonInterface $today = null): int
    {
        $today = ($today === null
            ? CarbonImmutable::now()
            : CarbonImmutable::parse($today))->startOfDay();

        $due = WorkItemReminder::query()
            ->pending()
            ->reachedFireDate($today)
            ->get();

        $activated = 0;

        foreach ($due as $reminder) {
            $reminder->state = WorkItemReminder::ACTIVE;
            $reminder->activated_at = now();
            $reminder->save();

            AuditRecorder::record(
                self::EVENT_REMINDER_ACTIVATED,
                $reminder,
                sprintf(
                    'یادآوری %s دورهٔ %s فعال شد (موعد %s)',
                    $reminder->kind === 'invoice' ? 'فاکتور' : 'گزارش',
                    (string) $reminder->period,
                    (string) $reminder->fire_date?->toDateString(),
                ),
                [
                    'reminder_id' => $reminder->getKey(),
                    'fire_date' => $reminder->fire_date?->toDateString(),
                    'due_date' => $reminder->due_date?->toDateString(),
                    'state' => WorkItemReminder::ACTIVE,
                ],
            );

            $activated++;
        }

        return $activated;
    }

    /**
     * Close the open reminders of one work item.
     *
     * Used when it is completed or cancelled. The reason is recorded so a reader can
     * tell «انجام شد» from «لغو شد» without inferring it from the work item's
     * current state, which may itself change later.
     */
    public function closeOpenFor(WorkItem $item, string $reason): int
    {
        $open = WorkItemReminder::query()
            ->forWorkItem((int) $item->getKey())
            ->openState()
            ->get();

        foreach ($open as $reminder) {
            $reminder->state = $reason;
            $reminder->closed_at = now();
            $reminder->close_reason = $reason;
            $reminder->save();

            AuditRecorder::record(
                self::EVENT_REMINDER_CLOSED,
                $reminder,
                sprintf('یادآوری دورهٔ %s بسته شد: %s', (string) $reminder->period, $reason),
                [
                    'reminder_id' => $reminder->getKey(),
                    'state' => $reason,
                    'work_item_id' => $item->getKey(),
                ],
            );
        }

        return $open->count();
    }

    /**
     * Close open reminders of this work item whose fire date no longer matches.
     *
     * The comparison is on fire_date, not on due_date: a due date that moves by a
     * day produces a reminder whose fire date moved by a day, and that is the field
     * the manager's queue is sorted by.
     */
    private function supersedeStaleFor(WorkItem $item, CarbonImmutable $currentFireDate): int
    {
        $stale = WorkItemReminder::query()
            ->forWorkItem((int) $item->getKey())
            ->openState()
            ->whereDate('fire_date', '!=', $currentFireDate->toDateString())
            ->get();

        foreach ($stale as $reminder) {
            $reminder->state = WorkItemReminder::SUPERSEDED;
            $reminder->closed_at = now();
            $reminder->close_reason = WorkItemReminder::SUPERSEDED;
            $reminder->save();

            AuditRecorder::record(
                self::EVENT_REMINDER_SUPERSEDED,
                $reminder,
                sprintf(
                    'یادآوری دورهٔ %s منسوخ شد: تاریخ تغییر کرد از %s به %s',
                    (string) $reminder->period,
                    (string) $reminder->fire_date?->toDateString(),
                    $currentFireDate->toDateString(),
                ),
                [
                    'reminder_id' => $reminder->getKey(),
                    'from_fire_date' => $reminder->fire_date?->toDateString(),
                    'to_fire_date' => $currentFireDate->toDateString(),
                    'state' => WorkItemReminder::SUPERSEDED,
                ],
            );
        }

        return $stale->count();
    }
}

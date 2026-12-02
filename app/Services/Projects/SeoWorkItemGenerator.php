<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\SeoProjectDetail;
use App\Models\WorkItem;
use App\Services\Reminders\ReminderSchedule;
use App\Services\Security\AuditRecorder;
use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * REQ-05.17 / REQ-12.05 — turn a project's schedule into work items.
 *
 * WHAT THIS CLASS IS FOR
 * ----------------------
 * The client document (§5-2) asks for recurring invoice and report obligations
 * — «امکان ثبت چند نوبت فاکتور یا گزارش برای یک پروژه (مثلاً ماهانه)». Before
 * this class, `work_items` rows only appeared when a human typed one in, one at
 * a time, per project. Nine real obligations were stuck as rows and no tenth
 * was ever produced.
 *
 * DESIGN CHOICE: WORK ITEMS ARE PERSISTED, REMINDERS ARE DERIVED
 * -------------------------------------------------------------
 * There is no reminder table and none is created here. A row in `work_items` is
 * the obligation itself: it carries a due date, a state and (once closed) the
 * invoice number and amount. The *reminder* is a query over those rows —
 * "pending work whose due_date is within N days" — computed on every page load.
 * That is why an overdue item needs no special handling: done_at IS NULL and
 * due_date < today, by definition.
 *
 * The consequence for this class is that it only ever creates the NEXT period's
 * obligation. It never "arms a timer"; it appends to a ledger.
 *
 * UNIQUENESS
 * ----------
 * `work_items` carries `UNIQUE(project_id, kind, period)` (migration
 * 2026_01_01_000400). That constraint — not this class — is what makes double
 * generation impossible, including under concurrency. The class still checks
 * first (to produce a useful per-item message instead of a constraint error),
 * but the database is the real guarantee.
 */
final class SeoWorkItemGenerator
{
    /**
     * The billing period a due date belongs to — Jalali year and month only.
     *
     * WHY NOT THE FULL DATE
     * ---------------------
     * `work_items.period` is documented as «1405-02 — the billing period», and
     * UNIQUE(project_id, kind, period) is what prevents two invoice reminders
     * for the same month. Writing the full date into it defeats that: 1405/09/25
     * and 1405/09/27 are different strings, so the constraint would happily
     * accept two invoices for Mehr. A period is a month, so the key is a month.
     *
     * WHY "1405/09" AND NOT "1405-02"
     * -------------------------------
     * The schema comment shows a dash, but every row the app has ever written
     * uses a slash (JalaliDate::formatAscii's separator), and WorkItem::title
     * splits on both. Rows are matched as strings by the unique index, so the
     * separator has to be one value — the one already in the table.
     *
     * normalizePeriod() below accepts either form on read, so a row written
     * before this fix still matches.
     */
    public static function periodKey(CarbonImmutable $due): string
    {
        $j = JalaliDate::fromCarbon($due);

        return sprintf('%04d/%02d', $j->year, $j->month);
    }

    /** Accept "1405-09", "1405/09", "1405/09/25" and return "1405/09". */
    public static function normalizePeriod(?string $period): ?string
    {
        if ($period === null || $period === '') {
            return null;
        }

        $parts = preg_split('~[-/]~', $period);

        if (count($parts) < 2) {
            return $period;
        }

        return sprintf('%04d/%02d', (int) $parts[0], (int) $parts[1]);
    }

    public function __construct(private readonly ?ReminderSchedule $schedule = null)
    {
    }

    private function schedule(): ReminderSchedule
    {
        return $this->schedule ?? new ReminderSchedule;
    }

    /**
     * Generate the obligation that a project's schedule implies for a period.
     *
     * Idempotent: calling it twice for the same (project, kind, period) creates
     * one row. Returns a status string so the caller can report accurately
     * instead of guessing.
     *
     * @return array{created:int, skipped:int, items:list<array<string, mixed>>}
     */
    public function generateForProject(Project $project, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now()->startOfDay();

        $created = 0;
        $skipped = 0;
        $items = [];

        // A stopped or cancelled project is not going to invoice anyone. The
        // generator must not keep producing obligations for it — that is how a
        // کارتابل fills with work that cannot be done.
        if (! $project->isActiveForScheduling()) {
            return ['created' => 0, 'skipped' => 0, 'items' => []];
        }

        $detail = $project->seoDetails;

        if ($detail === null) {
            return ['created' => 0, 'skipped' => 0, 'items' => []];
        }

        foreach ($this->targets($detail) as $kind => $due) {
            if ($due === null) {
                continue;
            }

            $outcome = $this->ensureItem($project, $detail, $kind, $due);

            if ($outcome['created']) {
                $created++;
            } else {
                $skipped++;
            }

            $items[] = $outcome + ['kind' => $kind];
        }

        return ['created' => $created, 'skipped' => $skipped, 'items' => $items];
    }

    /**
     * The (kind => due date) pairs this project's schedule currently implies.
     *
     * Only the date stored on the project is used. This method does NOT invent
     * a date when the schedule is empty: a project with no invoice_due_date has
     * no invoice obligation, and pretending it is due today would create work
     * nobody asked for. That is the difference between "backfill" and "guess".
     *
     * @return array{invoice: ?CarbonImmutable, report: ?CarbonImmutable}
     */
    private function targets(SeoProjectDetail $detail): array
    {
        return [
            'invoice' => $this->asImmutable($detail->invoice_due_date),
            'report' => $this->asImmutable($detail->report_due_date),
        ];
    }

    /**
     * The obligation for a period, tolerating the separators used over time.
     *
     * A plain `where('period', $period)` misses a row stored as "1405-09" (the
     * form the schema comment shows) and then the generator creates a second
     * invoice for a month that already has one. Both separators are therefore
     * tried, and rows written with the older full-date form are matched by
     * their year/month prefix.
     */
    private function findForPeriod(Project $project, string $kind, string $period): ?WorkItem
    {
        $rows = WorkItem::query()
            ->where('project_id', $project->id)
            ->where('kind', $kind)
            ->get();

        $wanted = self::normalizePeriod($period);

        foreach ($rows as $row) {
            if (self::normalizePeriod($row->period) === $wanted) {
                return $row;
            }
        }

        return null;
    }

    private function asImmutable(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->startOfDay();
    }

    /**
     * Create the obligation for one kind and one due date, or report why not.
     *
     * @return array{created:bool, reason:string, item:?WorkItem}
     */
    /*
     * Bring an obligation that already exists for this period into agreement
     * with the schedule it came from.
     *
     * A pending row FOLLOWS its schedule: due date, reminder offset and
     * recurrence are rewritten, and the move is recorded so a changed reminder
     * is explainable afterwards rather than mysterious. A row the manager
     * already marked `done` is their work, not a cache — it is never rewritten.
     * A `cancelled` row is a decision, not drift — likewise untouched.
     *
     * @return array{created:bool, reason:string, item:?WorkItem}
     */
    private function reconcilePending(WorkItem $existing, SeoProjectDetail $detail, CarbonImmutable $due): array
    {
        if ($existing->state !== 'pending') {
            return [
                'created' => false,
                'reason' => 'period-already-closed',
                'item' => $existing,
            ];
        }

        $before = [
            'due_date' => $existing->due_date?->toDateString(),
            'reminder_offset_days' => (int) $existing->reminder_offset_days,
            'recurrence' => $existing->recurrence,
        ];

        $after = [
            'due_date' => $due->toDateString(),
            'reminder_offset_days' => (int) ($detail->reminder_offset_days ?? 2),
            'recurrence' => $detail->recurrence,
        ];

        // Nothing moved. Re-running the generator must stay a no-op, including
        // in the audit log — a reschedule row per run would be noise that hides
        // the real moves.
        if ($before['due_date'] === $after['due_date']
            && $before['reminder_offset_days'] === $after['reminder_offset_days']
            && (string) $before['recurrence'] === (string) $after['recurrence']) {
            return [
                'created' => false,
                'reason' => 'already-exists',
                'item' => $existing,
            ];
        }

        $existing->forceFill($after)->save();

        AuditRecorder::record(
            'work_item_rescheduled',
            $existing,
            sprintf(
                'مورد کارتابل #%d (%s) از %s به %s منتقل شد؛ آستانهٔ یادآوری %s روز',
                $existing->id,
                $existing->kind,
                $before['due_date'] ?? '—',
                $after['due_date'],
                (string) $after['reminder_offset_days'],
            ),
            ['before' => $before, 'after' => $after],
        );

        return [
            'created' => false,
            'reason' => 'rescheduled',
            'item' => $existing,
        ];
    }

    /**
     * @return array{created:bool, reason:string, item:?WorkItem}
     */
    private function ensureItem(Project $project, SeoProjectDetail $detail, string $kind, CarbonImmutable $due): array
    {
        $period = self::periodKey($due);

        // Already there for this period — either generated by a previous run or
        // created by hand. Either way, one obligation per period is the rule.
        $existing = $this->findForPeriod($project, $kind, $period);

        if ($existing !== null) {
            /*
             * A row for this period exists. That used to be the end of the
             * story — "one obligation per period" — and it is wrong the moment
             * a due date changes.
             *
             * Within the same period the row was returned untouched, so the
             * کارتابل kept reminding the manager about the OLD date forever.
             * Across periods the old row looked handled and a second one was
             * created, leaving a stale obligation beside a fresh one. Both are
             * the same defect: the check compared periods, not dates.
             */
            return $this->reconcilePending($existing, $detail, $due);
        }

        /*
         * §5-2: «وضعیت فاکتور و گزارش مستقل باشد». A project whose invoice for
         * this period is already closed should not have it reopened by a second
         * run — but the REPORT for the same period is a separate obligation and
         * must still be produced. That is why the check above is per-kind rather
         * than per-project.
         */

        try {
            $item = WorkItem::create([
                'project_id' => $project->id,
                'kind' => $kind,
                'due_date' => $due->toDateString(),
                'period' => $period,
                'state' => 'pending',
                'recurrence' => $detail->recurrence,
                'reminder_offset_days' => (int) ($detail->reminder_offset_days ?? 2),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // The UNIQUE(project_id, kind, period) index fired between our check
            // and our insert — two schedulers raced. The row exists now, which
            // is the outcome we wanted; report it as skipped rather than
            // failing the whole run.
            if (! str_contains($e->getMessage(), 'UNIQUE')) {
                throw $e;
            }

            return ['created' => false, 'reason' => 'raced', 'item' => null];
        }

        return ['created' => true, 'reason' => 'created', 'item' => $item];
    }

    /**
     * Advance a closed obligation into the next period.
     *
     * REQ-05.17 — «برای پروژه‌ای که ماهانه است، نوبت بعدی به‌صورت خودکار ایجاد
     * شود». This is the "repeat" half of the feature: an invoice closed for
     * 1405-08 produces the obligation for 1405-09, using the project's own
     * recurrence and the clamped month-stepping in ReminderSchedule.
     *
     * Called from the scheduler and from the completion action, so closing an
     * invoice on the 3rd does not have to wait for the next cron run to see the
     * following month's obligation.
     *
     * @return array{created:bool, reason:string, item:?WorkItem}
     */
    public function generateNext(WorkItem $closed): array
    {
        if ($closed->recurrence === null) {
            return ['created' => false, 'reason' => 'not-recurring', 'item' => null];
        }

        if ($closed->due_date === null) {
            return ['created' => false, 'reason' => 'no-due-date', 'item' => null];
        }

        // A cancelled obligation means the retainer stopped or the month was
        // billed elsewhere. Advancing it would recreate the work that was just
        // deliberately cancelled.
        if ($closed->state === 'cancelled') {
            return ['created' => false, 'reason' => 'cancelled', 'item' => null];
        }

        $project = $closed->project;

        if ($project === null || ! $project->isActiveForScheduling()) {
            return ['created' => false, 'reason' => 'project-not-active', 'item' => null];
        }

        $nextDue = $this->schedule()->nextOccurrence(
            CarbonImmutable::parse($closed->due_date->toDateString()),
            $closed->recurrence,
        );

        $period = self::periodKey($nextDue);

        $existing = $this->findForPeriod($closed->project, $closed->kind, $period);

        if ($existing !== null) {
            return ['created' => false, 'reason' => 'already-exists', 'item' => $existing];
        }

        try {
            $item = WorkItem::create([
                'project_id' => $closed->project_id,
                'kind' => $closed->kind,
                'due_date' => $nextDue->toDateString(),
                'period' => $period,
                'state' => 'pending',
                'recurrence' => $closed->recurrence,
                'generated_from_id' => $closed->id,
                'reminder_offset_days' => $closed->reminder_offset_days,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (! str_contains($e->getMessage(), 'UNIQUE')) {
                throw $e;
            }

            return ['created' => false, 'reason' => 'raced', 'item' => null];
        }

        return ['created' => true, 'reason' => 'created', 'item' => $item];
    }

    /**
     * Keep the project's schedule and its open obligation in step.
     *
     * REQ-05.10 / A5a–A5e — when a manager changes the invoice date:
     *
     *   | old item state | what happens                                        |
     *   |----------------|-----------------------------------------------------|
     *   | pending        | the SAME row moves to the new date (no orphan)       |
     *   | done           | untouched; the new period gets a NEW row             |
     *   | cancelled      | untouched; the new period gets a NEW row             |
     *
     * Why pending migrates rather than being replaced: the manager is correcting
     * a date they just typed, not closing one obligation and opening another. If
     * we inserted instead, the old row would linger as a duplicate reminder for a
     * date that no longer exists — which is exactly the defect (two reminders for
     * one obligation) that §14 forbids.
     *
     * Why done/cancelled are untouched: they are history. Rewriting a completed
     * item's date would change what we recorded as having happened.
     *
     * Transactional: the schedule write and the item move must both land or
     * neither, otherwise the project claims a date that no obligation follows.
     *
     * @return array{moved:int, created:int, kept:int}
     */
    public function syncSchedule(Project $project, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::now()->startOfDay();
        $detail = $project->seoDetails;

        if ($detail === null) {
            return ['moved' => 0, 'created' => 0, 'kept' => 0];
        }

        /*
         * A stopped, cancelled, completed or draft project must not be given
         * new obligations — and must not have an open one moved either, because
         * that would make work appear to be still scheduled for a retainer that
         * has ended. The check lives here as well as in generateForProject on
         * purpose: syncSchedule is the entry point used by the project form, so
         * without it the form would keep creating obligations for a paused
         * project every time somebody edited it.
         */
        if (! $project->isActiveForScheduling()) {
            return ['moved' => 0, 'created' => 0, 'kept' => 0];
        }

        return DB::transaction(function () use ($project, $detail, $today): array {
            $moved = 0;
            $created = 0;
            $kept = 0;

            foreach ($this->targets($detail) as $kind => $due) {
                if ($due === null) {
                    continue;
                }

                $period = self::periodKey($due);

                // The obligation for this period, if any, in ANY state.
                $forPeriod = $this->findForPeriod($project, $kind, $period);

                if ($forPeriod !== null) {
                    /*
                     * A5d — same month, different day.
                     *
                     * The period key is year+month, so moving 1405/09/25 to
                     * 1405/09/27 lands on the same period and the lookup above
                     * finds the existing row. Returning "kept" without touching
                     * the date would leave the reminder on the OLD day while the
                     * project form shows the new one — the two things the
                     * manager compares would disagree.
                     *
                     * Only a PENDING row is moved. A done or cancelled row is
                     * history and must keep the date it was actually due.
                     */
                    $newDue = $due->toDateString();

                    if ($forPeriod->state === 'pending'
                        && $forPeriod->due_date?->toDateString() !== $newDue) {
                        $forPeriod->forceFill([
                            'due_date' => $newDue,
                            'recurrence' => $detail->recurrence,
                            'reminder_offset_days' => (int) ($detail->reminder_offset_days ?? 2),
                        ])->save();

                        $moved++;
                        continue;
                    }

                    $kept++;
                    continue;
                }

                /*
                 * Nothing exists for the new period yet. Two very different
                 * situations produce that, and conflating them loses money.
                 *
                 * (1) CORRECTION — the manager mistyped the date for an
                 *     obligation that belongs to this same period. There is an
                 *     open row for a period that is no longer wanted, and the
                 *     right move is to update it in place. That is A5a/A5d.
                 *
                 * (2) ADVANCE — last month is still unpaid and the manager is
                 *     setting next month's date. The August invoice is a fact,
                 *     not a typo. Moving it to September would silently delete
                 *     an obligation the client owes us for.
                 *
                 * The discriminator is the open row's PERIOD:
                 *   - same period as the target  -> correction, move the date;
                 *   - no period at all (a row made by the manual form) -> adopt
                 *     the schedule, there is nothing to contradict;
                 *   - an EARLIER period -> advance; leave history alone and
                 *     create the new period alongside it.
                 *
                 * This narrows the plan's A5a "pending moves" rule to the case
                 * it was written for. Widening it to every pending row would
                 * let a routine edit erase an unpaid invoice, which is the one
                 * outcome that must never happen.
                 */
                $openItem = WorkItem::query()
                    ->where('project_id', $project->id)
                    ->where('kind', $kind)
                    ->where('state', 'pending')
                    ->whereNull('done_at')
                    ->orderBy('due_date')
                    ->get()
                    ->first(fn (WorkItem $item) => $item->period === null
                        || self::normalizePeriod($item->period) === $period
                        || self::normalizePeriod($item->period) === null);

                if ($openItem !== null) {
                    $openItem->forceFill([
                        'due_date' => $due->toDateString(),
                        'period' => $period,
                        'recurrence' => $detail->recurrence,
                        'reminder_offset_days' => (int) ($detail->reminder_offset_days ?? 2),
                    ])->save();

                    $moved++;
                    continue;
                }

                // Nothing open to move (the previous period was closed, or this
                // is a brand-new project). Create the obligation.
                $outcome = $this->ensureItem($project, $detail, $kind, $due);

                if ($outcome['created']) {
                    $created++;
                } else {
                    $kept++;
                }
            }

            return ['moved' => $moved, 'created' => $created, 'kept' => $kept];
        });
    }
}

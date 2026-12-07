<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use App\Models\Concerns\HasDomainConstraints;
use App\Services\Reminders\ReminderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * REQ-05.01–05.06 — کارتابل item.
 *
 * §5 defines these as the recurring operational obligations of a project:
 * a monthly invoice and a monthly report. A row therefore has a `kind` and a
 * `period`, not a free-text title.
 *
 * The `title` accessor derives a human label instead of storing one. Storing it
 * would let the label drift from the kind, which is the field the scheduler
 * actually acts on.
 */
class WorkItem extends Model
{
    use HasDomainConstraints;

    /**
     * Columns whose value must come from the model's own constant.
     *
     * @return array<string, string>
     */
    protected function domainColumns(): array
    {
        return [
            'kind' => 'KINDS',
            'state' => 'STATES',
        ];
    }

    /**
     * Days before the due date at which a reminder becomes visible.
     *
     * Fixed at 2 by §5-2 / REQ-12.01–12.02: "دو روز تقویمی پیش از تاریخ
     * ثبت‌شده فاکتور". Not derived from `reminder_offset_days` — see
     * isInReminderWindow() for why that column is not consulted.
     */
    public const REMINDER_DAYS = 2;

    protected $fillable = [
        'project_id', 'kind', 'due_date', 'period', 'state', 'invoice_number',
        'invoice_amount', 'invoice_issue_date', 'document_attachment_id',
        'done_at', 'done_by', 'completion_notes', 'recurrence',
        'generated_from_id', 'reminder_offset_days',
    ];

    /**
     * CR-05-25 — keep the reminder set in step with this obligation.
     *
     * WHY THE HOOK IS ON THE MODEL AND NOT IN THE CONTROLLER
     * -----------------------------------------------------
     * A due date can be set or moved from at least four places: the manual work-item
     * form, the recurring generator, the project form that creates the first
     * period, and a console command. Wiring the reminder into any one of them means
     * the other three silently produce obligations with no reminder — which is
     * exactly the state CR-05-25 described, and re-creating it one controller at a
     * time is how a fix like this rots.
     *
     * The model hook covers every path that uses Eloquent, which is all of them.
     *
     * WHY `saved` AND NOT `created`/`updated`
     * ---------------------------------------
     * `saved` fires for both, and the service is idempotent: calling it when nothing
     * about the due date changed writes no reminder and no audit row. One hook that
     * is safe to over-call is simpler to reason about than two that each need the
     * caller to know which one applies.
     *
     * WHAT IT MUST NOT DO
     * -------------------
     * Never throw. A reminder that could not be created must not roll back the
     * obligation the manager just recorded — the obligation is the primary record
     * and the reminder is derived. Failures go to the application log, and the
     * nightly sweep recreates anything missed.
     */
    protected static function booted(): void
    {
        static::saved(function (WorkItem $item): void {
            /*
             * Skip while the schema is being built or seeded. A migration that
             * rewrites work_items, or a seeder running before the reminders table
             * exists, would otherwise fail on a missing table — and a migration
             * that cannot run is worse than a reminder that arrives one sweep late.
             */
            if (! Schema::hasTable('work_item_reminders')) {
                return;
            }

            $relevant = $item->wasRecentlyCreated
                || $item->wasChanged(['due_date', 'state', 'done_at', 'period', 'kind']);

            if (! $relevant) {
                return;
            }

            try {
                app(ReminderService::class)->ensureFor($item);
            } catch (Throwable $e) {
                /*
                 * Logged, not surfaced. See the comment above: the obligation is the
                 * primary record. The audit trail still shows the edit, and the sweep
                 * reconciles the reminder.
                 */
                try {
                    report($e);
                } catch (Throwable) {
                    error_log('reminder sync failed for work item ' . $item->getKey() . ': ' . $e->getMessage());
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'invoice_issue_date' => 'date',
            'done_at' => 'datetime',
            'invoice_amount' => 'integer',
        ];
    }

    public const KINDS = [
        'invoice' => 'صورتحساب',
        'report' => 'گزارش ماهانه',
    ];

    /**
     * The lifecycle of one obligation.
     *
     * `pending` is the only state that appears in the کارتابل as work to do.
     * `done` records an outcome (and, for invoices, the number and amount).
     * `cancelled` is for an obligation that should not happen — the client
     * stopped the retainer, the month was billed elsewhere — and it is kept
     * separate from `done` so "how many invoices did we actually issue" is
     * never inflated by cancellations.
     */
    public const STATES = [
        'pending' => 'در انتظار',
        'done' => 'انجام‌شده',
        'cancelled' => 'لغو شده',
    ];

    /**
     * Close an obligation, recording who did it and when.
     *
     * WHY THIS IS A METHOD AND NOT `$item->update([...])` AT THE CALL SITE:
     * the dashboard, the project page and the کارتابل page all offer this
     * action, and three copies of "set done_at, set done_by, set state, save"
     * is three chances to forget one of them. The state column and done_at
     * must never disagree — an item with done_at set but state still `pending`
     * would keep appearing in the open list forever.
     */
    public function complete(int $userId, ?string $notes = null, array $invoice = []): void
    {
        $this->forceFill([
            'state' => 'done',
            'done_at' => now(),
            'done_by' => $userId,
            'completion_notes' => $notes,
            'invoice_number' => $invoice['number'] ?? $this->invoice_number,
            'invoice_amount' => $invoice['amount'] ?? $this->invoice_amount,
            'invoice_issue_date' => $invoice['issue_date'] ?? $this->invoice_issue_date,
        ])->save();
    }

    /** Reopen a closed obligation — a mistake must be correctable. */
    public function reopen(): void
    {
        $this->forceFill([
            'state' => 'pending',
            'done_at' => null,
            'done_by' => null,
        ])->save();
    }

    public function isOpen(): bool
    {
        return $this->done_at === null && $this->state !== 'cancelled';
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * CR-05-25 — the reminders created for this obligation.
     *
     * Ordered by fire date so `$item->reminders->last()` is the newest, and the
     * newest is the one a reader usually wants. Every row is kept, including
     * superseded ones: a reminder that was replaced is evidence about what the system
     * computed before the date moved.
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(WorkItemReminder::class)->orderBy('fire_date');
    }

    /** The reminder the manager should be seeing now, if any. */
    public function currentReminder(): ?WorkItemReminder
    {
        return $this->reminders()
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->orderByDesc('fire_date')
            ->first();
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    protected function title(): Attribute
    {
        return Attribute::get(function (): string {
            $kind = self::KINDS[$this->kind] ?? $this->kind;
            $period = $this->period;

            if ($period === null) {
                return $kind;
            }

            // Stored as 1405-02 (Jalali); shown as «اردیبهشت ۱۴۰۵» so the list
            // reads like a calendar rather than a database dump.
            //
            // GUARD: a four-digit year above 1600 is a Gregorian year that was
            // written into this column by mistake. Rendering it with Persian
            // month names would silently produce "بهمن ۲۰۲۶" — wrong twice.
            // Returning the raw value makes the mistake visible instead.
            // Accept both separators: the schema comment shows "1405-02" but
            // JalaliDate::formatAscii() produces "1405/02". Normalising here
            // means neither producer has to care.
            [$year, $month] = array_pad(preg_split('~[-/]~', $period), 2, null);

            if ((int) $year > 1600) {
                return $kind . ' ' . $period;
            }
            $monthNames = [
                1 => 'فروردین', 2 => 'اردیبهشت', 3 => 'خرداد', 4 => 'تیر',
                5 => 'مرداد', 6 => 'شهریور', 7 => 'مهر', 8 => 'آبان',
                9 => 'آذر', 10 => 'دی', 11 => 'بهمن', 12 => 'اسفند',
            ];

            $monthLabel = $monthNames[(int) $month] ?? $month;

            return $kind . ' ' . $monthLabel . ' ' . \App\Support\Money::toPersianDigits((string) $year);
        });
    }

    /**
     * Whether this item has entered its reminder window yet.
     *
     * THE RULE (§5-2, REQ-12.01)
     * --------------------------
     * "سیستم باید دو روز تقویمی پیش از تاریخ ثبت‌شده فاکتور، یک یادآوری در
     *  کارتابل اصلی و داشبورد مدیر ایجاد کند."
     *
     * Two calendar days before the due date. The client document states the
     * number — it is not a setting. The `reminder_offset_days` column exists, is
     * validated, is copied onto every generated row and until now was read
     * nowhere; a configurable offset contradicts the requirement it is named
     * after, so the column is deliberately ignored here and REMINDER_DAYS is the
     * single source of truth. Code and UI both point at this constant.
     *
     * WHY A WINDOW RATHER THAN A FIRING MOMENT
     * ----------------------------------------
     * The کارتابل is a query over work_items, not a queue of delivered
     * notifications — there is no reminder table and nothing is "sent". So
     * "create a reminder two days before" means the item must be *visible* from
     * two days before. Evaluating it on every page load, rather than flagging it
     * once, is also what makes a broken scheduler harmless: no cron run can be
     * missed, because there is no run to miss.
     *
     * The rule that follows it — "هیچ موعد فاکتور یا گزارش ثبت‌شده‌ای نباید
     * صرفاً به دلیل گذشت تاریخ از دید مدیر پنهان شود" — is why this only ever
     * ADDS to the open set. Days within the window, the due date itself and
     * every overdue day all return true; nothing that was visible stops being
     * visible because of this method.
     */
    public function isInReminderWindow(?CarbonInterface $today = null): bool
    {
        if ($this->due_date === null) {
            return true;
        }

        $today = $today === null
            ? now()->startOfDay()
            : CarbonImmutable::parse($today)->startOfDay();

        return $this->due_date->startOfDay()->lte($today->addDays(self::REMINDER_DAYS));
    }

    /**
     * Open items the manager should currently be seeing: everything overdue,
     * everything due today, and everything inside the reminder window.
     *
     * Expressed as SQL so it can paginate and be counted. The comparison is on
     * whole dates, so the cutoff does not move during the day.
     */
    public function scopeInReminderWindow($query, ?CarbonInterface $today = null)
    {
        $cutoff = ($today === null
            ? now()->startOfDay()
            : CarbonImmutable::parse($today)->startOfDay())
            ->addDays(self::REMINDER_DAYS)
            ->toDateString();

        return $query->whereDate('due_date', '<=', $cutoff);
    }

    /**
     * The amount this obligation is expected to be worth, before it is closed.
     *
     * THE REQUIREMENT (§5-2, REQ-12.03)
     * ---------------------------------
     * «در اعلان مشخص باشد فاکتور مربوط به کدام مشتری و کدام پروژه است، مبلغ یا
     *  توضیح مالی آن چیست و موعد ارسال چه تاریخی است.»
     *
     * The notification has to state the amount — BEFORE the invoice is sent,
     * because that is when it is still a reminder. The application had exactly
     * the opposite: `invoice_amount` is written when the item is completed, so
     * the one moment the amount existed was the moment the reminder stopped
     * being one. Every pre-due notification showed a customer, a project and a
     * date, and no money.
     *
     * WHY THERE IS NO NEW COLUMN
     * --------------------------
     * The figure already exists one join away as `projects.amount` — the
     * per-project fee that the invoice is raised against. Copying it onto each
     * work item would create a second source of truth that silently goes stale
     * the moment a project is repriced, and adding a column is a schema change
     * this work is not authorised to make. So the expected amount is derived,
     * and a re-priced project immediately shows the new figure on every open
     * reminder.
     *
     * Once the real invoice exists, the actual figure wins: whatever
     * `invoice_amount` holds after completion is what was really billed, and a
     * reminder must never claim the expected number against a sent invoice.
     */
    public function expectedAmount(): ?int
    {
        if ($this->kind !== 'invoice') {
            // A report obligation has no amount of its own; §5-2 says «مبلغ یا
            // توضیح مالی», and for a report the financial note is the answer.
            return null;
        }

        // The recorded invoice beats the projection, always.
        if ($this->invoice_amount !== null) {
            return (int) $this->invoice_amount;
        }

        $projectAmount = $this->project?->amount;

        // 0 is the column default, not a price. Treating it as a real amount
        // would print «۰ ریال» on every project that never had a fee entered,
        // which reads as a billed zero rather than as "not recorded yet".
        if ($projectAmount === null || (int) $projectAmount <= 0) {
            return null;
        }

        return (int) $projectAmount;
    }

    /**
     * One line describing the financial side of this obligation, for a
     * notification row. Null when there is nothing truthful to say.
     */
    public function financialSummary(): ?string
    {
        $amount = $this->expectedAmount();

        if ($amount !== null) {
            $label = $this->invoice_amount !== null ? 'مبلغ فاکتور' : 'مبلغ مورد انتظار';

            return $label . ' ' . \App\Support\Money::fromRial($amount)->formatPersian() . ' ریال';
        }

        $notes = $this->project?->seoDetails?->financial_notes;

        return is_string($notes) && trim($notes) !== '' ? trim($notes) : null;
    }

    public function scopeOpen($query)
    {
        return $query->whereNull('done_at');
    }

    public function scopeOverdue($query)
    {
        return $query->open()->whereDate('due_date', '<', now()->startOfDay());
    }

    public function isOverdue(): bool
    {
        return $this->done_at === null && $this->due_date?->lt(now()->startOfDay());
    }
}

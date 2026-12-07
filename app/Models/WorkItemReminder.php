<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CR-05-25 / REQ-۱۲-۰۱ — one reminder that was actually created.
 *
 * This is the row the client document asked for when it said «یک یادآوری ...
 * ایجاد کند». Before it existed there was only a window over the work-item list,
 * which told a visitor that an item was due within two days but left no record
 * that anybody had been reminded.
 *
 * WHY THE STATE MACHINE IS THIS SMALL
 * -----------------------------------
 * pending → active → closed is the whole life of a reminder. The two interesting
 * transitions are handled where they belong rather than here:
 *
 *   superseded   the due date moved. The old reminder is closed as `superseded`
 *                and a NEW row is created for the new date. It is not updated in
 *                place, because the old fire date is a true statement about what
 *                the system computed at the time.
 *   resolved     the work item was completed.
 *   cancelled    the work item was cancelled.
 *
 * WHY `isOverdue()` IS NOT A STATE
 * --------------------------------
 * overdue is a function of today's date against fire_date, not something that
 * happens to a reminder. Storing it as a state would require a nightly job to keep
 * it true, and a reminder that is overdue while its row still says `active` is a
 * bug waiting to be reported. It is computed.
 */
class WorkItemReminder extends Model
{
    /** Created, waiting for its fire date. */
    public const PENDING = 'pending';

    /** Fire date reached; this is what the manager sees. */
    public const ACTIVE = 'active';

    /** The due date moved; a newer reminder replaced this one. */
    public const SUPERSEDED = 'superseded';

    /** The work item was completed. */
    public const RESOLVED = 'resolved';

    /** The work item was cancelled. */
    public const CANCELLED = 'cancelled';

    /** States a reminder can never leave. */
    public const CLOSED_STATES = [self::SUPERSEDED, self::RESOLVED, self::CANCELLED];

    protected $fillable = [
        'work_item_id', 'project_id', 'kind', 'period', 'due_date', 'fire_date',
        'offset_days', 'state', 'dedupe_key', 'activated_at', 'closed_at',
        'close_reason',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'fire_date' => 'date',
            'activated_at' => 'datetime',
            'closed_at' => 'datetime',
            'offset_days' => 'integer',
        ];
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->state, [self::PENDING, self::ACTIVE], true);
    }

    /**
     * A reminder whose fire date has passed and that nobody has acted on.
     *
     * Computed, not stored — see the class comment. The condition the client cares
     * about is «یادآوری‌های انجام‌نشده باید تا زمان تعیین وضعیت ... باقی بمانند»,
     * and this is that condition for a single row. The bulk form is
     * scopeOverdue().
     */
    public function isOverdue(?CarbonInterface $today = null): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        $today = $today === null
            ? CarbonImmutable::now()->startOfDay()
            : CarbonImmutable::parse($today)->startOfDay();

        return $this->fire_date->startOfDay()->lt($today);
    }

    /** Reminders waiting for their fire date. */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('state', self::PENDING);
    }

    /** Reminders the manager should be seeing now. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('state', self::ACTIVE);
    }

    public function scopeOpenState(Builder $query): Builder
    {
        return $query->whereIn('state', [self::PENDING, self::ACTIVE]);
    }

    /**
     * Open reminders whose fire date has come — whether today or days ago.
     *
     * Deliberately `<=` and not `=`: a reminder that came due on the 13th and was
     * never acted on is still the manager's problem on the 20th. This is the
     * «تا زمان تعیین وضعیت باقی بمانند» clause expressed as SQL.
     */
    public function scopeReachedFireDate(Builder $query, ?CarbonInterface $today = null): Builder
    {
        $cutoff = ($today === null
            ? CarbonImmutable::now()
            : CarbonImmutable::parse($today))->startOfDay()->toDateString();

        return $query->whereDate('fire_date', '<=', $cutoff);
    }

    public function scopeOverdue(Builder $query, ?CarbonInterface $today = null): Builder
    {
        $today = ($today === null
            ? CarbonImmutable::now()
            : CarbonImmutable::parse($today))->startOfDay();

        return $query->openState()->whereDate('fire_date', '<', $today->toDateString());
    }

    public function scopeForWorkItem(Builder $query, int $workItemId): Builder
    {
        return $query->where('work_item_id', $workItemId);
    }
}

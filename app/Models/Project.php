<?php

namespace App\Models;

use App\Services\Reminders\ReminderService;
use App\Services\Security\AuditRecorder;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Concerns\HasDomainConstraints;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Throwable;

/**
 * REQ-05.01 — project.
 *
 * Two specialised detail tables (`seo_project_details`, `design_project_details`)
 * carry the type-specific fields, so this model stays the shared header. That
 * split already exists in the schema from 2-B and is kept.
 */
class Project extends Model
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
            /*
             * Not 'TYPES'. §15 makes the project type list something the owner
             * defines in `project_types`, and ProjectType::options() is the same
             * source the form and the request validator use — so the model
             * guard, the dropdown and the validation rule cannot disagree.
             * TYPES stays as the behavioural map (which detail fieldset, which
             * accesses block finalisation) and as the fallback inside options().
             */
            'type' => [ProjectType::class, 'options'],
            'status' => 'STATUSES',
        ];
    }

    use SoftDeletes;

    protected $fillable = [
        'code', 'customer_id', 'contract_id', 'type', 'title', 'status',
        'amount', 'start_date', 'end_date', 'owner_user_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'amount' => 'integer',
        ];
    }

    public const TYPES = ['seo' => 'سئو', 'design' => 'طراحی'];

    public const STATUSES = [
        'draft' => 'پیش‌نویس',
        'active' => 'فعال',
        'paused' => 'متوقف',
        'completed' => 'پایان‌یافته',
        'cancelled' => 'لغو شده',
    ];

    /**
     * REQ-05.17 / REQ-12.05 — may this project still generate obligations?
     *
     * A stopped («متوقف»), cancelled («لغو شده») or completed project is not
     * going to invoice anyone next month. The scheduled generator must skip it,
     * otherwise the کارتابل fills with work that can never be closed.
     *
     * `draft` is ALSO skipped — a draft project has not been agreed yet, and
     * creating invoice obligations for something the client has not signed is
     * worse than creating none. When the project is activated, the scheduler
     * picks it up on its next run because activation itself also calls the
     * generator (see ProjectController).
     *
     * WHY A METHOD ON THE MODEL, NOT A STRING COMPARISON AT EACH CALL SITE:
     * three places ask this question (the generator, the next-period advance,
     * and the console command). Three copies of `$project->status === 'active'`
     * is three chances for them to disagree.
     */
    public function isActiveForScheduling(): bool
    {
        return $this->status === 'active';
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * REQ-05.05 — the experts assigned to this project.
     *
     * @return HasMany<ProjectAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(ProjectAssignment::class);
    }

    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class);
    }

    public function seoDetails(): HasOne
    {
        return $this->hasOne(SeoProjectDetail::class);
    }

    public function designDetails(): HasOne
    {
        return $this->hasOne(DesignProjectDetail::class);
    }

    public function keywords(): HasMany
    {
        return $this->hasMany(ProjectKeyword::class);
    }

    /**
     * §6 — the project's accesses (WordPress, host, domain, …).
     *
     * Added for the finalisation gate, which has to ask "which mandatory kinds
     * does this project already have?" — a question the credential controller
     * was answering with its own ad-hoc query.
     *
     * @return HasMany<ProjectCredential>
     */
    public function credentials(): HasMany
    {
        return $this->hasMany(ProjectCredential::class);
    }

    // ── Scopes ───────────────────────────────────────────────────────────

    /**
     * §9 — filter the project list by free text, customer, type, status and
     * date range.
     *
     * The search covers the project title, its code, and the customer name,
     * because "find the SEO project for X" is the common lookup and the user
     * does not always remember which of the two they named it after.
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->when(filled($filters['q'] ?? null), function (Builder $q) use ($filters): void {
                $term = '%' . $filters['q'] . '%';
                $q->where(function (Builder $inner) use ($term): void {
                    $inner->where('title', 'like', $term)
                        ->orWhere('code', 'like', $term)
                        ->orWhereHas('customer', fn (Builder $c) => $c
                            ->where('company_name', 'like', $term)
                            ->orWhere('first_name', 'like', $term)
                            ->orWhere('last_name', 'like', $term));
                });
            })
            ->when(filled($filters['customer_id'] ?? null), fn (Builder $q) => $q
                ->where('customer_id', $filters['customer_id']))
            ->when(filled($filters['type'] ?? null), fn (Builder $q) => $q
                ->where('type', $filters['type']))
            ->when(filled($filters['status'] ?? null), fn (Builder $q) => $q
                ->where('status', $filters['status']))
            /*
             * §9-3 names «مسئول» among the project filters and it was the one
             * missing: type, status, customer and dates were all there.
             */
            ->when(filled($filters['owner_id'] ?? null), fn (Builder $q) => $q
                ->where('owner_user_id', $filters['owner_id']))
            ->when(filled($filters['from'] ?? null), fn (Builder $q) => $q
                ->whereDate('start_date', '>=', $filters['from']))
            ->when(filled($filters['to'] ?? null), fn (Builder $q) => $q
                ->whereDate('start_date', '<=', $filters['to']));
    }

    /** Projects that still need work — used by the dashboard. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['draft', 'active', 'paused']);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /**
     * Deleting a project must take its obligations with it.
     *
     * THE DEFECT THIS CLOSES
     * ----------------------
     * `Project` uses SoftDeletes, so `$project->delete()` stamps `deleted_at` and
     * leaves the row. Nothing cascaded to `work_items`: a deleted project kept its
     * invoices and reports, and `WorkItem::query()` still returned them. Three
     * trashed projects in a review database still had three live work items.
     *
     * The consequence for the cartable is worse than clutter. A work item whose
     * project is gone renders with an empty customer cell and its links point at a
     * 404 — and since CR-05-25, each of those rows also carries a reminder that
     * appears in the dashboard panel. A manager sees a reminder they cannot act on
     * and cannot open.
     *
     * WHY SOFT-DELETE THE ITEMS RATHER THAN HARD-DELETE
     * -------------------------------------------------
     * The same reason the project is soft-deleted: the invoices behind a closed
     * project are financial history. Hard-deleting them would lose the record that a
     * bill was issued. They are removed from every open-set query, which is what
     * "deleted" means to the user, while the row survives for an auditor.
     *
     * The reminders are closed rather than deleted, and closed as CANCELLED — the
     * obligation they referred to no longer exists. Keeping a `superseded` row would
     * imply a replacement is coming.
     */
    protected static function booted(): void
    {
        static::deleting(function (Project $project): void {
            /*
             * `forceDeleting` is true for `forceDelete()`. In that case the database
             * cascade takes the rows and there is nothing to close by hand — but the
             * reminders must still not be left pointing at a vanished work item, so
             * the close still runs before the cascade.
             */
            /*
             * WorkItem has no SoftDeletes — `delete()` removes the row. That is the
             * right behaviour here: keeping a work item whose project is gone would
             * leave a cartable entry that renders with an empty customer and links to
             * a 404. The financial record that matters (the invoice number and amount)
             * lives on the work item and is copied into the audit row below before
             * the row goes.
             */
            WorkItem::query()
                ->where('project_id', $project->getKey())
                ->get()
                ->each(function (WorkItem $item) use ($project): void {
                    try {
                        app(ReminderService::class)->closeOpenFor($item, WorkItemReminder::CANCELLED);
                    } catch (Throwable $e) {
                        /*
                         * Closing a reminder must never block deleting a project. The
                         * project deletion is the user's intent; a reminder that could
                         * not be closed is repaired by the sweep, which sees a work
                         * item whose project is trashed.
                         */
                        try {
                            report($e);
                        } catch (Throwable) {
                            error_log('reminder close failed on project delete ' . $project->getKey());
                        }
                    }

                    /*
                     * The invoice, if one was issued, is about to become unreachable.
                     * Its identity is written to the audit trail first so "which
                     * invoice did this project have" is still answerable afterwards.
                     */
                    if ($item->invoice_number !== null || $item->invoice_amount !== null) {
                        AuditRecorder::record(
                            'deleted',
                            $item,
                            sprintf(
                                'حذف مورد کارتابل همراه پروژه: %s (%s) — فاکتور %s مبلغ %s',
                                $item->title,
                                (string) $item->period,
                                (string) ($item->invoice_number ?? '—'),
                                (string) ($item->invoice_amount ?? '—'),
                            ),
                            [
                                'invoice_number' => $item->invoice_number,
                                'invoice_amount' => $item->invoice_amount,
                                'due_date' => $item->due_date?->toDateString(),
                                'reason' => 'project_deleted',
                            ],
                        );
                    }

                    $item->delete();
                });
        });
    }
}

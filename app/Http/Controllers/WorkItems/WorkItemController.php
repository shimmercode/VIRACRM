<?php

namespace App\Http\Controllers\WorkItems;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\WorkItem;
use App\Services\Projects\SeoWorkItemGenerator;
use App\Services\Reminders\ReminderService;
use App\Services\Security\AuditRecorder;
use App\Support\JalaliDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * EXP-WORKITEM-001 — the کارتابل, made completable.
 *
 * THE GAP THIS CLOSES
 * -------------------
 * `work_items` held nine real obligations and the dashboard listed them, but no
 * route, controller or method anywhere could close one. `state` was written
 * once at seed time and `done_at` was permanently null. A recurring obligation
 * that can only be created and never discharged is a read-only report of work
 * nobody can finish.
 *
 * WHAT AN OPERATOR ACTUALLY NEEDS HERE
 * ------------------------------------
 * For a **report** item: mark it done, optionally with a note.
 * For an **invoice** item: §5 requires that once the invoice is issued its
 * number, amount and issue date are recorded against the item. That is not
 * decoration — the invoice numbers are the only link between the کارتابل and
 * the accounting module, so the completion form asks for them and the model
 * writes them in the same call as `done_at`. Capturing them separately would
 * allow an item to be marked done with no money recorded, which is how revenue
 * silently goes missing.
 *
 * CANCELLATION IS NOT COMPLETION
 * ------------------------------
 * `cancelled` exists because a retainer can end mid-period. Folding that into
 * `done` would inflate "invoices issued" and every downstream report. The two
 * outcomes are distinct records.
 */
class WorkItemController extends Controller
{
    public function __construct(private readonly ReminderService $reminders)
    {
    }

    /** The کارتابل page: every open obligation, bucketed the way a person works. */
    public function index(Request $request): View
    {
        $filters = [
            'kind' => (string) $request->query('kind', ''),
            'state' => (string) $request->query('state', 'open'),
            'project_id' => (string) $request->query('project_id', ''),
            'overdue' => (string) $request->query('overdue', ''),
        ];

        $query = WorkItem::query()
            ->with([
                'project:id,code,title,customer_id,amount',
                'project.customer:id,company_name,first_name,last_name',
                // §5-2 needs the financial note on each notification row.
                'project.seoDetails:id,project_id,financial_notes',
                'completedBy:id,name',
            ]);

        /*
         * "open" is the default because that is the working set, and it is the
         * set the reminder rule defines: an obligation becomes visible two days
         * before its due date (§5-2, REQ-12.01) and stays visible until somebody
         * records an outcome.
         *
         * Applying the window here rather than at creation is what makes the
         * reminder rule independent of the scheduler. The generator creates the
         * row as soon as the period is known — possibly a month early — and this
         * query decides when it is the manager's problem. No cron run has to
         * happen for a reminder to appear, so a missed run cannot lose one.
         *
         * `all` and explicit state filters are deliberately NOT windowed: an
         * auditor looking at history must see the full set, and the requirement
         * forbids hiding a registered due date from the manager's view.
         */
        if ($filters['state'] === 'open') {
            $query->whereNull('done_at')->where('state', '!=', 'cancelled')->inReminderWindow();
        } elseif ($filters['state'] !== '' && $filters['state'] !== 'all') {
            $query->where('state', $filters['state']);
        }

        if ($filters['kind'] !== '' && isset(WorkItem::KINDS[$filters['kind']])) {
            $query->where('kind', $filters['kind']);
        }

        if ($filters['project_id'] !== '') {
            $query->where('project_id', (int) $filters['project_id']);
        }

        if ($filters['overdue'] === '1') {
            $query->whereNull('done_at')->whereDate('due_date', '<', now()->startOfDay());
        }

        $items = $query->orderBy('due_date')->orderBy('id')->paginate(25)->withQueryString();

        $today = now()->startOfDay();

        return view('work-items.index', [
            'items' => $items,
            'filters' => $filters,
            'kinds' => WorkItem::KINDS,
            'states' => WorkItem::STATES,
            'projects' => Project::query()->orderBy('title')->get(['id', 'code', 'title']),
            'today' => $today,
            // Counts are computed over the whole open set, not the current page:
            // a badge that counts only the visible page is a lie at 25+ items.
            'summary' => [
                'overdue' => WorkItem::query()->overdue()->count(),
                'due_today' => WorkItem::query()->open()->whereDate('due_date', $today)->count(),
                'open' => WorkItem::query()->open()->count(),
                /*
                 * Scheduled but not yet in the reminder window. Counted, not
                 * listed — the honest counterpart to filtering the list. Without
                 * this number an empty inbox is indistinguishable from "nothing
                 * was ever scheduled", and a manager would have no way to tell a
                 * quiet week from a broken generator.
                 */
                'scheduled' => WorkItem::query()->open()
                    ->where('state', '!=', 'cancelled')
                    ->whereDate('due_date', '>', $today->copy()->addDays(WorkItem::REMINDER_DAYS))
                    ->count(),
            ],
        ]);
    }

    /** The completion form. Invoice items additionally ask for the invoice facts. */
    public function show(WorkItem $workItem): View
    {
        $workItem->load(['project.customer', 'completedBy:id,name']);

        return view('work-items.show', [
            'item' => $workItem,
            'states' => WorkItem::STATES,
        ]);
    }

    /**
     * Close an obligation.
     *
     * The invoice fields are required *only* for invoice items: asking a report
     * item for an invoice number would train the user to ignore the field.
     */
    public function complete(Request $request, WorkItem $workItem): RedirectResponse
    {
        if ($workItem->done_at !== null) {
            return back()->with('error', 'این مورد قبلاً بسته شده است.');
        }

        $rules = [
            'completion_notes' => ['nullable', 'string', 'max:2000'],
        ];

        if ($workItem->kind === 'invoice') {
            $rules['invoice_number'] = ['required', 'string', 'max:64'];
            $rules['invoice_amount'] = ['required', 'string', 'max:32'];
            $rules['invoice_issue_date'] = ['nullable', 'string', 'max:10'];
        }

        $data = $request->validate($rules);

        $amount = isset($data['invoice_amount'])
            ? (int) (Money::parse($data['invoice_amount'])?->amount ?? -1)
            : null;

        // Money::parse returns null for garbage; -1 distinguishes "unparseable"
        // from a legitimate zero. Storing a 0 that the user did not type would
        // understate revenue, and nothing later would question it.
        if ($amount !== null && $amount < 0) {
            return back()
                ->withInput()
                ->withErrors(['invoice_amount' => 'مبلغ صورتحساب معتبر نیست.']);
        }

        $issueDate = null;
        if (($data['invoice_issue_date'] ?? '') !== '') {
            $issueDate = JalaliDate::parse($data['invoice_issue_date'])?->toDateString();

            if ($issueDate === null) {
                return back()
                    ->withInput()
                    ->withErrors(['invoice_issue_date' => 'تاریخ صدور صورتحساب معتبر نیست.']);
            }
        }

        $workItem->complete(
            $request->user()->id,
            $data['completion_notes'] ?? null,
            [
                'number' => $data['invoice_number'] ?? null,
                'amount' => $amount,
                'issue_date' => $issueDate,
            ],
        );

        AuditRecorder::updated(
            $workItem,
            [
                'state' => ['pending', 'done'],
                'invoice_number' => $data['invoice_number'] ?? null,
                'invoice_amount' => $amount,
            ],
            'بستن مورد کارتابل: ' . $workItem->title,
        );

        /*
         * REQ-05.17 — closing a recurring obligation creates the next period's.
         *
         * Why here and not only in the nightly command: a manager who closes
         * August's invoice on the 3rd should see September's obligation now, not
         * tomorrow morning. The command exists for projects nobody touched; this
         * covers the one the manager is looking at.
         *
         * generateNext is idempotent, so the command running an hour later finds
         * the row already there and creates nothing.
         */
        $generated = app(SeoWorkItemGenerator::class)->generateNext($workItem->fresh(['project']));

        $message = 'مورد کارتابل بسته شد.';

        if ($generated['created'] && $generated['item'] !== null) {
            $message .= ' نوبت بعدی ایجاد شد: ' . $generated['item']->title . '.';
        }

        return redirect()
            ->route('work-items.index')
            ->with('success', $message);
    }

    /** Undo a closure. Mistakes happen and the audit keeps both events. */
    public function reopen(Request $request, WorkItem $workItem): RedirectResponse
    {
        if ($workItem->done_at === null) {
            return back()->with('error', 'این مورد باز است.');
        }

        $workItem->reopen();

        AuditRecorder::updated($workItem, ['state' => ['done', 'pending']],
            'بازکردن مورد کارتابل: ' . $workItem->title);

        return redirect()
            ->route('work-items.index')
            ->with('success', 'مورد کارتابل باز شد.');
    }

    /** Cancel an obligation that should not happen. Distinct from done. */
    public function cancel(Request $request, WorkItem $workItem): RedirectResponse
    {
        if ($workItem->done_at !== null) {
            return back()->with('error', 'مورد بسته‌شده را نمی‌توان لغو کرد؛ ابتدا آن را باز کنید.');
        }

        $data = $request->validate([
            'completion_notes' => ['required', 'string', 'max:2000'],
        ]);

        $workItem->forceFill([
            'state' => 'cancelled',
            'completion_notes' => $data['completion_notes'],
        ])->save();

        AuditRecorder::updated($workItem, ['state' => ['pending', 'cancelled']],
            'لغو مورد کارتابل: ' . $workItem->title);

        return redirect()
            ->route('work-items.index')
            ->with('success', 'مورد کارتابل لغو شد.');
    }

    /**
     * Move an obligation's due date.
     *
     * THE REQUIREMENT THIS ANSWERS
     * ----------------------------
     * §12: «اگر تاریخ سررسید تغییر کند، یادآور مربوط هم به‌روزرسانی شود» — if the due
     * date changes, the reminder must follow it. Before this method there was NO way
     * to change a due date at all: `WorkItemController` had index, show, complete,
     * reopen, cancel and store, and nothing else. The service handled a moved date
     * correctly and its tests proved it, but no route could move one, so the
     * requirement was true only for code no user could reach.
     *
     * WHAT ORDER THE WORK HAPPENS IN, AND WHY IT MATTERS
     * --------------------------------------------------
     * The date is saved FIRST, then `ensureFor()` reconciles. The other order —
     * reconcile against the old date, then save — leaves the reminder on the old
     * date whenever the save succeeds and the reconcile does not, and nobody notices
     * because the page redirected successfully.
     *
     * `ensureFor()` closes the open reminder and opens a new one for the new date.
     * That is deliberate rather than editing the existing row: the old reminder's
     * `dedupe_key` encodes the old date, so mutating its `due_date` would leave a row
     * that no future run can find again, and a second date change would create a
     * duplicate beside it.
     *
     * A done or cancelled item is refused rather than silently ignored: §12 says
     * those states stay untouched, and moving a deadline on a closed obligation is
     * an attempt to change history.
     */
    public function reschedule(Request $request, WorkItem $workItem): RedirectResponse
    {
        if ($workItem->done_at !== null || $workItem->state === 'cancelled') {
            return back()->with('error', 'تاریخ مورد بسته‌شده یا لغوشده قابل تغییر نیست.');
        }

        $data = $request->validate([
            'due_date' => ['required', 'string', 'max:10'],
        ]);

        $due = JalaliDate::parse($data['due_date']);

        if ($due === null) {
            return back()->withInput()->withErrors(['due_date' => 'تاریخ سررسید معتبر نیست.']);
        }

        $previous = $workItem->due_date === null
            ? null
            : CarbonImmutable::parse($workItem->due_date)->toDateString();

        $workItem->forceFill([
            'due_date' => $due->toDateString(),
        ])->save();

        /*
         * Reconcile against the saved row, not the in-memory copy: `ensureFor()` reads
         * `$item->due_date` and a stale attribute is exactly the bug this ordering
         * avoids.
         */
        $this->reminders->ensureFor($workItem->refresh());

        AuditRecorder::updated($workItem, ['due_date' => [$previous, $due->toDateString()]],
            'تغییر تاریخ سررسید مورد کارتابل: ' . $workItem->title);

        return redirect()
            ->route('work-items.show', $workItem)
            ->with('success', 'تاریخ سررسید و یادآور آن به‌روز شد.');
    }

    /** Create a one-off obligation on a project. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'kind' => ['required', Rule::in(array_keys(WorkItem::KINDS))],
            'due_date' => ['required', 'string', 'max:10'],
            'period' => ['nullable', 'string', 'max:16'],
            'recurrence' => ['nullable', 'string', 'max:16'],
        ]);

        // JalaliDate::parse returns null for an impossible date (1404/12/30 —
        // 1404 is not a leap year). Treating that as "no date" would create a
        // due-date-less obligation, so it is a validation error instead.
        $due = JalaliDate::parse($data['due_date']);

        if ($due === null) {
            return back()->withInput()->withErrors(['due_date' => 'تاریخ سررسید معتبر نیست.']);
        }

        /*
         * REQ-05.09 / §14 — «پس از تغییر تاریخ، یادآور تکراری ساخته نشود».
         *
         * TWO DEFECTS THIS CLOSES, both found by driving the real form twice.
         *
         * 1. WITH A PERIOD, the second click was an unhandled 500. The table's
         *    UNIQUE(project_id, kind, period) caught it, but as a database
         *    exception rather than a message — so the operator saw a stack-trace
         *    page and no way to tell whether the item had been created (it had).
         *
         * 2. WITHOUT A PERIOD, the guard did not exist at all. SQLite — like
         *    every SQL database — treats NULLs as distinct in a unique index, so
         *    `UNIQUE(project_id, kind, NULL)` never collides. Three clicks
         *    produced three identical work items, three entries in the cartable
         *    and three reminders for the same obligation.
         *
         * The generator (`GenerateWorkItems`) has its own existence check before
         * creating, which is why the scheduled path never showed this. The manual
         * path had none, and the two paths must agree about what "the same
         * obligation" means.
         *
         * A cancelled item does not count: cancelling is how an operator says
         * "this should not happen", so the same obligation must be creatable
         * again afterwards. Done items DO count — the obligation was discharged,
         * and creating it a second time would be a duplicate reminder for work
         * already finished.
         */
        $period = $data['period'] ?? null;

        $duplicate = WorkItem::query()
            ->where('project_id', (int) $data['project_id'])
            ->where('kind', $data['kind'])
            ->when(
                $period === null,
                fn ($q) => $q->whereNull('period'),
                fn ($q) => $q->where('period', $period),
            )
            ->where('state', '!=', 'cancelled')
            ->exists();

        if ($duplicate) {
            return back()
                ->withInput()
                ->withErrors([
                    'period' => 'برای این پروژه، یک مورد ' . (WorkItem::KINDS[$data['kind']] ?? $data['kind'])
                        . ' با همین دوره از قبل وجود دارد. برای ایجاد مورد جدید، دوره را عوض کنید.',
                ]);
        }

        $item = WorkItem::create([
            'project_id' => (int) $data['project_id'],
            'kind' => $data['kind'],
            'due_date' => $due->toDateString(),
            'period' => $data['period'] ?? null,
            'state' => 'pending',
            'recurrence' => $data['recurrence'] ?? null,
            'reminder_offset_days' => WorkItem::REMINDER_DAYS,
        ]);

        AuditRecorder::created($item, 'ایجاد مورد کارتابل: ' . $item->title);

        return redirect()
            ->route('work-items.index')
            ->with('success', 'مورد کارتابل ثبت شد.');
    }
}

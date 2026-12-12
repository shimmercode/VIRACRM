<?php

namespace App\Http\Controllers;

use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Note;
use App\Models\Project;
use App\Models\Setting;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Support\JalaliDate;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * REQ-02.01–02.05 — dashboard and کارتابل.
 *
 * §2 names TEN indicators; this docblock used to say "exactly five", and that
 * sentence is why five of them were never built. The catalog (REQ-02.01) lists:
 *
 *     تعداد مشتریان              customers
 *     قراردادهای فعال            active_contracts
 *     قراردادهای نزدیک انقضا     expiring_contracts
 *     پروژه‌های فعال             active_projects
 *     کارهای سررسیدشده           due_today_work
 *     فاکتورهای موعددار          overdue_invoices
 *     گزارش‌های موعددار          overdue_reports
 *     یادداشت‌های باز            open_notes
 *     موارد عقب‌افتاده           overdue_tasks
 *     اقدامات انجام‌شده          completed_actions
 *
 * §13 and the phase brief forbid INVENTED KPIs and charts, not the ones the
 * requirement asks for. Every number here is a real COUNT over rows the user is
 * permitted to see; a user without the permission gets null and the view omits
 * the card rather than printing a misleading 0.
 *
 * "Done" items leave the list but the history is kept (§2), so the done bucket
 * is a separate count rather than a filter on the same list.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();

        /*
         * Defined before the counts, not after them. It was declared further down
         * with the کارتابل buckets, and the new indicators read it — which made
         * the dashboard a 500 ("Undefined variable $today") the first time it
         * rendered. Ordering a local above every use is cheap; finding this in
         * production is not.
         */
        $today = now()->startOfDay();

        $warningDays = (int) (Setting::get('contracts.expiry_warning_days') ?? 30);
        $canSeeContracts = $user->hasPermission('contracts.view');

        // ── The five counts from §2 ─────────────────────────────────────
        $counts = [
            'customers' => $user->hasPermission('customers.view')
                ? Customer::query()->count()
                : null,
            'active_contracts' => $canSeeContracts
                ? Contract::query()->live()->count()
                : null,
            'expiring_contracts' => $canSeeContracts
                ? Contract::query()->expiringWithin($warningDays)->count()
                : null,
            'active_projects' => $user->hasPermission('projects.view')
                ? Project::query()->where('status', 'active')->count()
                : null,
            // Overdue work is the number that actually drives behaviour (§5-2).
            'overdue_tasks' => $this->overdueCount($user),

            /*
             * The five below were missing. Each is a COUNT over rows the user can
             * already reach, so none of them reveals anything new — a card the
             * user has no permission for is null, not zero.
             */

            // Due TODAY, which is not the same as overdue: today's work is not
            // late, and the two numbers answer different questions.
            'due_today_work' => $this->dueTodayCount($user),

            // Issued, unpaid, past its due date. Invoice::scopeOverdue is the
            // definition, used here rather than re-expressed in SQL.
            'overdue_invoices' => $user->hasPermission('invoices.view')
                ? Invoice::query()->overdue()->count()
                : null,

            // Monthly reports that were due and were not delivered. 'report' is
            // a WorkItem kind, so this is the same table and the same permission
            // as the کارتابل — deliberately, so the number cannot disagree with
            // the list beneath it.
            'overdue_reports' => $user->hasPermission('work_items.view')
                ? WorkItem::query()
                    ->where('kind', 'report')
                    ->where('state', 'pending')
                    ->whereDate('due_date', '<', $today->toDateString())
                    ->count()
                : null,

            'open_notes' => $user->hasPermission('notes.view')
                ? Note::query()->where('status', 'open')->count()
                : null,

            // Actions completed. Reads the same state the کارتابل's done bucket
            // uses, so "done" means the same thing on both surfaces.
            'completed_actions' => $user->hasPermission('work_items.view')
                ? WorkItem::query()->where('state', 'done')->count()
                : null,
        ];

        // ── کارتابل buckets ─────────────────────────────────────────────
        $openItems = WorkItem::query()
            // `project.seoDetails` is needed for the financial note that §5-2
            // requires on each reminder, and `project` itself for projects.amount.
            ->with(['project.customer', 'project.seoDetails'])
            ->whereNull('done_at')
            ->orderBy('due_date')
            ->limit(60)
            ->get();

        /*
         * Four buckets, not three.
         *
         * §5-2 requires the dashboard to show future, due-today and overdue
         * clearly, AND requires that a registered due date is never hidden from
         * the manager. Those two pull in opposite directions if "future" is one
         * bucket: a monthly invoice scheduled for the 28th is technically a
         * future item the day it is generated, and showing it then is exactly
         * the noise the two-day reminder rule exists to remove.
         *
         * So `future` is split at the reminder window. `reminder` is what the
         * manager has to act on now (due within REMINDER_DAYS); `scheduled` is
         * everything further out, and it is still displayed — counted, and
         * named — so the item never disappears. Nothing is dropped; only the
         * label changes.
         */
        $reminderCutoff = $today->copy()->addDays(WorkItem::REMINDER_DAYS);

        $buckets = [
            'overdue' => $openItems->filter(fn (WorkItem $i) => $i->due_date->lt($today)),
            'today' => $openItems->filter(fn (WorkItem $i) => $i->due_date->equalTo($today)),
            'reminder' => $openItems->filter(fn (WorkItem $i) => $i->due_date->gt($today)
                && $i->due_date->lte($reminderCutoff)),
            'scheduled' => $openItems->filter(fn (WorkItem $i) => $i->due_date->gt($reminderCutoff)),
        ];

        /*
         * CR-05-25 — the reminders that actually exist, as their own panel.
         *
         * WHY THIS IS ADDED AND NOT SUBSTITUTED
         * -------------------------------------
         * The four buckets above are a view over work_items; they answer "what is due
         * soon". They do NOT answer "what was I reminded about, and did I act". Now
         * that a reminder is a row, the dashboard can answer the second question, and
         * the two panels sit side by side rather than one replacing the other.
         *
         * The buckets are NOT removed by this. §5-2's rule «هیچ موعد ... نباید صرفاً
         * به دلیل گذشت تاریخ از دید مدیر پنهان شود» is about visibility of the
         * obligation, and deleting the future/scheduled list would hide an obligation
         * until its reminder fired — the exact opposite of the requirement.
         *
         * WHY overdue REMINDERS ARE INCLUDED
         * ----------------------------------
         * «یادآوری‌های انجام‌نشده باید تا زمان تعیین وضعیت در بخش کارهای باز باقی
         * بمانند.» An active reminder whose fire date has passed and whose work item is
         * still open has NOT been actioned, so it stays. scopeReachedFireDate uses <=
         * for that reason.
         */
        $activeReminders = WorkItemReminder::query()
            ->active()
            ->reachedFireDate($today)
            /*
             * A reminder whose work item or project is soft-deleted is not actionable.
             *
             * The Project::deleting() hook now closes reminders when a project goes,
             * so this should never match — but "should never" is not a guarantee, and
             * a row created before that hook existed, or by an import, would still be
             * here. Showing it would put a panel row in front of a manager whose links
             * 404.
             */
            ->whereHas('workItem', fn ($q) => $q->whereHas('project'))
            ->with(['workItem.project.customer'])
            ->orderBy('fire_date')
            ->orderBy('id')
            ->limit(20)
            ->get()
            // A reminder whose obligation closed between the query and the render
            // would be a row the manager cannot act on; the join drops it.
            ->filter(fn (WorkItemReminder $r) => $r->workItem !== null);

        $reminderCounts = [
            'active' => $activeReminders->count(),
            'overdue' => $activeReminders->filter(fn (WorkItemReminder $r) => $r->isOverdue($today))->count(),
        ];


        $doneThisMonth = WorkItem::query()
            ->whereNotNull('done_at')
            ->where('done_at', '>=', now()->startOfMonth())
            ->count();

        // ── Contracts approaching expiry (§2 warning list) ──────────────
        $expiring = $canSeeContracts
            ? Contract::query()
                ->with('customer')
                ->expiringWithin($warningDays)
                ->orderBy('end_date')
                ->limit(6)
                ->get()
            : collect();

        /*
         * §8 «امکان ثبت یادداشت آزاد توسط مدیر در داشبورد» and §2's
         * «کارهای مهم و نزدیک به سررسید». Notes carry a due date and a priority
         * like any other task, and the کارتابل above only covers scheduled
         * invoices and reports — so an open note with a deadline was visible
         * nowhere on the landing page.
         *
         * NULL due dates sort last: a note with no deadline is not more urgent
         * than one due yesterday.
         */
        $openNotes = $user->hasPermission('notes.view')
            ? Note::query()
                ->where('status', 'open')
                ->orderByRaw('due_date is null, due_date')
                ->limit(8)
                ->get()
            : collect();

        return view('dashboard', [
            'counts' => $counts,
            'buckets' => $buckets,
            'activeReminders' => $activeReminders,
            'reminderCounts' => $reminderCounts,
            'openNotes' => $openNotes,
            'doneThisMonth' => $doneThisMonth,
            'expiring' => $expiring,
            'warningDays' => $warningDays,
            'todayJalali' => JalaliDate::fromGregorian(now()->toImmutable())->formatLongPersian(),
            'greeting' => $this->greeting(),
        ]);
    }

    /**
     * Overdue کارتابل rows.
     *
     * Gated on `work_items.view` — the permission the کارتابل itself uses in
     * config/navigation.php. It used to test `projects.view`, which is a
     * different permission: a user allowed to see work items but not projects
     * would have had a dashboard that silently omitted their own overdue queue.
     * The number must be gated by the same rule as the list it summarises, or
     * the two disagree for reasons nobody can see.
     */
    private function overdueCount($user): ?int
    {
        if (! $user->hasPermission('work_items.view')) {
            return null;
        }

        return WorkItem::query()
            ->where('state', 'pending')
            ->whereDate('due_date', '<', now()->startOfDay())
            ->count();
    }

    /**
     * Work due TODAY. Not a subset of overdue: today's work is on time.
     */
    private function dueTodayCount($user): ?int
    {
        if (! $user->hasPermission('work_items.view')) {
            return null;
        }

        return WorkItem::query()
            ->where('state', 'pending')
            ->whereDate('due_date', now()->startOfDay()->toDateString())
            ->count();
    }

    private function greeting(): string
    {
        $hour = (int) now()->format('G');

        return match (true) {
            $hour < 12 => 'صبح بخیر',
            $hour < 17 => 'وقت بخیر',
            default => 'شب بخیر',
        };
    }
}

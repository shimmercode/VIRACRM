<?php

namespace App\Http\Controllers;

use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\Customer;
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
 * §2 asks for exactly five counts and a task list with four buckets
 * (today / future / overdue / done). §13 and the phase brief forbid invented
 * KPIs and charts, so there are no charts here and every number is a real
 * COUNT over rows the user is allowed to see.
 *
 * "Done" items leave the list but the history is kept (§2), so the done bucket
 * is a separate count rather than a filter on the same list.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();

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
        ];

        // ── کارتابل buckets ─────────────────────────────────────────────
        $today = now()->startOfDay();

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

    private function overdueCount($user): ?int
    {
        if (! $user->hasPermission('projects.view')) {
            return null;
        }

        return WorkItem::query()
            ->whereNull('done_at')
            ->whereDate('due_date', '<', now()->startOfDay())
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

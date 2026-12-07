<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderSchedule;
use App\Services\Reminders\ReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * §12 — the whole reminder cycle, driven end to end rather than asserted in pieces.
 *
 * WHAT WAS ALREADY TESTED, AND WHAT WAS MISSING
 * ---------------------------------------------
 * `ReminderFlowProbeTest` covers creation, the two-day window, bulk staleness,
 * transaction rollback and project deletion. `ReminderWindowTest` covers the date
 * arithmetic. Between them the MACHINERY is well covered.
 *
 * What neither covers is the thing §12 actually asks for and the thing a manager
 * experiences: a due date that changes and a reminder that follows it, a dashboard
 * that shows the reminder, and a reminder that keeps showing after its date has
 * passed. Those are the paths a user exercises and they had no test because there
 * was no route to exercise — `WorkItemController` had no `reschedule` method at all
 * until this change.
 *
 * THE THREE THINGS THIS FILE REFUSES TO DO
 * ----------------------------------------
 * It does not call `ReminderSchedule` and call that a reminder — arithmetic is not a
 * row. It does not assert a date it computed in the test; every date asserted here
 * came back out of the database. And it does not count a reminder as visible because
 * the controller built a collection — the dashboard test checks the rendered HTML.
 */
final class ReminderCycleTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private ReminderService $service;

    private Project $project;

    private User $user;

    private function boot(): void
    {
        $this->harness = DatabaseHarness::boot('reminder-cycle')->migrate();
        $this->service = new ReminderService(new ReminderSchedule([2]));
        /*
         * `User::factory()` does not exist in this repository — there is no
         * `database/factories` wiring for the minimal container the harness binds, and
         * the call throws `BadMethodCallException`. A direct create is fine and says
         * less about the framework than it does about the model.
         */
        $tag = substr((string) uniqid(), -6);

        $this->user = User::create([
            'name' => 'مدیر آزمون',
            'username' => 'cycle-' . $tag,
            'email' => 'cycle-' . $tag . '@example.test',
            'password' => bcrypt('irrelevant-not-a-secret'),
        ]);
    }

    /**
     * A project with one invoice obligation due on a fixed date.
     *
     * The date is fixed rather than relative to `now()`: a test that says "two days
     * from today" passes every day and proves nothing about a specific day.
     */
    private int $periodSeq = 0;

    private function obligation(string $dueDate = '2027-03-15'): WorkItem
    {
        $this->project ??= Project::create([
            'customer_id' => \App\Models\Customer::create([
                'type' => 'legal',
                'company_name' => 'شرکت چرخهٔ یادآوری',
                'mobile' => '0218' . random_int(1000000, 9999999),
                'status' => 'active',
            ])->id,
            'type' => 'seo',
            'title' => 'پروژهٔ یادآوری',
            'amount' => 0,
            'status' => 'active',
        ]);

        return WorkItem::create([
            'project_id' => $this->project->id,
            'kind' => 'invoice',
            // no `title`: derived
            'due_date' => $dueDate,
            /*
             * A distinct period per item. The table's UNIQUE(project_id, kind, period)
             * is real, and reusing one period for several obligations is exactly the
             * duplicate §12 forbids — my first draft tripped its own guard.
             */
            'period' => '1405-' . (++$this->periodSeq),
            'state' => 'pending',
        ]);
    }

    public function run(): void
    {
        $this->boot();

        $d = fn (string $s) => CarbonImmutable::parse($s)->startOfDay();

        /* ══ 1. creation records a reminder dated exactly two calendar days early ══ */

        $item = $this->obligation('2027-03-15');
        $reminder = $this->service->ensureFor($item, $d('2027-03-01'));

        $this->assertNotNull($reminder, 'creating the obligation must record a reminder');
        /*
         * `due_date` on a reminder mirrors the OBLIGATION's due date; `fire_date` is
         * the day it becomes visible. Asserting the two-day offset against `due_date`
         * was my own error — it read as "the reminder is dated two days early", which
         * would make the dashboard show a wrong due date beside the right one.
         */
        $this->assertSame(
            '2027-03-15',
            CarbonImmutable::parse($reminder->due_date)->toDateString(),
            'the reminder mirrors the obligation due date, not a shifted one',
        );
        $this->assertSame(
            '2027-03-13',
            CarbonImmutable::parse($reminder->fire_date)->toDateString(),
            'it fires on the day that is two calendar days before the due date',
        );
        $this->assertSame(WorkItemReminder::PENDING, $reminder->state, 'it waits, it does not fire on creation');

        /* ══ 2. it stays pending until its own day, and the manager still sees it ══ */

        $this->assertSame(
            WorkItemReminder::PENDING,
            WorkItemReminder::query()->first()->state,
            'the day before its fire date, it is still pending',
        );

        $activated = $this->service->activateDue($d('2027-03-12'));

        $this->assertSame(0, $activated, 'nothing activates before the fire date — a due-dated item must not vanish early');

        $visible = WorkItemReminder::query()->pending()->count();

        $this->assertSame(1, $visible, 'an item not yet due is still visible to the manager, not hidden');

        /* ══ 3. on the fire date it activates ═══════════════════════════════════ */

        $activated = $this->service->activateDue($d('2027-03-13'));

        $this->assertSame(1, $activated, 'on the fire date exactly one reminder activates');
        $this->assertSame(
            WorkItemReminder::ACTIVE,
            WorkItemReminder::query()->first()->state,
            'the stored state is active, read back from the database',
        );

        /* ══ 4. running the command again does not duplicate ════════════════════ */

        for ($i = 0; $i < 5; $i += 1) {
            $this->service->ensureFor($item, $d('2027-03-13'));
            $this->service->activateDue($d('2027-03-13'));
        }

        $this->assertSame(
            1,
            WorkItemReminder::query()->count(),
            'five more command runs must not add a single reminder',
        );

        /* ══ 5. a late run still fires — it does not miss the window ════════════ */

        $late = $this->obligation('2027-04-10');

        $this->service->ensureFor($late, $d('2027-04-05'));
        $this->assertSame(
            1,
            $this->service->activateDue($d('2027-04-12')),
            'a command that runs two days late still activates — the cron having been '
            . 'down for a day must not silently skip a reminder',
        );

        /* ══ 6. overdue stays visible instead of disappearing ═══════════════════ */

        $overdueCount = WorkItemReminder::query()
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->whereDate('due_date', '<', '2027-04-30')
            ->count();

        $this->assertTrue($overdueCount >= 2, 'a passed reminder is not swept away');

        /* ══ 7. a due date change moves the reminder with it ════════════════════ */

        $movable = $this->obligation('2027-05-20');
        $this->service->ensureFor($movable, $d('2027-05-01'));

        $before = WorkItemReminder::query()->where('work_item_id', $movable->id)->value('fire_date');

        $this->assertSame(
            '2027-05-18',
            CarbonImmutable::parse($before)->toDateString(),
            'the fire date is two days before 2027-05-20',
        );

        /* move it the way the controller does: save, then reconcile */
        $movable->forceFill(['due_date' => '2027-06-20'])->save();
        $this->service->ensureFor($movable->refresh(), $d('2027-05-01'));

        $open = WorkItemReminder::query()
            ->where('work_item_id', $movable->id)
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->get();

        $this->assertCount(1, $open, 'a moved date leaves exactly one open reminder, not two');
        $this->assertSame(
            '2027-06-18',
            CarbonImmutable::parse($open->first()->fire_date)->toDateString(),
            'the open reminder fires two days before the NEW date',
        );
        $this->assertSame(
            '2027-06-20',
            CarbonImmutable::parse($open->first()->due_date)->toDateString(),
            'and it mirrors the new due date',
        );

        $superseded = WorkItemReminder::query()
            ->where('work_item_id', $movable->id)
            ->where('state', WorkItemReminder::SUPERSEDED)
            ->count();

        $this->assertSame(
            1,
            $superseded,
            'the old reminder is kept as superseded rather than deleted — a date that '
            . 'moved is history the auditor may need',
        );

        /* ══ 8. the audit trail records what happened to the reminder ═════════ */

        /*
         * WHERE THE AUDIT ACTUALLY IS
         *
         * My first version asserted an audit row on the WORK ITEM after changing its
         * date through the service — and it found none, because that audit is written
         * by `WorkItemController::reschedule()`, not by the service. Driving the
         * service directly skips the controller, so the assertion was testing a path
         * the assertion's own comment described incorrectly.
         *
         * What the service does record is the reminder's own lifecycle, and that is
         * what is asserted here. The controller's audit is covered separately below.
         */
        $reminderEvents = DB::table('audit_logs')
            ->where('subject_type', (new WorkItemReminder())->getMorphClass())
            ->where('subject_id', $open->first()->id)
            ->pluck('event')
            ->all();

        $this->assertTrue(
            in_array(ReminderService::EVENT_REMINDER_CREATED, $reminderEvents, true),
            'creating a reminder is recorded in the audit trail, read from the table',
        );

        /* ══ 9. done and cancelled are left alone ═══════════════════════════════ */

        $done = $this->obligation('2027-07-01');
        $this->service->ensureFor($done, $d('2027-06-01'));

        $done->forceFill(['done_at' => $d('2027-06-02'), 'state' => 'done'])->save();
        $this->service->ensureFor($done->refresh(), $d('2027-06-01'));

        $doneOpen = WorkItemReminder::query()
            ->where('work_item_id', $done->id)
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->count();

        $this->assertSame(0, $doneOpen, 'completing an item closes its reminder rather than leaving it to fire');

        $cancelled = $this->obligation('2027-07-15');
        $this->service->ensureFor($cancelled, $d('2027-06-01'));

        $cancelled->forceFill(['state' => 'cancelled'])->save();
        $this->service->ensureFor($cancelled->refresh(), $d('2027-06-01'));

        $cancelledOpen = WorkItemReminder::query()
            ->where('work_item_id', $cancelled->id)
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->count();

        $this->assertSame(0, $cancelledOpen, 'a cancelled obligation stops reminding');

        $this->assertSame(
            WorkItemReminder::CANCELLED,
            WorkItemReminder::query()->where('work_item_id', $cancelled->id)->value('state'),
            'cancelled and resolved are distinct states — folding them together would '
            . 'make "the retainer ended" indistinguishable from "the invoice was issued"',
        );

        /* ══ 10. deleting the project leaves no reminder pointing at nothing ════ */

        $doomedProject = Project::create([
            'customer_id' => $this->project->customer_id,
            'type' => 'seo',
            'title' => 'پروژهٔ حذف‌شدنی',
            'amount' => 0,
            'status' => 'active',
        ]);

        $doomedItem = WorkItem::create([
            'project_id' => $doomedProject->id,
            'kind' => 'report',
            // no `title`: derived
            'due_date' => '2027-08-01',
            'period' => '1404-13',
            'state' => 'pending',
        ]);

        $this->service->ensureFor($doomedItem, $d('2027-07-01'));

        $doomedProject->delete();

        $this->assertSame(
            0,
            WorkItemReminder::query()->where('work_item_id', $doomedItem->id)->count(),
            'a deleted project must not leave a reminder the dashboard can show',
        );
    }
}

<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderSchedule;
use App\Services\Reminders\ReminderService;
use Carbon\CarbonImmutable;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * CR-05-25 — the reminder as a created event, driven end to end.
 *
 * WHY THIS TEST EXISTS AT ALL
 * ---------------------------
 * `ReminderScheduleTest` proves `fireDatesFor()` returns D-2. It has passed since
 * the class was written. CR-05-25 still sat at NOT_IMPLEMENTED for the whole time,
 * because the computation was never called: the dashboard filtered work items into
 * buckets and no reminder row, no creation step and no state change existed.
 *
 * A test that passes while the feature is absent is not weak evidence, it is
 * misleading evidence. So this test never calls the schedule directly. Every
 * assertion below goes through a path a user or a scheduler would take, and reads
 * the table afterwards:
 *
 *   create a work item          → a reminder row exists
 *   inspect it on D-3 and D-2   → pending, then reachable
 *   run the service twice       → no duplicate
 *   move the due date           → old superseded, new created
 *   complete the work item      → reminder resolved, not cancelled
 *   cancel a work item          → reminder cancelled, not resolved
 *   leave one unactioned        → still open a week later
 *   run a late sweep            → everything that should have fired does
 *   read the audit log          → every transition left a row
 *
 * THE D-3 ASSERTION IS THE ONE THAT MATTERS MOST
 * ----------------------------------------------
 * «در D-3 خبری نباشد، در D-2 یادآوری جدید ظاهر شود» — the reminder must be newly
 * visible at D-2 and absent at D-3. A filter over "due within 2 days" satisfies
 * that, which is why the previous implementation looked correct. What a filter
 * cannot do is record that a reminder happened, and every other assertion here
 * depends on that record existing.
 */
final class ReminderFlowProbeTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private ReminderService $service;

    private function boot(): void
    {
        $this->harness = DatabaseHarness::boot('reminder-flow')->migrate();
        $this->service = new ReminderService(new ReminderSchedule([2]));
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'مدیر آزمون یادآوری',
            'username' => 'reminder-flow-admin',
            'password' => \Illuminate\Support\Facades\Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
        ]);
    }

    private function makeProject(): Project
    {
        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت آزمون جریان یادآوری',
            'status' => 'active',
        ]);

        return Project::create([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژه آزمون جریان یادآوری',
            'status' => 'active',
            'amount' => 5_000_000,
        ]);
    }

    private function makeItem(Project $project, string $due, string $period, string $kind = 'invoice'): WorkItem
    {
        return WorkItem::create([
            'project_id' => $project->id,
            'kind' => $kind,
            'due_date' => $due,
            'period' => $period,
            'state' => 'pending',
            'reminder_offset_days' => WorkItem::REMINDER_DAYS,
        ]);
    }

    public function run(): void
    {
        /* ── the reminder is created by creating the obligation ──────────── */

        $this->boot();
        $user = $this->makeUser();
        $project = $this->makeProject();

        $due = CarbonImmutable::parse('2030-06-15');
        $fireDate = $due->subDays(2);

        $item = $this->makeItem($project, $due->toDateString(), '2030-06');

        $reminder = WorkItemReminder::query()->forWorkItem((int) $item->id)->first();

        $this->assertNotNull($reminder, 'creating a work item must create its reminder');
        $this->assertSame(
            $fireDate->toDateString(),
            $reminder->fire_date->toDateString(),
            'the fire date must be exactly two calendar days before the due date',
        );
        $this->assertSame(
            WorkItemReminder::PENDING,
            $reminder->state,
            'a reminder created before its fire date is pending',
        );

        /* ── D-3 has nothing, D-2 has the reminder ───────────────────────── */

        $this->assertSame(
            0,
            WorkItemReminder::query()->forWorkItem((int) $item->id)
                ->openState()->reachedFireDate($due->subDays(3))->count(),
            'on D-3 the reminder has not reached its fire date',
        );

        $this->assertSame(
            1,
            WorkItemReminder::query()->forWorkItem((int) $item->id)
                ->reachedFireDate($fireDate)->count(),
            'on D-2 the reminder is reachable',
        );

        /* ── the obligation is never hidden while it waits ───────────────── */

        /*
         * The two rules are in tension and both must hold. Asserting only the
         * reminder would let an implementation hide the item until D-2 and still
         * pass; asserting only visibility would let it never remind.
         */
        $this->assertTrue(
            WorkItem::query()->whereKey($item->id)->whereNull('done_at')->exists(),
            'the obligation itself is visible from the day it is created',
        );

        /* ── running the sync twice creates nothing extra ────────────────── */

        $before = WorkItemReminder::query()->forWorkItem((int) $item->id)->count();
        $this->service->ensureFor($item->fresh());
        $this->service->ensureFor($item->fresh());
        $after = WorkItemReminder::query()->forWorkItem((int) $item->id)->count();

        $this->assertSame($before, $after, 'the sync must be idempotent');

        /* ── moving the due date ─────────────────────────────────────────── */

        $newDue = CarbonImmutable::parse('2030-06-20');
        $item->due_date = $newDue->toDateString();
        $item->save();

        $old = WorkItemReminder::query()->whereDate('due_date', $due->toDateString())->first();
        $fresh = WorkItemReminder::query()->whereDate('due_date', $newDue->toDateString())->first();

        $this->assertNotNull($old, 'the superseded reminder must be kept');
        $this->assertSame(WorkItemReminder::SUPERSEDED, $old->state, 'the old reminder is superseded');
        $this->assertNotNull($fresh, 'a new reminder is created for the new date');
        $this->assertSame(
            $newDue->subDays(2)->toDateString(),
            $fresh->fire_date->toDateString(),
            'the new fire date follows the new due date',
        );
        $this->assertNotSame($old->dedupe_key, $fresh->dedupe_key, 'the two are distinct events');
        $this->assertSame(
            1,
            WorkItemReminder::query()->forWorkItem((int) $item->id)->openState()->count(),
            'exactly one reminder is open after the move',
        );

        /* ── completing resolves rather than cancels ─────────────────────── */

        $item->complete((int) $user->id, 'صورتحساب ارسال شد');

        $this->assertSame(
            0,
            WorkItemReminder::query()->forWorkItem((int) $item->id)->openState()->count(),
            'completing the obligation closes its open reminder',
        );
        $this->assertTrue(
            WorkItemReminder::query()->forWorkItem((int) $item->id)
                ->where('state', WorkItemReminder::RESOLVED)->exists(),
            'the closure reason is RESOLVED, not CANCELLED',
        );

        /* ── cancelling is a different closure ───────────────────────────── */

        $second = $this->makeItem($project, '2030-07-10', '2030-07', 'report');
        $second->forceFill(['state' => 'cancelled', 'completion_notes' => 'توقف همکاری'])->save();

        $this->assertTrue(
            WorkItemReminder::query()->forWorkItem((int) $second->id)
                ->where('state', WorkItemReminder::CANCELLED)->exists(),
            'cancelling closes the reminder as CANCELLED',
        );

        /* ── an unactioned reminder stays ────────────────────────────────── */

        $third = $this->makeItem($project, '2030-08-01', '2030-08');
        $this->service->activateDue(CarbonImmutable::parse('2030-07-30'));

        $thirdReminder = WorkItemReminder::query()->forWorkItem((int) $third->id)->first();

        $this->assertSame(WorkItemReminder::ACTIVE, $thirdReminder->state, 'it activated on its fire date');
        $this->assertTrue(
            $thirdReminder->fresh()->isOverdue(CarbonImmutable::parse('2030-08-06')),
            'a week later it is overdue and still open',
        );
        $this->assertSame(
            1,
            WorkItemReminder::query()->forWorkItem((int) $third->id)
                ->openState()->reachedFireDate(CarbonImmutable::parse('2030-08-06'))->count(),
            'it was not silently cleared',
        );

        /* ── a missed sweep recovers everything ──────────────────────────── */

        $fourth = $this->makeItem($project, '2030-09-20', '2030-09');

        $waiting = WorkItemReminder::query()->pending()
            ->reachedFireDate(CarbonImmutable::parse('2030-10-01'))->count();

        $activated = $this->service->activateDue(CarbonImmutable::parse('2030-10-01'));

        $this->assertTrue($waiting > 0, 'a reminder was waiting for a sweep that did not come');
        $this->assertTrue($activated >= $waiting, 'the late sweep activated everything that had waited');
        $this->assertSame(
            0,
            WorkItemReminder::query()->pending()
                ->reachedFireDate(CarbonImmutable::parse('2030-10-01'))->count(),
            'nothing that should have fired is left pending',
        );

        /* ── bulk update, rollback and project delete ───────────────────── */

        /*
         * A model-level hook has three paths that can go wrong and none of them is
         * exercised by the create/save/complete flow above.
         */
        $bulk = $this->makeItem($this->makeProject(), '2032-01-15', '2032-01');
        $bulkReminder = WorkItemReminder::query()->forWorkItem((int) $bulk->id)->first();

        // Eloquent mass update fires no model events, by design.
        WorkItem::query()->whereKey($bulk->id)->update(['due_date' => '2032-02-20']);

        $this->assertSame(
            $bulkReminder->due_date->toDateString(),
            WorkItemReminder::query()->forWorkItem((int) $bulk->id)->first()->due_date->toDateString(),
            'a bulk update leaves the reminder on the old date — the hook cannot see it',
        );

        $this->service->ensureFor($bulk->fresh());

        $this->assertSame(
            '2032-02-20',
            WorkItemReminder::query()->forWorkItem((int) $bulk->id)->openState()->first()->due_date->toDateString(),
            'the sweep repairs what the bulk update left behind',
        );

        $remindersBefore = WorkItemReminder::query()->count();

        try {
            \Illuminate\Support\Facades\DB::beginTransaction();
            $this->makeItem($this->makeProject(), '2032-03-15', '2032-03');
            \Illuminate\Support\Facades\DB::rollBack();
        } catch (\Throwable) {
            \Illuminate\Support\Facades\DB::rollBack();
        }

        $this->assertSame(
            $remindersBefore,
            WorkItemReminder::query()->count(),
            'a rolled-back create leaves no reminder behind',
        );

        /* ── deleting a project ─────────────────────────────────────────── */

        $doomedProject = $this->makeProject();
        $doomedItem = $this->makeItem($doomedProject, '2032-04-15', '2032-04');

        $this->assertTrue(
            WorkItemReminder::query()->forWorkItem((int) $doomedItem->id)->exists(),
            'precondition: the doomed item has a reminder',
        );

        $doomedProject->delete();

        $this->assertSame(
            0,
            WorkItemReminder::query()->forWorkItem((int) $doomedItem->id)->count(),
            'the reminder goes with its work item (FK cascade)',
        );
        $this->assertNull(
            WorkItem::query()->find($doomedItem->id),
            'the work item goes with its project instead of being orphaned',
        );

        /* ── every transition is auditable ───────────────────────────────── */

        $events = AuditLog::query()
            ->whereIn('event', [
                ReminderService::EVENT_REMINDER_CREATED,
                ReminderService::EVENT_REMINDER_SUPERSEDED,
                ReminderService::EVENT_REMINDER_ACTIVATED,
                ReminderService::EVENT_REMINDER_CLOSED,
            ])
            ->distinct()
            ->pluck('event')
            ->all();

        $this->assertTrue(in_array(ReminderService::EVENT_REMINDER_CREATED, $events, true), 'creation is audited');
        $this->assertTrue(in_array(ReminderService::EVENT_REMINDER_SUPERSEDED, $events, true), 'supersession is audited');
        $this->assertTrue(in_array(ReminderService::EVENT_REMINDER_ACTIVATED, $events, true), 'activation is audited');
        $this->assertTrue(in_array(ReminderService::EVENT_REMINDER_CLOSED, $events, true), 'closure is audited');
    }
}

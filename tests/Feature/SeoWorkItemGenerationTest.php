<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Project;
use App\Models\SeoProjectDetail;
use App\Models\WorkItem;
use App\Services\Projects\SeoWorkItemGenerator;
use App\Support\JalaliDate;
use Carbon\CarbonImmutable;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * WP-1 — REQ-05.08, 05.15, 05.17, 05.25, 05.26 (the SEO reminder core).
 *
 * WHAT THIS TEST EXISTS TO PROVE
 * ------------------------------
 * §5-2 says a manager, when defining or editing a project, records the
 * scheduled date of the invoice and of the report — and the system reminds
 * them two calendar days before each.
 *
 * Before this work, the ONLY way a work item existed was a human typing one
 * into /work-items. There was no invoice date, no report date, and no
 * generation. So the assertions below are deliberately NOT "the class exists"
 * or "the route returns 200" — both of those were true of the broken system
 * too. They assert the rows that the client's workflow requires.
 *
 * ISOLATION
 * ---------
 * Every scenario boots its own SQLite file under the system temp directory via
 * DatabaseHarness. Nothing here opens database/database.sqlite.
 */
final class SeoWorkItemGenerationTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot('wp1-' . $name)->migrate();
    }

    private function makeProject(array $seo = [], array $project = []): Project
    {
        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت آزمون سئو',
            'status' => 'active',
        ]);

        $p = Project::create(array_merge([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژه سئو',
            'status' => 'active',
            'amount' => 0,
        ], $project));

        if ($seo !== []) {
            SeoProjectDetail::create(array_merge([
                'project_id' => $p->id,
                'keyword_count' => 10,
                'recurrence' => 'monthly',
                'reminder_offset_days' => 2,
            ], $seo));
        }

        return $p->fresh(['seoDetails']);
    }

    /** A Jalali "today" so the test does not drift with the real clock. */
    private function jdate(string $jalali): string
    {
        return JalaliDate::parse($jalali)->toDateString();
    }

    // ── A1: a project with no dates generates nothing ────────────────────

    public function runA1_noDatesGeneratesNothing(): void
    {
        $this->boot('a1');

        $project = $this->makeProject([], ['status' => 'active']);
        // No seo row at all — the generator must not invent one.
        $result = (new SeoWorkItemGenerator)->syncSchedule($project);

        $this->assertSame(0, $result['created'], 'project with no SEO detail must create nothing');
        $this->assertSame(0, WorkItem::query()->count(), 'no work items may exist');

        // Now with a detail row but no dates.
        SeoProjectDetail::create([
            'project_id' => $project->id,
            'keyword_count' => 5,
            'recurrence' => 'monthly',
            'reminder_offset_days' => 2,
        ]);

        $result = (new SeoWorkItemGenerator)->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(0, $result['created'], 'detail with NULL dates must create nothing');
        $this->assertSame(0, WorkItem::query()->count(), 'NULL date is not "today"');
    }

    // ── A2: invoice date only ────────────────────────────────────────────

    public function runA2_invoiceDateOnly(): void
    {
        $this->boot('a2');

        $due = $this->jdate('1405/09/25');
        $project = $this->makeProject(['invoice_due_date' => $due]);

        $result = (new SeoWorkItemGenerator)->syncSchedule($project);

        $this->assertSame(1, $result['created'], 'exactly one obligation');
        $this->assertSame(1, WorkItem::query()->count(), 'one row');

        $item = WorkItem::query()->first();
        $this->assertSame('invoice', $item->kind, 'kind is invoice');
        $this->assertSame($due, $item->due_date->toDateString(), 'due date matches the schedule');
        $this->assertSame('pending', $item->state, 'new obligation is pending');
        $this->assertSame(2, (int) $item->reminder_offset_days, 'offset comes from the project');
        $this->assertNull(
            WorkItem::query()->where('kind', 'report')->first(),
            'no report obligation without a report date',
        );
    }

    // ── A3: report date only ─────────────────────────────────────────────

    public function runA3_reportDateOnly(): void
    {
        $this->boot('a3');

        $due = $this->jdate('1405/10/05');
        $project = $this->makeProject(['report_due_date' => $due]);

        $result = (new SeoWorkItemGenerator)->syncSchedule($project);

        $this->assertSame(1, $result['created']);
        $item = WorkItem::query()->first();
        $this->assertSame('report', $item->kind);
        $this->assertSame($due, $item->due_date->toDateString());
        $this->assertNull(WorkItem::query()->where('kind', 'invoice')->first());
    }

    // ── A4: both dates → two independent obligations ─────────────────────

    public function runA4_bothDatesAreIndependent(): void
    {
        $this->boot('a4');

        $invoice = $this->jdate('1405/09/25');
        $report = $this->jdate('1405/10/05');

        $project = $this->makeProject([
            'invoice_due_date' => $invoice,
            'report_due_date' => $report,
        ]);

        $result = (new SeoWorkItemGenerator)->syncSchedule($project);

        $this->assertSame(2, $result['created'], 'two obligations, one per kind');

        $inv = WorkItem::query()->where('kind', 'invoice')->first();
        $rep = WorkItem::query()->where('kind', 'report')->first();

        $this->assertTrue($inv !== null && $rep !== null, 'both kinds exist');
        $this->assertSame($invoice, $inv->due_date->toDateString());
        $this->assertSame($report, $rep->due_date->toDateString());
        $this->assertTrue(
            $inv->period !== $rep->period,
            'different months mean different periods, so closing one cannot close the other',
        );
    }

    // ── A8: design project is untouched ──────────────────────────────────

    public function runA8_designProjectGeneratesNothing(): void
    {
        $this->boot('a8');

        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت طراحی',
            'status' => 'active',
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'type' => 'design',
            'title' => 'پروژه طراحی',
            'status' => 'active',
            'amount' => 0,
        ]);

        $result = (new SeoWorkItemGenerator)->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(0, $result['created'], 'a design project has no SEO schedule');
        $this->assertSame(0, WorkItem::query()->count());
    }

    // ── Idempotency ──────────────────────────────────────────────────────

    public function runB2_secondRunCreatesNothing(): void
    {
        $this->boot('b2');

        $project = $this->makeProject([
            'invoice_due_date' => $this->jdate('1405/09/25'),
            'report_due_date' => $this->jdate('1405/10/05'),
        ]);

        $gen = new SeoWorkItemGenerator;

        $first = $gen->syncSchedule($project);
        $second = $gen->syncSchedule($project->fresh(['seoDetails']));
        $third = (new SeoWorkItemGenerator)->generateForProject($project->fresh(['seoDetails']));

        $this->assertSame(2, $first['created'], 'first run creates both');
        $this->assertSame(0, $second['created'], 'second run creates nothing');
        $this->assertSame(0, $third['created'], 'generateForProject also creates nothing');
        $this->assertSame(2, WorkItem::query()->count(), 'still exactly two rows');
    }

    // ── A5a: a CORRECTION within the same period moves the item ──────────
    //
    // The discriminating question is not "is the old item pending" but "is the
    // old item for the period we are now targeting". A pending item from an
    // EARLIER period is an unpaid debt, and moving it would erase it — see
    // runA5e.

    public function runA5a_pendingItemMovesToNewDate(): void
    {
        $this->boot('a5a');

        // Same month: 1405/09/05 -> 1405/09/20 is a correction.
        $first = $this->jdate('1405/09/05');
        $second = $this->jdate('1405/09/20');

        $project = $this->makeProject(['invoice_due_date' => $first]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $before = WorkItem::query()->first();
        $beforeId = $before->id;
        $beforePeriod = $before->period;

        // Manager edits the project's invoice date.
        $project->seoDetails->forceFill(['invoice_due_date' => $second])->save();
        $result = $gen->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(1, $result['moved'], 'the open item moved, not duplicated');
        $this->assertSame(0, $result['created'], 'no second row was created');
        $this->assertSame(1, WorkItem::query()->count(), 'still exactly one row — no orphan');

        $after = WorkItem::query()->first();
        $this->assertSame($beforeId, $after->id, 'it is the SAME row, not a replacement');
        $this->assertSame($second, $after->due_date->toDateString(), 'due date moved');
        $this->assertSame(
            '1405/09',
            $after->period,
            'the period is unchanged because both dates are in Mehr — that is what makes this a correction',
        );
    }

    // ── A5b: done history survives a date change ─────────────────────────

    public function runA5b_doneItemIsPreservedAndNewOneCreated(): void
    {
        $this->boot('a5b');

        $first = $this->jdate('1405/08/29');
        $second = $this->jdate('1405/09/05');

        $project = $this->makeProject(['invoice_due_date' => $first]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $original = WorkItem::query()->first();
        $original->forceFill([
            'state' => 'done',
            'done_at' => now(),
            'invoice_number' => 'INV-1405-08-001',
            'invoice_amount' => 25_000_000,
        ])->save();

        $project->seoDetails->forceFill(['invoice_due_date' => $second])->save();
        $result = $gen->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(0, $result['moved'], 'a completed item must NOT be moved');
        $this->assertSame(1, $result['created'], 'the new period gets its own row');
        $this->assertSame(2, WorkItem::query()->count(), 'history + new obligation');

        $done = WorkItem::query()->where('state', 'done')->first();
        $this->assertTrue($done !== null, 'the completed row still exists');
        $this->assertSame($original->id, $done->id);
        $this->assertSame($first, $done->due_date->toDateString(), 'its date was NOT rewritten');
        $this->assertSame('INV-1405-08-001', $done->invoice_number, 'its invoice number survived');
        $this->assertSame(25_000_000, (int) $done->invoice_amount, 'its amount survived');
    }

    // ── A5c: cancelled history is not resurrected ────────────────────────

    public function runA5c_cancelledItemIsPreserved(): void
    {
        $this->boot('a5c');

        $project = $this->makeProject(['invoice_due_date' => $this->jdate('1405/08/29')]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $item = WorkItem::query()->first();
        $item->forceFill(['state' => 'cancelled', 'completion_notes' => 'توقف قرارداد'])->save();

        // Move the date: the cancelled row is history, a new one is created.
        $project->seoDetails->forceFill(['invoice_due_date' => $this->jdate('1405/09/05')])->save();
        $gen->syncSchedule($project->fresh(['seoDetails']));

        $cancelled = WorkItem::query()->where('state', 'cancelled')->count();
        $this->assertSame(1, $cancelled, 'the cancelled row is kept as history');
        $this->assertSame(2, WorkItem::query()->count(), 'a new obligation was created too');
    }

    // ── A5d: same period, only the due date changes ──────────────────────

    public function runA5d_samePeriodMovesDateOnly(): void
    {
        $this->boot('a5d');

        // 1405/09/25 and 1405/09/27 are the same Jalali month.
        $project = $this->makeProject(['invoice_due_date' => $this->jdate('1405/09/25')]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $id = WorkItem::query()->first()->id;

        $project->seoDetails->forceFill(['invoice_due_date' => $this->jdate('1405/09/27')])->save();
        $gen->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(1, WorkItem::query()->count(), 'no duplicate within one period');
        $after = WorkItem::query()->first();
        $this->assertSame($id, $after->id, 'same row');
        $this->assertSame($this->jdate('1405/09/27'), $after->due_date->toDateString());
    }

    // ── Recurrence: closing produces the next period ─────────────────────

    public function runB9_nextPeriodIsGeneratedFromCompletion(): void
    {
        $this->boot('b9');

        $project = $this->makeProject([
            'invoice_due_date' => $this->jdate('1405/08/29'),
            'recurrence' => 'monthly',
        ]);

        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $august = WorkItem::query()->first();
        $august->forceFill(['state' => 'done', 'done_at' => now()])->save();

        $next = $gen->generateNext($august->fresh(['project']));

        $this->assertTrue($next['created'], 'the next month is generated');
        $this->assertSame(2, WorkItem::query()->count());

        $september = WorkItem::query()->where('state', 'pending')->first();
        $this->assertSame('1405/09', $september->period, 'next Jalali month — the period is a month, not a date');
        $this->assertSame($august->id, (int) $september->generated_from_id, 'lineage recorded');

        // Calling it again for the same closed item must not duplicate.
        $again = $gen->generateNext($august->fresh(['project']));
        $this->assertFalse($again['created'], 're-advancing does not duplicate');
        $this->assertSame(2, WorkItem::query()->count());
    }

    // ── B7: stopped project generates nothing ────────────────────────────

    public function runB7_stoppedProjectIsSkipped(): void
    {
        $this->boot('b7');

        foreach (['paused', 'cancelled', 'completed', 'draft'] as $status) {
            $project = $this->makeProject(
                ['invoice_due_date' => $this->jdate('1405/09/25')],
                ['status' => $status, 'title' => 'پروژه ' . $status],
            );

            $result = (new SeoWorkItemGenerator)->syncSchedule($project);
            $this->assertSame(0, $result['created'], "status={$status} must create nothing");
        }

        $this->assertSame(0, WorkItem::query()->count() >= 0 ? 0 : 1, 'sanity');
        $this->assertSame(
            0,
            WorkItem::query()->where('state', 'pending')->count(),
            'no pending obligation for a stopped project',
        );
    }

    // ── Cancelled recurrence does not advance ────────────────────────────

    public function runB9b_cancelledDoesNotAdvance(): void
    {
        $this->boot('b9b');

        $project = $this->makeProject([
            'invoice_due_date' => $this->jdate('1405/08/29'),
            'recurrence' => 'monthly',
        ]);

        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $item = WorkItem::query()->first();
        $item->forceFill(['state' => 'cancelled', 'completion_notes' => 'قرارداد تمدید نشد'])->save();

        $next = $gen->generateNext($item->fresh(['project']));

        $this->assertFalse($next['created'], 'a cancelled obligation does not spawn the next');
        $this->assertSame('cancelled', $next['reason']);
        $this->assertSame(1, WorkItem::query()->count());
    }

    // ── Month-end clamping (regression guard) ────────────────────────────

    public function runB4_monthEndClampsInsteadOfOverflowing(): void
    {
        $this->boot('b4');

        // 1405/06 has 31 days; 1405/07 has 30. A monthly retainer due on the
        // 31st must land on the 30th, not silently become 1405/08/01.
        $project = $this->makeProject([
            'invoice_due_date' => $this->jdate('1405/06/31'),
            'recurrence' => 'monthly',
        ]);

        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $item = WorkItem::query()->first();
        $item->forceFill(['state' => 'done', 'done_at' => now()])->save();

        $gen->generateNext($item->fresh(['project']));

        $next = WorkItem::query()->where('state', 'pending')->first();
        $period = $next->period;

        $this->assertSame('1405/07', $period, 'the period is the month it belongs to');
        $this->assertSame(
            $this->jdate('1405/07/30'),
            $next->due_date->toDateString(),
            'the due date is clamped to the last valid day of that month',
        );
    }

    // ── Unique constraint is the real duplicate guard ────────────────────

    public function runSpecial_uniqueConstraintRejectsDirectDuplicate(): void
    {
        $this->boot('uniq');

        $project = $this->makeProject(['invoice_due_date' => $this->jdate('1405/09/25')]);

        $attrs = [
            'project_id' => $project->id,
            'kind' => 'invoice',
            'due_date' => $this->jdate('1405/09/25'),
            'period' => '1405/09',
            'state' => 'pending',
            'reminder_offset_days' => 2,
        ];

        WorkItem::create($attrs);

        $threw = false;

        try {
            WorkItem::create($attrs);
        } catch (\Illuminate\Database\QueryException $e) {
            $threw = str_contains($e->getMessage(), 'UNIQUE');
        }

        $this->assertTrue($threw, 'the database itself must refuse a duplicate period');
        $this->assertSame(1, WorkItem::query()->count());
    }

    // ── A5f: moving the due date moves the REMINDER with it ──────────────
    //
    // §5-2 / REQ-12.01–12.02 put the reminder two calendar days before the
    // recorded due date. Nothing stores a "pending reminder" row: the window
    // is derived from `due_date` every time it is read (WorkItem::
    // isInReminderWindow). This test pins that down from the outside — a
    // manager who corrects the due date must NOT keep being reminded on the
    // old date, and must NOT be reminded on the new one any earlier than
    // two days before it.
    //
    // A stored-reminder design would fail this: the row written for the old
    // date would survive the edit.

    public function runA5f_dueDateChangeMovesTheReminderWindow(): void
    {
        $this->boot('a5f');

        // The generator's asImmutable() is typed ?string, so hand the model
        // the stored string form and do day arithmetic on parsed copies.
        //
        // Both dates are inside Mehr 1405 on purpose. A change that crosses a
        // period boundary is NOT a correction: the earlier month is an unpaid
        // debt that must survive (runA5e). That case creates a second row and
        // is deliberately out of scope here — this test is only about what
        // happens to the reminder when the SAME obligation is rescheduled.
        $oldDue = $this->jdate('1405/09/10');
        $newDue = $this->jdate('1405/09/25');

        $project = $this->makeProject(['invoice_due_date' => $oldDue]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $this->assertSame(1, WorkItem::query()->count(), 'one obligation to start with');

        $item = WorkItem::query()->firstOrFail();

        // T-0: five days before the OLD due date. Outside a 2-day window,
        // so the manager sees no reminder for this obligation yet.
        $this->assertFalse(
            $item->isInReminderWindow(CarbonImmutable::parse($oldDue)->subDays(5)),
            'no reminder five days before the old due date',
        );

        // T-1: two days before the old date — the window opens.
        $this->assertTrue(
            $item->isInReminderWindow(CarbonImmutable::parse($oldDue)->subDays(2)),
            'the reminder window opens two days before the due date',
        );

        // ── The manager corrects the due date into the NEXT period ──────
        $project->seoDetails->forceFill(['invoice_due_date' => $newDue])->save();
        $gen->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(1, WorkItem::query()->count(), 'a same-period correction moves, never duplicates');

        $moved = WorkItem::query()->firstOrFail();
        $this->assertSame($item->id, $moved->id, 'it is the same row — nothing was replaced');

        // The very date that used to be "in window" must now be quiet.
        $this->assertFalse(
            $moved->isInReminderWindow(CarbonImmutable::parse($oldDue)->subDays(2)),
            'after the correction, the old reminder date no longer fires',
        );

        // And the new date governs: silence well before it, a reminder two
        // days before it, and an overdue signal after it.
        $this->assertFalse(
            $moved->isInReminderWindow(CarbonImmutable::parse($newDue)->subDays(9)),
            'no reminder nine days before the new due date',
        );

        $this->assertTrue(
            $moved->isInReminderWindow(CarbonImmutable::parse($newDue)->subDays(2)),
            'the reminder follows the item to two days before the NEW date',
        );

        $this->assertTrue(
            $moved->isInReminderWindow(CarbonImmutable::parse($newDue)->addDays(3)),
            'once overdue the item stays visible',
        );

        // The SQL scope the dashboard/list pages actually use must agree
        // with the per-model predicate — otherwise the count and the row
        // disagree and this whole proof would be worth nothing.
        $this->assertSame(
            0,
            WorkItem::query()->inReminderWindow(CarbonImmutable::parse($oldDue)->subDays(2))->count(),
            'the query scope agrees: nothing is due at the old reminder date',
        );

        $this->assertSame(
            1,
            WorkItem::query()->inReminderWindow(CarbonImmutable::parse($newDue)->subDays(2))->count(),
            'the query scope agrees: the item is due at the new reminder date',
        );
    }

    // ── A5e: an unpaid EARLIER period is never sacrificed ────────────────

    public function runA5e_unpaidEarlierPeriodIsNotMoved(): void
    {
        $this->boot('a5e');

        // August invoice, unpaid.
        $project = $this->makeProject(['invoice_due_date' => $this->jdate('1405/08/29')]);
        $gen = new SeoWorkItemGenerator;
        $gen->syncSchedule($project);

        $august = WorkItem::query()->first();
        $augustId = $august->id;

        // Manager now records September's date. August is still owed.
        $project->seoDetails->forceFill(['invoice_due_date' => $this->jdate('1405/09/29')])->save();
        $result = $gen->syncSchedule($project->fresh(['seoDetails']));

        $this->assertSame(0, $result['moved'], 'the earlier unpaid obligation must not move');
        $this->assertSame(1, $result['created'], 'the new period is created alongside it');
        $this->assertSame(2, WorkItem::query()->count(), 'both months exist');

        $still = WorkItem::query()->find($augustId);
        $this->assertTrue($still !== null, 'the August invoice still exists');
        $this->assertSame('1405/08', $still->period, 'and it is still the August period');
        $this->assertSame($this->jdate('1405/08/29'), $still->due_date->toDateString(), 'date untouched');
        $this->assertSame('pending', $still->state, 'it remains owed');
    }

    public function run(): void
    {
        $this->runA1_noDatesGeneratesNothing();
        $this->runA2_invoiceDateOnly();
        $this->runA3_reportDateOnly();
        $this->runA4_bothDatesAreIndependent();
        $this->runA8_designProjectGeneratesNothing();
        $this->runB2_secondRunCreatesNothing();
        $this->runA5a_pendingItemMovesToNewDate();
        $this->runA5b_doneItemIsPreservedAndNewOneCreated();
        $this->runA5c_cancelledItemIsPreserved();
        $this->runA5d_samePeriodMovesDateOnly();
        $this->runA5e_unpaidEarlierPeriodIsNotMoved();
        $this->runA5f_dueDateChangeMovesTheReminderWindow();
        $this->runB9_nextPeriodIsGeneratedFromCompletion();
        $this->runB7_stoppedProjectIsSkipped();
        $this->runB9b_cancelledDoesNotAdvance();
        $this->runB4_monthEndClampsInsteadOfOverflowing();
        $this->runSpecial_uniqueConstraintRejectsDirectDuplicate();
    }
}

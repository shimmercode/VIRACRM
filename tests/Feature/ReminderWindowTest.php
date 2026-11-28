<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * CR-05-10 / GAP-P1-08 — the reminder interval.
 *
 * THE DEFECT
 * ----------
 * `reminder_offset_days` existed as an editable project setting. It was
 * validated, defaulted, copied onto every generated work item — and then read
 * nowhere. The کارتابل query did not mention it, the generator did not use it,
 * no scheduler consulted it. A manager could set it to 30 and see identical
 * behaviour to 0.
 *
 * WHY THE FIX IS NOT "WIRE UP THE SETTING"
 * ----------------------------------------
 * The client document states the interval as a rule, in four separate places:
 * «دو روز تقویمی پیش از تاریخ ثبت‌شده فاکتور» (§5-2, REQ-12.01) and the same for
 * reports (REQ-12.02). It is not a preference. Making the stored number decide
 * would have contradicted the requirement it is named after — the setting was
 * not merely unused, it was unauthorised.
 *
 * So the interval is fixed in WorkItem::REMINDER_DAYS and the visibility rule is
 * implemented where it can be observed: the کارتابل query.
 *
 * WHAT MUST HOLD, AND WHY EACH MATTERS
 * ------------------------------------
 * - at 3 days out: not yet in the inbox (otherwise the reminder is meaningless,
 *   every generated item appears the moment it is created);
 * - at 2 days out: visible (this is the requirement's exact number);
 * - due today, and every overdue day: visible (the same section forbids hiding
 *   a registered due date from the manager);
 * - and nothing is ever deleted or mutated by the rule — it only chooses what a
 *   query returns.
 *
 * ISOLATION: every scenario boots its own SQLite file under the harness temp
 * root. The shared review database is never opened.
 */
final class ReminderWindowTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot($name)->migrate();
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'مدیر آزمون',
            'username' => 'reminder-admin',
            'password' => \Illuminate\Support\Facades\Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
        ]);
    }

    private function makeProject(int $amount = 0): Project
    {
        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت آزمون یادآوری',
            'status' => 'active',
        ]);

        return Project::create([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژه آزمون یادآوری',
            'status' => 'active',
            'amount' => $amount,
        ]);
    }

    /**
     * One work item due $dueInDays from today.
     *
     * `period` must be unique per (project, kind) — UNIQUE(project_id, kind,
     * period) is what makes generation idempotent. Two fixtures due in the same
     * month would therefore collide, which is the index doing its job. The
     * counter keeps each fixture on its own period while the DUE DATE, which is
     * the field under test, stays exactly where the scenario wants it.
     */
    private int $fixtureSequence = 0;

    private function makeItem(Project $project, int $dueInDays, array $extra = []): WorkItem
    {
        $due = CarbonImmutable::now()->startOfDay()->addDays($dueInDays);
        $this->fixtureSequence++;

        // Alternate the kind as well, so a dozen fixtures do not all claim the
        // same (kind, period) pair when several land in one month. A caller that
        // cares about the kind passes it in `$extra` and wins — expecting an
        // invoice and silently getting a report is how the WP-8 assertions read
        // null and looked like an accessor bug.
        $kind = ($this->fixtureSequence % 2 === 0) ? 'invoice' : 'report';
        $period = $due->copy()->subYears(1)->addMonths($this->fixtureSequence % 12)->format('Y/m');

        return WorkItem::create(array_merge([
            'project_id' => $project->id,
            'kind' => $kind,
            'period' => $period,
            'due_date' => $due->toDateString(),
            'state' => 'pending',
            'reminder_offset_days' => WorkItem::REMINDER_DAYS,
        ], $extra));
    }

    public function run(): void
    {
        $this->theIntervalIsTheNumberTheDocumentStates();
        $this->theWindowOpensExactlyTwoDaysBefore();
        $this->overdueStaysVisible();
        $this->theQueryMatchesThePerModelRule();
        $this->theStoredOffsetCannotChangeTheBehaviour();
        $this->theRuleHidesNothingFromTheAuditView();
        $this->theAmountIsKnownBeforeTheInvoiceExists();
        $this->aProjectWithoutAFeeShowsNoFakeZero();
        $this->theRealInvoiceBeatsTheProjection();
        $this->aReportHasNoAmountOnlyANote();
    }

    /**
     * The constant is the requirement. If somebody "helpfully" makes it 3 or 1,
     * every reminder in the system moves and this is the assertion that says why
     * that is not allowed.
     */
    private function theIntervalIsTheNumberTheDocumentStates(): void
    {
        $this->assertSame(
            2,
            WorkItem::REMINDER_DAYS,
            '§5-2 fixes the reminder at «دو روز تقویمی» — REQ-12.01/12.02',
        );
    }

    private function theWindowOpensExactlyTwoDaysBefore(): void
    {
        $this->boot('reminder_window');

        $this->makeUser();
        $project = $this->makeProject();

        $far = $this->makeItem($project, 3);
        $near = $this->makeItem($project, 2);
        $today = $this->makeItem($project, 0);

        $visibleIds = WorkItem::query()
            ->open()
            ->inReminderWindow()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->assertTrue(
            ! in_array((int) $far->id, $visibleIds, true),
            'an item due in 3 days is not yet in the کارتابل — otherwise every generated item shows immediately',
        );

        $this->assertTrue(
            in_array((int) $near->id, $visibleIds, true),
            'an item due in exactly 2 days IS in the کارتابل (the requirement\'s number)',
        );

        $this->assertTrue(
            in_array((int) $today->id, $visibleIds, true),
            'an item due today is in the کارتابل',
        );
    }

    /**
     * «یادآوری‌های انجام‌نشده باید تا زمان تعیین وضعیت در بخش کارهای باز باقی
     * بمانند» and «هیچ موعد فاکتور یا گزارش ثبت‌شده‌ای نباید صرفاً به دلیل گذشت
     * تاریخ از دید مدیر پنهان شود». An overdue item is the one the rule most
     * needs to keep visible, so this is checked at a month out.
     */
    private function overdueStaysVisible(): void
    {
        $this->boot('reminder_overdue');

        $this->makeUser();
        $project = $this->makeProject();

        $overdue = $this->makeItem($project, -30);

        $visible = WorkItem::query()->open()->inReminderWindow()->pluck('id')->all();

        $this->assertTrue(
            in_array((int) $overdue->id, $visible, true),
            'an item 30 days overdue is still in the open set — overdue is never hidden',
        );
        $this->assertTrue($overdue->isOverdue(), 'and the model agrees it is overdue');
    }

    /**
     * The SQL scope and the per-model method must agree.
     *
     * They answer the same question in two places — the paginated query and the
     * dashboard's in-memory filter — and a disagreement would show one item in
     * the list that the dashboard does not count, or the reverse. Two
     * implementations of one business rule are only acceptable if they are
     * checked against each other.
     */
    private function theQueryMatchesThePerModelRule(): void
    {
        $this->boot('reminder_agreement');

        $this->makeUser();
        $project = $this->makeProject();

        for ($d = -5; $d <= 6; $d++) {
            $this->makeItem($project, $d);
        }

        $fromQuery = WorkItem::query()
            ->open()
            ->inReminderWindow()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $fromMethod = WorkItem::query()
            ->open()
            ->get()
            ->filter(fn (WorkItem $item) => $item->isInReminderWindow())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            $fromMethod,
            $fromQuery,
            'scopeInReminderWindow() and isInReminderWindow() select the same items for due dates -5..+6',
        );

        // And the boundary is where the constant says, not wherever it happens
        // to fall: 12 items, of which -5..+2 (eight) are inside the window.
        $this->assertSame(
            8,
            count($fromQuery),
            'exactly the eight items due within [-5, +2] days are in the window',
        );
    }

    /**
     * THE ORIGINAL DEFECT, ASSERTED DIRECTLY: the stored column must not change
     * the outcome. Three items with offsets 0, 2 and 60 and the same due date
     * must be treated identically, because none of those numbers is consulted.
     */
    private function theStoredOffsetCannotChangeTheBehaviour(): void
    {
        $this->boot('reminder_dead_column');

        $this->makeUser();
        $project = $this->makeProject();

        $zero = $this->makeItem($project, 5, ['reminder_offset_days' => 0]);
        $two = $this->makeItem($project, 5, ['reminder_offset_days' => 2]);
        $sixty = $this->makeItem($project, 5, ['reminder_offset_days' => 60]);

        $visible = WorkItem::query()->open()->inReminderWindow()->pluck('id')->all();

        // All three are 5 days out: none is visible, regardless of the stored
        // offset. Before the fix each of these claimed a different schedule.
        foreach ([$zero, $two, $sixty] as $item) {
            $this->assertTrue(
                ! in_array((int) $item->id, $visible, true),
                'an item due in 5 days is outside the window whatever reminder_offset_days says',
            );
        }

        $this->assertSame(
            0,
            WorkItem::query()->open()->inReminderWindow()->count(),
            'the stored offset contributes nothing to visibility — it is a dead column, not a setting',
        );
    }

    /**
     * The window filters one listing; it must not delete or mutate anything.
     *
     * A reminder implementation that "marks items visible" by rewriting a flag
     * would lose the full history the requirement explicitly preserves. This
     * asserts the row count is untouched and a far-future item is still
     * retrievable through the unfiltered open scope.
     */
    private function theRuleHidesNothingFromTheAuditView(): void
    {
        $this->boot('reminder_no_mutation');

        $this->makeUser();
        $project = $this->makeProject();

        $far = $this->makeItem($project, 20);
        $before = WorkItem::query()->count();

        WorkItem::query()->open()->inReminderWindow()->get();

        $this->assertSame(
            $before,
            WorkItem::query()->count(),
            'evaluating the window creates or removes no rows',
        );

        $inUnfiltered = WorkItem::query()
            ->open()
            ->whereKey($far->id)
            ->exists();

        $this->assertTrue(
            $inUnfiltered,
            'a far-future item is still visible through the unfiltered open scope — only the default listing windows it',
        );

        $this->assertSame(
            'pending',
            $far->fresh()->state,
            'and its state is untouched: visibility is a query, not a status change',
        );
    }

    /**
     * GAP-P2-05 / CR-05-11 — «مبلغ یا توضیح مالی آن چیست».
     *
     * The requirement puts the amount in the *notification*, which exists before
     * the invoice is sent. The application only ever stored the amount when the
     * item was closed, so the figure arrived exactly when the reminder stopped
     * being one. The expected amount is now derived from `projects.amount`,
     * which is the fee the invoice will be raised against.
     */
    private function theAmountIsKnownBeforeTheInvoiceExists(): void
    {
        $this->boot('reminder_amount');

        $this->makeUser();
        $project = $this->makeProject(125_000_000);

        $item = $this->makeItem($project, 1, ['kind' => 'invoice']);
        $item->load('project.seoDetails');

        $this->assertSame(
            125_000_000,
            $item->expectedAmount(),
            'an open invoice reminder knows its expected amount before completion',
        );

        $this->assertSame(null, $item->invoice_amount, 'and nothing has been billed yet');

        $summary = $item->financialSummary();
        $this->assertTrue(
            is_string($summary) && str_contains($summary, 'مبلغ مورد انتظار'),
            'the notification line says the amount is expected, not billed: ' . (string) $summary,
        );
    }

    /**
     * `projects.amount` defaults to 0. Printing «۰ ریال» for a project that never
     * had a fee entered would state a billed zero — a lie dressed as a fact. The
     * requirement allows «یا توضیح مالی» precisely for this case.
     */
    private function aProjectWithoutAFeeShowsNoFakeZero(): void
    {
        $this->boot('reminder_no_amount');

        $this->makeUser();
        $project = $this->makeProject(0);
        $project->seoDetails()->create([
            'project_id' => $project->id,
            'financial_notes' => 'مبلغ پس از توافق نهایی اعلام می‌شود',
        ]);

        $item = $this->makeItem($project, 1, ['kind' => 'invoice']);
        $item->load('project.seoDetails');

        $this->assertSame(null, $item->expectedAmount(), 'a zero fee is "not recorded", not "zero rial"');
        $this->assertSame(
            'مبلغ پس از توافق نهایی اعلام می‌شود',
            $item->financialSummary(),
            'the financial note stands in for the missing amount',
        );
    }

    /**
     * Once the invoice exists, its number is what was actually billed. A
     * reminder that kept projecting the project fee against a sent invoice would
     * contradict the invoice itself.
     */
    private function theRealInvoiceBeatsTheProjection(): void
    {
        $this->boot('reminder_amount_actual');

        $this->makeUser();
        $project = $this->makeProject(125_000_000);

        $item = $this->makeItem($project, -1, ['kind' => 'invoice', 'invoice_amount' => 118_500_000]);
        $item->load('project.seoDetails');

        $this->assertSame(
            118_500_000,
            $item->expectedAmount(),
            'the recorded invoice amount wins over the project fee',
        );
        $this->assertTrue(
            str_contains((string) $item->financialSummary(), 'مبلغ فاکتور'),
            'and the line is labelled as the invoice amount, not an expectation',
        );
    }

    /**
     * A report obligation has no amount. It must fall back to the financial note
     * and, with neither, produce nothing at all rather than a meaningless zero.
     */
    private function aReportHasNoAmountOnlyANote(): void
    {
        $this->boot('reminder_report');

        $this->makeUser();
        $project = $this->makeProject(90_000_000);

        $item = $this->makeItem($project, 2, ['kind' => 'report']);
        $item->load('project.seoDetails');

        $this->assertSame(null, $item->expectedAmount(), 'a report has no amount of its own');
        $this->assertSame(
            null,
            $item->financialSummary(),
            'with no note either, nothing is shown — better than «۰ ریال»',
        );
    }
}

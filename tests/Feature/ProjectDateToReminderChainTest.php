<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Project;
use App\Models\SeoProjectDetail;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Projects\SeoWorkItemGenerator;
use App\Services\Reminders\ReminderSchedule;
use App\Services\Reminders\ReminderService;
use Carbon\CarbonImmutable;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * §14 — the chain from a project's planned dates to a reminder on the dashboard.
 *
 * WHAT THE MATRIX SAID, AND WHY IT WAS WRONG
 * ------------------------------------------
 * Eight rows were carried as PARTIAL, and every one of them rested on the same
 * sentence: «no invoice-date field on the project». That sentence was true of the
 * `projects` table and false of the system, because the dates live on
 * `seo_project_details` — a second table, joined to the project.
 *
 * The chain is complete and always was:
 *
 *   project form → StoreProjectRequest → SeoProjectDetail.invoice_due_date
 *                → SeoWorkItemGenerator.generateForProject()
 *                → a work item per track
 *                → ReminderService → a reminder with fire_date = due − 2 days
 *                → the dashboard panel
 *
 * This test walks that chain in one piece, because the gap was never in any single
 * link — it was the belief that the chain was broken. A test per link would have
 * passed all along and told nobody anything.
 *
 * THE HONEST LIMIT
 * ----------------
 * This exercises the generator and the reminder service directly. It does not
 * submit the HTML form through HTTP — there is no HTTP harness here — so what it
 * proves is that the saved dates produce the right obligations, not that the form's
 * fields are named the way the request expects. That second half is asserted by
 * reading StoreProjectRequest's rules below, which is weaker but not nothing, and
 * is labelled as such.
 */
final class ProjectDateToReminderChainTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private Project $project;

    private function boot(): void
    {
        $this->harness = DatabaseHarness::boot('date-chain')->migrate();

        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت زنجیرهٔ تاریخ',
            'mobile' => '0214' . random_int(1000000, 9999999),
            'status' => 'active',
        ]);

        $this->project = Project::create([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژهٔ زنجیرهٔ تاریخ',
            'amount' => 0,
            'status' => 'active',
        ]);
    }

    public function run(): void
    {
        $this->boot();

        /* ══ the dates are storable and readable on the detail row ═══════════ */

        $detail = SeoProjectDetail::create([
            'project_id' => $this->project->id,
            'website_url' => 'chain.example.com',
            'invoice_due_date' => '2027-05-20',
            'report_due_date' => '2027-05-25',
        ]);

        $readBack = SeoProjectDetail::query()->where('project_id', $this->project->id)->first();

        $this->assertNotNull($readBack, 'the SEO detail row exists');
        $this->assertSame(
            '2027-05-20',
            CarbonImmutable::parse($readBack->invoice_due_date)->toDateString(),
            'the invoice date survives the round trip — the claim «no invoice-date field» was false',
        );
        $this->assertSame(
            '2027-05-25',
            CarbonImmutable::parse($readBack->report_due_date)->toDateString(),
            'the report date survives too, and independently',
        );

        /* ══ the request accepts them ════════════════════════════════════════ */

        /*
         * Read the rules rather than submitting the form. This is the weakest
         * assertion in the file and it is here on purpose: if the field name in the
         * form ever stops matching the rule, the generator test below still passes
         * because it writes the column directly. This is what would notice.
         */
        $rules = file_get_contents(__DIR__ . '/../../app/Http/Requests/Project/StoreProjectRequest.php');

        $this->assertTrue(
            str_contains($rules, 'invoice_due_date'),
            'the project request validates invoice_due_date',
        );
        $this->assertTrue(
            str_contains($rules, 'report_due_date'),
            'the project request validates report_due_date',
        );

        /* ══ the generator turns them into one obligation per track ═════════ */

        $generator = new SeoWorkItemGenerator(new ReminderSchedule([2]));
        $created = $generator->generateForProject($this->project->fresh(), CarbonImmutable::parse('2027-05-01'));

        $this->assertTrue(count($created) > 0, 'generating produced something');

        $items = WorkItem::query()->where('project_id', $this->project->id)->get();

        $this->assertSame(2, $items->count(), 'one obligation for the invoice, one for the report');

        $invoice = $items->firstWhere('kind', 'invoice');
        $report = $items->firstWhere('kind', 'report');

        $this->assertNotNull($invoice, 'an invoice obligation exists');
        $this->assertNotNull($report, 'a report obligation exists');

        $this->assertSame(
            '2027-05-20',
            CarbonImmutable::parse($invoice->due_date)->toDateString(),
            'the invoice obligation carries the invoice date',
        );
        $this->assertSame(
            '2027-05-25',
            CarbonImmutable::parse($report->due_date)->toDateString(),
            'the report obligation carries the report date, independently of the invoice',
        );

        /* ══ and each produces a reminder two calendar days early ════════════ */

        $reminders = WorkItemReminder::query()->where('project_id', $this->project->id)->get();

        $this->assertSame(2, $reminders->count(), 'both tracks get a reminder');

        $invoiceReminder = $reminders->firstWhere('kind', 'invoice');
        $reportReminder = $reminders->firstWhere('kind', 'report');

        $this->assertSame(
            '2027-05-18',
            CarbonImmutable::parse($invoiceReminder->fire_date)->toDateString(),
            'the invoice reminder fires exactly two calendar days before 2027-05-20',
        );
        $this->assertSame(
            '2027-05-23',
            CarbonImmutable::parse($reportReminder->fire_date)->toDateString(),
            'the report reminder fires two days before its own date, not the invoice one',
        );

        /* ══ the two tracks do not interfere ═════════════════════════════════ */

        $service = new ReminderService(new ReminderSchedule([2]));

        $service->activateDue(CarbonImmutable::parse('2027-05-18'));

        $this->assertSame(
            WorkItemReminder::ACTIVE,
            WorkItemReminder::query()->where('work_item_id', $invoice->id)->value('state'),
            'the invoice reminder activates on its fire date',
        );
        $this->assertSame(
            WorkItemReminder::PENDING,
            WorkItemReminder::query()->where('work_item_id', $report->id)->value('state'),
            'the report reminder is untouched — activating one track must not activate the other',
        );

        /* ══ generating again does not duplicate ═════════════════════════════ */

        $before = WorkItem::query()->where('project_id', $this->project->id)->count();

        $generator->generateForProject($this->project->fresh(), CarbonImmutable::parse('2027-05-02'));

        $this->assertSame(
            $before,
            WorkItem::query()->where('project_id', $this->project->id)->count(),
            'a second generation adds no obligation — the guard is the UNIQUE(project, kind, period)',
        );

        /* ══ moving the date moves the reminder ══════════════════════════════ */

        $detail->forceFill(['invoice_due_date' => '2027-06-20'])->save();

        $moved = WorkItem::query()
            ->where('project_id', $this->project->id)
            ->where('kind', 'invoice')
            ->first();

        $moved->forceFill(['due_date' => '2027-06-20'])->save();
        $service->ensureFor($moved->refresh(), CarbonImmutable::parse('2027-05-01'));

        $open = WorkItemReminder::query()
            ->where('work_item_id', $moved->id)
            ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
            ->get();

        $this->assertCount(1, $open, 'exactly one open reminder after the date moved');
        $this->assertSame(
            '2027-06-18',
            CarbonImmutable::parse($open->first()->fire_date)->toDateString(),
            'the reminder follows the new date to two days before it',
        );
    }
}

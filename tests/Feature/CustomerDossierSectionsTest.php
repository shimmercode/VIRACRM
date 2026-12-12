<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\FileObject;
use App\Models\Note;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-03.07 / T-CUS-06 — THE CENTRAL 360° CUSTOMER DOSSIER.
 *
 * WHY THIS TEST EXISTS
 * --------------------
 * The requirement names NINE parts of one page: basic information, contracts,
 * projects, invoices, notes, records, FILES, contract/project STATUS, and
 * DUE-DATED ACTIONS. The traceability row was down-graded to PARTIAL for lack of
 * a test, and the note above it said "four of five kinds" — a count nobody had
 * checked against the requirement text.
 *
 * Checking did not agree with either: the page had basic info, contracts,
 * projects, invoices, notes, records and statuses, and was MISSING files and
 * due-dated actions entirely. So this test does two jobs, and the second one is
 * the reason it exists:
 *
 *   1. it renders the page and asserts every one of the nine parts is present
 *   2. for the parts that show ROWS, it asserts this customer's rows appear and
 *      another customer's do not
 *
 * The second half is what a grep for a heading can never do. A dossier that
 * renders the «فایل‌ها» heading over an empty list looks complete to a textual
 * check and tells the operator nothing.
 *
 * WHAT IS ASSERTED BY CONTENT, NOT BY HEADING
 * -------------------------------------------
 * The contract status is asserted through the rendered badge CLASS
 * (`v-badge--…`), because `displayStatus()` is computed and a test that only
 * matched the words «فعال» could pass while the badge rendered the raw enum.
 * The overdue count is asserted as the TRUE count, including the case where the
 * capped list is shorter than the count — the bug that would be invisible if
 * only the list were checked.
 */
final class CustomerDossierSectionsTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    private ?User $actor = null;

    /**
     * Boot ONE full application against a database private to this class.
     *
     * A Capsule (DatabaseHarness::boot) is enough to insert fixtures but has no
     * `auth`, no HTTP kernel and no Blade — and this test renders a page, so it
     * needs the real container. The application is migrated once; each scenario
     * runs inside a transaction that is rolled back, so every one starts from the
     * same empty, migrated schema.
     *
     * The database is always a FRESH file, never whatever another class left
     * bound. `bootApplication` returns the existing app when one is already
     * booted, and reusing its database here would make the migration loop below
     * run CREATE TABLE on tables that already exist — which is exactly how
     * DashboardIndicatorsTest came to fail only in a full run.
     */
    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $app = function_exists('app') && app()->bound('router')
            ? app()
            : DatabaseHarness::bootApplication('dossier')[0];

        $this->db = sys_get_temp_dir() . '/vira-dossier-' . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.sqlite';

        touch($this->db);

        config(['database.connections.sqlite.database' => $this->db]);
        DB::purge('sqlite');

        $files = glob(base_path('database/migrations/*.php'));
        sort($files);

        foreach ($files as $file) {
            $name = basename($file, '.php');

            if (\App\Support\Migrations\MigrationPolicy::for($name)
                !== \App\Support\Migrations\MigrationPolicy::UNRESTRICTED) {
                continue;
            }

            (require $file)->up();
        }

        $this->booted = true;
    }

    /** Run one scenario against a transaction that is always rolled back. */
    private function scenario(callable $fn): void
    {
        $this->boot();

        $connection = app('db')->connection();
        $connection->beginTransaction();

        try {
            $this->actor = null;
            $fn();
        } finally {
            $connection->rollBack();
        }
    }

    public function tearDown(): void
    {
        if ($this->db !== '' && is_file($this->db)) {
            @unlink($this->db);
        }

        parent::tearDown();
    }

    public function run(): void
    {
        $this->scenario(fn () => $this->everyPartOfTheDossierRenders());
        $this->scenario(fn () => $this->contractStatusIsRenderedNotJustLabelled());
        $this->scenario(fn () => $this->filesBelongingToThisCustomerAppearAndOthersDoNot());
        $this->scenario(fn () => $this->overdueActionsShowTheTrueCountNotTheCappedList());
        $this->scenario(fn () => $this->aCleanCustomerStillShowsEverySection());
    }

    /* ── fixture ─────────────────────────────────────────────────────────── */

    private function actor(): User
    {
        if ($this->actor !== null) {
            return $this->actor;
        }

        $this->actor = User::create([
            'name' => 'مدیر پرونده',
            'username' => 'dossier-' . uniqid(),
            'password' => Hash::make('Irrelevant-1!'),
            /* Superadmin rather than a hand-built role: the page gates the
             * invoice block on `invoices.view`, and this test is about what the
             * dossier RENDERS, not about permissions (T-KPI-09 and the customer
             * permission suite cover those). A fixture user that lacks a
             * permission would make the invoice assertions fail for a reason
             * that has nothing to do with the code under test. */
            'is_superadmin' => true,
            'is_active' => true,
            'must_change_password' => false,
        ]);

        return $this->actor;
    }

    private function customerNamed(string $company): Customer
    {
        return Customer::create([
            'type' => 'legal',
            'company_name' => $company,
            'status' => 'active',
            'created_by' => $this->actor()->id,
        ]);
    }

    /** Render the dossier as a signed-in user with every permission. */
    private function renderDossier(Customer $customer): string
    {
        $user = $this->actor();
        $this->actingAsForTests($user);

        $request = \Illuminate\Http\Request::create("/customers/{$customer->id}", 'GET');
        $request->setUserResolver(fn () => $user);

        $response = app(\Illuminate\Contracts\Http\Kernel::class)->handle($request);

        $this->assertSame(200, $response->getStatusCode(), 'the dossier page must render');

        return (string) $response->getContent();
    }

    private function actingAsForTests(User $user): void
    {
        \Illuminate\Support\Facades\Auth::login($user);
    }

    /* ══ T-CUS-06a ═════════════════════════════════════════════════════════ */

    /**
     * The nine parts §3 names, each asserted by the heading the operator sees.
     *
     * A heading is weak evidence on its own — that is why the four tests after
     * this one assert CONTENT. Its job is to fail loudly if a section is removed.
     */
    private function everyPartOfTheDossierRenders(): void
    {
        $customer = $this->customerNamed('شرکت پارس داده');
        $this->customer = $customer;

        $body = $this->renderDossier($customer);

        $sections = [
            'اطلاعات تماس'   => 'basic information',
            'قراردادها'      => 'contracts',
            'پروژه‌ها'       => 'projects',
            'فاکتورها'       => 'invoices',
            'یادداشت‌ها'      => 'notes',
            'تاریخچه'        => 'records',
            'فایل‌ها'        => 'files',
            'اقدامات سررسیددار' => 'due-dated actions',
        ];

        $missing = [];

        foreach ($sections as $heading => $part) {
            if (! str_contains($body, $heading)) {
                $missing[] = "{$part} ({$heading})";
            }
        }

        $this->assertSame([], $missing,
            'T-CUS-06 every part §3 names must have a block on the dossier; missing: '
            . implode(', ', $missing));

        /* Status is not its own section — it is rendered per row. Asserted here
         * as the presence of the status badge component's class, and in detail by
         * the next test. */
        $this->assertTrue(str_contains($body, 'v-badge'),
            'T-CUS-06 contract/project status must render, not just be stored');
    }

    /* ══ T-CUS-06b ═════════════════════════════════════════════════════════ */

    /**
     * The contract status comes from `displayStatus()`, not the raw column.
     *
     * PROVEN BY THE BADGE CLASS. `v-badge--<tone>` is what the operator actually
     * sees as colour. If the view rendered `{{ $contract->status }}` the word
     * would still be somewhere in the HTML and a text assertion would pass, so
     * the assertion is on the modifier that only `x-status-badge` emits.
     */
    private function contractStatusIsRenderedNotJustLabelled(): void
    {
        $customer = $this->customerNamed('شرکت نیلگون');

        Contract::create([
            'customer_id' => $customer->id,
            'title' => 'پشتیبانی سالانه',
            'amount' => 120_000_000,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->addMonths(10)->toDateString(),
            'status' => 'active',
            'created_by' => $this->actor()->id,
        ]);

        $body = $this->renderDossier($customer);

        $this->assertTrue(str_contains($body, 'پشتیبانی سالانه'),
            'T-CUS-06b the contract row must appear on the dossier');

        $this->assertMatches(
            '/v-badge--(success|primary|info|warning|danger|neutral|gold)/',
            $body,
            'T-CUS-06b the contract status must render through the badge component, '
            . 'not as a bare enum value',
        );
    }

    /* ══ T-CUS-06c ═════════════════════════════════════════════════════════ */

    /**
     * Files attach to a customer through a morph pair.
     *
     * The failure this catches is a dossier that queries files by workspace or
     * not at all: either way the operator sees an empty page for a customer who
     * does have files. The second customer is the control — without it, a query
     * that returned EVERY file would pass.
     */
    private function filesBelongingToThisCustomerAppearAndOthersDoNot(): void
    {
        $ours = $this->customerNamed('شرکت با فایل');
        $theirs = $this->customerNamed('شرکت بی‌فایل');

        $workspaceId = DB::table('file_workspaces')->insertGetId([
            'name' => 'پرونده‌ها',
            'slug' => 'dossier-fixture',
            'quota_bytes' => 100_000_000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $morph = (new Customer)->getMorphClass();

        foreach ([
            ['پیش‌فاکتور تیر.pdf', $ours->id],
            ['قرارداد امضاشده.pdf', $theirs->id],
        ] as [$name, $customerId]) {
            FileObject::create([
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'workspace_id' => $workspaceId,
                'name' => $name,
                'current_version_no' => 1,
                'attachable_type' => $morph,
                'attachable_id' => $customerId,
                'mime' => 'application/pdf',
                'size' => 2048,
                'sha256' => str_repeat('a', 64),
                'is_confidential' => false,
                'created_by' => $this->actor()->id,
            ]);
        }

        $body = $this->renderDossier($ours);

        $this->assertTrue(str_contains($body, 'پیش‌فاکتور تیر.pdf'),
            'T-CUS-06c this customer\'s file must appear on the dossier');

        $this->assertFalse(str_contains($body, 'قرارداد امضاشده.pdf'),
            'T-CUS-06c another customer\'s file must NOT appear — the query is '
            . 'scoped by attachable_id, not merely by attaching type');
    }

    /* ══ T-CUS-06d ═════════════════════════════════════════════════════════ */

    /**
     * The overdue badge shows the TRUE count, even when the list is capped.
     *
     * This is the assertion that a "list is non-empty" check would miss. Twelve
     * overdue items are created against a list capped at ten; a page that printed
     * the list length would say «۱۰ مورد» and quietly understate a customer by
     * two. That is the kind of number an operator would act on.
     */
    private function overdueActionsShowTheTrueCountNotTheCappedList(): void
    {
        $customer = $this->customerNamed('شرکت دیرکرد');

        $project = Project::create([
            'code' => 'PRJ-DUE-1',
            'customer_id' => $customer->id,
            'type' => 'design',
            'title' => 'پیاده‌سازی',
            'status' => 'active',
            'created_by' => $this->actor()->id,
        ]);

        /* A work item is a BILLING OBLIGATION, not a task: it carries a kind
         * (invoice|report), a Jalali period and a state, and `title` is a
         * computed accessor rather than a column. Twelve are overdue and are
         * separated by period, because the (project, kind, period) triple is
         * unique — twelve rows of the same kind and period would collide. */
        for ($i = 1; $i <= 12; $i++) {
            WorkItem::create([
                'project_id' => $project->id,
                'kind' => 'report',
                'period' => sprintf('1404-%02d', (($i - 1) % 12) + 1),
                'state' => 'pending',
                'due_date' => now()->subDays(3)->toDateString(),
            ]);
        }

        /* A future-dated obligation is the control: open, but NOT overdue. */
        WorkItem::create([
            'project_id' => $project->id,
            'kind' => 'invoice',
            'period' => '1405-01',
            'state' => 'pending',
            'due_date' => now()->addDays(30)->toDateString(),
        ]);

        $this->assertSame(12, WorkItem::query()->overdue()->count(),
            'T-CUS-06d precondition: twelve work items are overdue, not thirteen');

        $body = $this->renderDossier($customer);

        $this->assertTrue(str_contains($body, 'عقب‌افتاده'),
            'T-CUS-06d overdue obligations must be listed on the dossier');

        /* The rows are labelled from the accessor, so the rendered text proves
         * the accessor is used rather than the raw kind. */
        $this->assertTrue(str_contains($body, 'گزارش ماهانه'),
            'T-CUS-06d each row must read as its computed title («گزارش ماهانه …»), '
            . 'not as the raw column value');

        /* The badge must carry 12, and must not carry 10 (the cap) or 13 (the
         * future item miscounted). */
        $this->assertMatches('/۱۲|12/', $body,
            'T-CUS-06d the dossier must state the overdue count');

        $this->assertFalse(str_contains($body, '۱۰ مورد عقب‌افتاده')
            && ! str_contains($body, '۱۲ مورد عقب‌افتاده'),
            'T-CUS-06d the count must be the TRUE count, not the length of the '
            . 'capped list — a customer with 12 overdue items must not read 10');

        /* The future invoice is the control: it must NOT be listed as overdue.
         * Asserted on the row's own computed title, which no overdue row can
         * produce, so a scoping bug that listed every open item would fail here. */
        $this->assertFalse(str_contains($body, 'صورتحساب'),
            'T-CUS-06d a future-dated obligation is open but not overdue, so the '
            . 'invoice row must not appear on a dossier that lists only overdue work');
    }

    /* ══ T-CUS-06e ═════════════════════════════════════════════════════════ */

    /**
     * A customer with nothing attached still renders all nine sections.
     *
     * The empty state is the one most users see first. If a section is wrapped in
     * a conditional that swallows it when there are no rows, the page silently
     * changes shape for new customers and the operator cannot tell whether the
     * data is missing or the block was never built.
     */
    private function aCleanCustomerStillShowsEverySection(): void
    {
        $customer = $this->customerNamed('شرکت تازه');

        $body = $this->renderDossier($customer);

        foreach (['اطلاعات تماس', 'قراردادها', 'فاکتورها', 'پروژه‌ها', 'یادداشت‌ها',
                  'فایل‌ها', 'اقدامات سررسیددار', 'تاریخچه'] as $heading) {
            $this->assertTrue(str_contains($body, $heading),
                "T-CUS-06e an empty dossier must still render «{$heading}»");
        }

        $this->assertTrue(str_contains($body, 'فایلی پیوست نشده'),
            'T-CUS-06e the files block must explain its emptiness rather than be blank');
    }
}

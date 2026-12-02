<?php

namespace Database\Seeders;

use App\Enums\CustomerType;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use App\Models\PayrollRule;
use App\Models\Payslip;
use App\Models\Project;
use App\Models\SeoProjectDetail;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * DEVELOPMENT ONLY — demo records for visual review.
 *
 * NEVER run on a real installation. This seeder is NOT called from
 * DatabaseSeeder; it only runs when tools/seed.php is invoked with --demo.
 *
 * The data is deliberately realistic but obviously fictional (sample company
 * names, example.com domains) so nobody can mistake it for real client data —
 * the phase brief forbids presenting sample data as a real product.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        /*
         * FIXED registration numbers, not random_int().
         *
         * These rows used `random_int(100000, 999999)`, so the identity of every
         * legal customer — and therefore `normalized_national_id` — changed on
         * every seed. A search suite cannot assert "searching the company ID
         * finds the customer" against a value that is different each run, and a
         * demo install could not document its own sample data.
         *
         * Demo data is a fixture: it must be identical everywhere. The values
         * below are obviously synthetic (they are not valid Iranian company
         * registration numbers) so nobody can mistake them for real clients.
         */
        $customers = [
            ['legal', 'شرکت آرمان داده پرداز', 'active', '02188776655', '09121234567', 'arman.example.com', 'تهران', '101010'],
            ['legal', 'گروه صنعتی پارس نوین', 'active', '02166554433', '09127654321', 'parsnovin.example.com', 'اصفهان', '903809'],
            ['legal', 'فروشگاه اینترنتی دیبا', 'prospect', '02144332211', '09351112233', 'diba.example.com', 'تهران', '202020'],
            ['natural', 'سارا محمدی', 'active', null, '09122223344', 'saramd.example.com', 'شیراز', null],
            ['natural', 'رضا کریمی', 'lead', null, '09133334455', 'rezak.example.com', 'مشهد', null],
            ['legal', 'کلینیک تخصصی مهرگان', 'inactive', '02155443322', '09194445566', 'mehregan.example.com', 'کرج', '303030'],
        ];

        $created = [];

        foreach ($customers as [$type, $name, $status, $phone, $mobile, $domain, $city, $registration]) {
            $attributes = [
                'type' => $type,
                'status' => $status,
                'phone' => $phone,
                'mobile' => $mobile,
                'city' => $city,
                'email' => 'info@' . $domain,
                'acquaintance_source' => 'معرفی مشتریان قبلی',
            ];

            if ($type === 'legal') {
                $attributes['company_name'] = $name;
                $attributes['registration_number'] = $registration;
            } else {
                [$first, $last] = explode(' ', $name);
                $attributes['first_name'] = $first;
                $attributes['last_name'] = $last;
            }

            $customer = Customer::query()->firstOrCreate(
                $type === 'legal' ? ['company_name' => $name] : ['first_name' => $attributes['first_name'], 'last_name' => $attributes['last_name']],
                $attributes
            );

            if ($customer->websites()->count() === 0) {
                $customer->websites()->create([
                    'url' => 'https://' . $domain,
                    'domain' => $domain,
                    'label' => 'سایت اصلی',
                    'is_primary' => true,
                ]);
            }

            $created[] = $customer;
        }

        $today = CarbonImmutable::now()->startOfDay();

        // Contracts spread across the status range, including one that is
        // inside the expiry window so the warning UI has something real to show.
        $contracts = [
            [0, 'قرارداد سئو و بهینه‌سازی سالانه', 240_000_000, -300, 12, 'active'],
            [1, 'قرارداد طراحی وب‌سایت شرکتی', 480_000_000, -200, 8, 'active'],
            [2, 'قرارداد راه‌اندازی فروشگاه اینترنتی', 850_000_000, -60, 160, 'draft'],
            [3, 'قرارداد پشتیبانی ماهانه سئو', 96_000_000, -120, 20, 'active'],
            [0, 'قرارداد گزارش‌های ماهانه', 120_000_000, -400, -30, 'expired'],
        ];

        foreach ($contracts as $i => [$customerIndex, $title, $amount, $startOffset, $endOffset, $status]) {
            $customer = $created[$customerIndex] ?? null;
            if ($customer === null) {
                continue;
            }

            /*
             * A contract that has left draft MUST carry finalized_at.
             *
             * These rows were created with status 'active' and finalized_at null,
             * a state the application itself cannot produce: finalisation is what
             * stamps the date and freezes the body. ContractPdf::build() refuses
             * to print an unfinalised contract, so GET /contracts/1/pdf answered
             * 409 for a contract the seeder called 'active' — the demo data was
             * internally inconsistent and made a correct refusal look like a bug.
             *
             * Active/expired rows are finalised relative to their start date;
             * the draft is deliberately left unfinalised so the refusal path
             * still has a real subject.
             */
            $finalized = $status === 'draft'
                ? null
                : $today->addDays($startOffset)->setTime(10, 30);

            Contract::query()->firstOrCreate(
                ['title' => $title],
                [
                    'customer_id' => $customer->id,
                    'title' => $title,
                    'amount' => $amount,
                    'start_date' => $today->addDays($startOffset)->toDateString(),
                    'end_date' => $today->addDays($endOffset)->toDateString(),
                    'status' => $status,
                    'finalized_at' => $finalized,
                    'number' => ($status === 'draft' ? 'VIRA-D-' : 'VIRA-')
                        . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                    'description' => 'این قرارداد نمونه برای بررسی رابط کاربری ثبت شده است.',
                ]
            );
        }

        // A couple of projects with open work items, so the dashboard کارتابل
        // renders real rows in each bucket.
        $projectSpecs = [
            [0, 'seo', 'پروژهٔ سئو آرمان داده', 'active', -90, 270],
            [1, 'design', 'پروژهٔ طراحی پارس نوین', 'active', -40, 140],
            [3, 'seo', 'پروژهٔ سئو سارا محمدی', 'active', -20, 300],
        ];

        foreach ($projectSpecs as [$customerIndex, $type, $title, $status, $startOffset, $endOffset]) {
            $customer = $created[$customerIndex] ?? null;
            if ($customer === null) {
                continue;
            }

            $project = Project::query()->firstOrCreate(
                ['title' => $title],
                [
                    'customer_id' => $customer->id,
                    'type' => $type,
                    'title' => $title,
                    'status' => $status,
                    'amount' => 150_000_000,
                    'start_date' => $today->addDays($startOffset)->toDateString(),
                    'end_date' => $today->addDays($endOffset)->toDateString(),
                ]
            );

            /*
             * One overdue, one due today, one upcoming: all three buckets fill.
             *
             * The offset also varies per PROJECT. Every project used the same
             * three dates, so the whole fixture held only three distinct due
             * dates and six rows collapsed onto two of them. A sort test that
             * compares the first row ascending against the first row descending
             * then sees the same id twice and reports sorting as broken — the
             * report was sorting correctly, there was nothing to order.
             */
            $offsets = [-6 + $project->id, 0 + $project->id, 9 + $project->id];

            foreach ($offsets as $k => $offset) {
                $due = $today->addDays($offset);

                // `period` is a JALALI year-month ("1405-02"), per the schema
                // comment and the client's billing calendar (§11). Formatting it
                // with Carbon's Y-m would store Gregorian and then be rendered
                // with Persian month names — producing "بهمن ۲۰۲۶" for a
                // November date. The conversion belongs here, once.
                $period = \App\Support\JalaliDate::fromCarbon($due)->formatAscii();
                $period = substr($period, 0, 7); // YYYY/MM

                WorkItem::query()->firstOrCreate(
                    [
                        'project_id' => $project->id,
                        'kind' => $k === 1 ? 'report' : 'invoice',
                        'period' => $period,
                    ],
                    [
                        'project_id' => $project->id,
                        'kind' => $k === 1 ? 'report' : 'invoice',
                        'due_date' => $due->toDateString(),
                        'period' => $period,
                        'state' => 'pending',
                        /*
                         * Invoice rows carry their number and amount.
                         *
                         * They were seeded without either, so the work-items
                         * XLSX export produced an «مبلغ (ریال)» column with no
                         * value in a single row — and xlsx-flow's T-XLSX-3, which
                         * asserts that money cells are numeric (t="n") so Excel
                         * can SUM them, found zero cells and failed. The export
                         * code was right; the fixture gave it nothing to export.
                         *
                         * Only invoice-kind rows get an amount, because a
                         * report row has no invoice. A fixture where a report
                         * carried one would make the amount column look
                         * populated while meaning nothing.
                         */
                        'invoice_number' => $k === 1 ? null
                            : 'INV-' . $project->id . '-' . str_pad((string) ($k + 1), 2, '0', STR_PAD_LEFT),
                        'invoice_amount' => $k === 1 ? null : 12_500_000 * ($k + 1),
                        'invoice_issue_date' => $k === 1 ? null : $due->subDays(5)->toDateString(),
                    ]
                );
            }
        }

        /*
         * ── SEO project details: the schedule the reminder generator reads ──
         *
         * SeoWorkItemGenerator reads invoice_due_date and report_due_date from
         * seo_project_details, and creates nothing when a project has no row —
         * which is correct, because inventing a due date is worse than a gap.
         *
         * But the demo seeded no detail rows at all, so `vira:generate-work-items`
         * reported "0 created, بدون تغییر" for every project, every time. The
         * command looked broken and was in fact being given nothing to do. A
         * Scheduler entry that can never produce work is not a tested Scheduler
         * entry.
         *
         * The two SEO projects get a MONTHLY recurrence with a staggered offset,
         * so the generator has real obligations to create and the work-items
         * board has something to reconcile.
         */
        $seoSpecs = [
            ['پروژهٔ سئو آرمان داده', 30, 5, 20],
            ['پروژهٔ سئو سارا محمدی', 10, 8, 24],
        ];

        foreach ($seoSpecs as $offset => [$projectTitle, $package, $invoiceDay, $reportDay]) {
            $seoProject = Project::query()->where('title', $projectTitle)->first();

            if ($seoProject === null) {
                continue;
            }

            SeoProjectDetail::query()->firstOrCreate(
                ['project_id' => $seoProject->id],
                [
                    'seo_package_id' => null,
                    'keyword_count' => $package,
                    'recurrence' => 'monthly',
                    'reminder_offset_days' => 3,
                    'website_url' => 'https://' . ($offset === 0 ? 'arman' : 'saramd') . '.example.com',
                    'invoice_due_date' => $today->addDays($invoiceDay)->toDateString(),
                    'report_due_date' => $today->addDays($reportDay)->toDateString(),
                ]
            );
        }

        /*
         * ── PAYROLL: one employee, one published period, one payslip ──────
         *
         * The demo had none of these, so the payslip PDF route had no subject:
         * pdf-flow reported "no payslip in the fixture — cannot prove the
         * payslip export" and left the confidential-payslip path unverified.
         * That is an honest refusal, but it also means the one document type
         * with the most sensitive content had never been exercised.
         *
         * The period is PUBLISHED because an unpublished one cannot legally
         * produce a payslip — the same rule that made an unfinalised contract
         * refuse earlier. Seeding a draft period and a payslip inside it would
         * recreate exactly that inconsistency.
         */
        $employee = Employee::query()->firstOrCreate(
            ['code' => 'DEMO-E-001'],
            [
                'first_name' => 'مینا',
                'last_name' => 'رضایی',
                'national_id' => '0012345678',
                'mobile' => '09121110000',
                'email' => 'mina.rezaei@vira.example',
                'position' => 'کارشناس سئو',
                'start_date' => $today->subDays(400)->toDateString(),
                'status' => 'active',
            ]
        );

        $rule = PayrollRule::query()->first();
        $jalali = \App\Support\JalaliDate::fromCarbon($today->subDays(40));

        $period = PayrollPeriod::query()->firstOrCreate(
            [
                'jalali_year' => (string) $jalali->year,
                'jalali_month' => (string) $jalali->month,
            ],
            [
                'state' => 'published',
                'payroll_rule_id' => $rule?->id,
                'published_at' => $today->subDays(5),
            ]
        );

        /* The payslip stores computed totals, so the arithmetic is done here the
         * same way a real computation would: earnings minus deductions equals
         * net. A row whose totals do not add up would be worse than no row —
         * the PDF prints them, and an accountant reading it would trust it. */
        $base = 180_000_000;
        $bonus = 12_000_000;
        $overtime = 7_500_000;
        $advance = 20_000_000;
        $deductions = 9_300_000;
        $earnings = $base + $bonus + $overtime;
        $totalDeductions = $advance + $deductions;

        Payslip::query()->firstOrCreate(
            ['payroll_period_id' => $period->id, 'employee_id' => $employee->id],
            [
                'base_salary' => $base,
                'worked_days' => 30,
                'bonus' => $bonus,
                'overtime' => $overtime,
                'advance' => $advance,
                'deductions' => $deductions,
                'input_notes' => 'دادهٔ نمونه برای بررسی رابط کاربری.',
                'projects_total' => 0,
                'total_earnings' => $earnings,
                'total_deductions' => $totalDeductions,
                'net_payable' => $earnings - $totalDeductions,
                'payroll_rule_id' => $rule?->id,
                'computed_at' => $today->subDays(4)->setTime(9, 15),
            ]
        );

        $this->command?->info(
            'Demo data: ' . Customer::query()->count() . ' customers, '
            . Contract::query()->count() . ' contracts, '
            . Project::query()->count() . ' projects, '
            . WorkItem::query()->count() . ' work items, '
            . Payslip::query()->count() . ' payslips.'
        );
    }
}

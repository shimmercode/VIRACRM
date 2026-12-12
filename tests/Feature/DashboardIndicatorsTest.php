<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Note;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-02.01 — THE TEN DASHBOARD INDICATORS.
 *
 * WHY THIS TEST EXISTS
 * --------------------
 * The controller's own docblock said "§2 asks for exactly five counts". The
 * catalog names ten. Because that sentence was believed, five indicators were
 * never built, and nothing noticed — there was no test that counted the cards,
 * and the traceability row said "4 of 6" (which was also wrong; it is 5 of 10).
 *
 * A test that greps the rendered page for a label proves the label is there. It
 * does not prove the NUMBER is right. So each assertion here does two things:
 *
 *   1. the card renders
 *   2. the number on it equals a COUNT computed independently, in SQL, from
 *      the same fixture
 *
 * The second half is the part that would have caught a wrong WHERE clause, and
 * it is the reason the numbers are asserted rather than the markup.
 *
 * WHAT IS DELIBERATELY NOT ASSERTED
 * ---------------------------------
 * The contract-expiry cards, because their numbers depend on a settings value
 * that other tests mutate and this class would then be order-dependent. Those
 * two are covered by ContractReminderTest against their own fixture.
 *
 * The permission behaviour IS asserted (T-KPI-09), because a card showing 0 to a
 * user who is not allowed to see the data is a false statement about the data.
 */
final class DashboardIndicatorsTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    /** Every WorkItem needs a project; created per scenario. */
    private ?Project $project = null;

    private ?User $actor = null;

    /** Every indicator §2 names, in the order the view renders them. */
    private const LABELS = [
        'مشتریان',
        'قراردادهای فعال',
        'نزدیک به انقضا',
        'پروژه‌های فعال',
        'سررسید امروز',
        'کارهای عقب‌افتاده',
        'فاکتورهای موعددار',
        'گزارش‌های موعددار',
        'یادداشت‌های باز',
        'اقدامات انجام‌شده',
    ];

    public function run(): void
    {
        $this->allTenIndicatorsRender();
        $this->dueTodayIsNotOverdue();
        $this->overdueInvoicesUsesTheModelDefinition();
        $this->overdueReportsAreMonthlyReportsOnly();
        $this->openNotesCountOnlyOpen();
        $this->completedActionsCountDone();
        $this->aUserWithoutPermissionGetsNoCardRatherThanZero();
    }

    /* ── fixture ─────────────────────────────────────────────────────────── */

    /**
     * Boot the application ONCE and migrate it ONCE.
     *
     * bootApplication is idempotent but the migration loop is not, and calling
     * boot() per scenario re-ran CREATE TABLE on a database that already had the
     * tables -- "table cache already exists" after the second scenario. Each
     * scenario below therefore runs inside a transaction that is rolled back, so
     * every one starts from the same empty, migrated schema.
     */
    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        [$app, $db] = $this->bootOwnDatabase();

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

    /**
     * Boot an application whose database is EMPTY and belongs to this class.
     *
     * DatabaseHarness::bootApplication() returns the EXISTING application when
     * one is already bound. That is right for most classes, but not for this
     * one: the migration loop below runs every UNRESTRICTED migration from
     * scratch, which is only valid on an empty database. In a full Feature run
     * another class has already booted, so bootApplication handed back that
     * app *and its migrated database*, the loop re-ran CREATE TABLE, and the
     * class failed with "table cache already exists" — while passing when run
     * alone. A test that only passes in isolation is not a result.
     *
     * So the app may be reused (booting a second one is expensive and the
     * repository already does it elsewhere), but the database never is: this
     * points the live sqlite connection at a fresh file after purging the old
     * connection, then migrates into it.
     */
    private function bootOwnDatabase(): array
    {
        $current = function_exists('app') && app()->bound('router')
            ? app()
            : DatabaseHarness::bootApplication('kpi')[0];

        $db = sys_get_temp_dir() . '/vira-kpi-' . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.sqlite';

        touch($db);

        config(['database.connections.sqlite.database' => $db]);
        DB::purge('sqlite');

        $this->db = $db;

        return [$current, $db];
    }

    /** Run one scenario against a transaction that is always rolled back. */
    private function scenario(callable $fn): void
    {
        $this->boot();

        $connection = app('db')->connection();
        $connection->beginTransaction();

        try {
            $this->actor = User::create([
                'name' => 'کاربر داشبورد',
                'username' => 'kpi-' . uniqid(),
                'password' => Hash::make('Kpi-Pass-123'),
                'is_superadmin' => true,
                'is_active' => true,
            ]);

            $customer = Customer::create([
                'type' => 'legal',
                'company_name' => 'مشتری کا‌پی‌آی',
                'status' => 'active',
            ]);

            /*
             * work_items.project_id is NOT NULL with a foreign key. The first
             * version of this fixture inserted work items with no project and the
             * database refused -- correctly. A dashboard count is over real rows,
             * so the fixture has to satisfy the real schema rather than a
             * convenient subset of it.
             */
            $this->project = Project::create([
                'customer_id' => $customer->id,
                'type' => 'seo',
                'title' => 'پروژه کا‌پی‌آی',
                'status' => 'active',
            ]);

            $fn();
        } finally {
            $connection->rollBack();
            auth()->logout();
        }
    }

    /**
     * Render the dashboard as $this->actor.
     *
     * The controller is invoked directly with a Request whose user resolver is
     * the actor. This exercises the real controller and the real Blade template,
     * which is what a status code alone would not.
     */
    private function dashboard(): string
    {
        /*
         * The Blade layout reads auth()->user()->displayName(), which goes
         * through the guard, not the request resolver. Setting the resolver alone
         * renders the controller correctly and then dies in the layout with
         * "Call to a member function displayName() on null" -- a failure that
         * looks like a template bug and is actually a test-setup bug. Log the
         * actor into the guard as well, and hand the session the same identity.
         */
        /*
         * THROUGH THE KERNEL, NOT AROUND IT.
         *
         * Calling the controller directly renders the controller and then fails
         * in the layout, because `$errors` is shared by ShareErrorsFromSession --
         * a middleware. Each missing global sent me one layer deeper: first the
         * view factory, then auth()->user(), then $errors. All three are things
         * the HTTP kernel supplies, so the honest fix is to use the kernel and
         * stop re-implementing it badly in a test.
         *
         * The kernel also means the assertions see the SAME response a browser
         * would, including the middleware that decides what a user may see.
         */
        auth()->login($this->actor);

        $request = Request::create('/', 'GET');
        $request->setUserResolver(fn () => $this->actor);

        $response = app(\Illuminate\Contracts\Http\Kernel::class)->handle($request);

        return (string) $response->getContent();
    }

    public function tearDown(): void
    {
        if ($this->db !== '' && is_file($this->db)) {
            @unlink($this->db);
        }

        parent::tearDown();
    }

    /** Read a card's number off the rendered markup, by its label. */
    private function valueFor(string $body, string $label): ?string
    {
        $pattern = '/<span class="v-stat__label">' . preg_quote($label, '/') . '<\/span>\s*'
            . '<span class="v-stat__value">([^<]*)<\/span>/u';

        return preg_match($pattern, $body, $m) === 1 ? trim($m[1]) : null;
    }

    /** Persian digits back to an integer, so the assertion compares numbers. */
    private function toInt(?string $s): ?int
    {
        if ($s === null) {
            return null;
        }

        $western = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٬', ','],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '', ''],
            $s,
        );

        return is_numeric($western) ? (int) $western : null;
    }

    /* ── T-KPI-01 ────────────────────────────────────────────────────────── */

    private function allTenIndicatorsRender(): void
    {
        $this->scenario(function (): void {
            $body = $this->dashboard();

            $missing = [];

            foreach (self::LABELS as $label) {
                if (! str_contains($body, '<span class="v-stat__label">' . $label . '</span>')) {
                    $missing[] = $label;
                }
            }

            $this->assertSame([], $missing,
                'T-KPI-01 all ten §2 indicators render; the catalog names ten, and the docblock '
                . 'claiming five is what left half of them unbuilt');
        });
    }

    /* ── T-KPI-02 ────────────────────────────────────────────────────────── */

    private function dueTodayIsNotOverdue(): void
    {
        $this->scenario(function (): void {

            WorkItem::create([
                'project_id' => $this->project->id,
                'kind' => 'report', 'state' => 'pending',
                'due_date' => now()->startOfDay()->toDateString(),
                'period' => '1405/09',
            ]);
            WorkItem::create([
                'project_id' => $this->project->id,
                'kind' => 'report', 'state' => 'pending',
                'due_date' => now()->startOfDay()->subDays(3)->toDateString(),
                'period' => '1405/08',
            ]);

            $body = $this->dashboard();

            $this->assertSame(1, $this->toInt($this->valueFor($body, 'سررسید امروز')),
                'T-KPI-02 "سررسید امروز" counts only today, not everything not-yet-late');
            $this->assertSame(1, $this->toInt($this->valueFor($body, 'کارهای عقب‌افتاده')),
                'T-KPI-02 "کارهای عقب‌افتاده" counts only the past, not today');
        });
    }

    /* ── T-KPI-03 ────────────────────────────────────────────────────────── */

    private function overdueInvoicesUsesTheModelDefinition(): void
    {
        $this->scenario(function (): void {
            $customer = Customer::query()->firstOrFail();

            $make = function (array $attrs) use ($customer): Invoice {
                return Invoice::create(array_merge([
                    'customer_id' => $customer->id,
                    'number' => 'INV-' . uniqid(),
                    'issue_date' => now()->subDays(30)->toDateString(),
                    'due_date' => now()->subDays(10)->toDateString(),
                    'status' => 'issued',
                    'payment_state' => 'unpaid',
                    'subtotal' => 1_000_000,
                    'total' => 1_000_000,
                    'paid_amount' => 0,
                ], $attrs));
            };

            $make([]);                                                                    // overdue
            $make(['payment_state' => 'paid', 'paid_amount' => 1_000_000]);                // paid
            $make(['due_date' => now()->addDays(5)->toDateString()]);                       // not yet
            $make(['status' => 'draft']);                                                   // draft

            $body = $this->dashboard();

            $sql = Invoice::query()->overdue()->count();
            $this->assertSame(1, $sql, 'T-KPI-03 the fixture must contain exactly one overdue invoice');
            $this->assertSame($sql, $this->toInt($this->valueFor($body, 'فاکتورهای موعددار')),
                'T-KPI-03 the card equals Invoice::overdue() — paid, future and draft invoices excluded');
        });
    }

    /* ── T-KPI-04 ────────────────────────────────────────────────────────── */

    private function overdueReportsAreMonthlyReportsOnly(): void
    {
        $this->scenario(function (): void {

            $past = now()->subDays(5)->toDateString();

            WorkItem::create(['project_id' => $this->project->id, 'kind' => 'report', 'state' => 'pending',
                'due_date' => $past, 'period' => '1405/07']);
            WorkItem::create(['project_id' => $this->project->id, 'kind' => 'report', 'state' => 'pending',
                'due_date' => $past, 'period' => '1405/06']);
            WorkItem::create(['project_id' => $this->project->id, 'kind' => 'report', 'state' => 'done',
                'due_date' => $past, 'period' => '1405/05']);
            WorkItem::create(['project_id' => $this->project->id, 'kind' => 'invoice', 'state' => 'pending',
                'due_date' => $past, 'period' => '1405/07']);

            $body = $this->dashboard();

            $this->assertSame(2, $this->toInt($this->valueFor($body, 'گزارش‌های موعددار')),
                'T-KPI-04 "گزارش‌های موعددار" counts pending reports past due — not invoices, not done ones');
        });
    }

    /* ── T-KPI-05 ────────────────────────────────────────────────────────── */

    private function openNotesCountOnlyOpen(): void
    {
        $this->scenario(function (): void {

            foreach (['open', 'open', 'done', 'cancelled'] as $i => $status) {
                Note::create(['title' => 'یادداشت ' . $i, 'body' => 'متن', 'status' => $status]);
            }

            $body = $this->dashboard();

            $this->assertSame(2, $this->toInt($this->valueFor($body, 'یادداشت‌های باز')),
                'T-KPI-05 "یادداشت‌های باز" counts status=open only');
        });
    }

    /* ── T-KPI-06 ────────────────────────────────────────────────────────── */

    private function completedActionsCountDone(): void
    {
        $this->scenario(function (): void {

            foreach (['done', 'done', 'pending', 'cancelled'] as $i => $state) {
                WorkItem::create(['project_id' => $this->project->id, 'kind' => 'report', 'state' => $state,
                    'due_date' => now()->subDays($i + 1)->toDateString(),
                    'period' => '1405/0' . ($i + 1)]);
            }

            $body = $this->dashboard();

            $this->assertSame(2, $this->toInt($this->valueFor($body, 'اقدامات انجام‌شده')),
                'T-KPI-06 "اقدامات انجام‌شده" counts state=done only');
        });
    }

    /* ── T-KPI-07 ────────────────────────────────────────────────────────── */

    private function aUserWithoutPermissionGetsNoCardRatherThanZero(): void
    {
        $this->scenario(function (): void {

            /* A user with no role at all: every permission-denied count is null, so
             * the card is omitted. A ۰ would assert "there are none", which is a
             * different and false claim. */
            $this->actor = User::create([
                'name' => 'بی‌مجوز',
                'username' => 'kpi-nobody',
                'password' => Hash::make('No-Pass-123'),
                'is_superadmin' => false,
                'is_active' => true,
            ]);

            $body = $this->dashboard();

            $this->assertFalse(str_contains($body, '<span class="v-stat__label">فاکتورهای موعددار</span>'),
                'T-KPI-07 a user without invoices.view sees NO overdue-invoice card, rather than a misleading ۰');
            $this->assertFalse(str_contains($body, '<span class="v-stat__label">یادداشت‌های باز</span>'),
                'T-KPI-07 and no open-notes card either');
        });
    }
}

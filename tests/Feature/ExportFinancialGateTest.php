<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Project;
use App\Models\Role;
use App\Models\Customer;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-09.06 / T-XLSX-9b — THE AMOUNT COLUMNS ARE GATED PER REQUEST.
 *
 * The export's docblock makes a specific promise: an export is "the easiest way
 * to walk a number out of a system that would not show it on screen", so the
 * amount columns are gated on `projects.view_financials` — the same grant the
 * project screen uses — and evaluated on the REQUEST rather than at route
 * registration.
 *
 * That promise had never been executed. xlsx-format-validation proves 24 things
 * about the file's bytes, judged by openpyxl; every one of them is about format.
 * None of them touches the column gate, because the harness that produced them
 * has no Laravel install to change a role in. So the gate was the one part of
 * this feature nobody had run.
 *
 * WHY THIS NEEDS ITS OWN CLASS
 * ----------------------------
 * It needs a real container, because the thing under test is `hasPermission()`
 * reading the authenticated user's roles through the same relation the screens
 * use. A Capsule has no auth. It also needs a user whose permissions it controls,
 * which means building a role — not switching between the four seeded codes,
 * where both roles that can even reach the export also hold the financial grant.
 */
final class ExportFinancialGateTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    public function run(): void
    {
        $this->scenario(fn () => $this->aUserWithoutTheGrantGetsNoAmountColumns());
        $this->scenario(fn () => $this->aUserWithTheGrantGetsThem());
    }

    /* ── boot ────────────────────────────────────────────────────────────── */

    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if (! function_exists('app') || ! app()->bound('router')) {
            DatabaseHarness::bootApplication('export-gate');
        }

        $this->db = sys_get_temp_dir() . '/vira-exportgate-' . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.sqlite';

        touch($this->db);

        config(['database.connections.sqlite.database' => $this->db]);
        DB::purge('sqlite');

        foreach ((function () {
            $files = glob(base_path('database/migrations/*.php'));
            sort($files);

            return $files;
        })() as $file) {
            $name = basename($file, '.php');

            if (\App\Support\Migrations\MigrationPolicy::for($name)
                !== \App\Support\Migrations\MigrationPolicy::UNRESTRICTED) {
                continue;
            }

            (require $file)->up();
        }

        $this->booted = true;
    }

    private function scenario(callable $fn): void
    {
        $this->boot();

        $connection = app('db')->connection();
        $connection->beginTransaction();

        try {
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

    /* ── fixture ─────────────────────────────────────────────────────────── */

    /**
     * A user holding exactly `reports.view`, optionally plus the amount grant.
     *
     * Built as a role rather than reusing a seeded one on purpose: the seeded
     * `accountant` and `manager` both hold `projects.view_financials`, so
     * switching between them can never produce the "may export, may not see
     * amounts" user this check is about.
     */
    private function userWith(string $name, bool $canSeeAmounts): User
    {
        $user = User::create([
            'name' => $name,
            'username' => strtolower($name) . '-' . uniqid(),
            'password' => Hash::make('Irrelevant-1!'),
            'is_active' => true,
        ]);

        $codes = ['reports.view'];

        if ($canSeeAmounts) {
            $codes[] = 'projects.view_financials';
        }

        $role = Role::create([
            'code' => strtolower($name) . '-' . uniqid(),
            'title' => $name,
        ]);

        /* The permission catalog is normally built by RoleSeeder, which a
         * migration-only boot never runs. Creating the two rows this test needs
         * is deliberate: it names exactly which grants are under test instead of
         * inheriting a seeded matrix whose other rows are irrelevant here. */
        foreach ($codes as $code) {
            /* `area` and `action` are NOT NULL because the UI groups the
             * matrix by them — they are the two halves the code is built from,
             * so deriving them from the code keeps the row self-consistent. */
            [$area, $action] = array_pad(explode('.', $code, 2), 2, 'view');

            Permission::query()->firstOrCreate(
                ['code' => $code],
                ['area' => $area, 'action' => $action, 'title' => $code],
            );
        }

        $permissionIds = Permission::query()
            ->whereIn('code', $codes)
            ->pluck('id')
            ->all();

        $this->assertCount(count($codes), $permissionIds,
            "precondition: every permission code must exist — got " . implode(', ', $codes));

        $role->permissions()->sync($permissionIds);
        $user->roles()->sync([$role->id]);
        $user->unsetRelation('roles');
        $user->load('roles.permissions');

        $user->refresh();

        $this->assertTrue($user->hasPermission('reports.view'),
            'precondition: the fixture user holds reports.view');

        return $user;
    }

    private function seedOneInvoice(): void
    {
        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت خروجی',
            'status' => 'active',
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژهٔ خروجی',
            'status' => 'active',
        ]);

        WorkItem::create([
            'project_id' => $project->id,
            'kind' => 'invoice',
            'period' => '1405/03',
            'state' => 'pending',
            'due_date' => now()->addDays(5)->toDateString(),
            'invoice_number' => 'INV-GATE-1',
            'invoice_amount' => 4_200_000,
        ]);
    }

    /** Run the export and return the XLSX bytes. */
    private function exportAs(User $user): string
    {
        \Illuminate\Support\Facades\Auth::login($user);

        $request = \Illuminate\Http\Request::create('/reports/work-items/export', 'GET');
        $request->setUserResolver(fn () => $user);

        $response = app(\Illuminate\Contracts\Http\Kernel::class)->handle($request);

        $this->assertSame(200, $response->getStatusCode(),
            'REQ-09.06 the export must be reachable for a user holding reports.view');

        if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            ob_start();
            $response->sendContent();

            return (string) ob_get_clean();
        }

        return (string) $response->getContent();
    }

    /* ══ T-XLSX-9b ═════════════════════════════════════════════════════════ */

    /**
     * Without the grant the file must not contain the amount columns.
     *
     * Asserted against the SHEET'S SHARED STRINGS, which is where a real XLSX
     * keeps its header text: 'مبلغ (ریال)' is written once into the string table
     * and referenced by index. A check that the file is merely smaller would
     * pass for a file that is smaller for an unrelated reason, and a check that
     * greps the raw zip bytes for the literal header would never match at all
     * because the entry is deflated.
     */
    private function aUserWithoutTheGrantGetsNoAmountColumns(): void
    {
        $this->seedOneInvoice();

        $bytes = $this->exportAs($this->userWith('limited', false));
        $sheet = $this->sheetXml($bytes);

        $this->assertTrue($sheet !== '', 'T-XLSX-9b the export must produce a worksheet');

        $this->assertFalse(str_contains($sheet, 'مبلغ (ریال)'),
            'T-XLSX-9b the amount column must be ABSENT for a user without '
            . 'projects.view_financials — an export is the easiest way to walk a '
            . 'number out of a system that would not show it on screen');

        $this->assertFalse(str_contains($sheet, 'شماره فاکتور'),
            'T-XLSX-9b the invoice-number column travels with the amount and '
            . 'must be absent under the same grant');

        /* THE CONTROL, and it is the assertion that makes the two above mean
         * anything: without it a file that failed to generate would satisfy
         * every "must not contain". The due-date column is what a non-financial
         * user IS allowed to see. */
        $this->assertTrue(str_contains($sheet, 'تاریخ سررسید'),
            'T-XLSX-9b the export must still have been produced — the due-date '
            . 'column a non-financial user may see is present');

        /* And the amount VALUE must not be reachable either. A gate that hid the
         * header while still writing the cells would leak the number without its
         * label, which is worse than not exporting at all because it looks safe. */
        $this->assertFalse(str_contains($sheet, '4200000'),
            'T-XLSX-9b the amount VALUE must not be in the file either — hiding '
            . 'the header while writing the cell would leak the number unlabelled');
    }

    /**
     * With the grant both columns appear. Together with the test above this
     * pins the behaviour in both directions rather than only one.
     */
    private function aUserWithTheGrantGetsThem(): void
    {
        $this->seedOneInvoice();

        $sheet = $this->sheetXml($this->exportAs($this->userWith('privileged', true)));

        $this->assertTrue(str_contains($sheet, 'مبلغ (ریال)'),
            'T-XLSX-9b a user holding projects.view_financials must see the amount column');

        $this->assertTrue(str_contains($sheet, 'شماره فاکتور'),
            'T-XLSX-9b a user holding projects.view_financials must see the invoice number');

        $this->assertTrue(str_contains($sheet, '4200000'),
            'T-XLSX-9b the actual amount must appear when the grant is held — the '
            . 'mirror of the assertion above, so the gate cannot pass by hiding the '
            . 'columns from everyone');
    }

    /**
     * Read the sheet's cells out of an XLSX without a zip extension.
     *
     * Two facts about this writer shape the helper:
     *
     *   • it writes STORED (uncompressed) zip entries, so the bytes can be
     *     walked directly — but the method is still honoured, because switching
     *     to deflate is a one-line change someone will make for size;
     *   • it writes strings INLINE (`t="inlineStr"` with `<is><t>`), not into a
     *     shared-strings table. A check that looked for `sharedStrings.xml`
     *     would find no such entry and report every assertion as "not present",
     *     which is a false negative in the safe direction but would silently
     *     stop testing anything.
     */
    private function sheetXml(string $bytes): string
    {
        $offset = 0;

        while (($pos = strpos($bytes, "PK\x03\x04", $offset)) !== false) {
            $meta = unpack('vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vnameLen/vextraLen', substr($bytes, $pos + 4, 26));

            $dataStart = $pos + 30 + $meta['nameLen'] + $meta['extraLen'];
            $name = substr($bytes, $pos + 30, $meta['nameLen']);
            $data = substr($bytes, $dataStart, $meta['compressed']);

            if ($name === 'xl/worksheets/sheet1.xml') {
                return $meta['method'] === 8 ? (string) @gzinflate($data) : $data;
            }

            $offset = $dataStart + $meta['compressed'];
        }

        return '';
    }
}

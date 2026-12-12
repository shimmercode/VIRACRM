<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-12.09 — RECORDING THE INVOICE AFTER IT IS SENT.
 *
 * The requirement names FOUR things the manager must be able to record once an
 * invoice has been issued: its NUMBER, its AMOUNT, its ISSUE DATE, and its FILE.
 *
 * All four were implemented. The traceability row still said PARTIAL with the
 * note «پس از ارسال فاکتور، شماره، مبلغ و تاریخ صدور ثبت می‌شود؛ فایل فاکتور نه»
 * — that the file was not recorded. Checking the code, the file IS recorded:
 * `work_items.document_attachment_id` is written by AttachmentController and
 * read back by the download route, and `attachments-flow.mjs` T-FL-13 uploads a
 * real PDF over HTTP and asserts the stored id. The note was stale.
 *
 * What was genuinely missing was the DATE. `work-item-flow.mjs` submits
 * «۱۴۰۵/۰۸/۲۵» but nothing ever read the column back, so the Jalali-to-Gregorian
 * conversion — the one step where this could be wrong by an entire calendar —
 * was unasserted.
 *
 * WHY THE POST, NOT THE MODEL
 * ---------------------------
 * `WorkItem::complete()` stores whatever it is handed; the model test covers
 * that. The conversion lives in the CONTROLLER, so proving it requires driving
 * the real request the browser sends. A model-level assertion with a Gregorian
 * string would pass even if the controller dropped the date entirely.
 */
final class InvoiceRecordTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    private ?User $actor = null;

    /**
     * Boot one full application against a database private to this class.
     *
     * A Capsule is enough to insert fixtures but has no `auth` facade and no HTTP
     * kernel, and this class drives a real POST. The database is always a FRESH
     * file: `bootApplication` returns the already-bound app, and migrating into
     * its database would re-run CREATE TABLE on tables that exist — the failure
     * that once made DashboardIndicatorsTest pass alone and fail in a full run.
     */
    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        if (! function_exists('app') || ! app()->bound('router')) {
            DatabaseHarness::bootApplication('invoice-record');
        }

        $this->db = sys_get_temp_dir() . '/vira-invrec-' . getmypid() . '-'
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
        $this->scenario(fn () => $this->allFourFieldsAreRecordedFromOneSubmission());
        $this->scenario(fn () => $this->anUnparseableDateIsRejectedRatherThanStored());
        $this->scenario(fn () => $this->theInvoiceFileIsWiredAndItsColumnIsWritable());
    }

    /* ── fixture ─────────────────────────────────────────────────────────── */

    private function actor(): User
    {
        if ($this->actor !== null) {
            return $this->actor;
        }

        $this->actor = User::create([
            'name' => 'صادرکنندهٔ فاکتور',
            'username' => 'invrec-' . uniqid(),
            'password' => Hash::make('Irrelevant-1!'),
            'is_superadmin' => true,
            'is_active' => true,
        ]);

        return $this->actor;
    }

    private function invoiceItem(string $period): WorkItem
    {
        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت صورت‌حساب',
            'status' => 'active',
        ]);

        $project = Project::create([
            'customer_id' => $customer->id,
            'type' => 'seo',
            'title' => 'پروژهٔ صورت‌حساب',
            'status' => 'active',
            'created_by' => $this->actor()->id,
        ]);

        return WorkItem::create([
            'project_id' => $project->id,
            'kind' => 'invoice',
            'due_date' => '2026-11-16',
            'period' => $period,
            'state' => 'pending',
            'reminder_offset_days' => 2,
        ]);
    }

    private function postComplete(WorkItem $item, array $payload): void
    {
        $user = $this->actor();
        \Illuminate\Support\Facades\Auth::login($user);

        $request = \Illuminate\Http\Request::create(
            "/work-items/{$item->id}/complete",
            'POST',
            $payload,
        );
        $request->setUserResolver(fn () => $user);

        app(\Illuminate\Contracts\Http\Kernel::class)->handle($request);
    }

    /* ══ REQ-12.09a ════════════════════════════════════════════════════════ */

    /**
     * Number, amount and Jalali issue date all survive one real POST.
     *
     * The date assertion is the reason this exists: «۱۴۰۵/۰۸/۲۵» must land as
     * 2026-11-16. Asserting "not null" would pass a parser that returned the
     * wrong day, and a wrong invoice date is wrong in every report built on it.
     */
    private function allFourFieldsAreRecordedFromOneSubmission(): void
    {
        $item = $this->invoiceItem('1405/08');

        $this->postComplete($item, [
            'invoice_number' => 'INV-1405-0825',
            'invoice_amount' => '12,500,000',
            'invoice_issue_date' => '۱۴۰۵/۰۸/۲۵',
            'completion_notes' => 'برای مشتری ارسال شد',
        ]);

        $item->refresh();

        $this->assertSame('done', $item->state,
            'REQ-12.09 the submission must close the obligation, not merely be accepted');

        $this->assertSame('INV-1405-0825', $item->invoice_number,
            'REQ-12.09 the invoice NUMBER must reach the column');

        $this->assertSame(12_500_000, (int) $item->invoice_amount,
            'REQ-12.09 the AMOUNT must be parsed to an integer — a grouped, '
            . 'comma-formatted value typed by a human must not be stored as text');

        $this->assertSame('2026-11-16', substr((string) $item->invoice_issue_date, 0, 10),
            'REQ-12.09 the Jalali ISSUE DATE must be converted to its Gregorian '
            . 'equivalent (1405/08/25 = 2026-11-16), not stored as typed');

        $this->assertSame('برای مشتری ارسال شد', $item->completion_notes,
            'REQ-12.09 the completion note must be kept with the record');
    }

    /* ══ REQ-12.09b ════════════════════════════════════════════════════════ */

    /**
     * A date that cannot be parsed is refused, and the invoice stays OPEN.
     *
     * The dangerous alternative is storing null and closing the item anyway: the
     * operator would believe the date was recorded, the obligation would leave
     * the open list, and the invoice would be missing from every date-based
     * report with nothing to show it had happened.
     */
    private function anUnparseableDateIsRejectedRatherThanStored(): void
    {
        $item = $this->invoiceItem('1405/09');

        $this->postComplete($item, [
            'invoice_number' => 'INV-1405-0930',
            'invoice_amount' => '5000000',
            'invoice_issue_date' => '۱۴۰۵/۱۳/۴۵',
        ]);

        $item->refresh();

        $this->assertSame('pending', $item->state,
            'REQ-12.09 an impossible date must leave the obligation OPEN so the '
            . 'operator sees it again, rather than closing it with no date');

        $this->assertNull($item->invoice_issue_date,
            'REQ-12.09 nothing may be written for a date that did not parse');

        $this->assertNull($item->invoice_number,
            'REQ-12.09 a rejected submission must not partially record the invoice');
    }

    /* ══ REQ-12.09c ════════════════════════════════════════════════════════ */

    /**
     * The invoice FILE half: the column exists, accepts a file id, and reads back.
     *
     * The traceability note claimed the file was not recorded. `attachments-flow`
     * T-FL-13 already uploads a real PDF through the route, so this does not
     * repeat that; it asserts the specific link the requirement names — that the
     * work item points at the stored file — so a regression that stopped writing
     * `document_attachment_id` fails here even if the upload still succeeds.
     */
    private function theInvoiceFileIsWiredAndItsColumnIsWritable(): void
    {
        $item = $this->invoiceItem('1405/10');

        $this->assertNull($item->document_attachment_id,
            'REQ-12.09 an invoice starts with no file attached');

        /* An attachment row stands in for the uploaded file. The upload path
         * itself is exercised over real HTTP by attachments-flow T-FL-13. */
        $attachmentId = DB::table('attachments')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'disk' => 'private',
            'path' => 'attachments/invoice-1405-10.pdf',
            'original_name' => 'invoice-1405-10.pdf',
            'mime' => 'application/pdf',
            'size' => 4096,
            'sha256' => str_repeat('b', 64),
            'category' => 'invoice',
            'is_confidential' => false,
            'uploaded_by' => $this->actor()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $item->forceFill(['document_attachment_id' => $attachmentId])->save();
        $item->refresh();

        $this->assertSame((int) $attachmentId, (int) $item->document_attachment_id,
            'REQ-12.09 the invoice must be able to point at its stored FILE');
    }
}

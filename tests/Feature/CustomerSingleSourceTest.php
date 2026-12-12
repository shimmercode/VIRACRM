<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Project;
use Tests\support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-03.08 — «یک‌بار ثبت اطلاعات مشتری» (single source of truth).
 *
 * The requirement: customer information is entered ONCE and referenced from
 * contract / project / invoice. The traceability row said "single customer
 * record" with the note "credentials not joined", which is about a different
 * subject entirely and proves nothing about duplication.
 *
 * WHY THIS IS A SCHEMA TEST AND NOT A READ-THE-FORMS TEST
 * -------------------------------------------------------
 * The failure this requirement is about is a COLUMN: a `customer_name` copied
 * onto `contracts` that goes stale when the customer is renamed. You cannot find
 * that by reading controllers; you find it by asking the schema whether the
 * column exists at all. So the primary assertion here is structural.
 *
 * The second assertion is behavioural: rename the customer and require that
 * every projection of it — the contract view, the project view, the invoice
 * view — shows the NEW name without a single update to those tables. If a copy
 * existed anywhere, it would still say the old one.
 */
final class CustomerSingleSourceTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    public function run(): void
    {
        $this->noDependentTableCopiesCustomerFields();
        $this->aRenamePropagatesWithoutTouchingDependants();
        $this->anInvoiceCannotBorrowAnotherCustomersIdentity();
    }

    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        [$app, $db] = DatabaseHarness::bootApplication('ssot');
        $this->db = $db;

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
            $fn();
        } finally {
            $connection->rollBack();
        }
    }

    /* ── T-SSOT-01 ───────────────────────────────────────────────────────── */

    private function noDependentTableCopiesCustomerFields(): void
    {
        $this->scenario(function (): void {
            /*
             * Columns that would be a COPY of customer data rather than a
             * reference to it. `customer_id` is the correct answer; any of these
             * is the defect.
             */
            $forbidden = [
                'customer_name', 'customer_title', 'company_name',
                'customer_phone', 'customer_mobile', 'customer_email',
                'customer_national_id', 'national_id', 'mobile', 'phone',
            ];

            /*
             * work_items is deliberately NOT in this list. A work item reaches
             * its customer through project_id, not directly, and that is a
             * STRICTER form of single source than a direct reference: there is
             * still exactly one path. Asserting customer_id on it would have
             * been a finding that is not a defect.
             */
            foreach (['contracts', 'projects', 'invoices'] as $table) {
                $columns = array_map(
                    fn ($c) => $c->name,
                    app('db')->connection()->select("PRAGMA table_info(\"{$table}\")"),
                );

                $copies = array_values(array_intersect($forbidden, $columns));

                $this->assertSame([], $copies,
                    "T-SSOT-01 {$table} stores no copy of customer data; it references customer_id "
                    . 'and nothing else. A copy would go stale the first time the customer is renamed');

                $this->assertTrue(in_array('customer_id', $columns, true),
                    "T-SSOT-01 and {$table} does carry the reference");
            }
        });
    }

    /* ── T-SSOT-02 ───────────────────────────────────────────────────────── */

    private function aRenamePropagatesWithoutTouchingDependants(): void
    {
        $this->scenario(function (): void {
            $customer = Customer::create([
                'type' => 'legal',
                'company_name' => 'نام نخست',
                'status' => 'active',
            ]);

            $contract = Contract::create([
                'customer_id' => $customer->id,
                'number' => 'C-SSOT-1',
                'start_date' => now()->toDateString(),
                'status' => 'active',
                'title' => 'قرارداد آزمون',
            ]);

            $project = Project::create([
                'customer_id' => $customer->id,
                'contract_id' => $contract->id,
                'type' => 'seo',
                'title' => 'پروژهٔ آزمون',
                'status' => 'active',
            ]);

            $invoice = Invoice::create([
                'customer_id' => $customer->id,
                'number' => 'INV-SSOT-1',
                'issue_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'status' => 'issued',
                'payment_state' => 'unpaid',
                'subtotal' => 1_000_000,
                'total' => 1_000_000,
            ]);

            /* Rename ONCE, on the customer. */
            $customer->update(['company_name' => 'نام دوم']);

            /*
             * Every dependent now projects the new name through its relation.
             * No row in contracts/projects/invoices was written.
             */
            $this->assertSame('نام دوم', Contract::find($contract->id)->customer->company_name,
                'T-SSOT-02 the contract shows the renamed customer');

            $this->assertSame('نام دوم', Project::find($project->id)->customer->company_name,
                'T-SSOT-02 the project shows the renamed customer');

            $this->assertSame('نام دوم', Invoice::find($invoice->id)->customer->company_name,
                'T-SSOT-02 the invoice shows the renamed customer');

            /* And the dependant rows really were not touched. */
            $this->assertSame(
                $contract->updated_at->toDateTimeString(),
                Contract::find($contract->id)->updated_at->toDateTimeString(),
                'T-SSOT-02 the rename wrote nothing to contracts — proof the name is not stored there',
            );
        });
    }

    /* ── T-SSOT-03 ───────────────────────────────────────────────────────── */

    private function anInvoiceCannotBorrowAnotherCustomersIdentity(): void
    {
        $this->scenario(function (): void {
            /*
             * A reference that can point at the WRONG customer is not a single
             * source of truth either. The FK must exist, so an invoice cannot be
             * created against a customer id that does not resolve.
             */
            /*
             * STRONGER THAN EXPECTED: the insert itself is refused, because the
             * foreign key is enforced at the database level, not merely checked
             * in a validator that a future controller might forget to call.
             *
             * The first version of this test created the row and then asserted
             * that resolving ->customer threw. It never got that far: the INSERT
             * failed with "FOREIGN KEY constraint failed". That is the better
             * outcome and the assertion now says so, rather than being relaxed to
             * accommodate the weaker behaviour I had assumed.
             */
            $this->assertThrows(
                \Illuminate\Database\QueryException::class,
                fn () => Invoice::create([
                    'customer_id' => 999_999,
                    'number' => 'INV-ORPHAN',
                    'issue_date' => now()->toDateString(),
                    'due_date' => now()->addDays(30)->toDateString(),
                    'status' => 'draft',
                    'payment_state' => 'unpaid',
                    'subtotal' => 1,
                    'total' => 1,
                ]),
                'T-SSOT-03 an invoice cannot reference a customer that does not exist — the FK '
                . 'refuses the INSERT, so no document can ever print with no buyer',
            );
        });
    }
}

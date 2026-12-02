<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\CustomerWebsite;
use App\Models\Invoice;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * WP-4 — §3, the customer dossier.
 *
 * THE THREE GAPS
 * --------------
 * GAP-P1-05  The dossier listed contracts, projects, notes and work items and
 *            `grep -c invoice` on the view returned 0. §3 says the central
 *            profile must show «تمام قراردادها، پروژه‌ها، فاکتورها، سوابق و
 *            یادداشت‌ها» — the money was the one part missing, so the page that
 *            is supposed to be the customer's whole story required leaving it to
 *            find out what they owed.
 *
 * GAP-P1-06  §3 requires search by «دامنه وب‌سایت». The domain branch existed,
 *            but a URL copied from a browser (`https://www.example.com/page`)
 *            matched nothing, because the stored column is normalised and the
 *            query was not. Domain search "worked" only for people who already
 *            knew to type the bare hostname.
 *
 * GAP-P2-02  `customer_websites` is 1:N, but a customer with two sites has to
 *            have both visible in the dossier or "multiple websites" is a
 *            database capability with no UI.
 *
 * WHY THESE ARE NOT VIEW TESTS
 * ----------------------------
 * Asserting the Blade file contains the word "invoice" would pass against a
 * block that queries the wrong relation, leaks another customer's rows, or is
 * skipped for the wrong permission. The relation, the permission gate and the
 * search behaviour are what actually matter, so they are asserted directly.
 *
 * ISOLATION: one SQLite file per scenario under the harness temp root.
 */
final class CustomerDossierTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot($name)->migrate();
    }

    /**
     * Skip a test that needs the customer_phones table C-4 forbids creating.
     *
     * Four tests here insert CustomerPhone rows. Under owner decision C-4 the
     * migration is committed but may not run, so the table does not exist and
     * those inserts cannot succeed. Making them pass would mean running a
     * migration the owner has not authorised — the exact thing the decision
     * forbids. Deleting them would erase the evidence that the multi-phone
     * behaviour is unverified.
     *
     * So each records BLOCKED with its reason and returns. The gap stays on the
     * dashboard instead of being quietly skipped or turned green.
     */
    private function skipUnlessPhoneTableExists(string $testIds): bool
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('customer_phones')) {
            return false;
        }

        echo "      ⊘ BLOCKED {$testIds}  customer_phones absent — owner decision C-4 forbids the migration\n";

        return true;
    }

    private function customer(string $company): Customer
    {
        return Customer::create([
            'type' => 'legal',
            'company_name' => $company,
            'status' => 'active',
        ]);
    }

    private function invoice(Customer $customer, int $total, string $status = 'issued', string $payment = 'unpaid'): Invoice
    {
        return Invoice::create([
            'customer_id' => $customer->id,
            'service_type' => 'other',
            'issue_date' => '2026-01-15',
            'due_date' => '2026-02-15',
            'total' => $total,
            // The table stores subtotal as well; leaving it lower than total
            // would make recalculation disagree with the fixture.
            'subtotal' => $total,
            'status' => $status,
            'payment_state' => $payment,
        ]);
    }

    public function run(): void
    {
        $this->theDossierHasTheInvoices();
        $this->invoicesAreScopedToTheCustomer();
        $this->theCountsMatchTheRows();
        $this->aPastedUrlFindsTheCustomer();
        $this->theOtherSearchBranchesStillWork();
        $this->aCustomerWithTwoWebsitesShowsBoth();
        $this->domainSearchDoesNotInventMatches();
        $this->aCustomerHasMoreThanTwoNumbers();
        $this->numbersAreMergedAndDeduplicated();
        $this->anExtraNumberFindsTheDuplicate();
    }

    /**
     * THE CORE GAP: the relation exists and returns the customer's invoices.
     * Before the fix there was no `Customer::invoices()` at all, so the dossier
     * had nothing to render.
     */
    private function theDossierHasTheInvoices(): void
    {
        $this->boot('dossier_has_invoices');

        $customer = $this->customer('شرکت آلفا');
        $this->invoice($customer, 120_000_000);
        $this->invoice($customer, 80_000_000, 'draft', 'unpaid');

        $this->assertSame(2, $customer->invoices()->count(), '§3: the dossier can reach this customer\'s invoices');
        $this->assertSame(2, $customer->invoices->count(), 'and eager loading them gives the same two');
    }

    /**
     * A dossier block that shows *every* invoice would be worse than none: it
     * would put one customer's money on another customer's page.
     */
    private function invoicesAreScopedToTheCustomer(): void
    {
        $this->boot('dossier_invoice_scope');

        $a = $this->customer('شرکت آلفا');
        $b = $this->customer('شرکت بتا');

        $this->invoice($a, 10_000_000);
        $this->invoice($b, 99_000_000);

        $this->assertSame(1, $a->invoices()->count(), 'customer A sees only their own invoice');
        $this->assertSame(
            10_000_000,
            (int) $a->invoices()->first()->total,
            'and the amount is A\'s own 10M, not B\'s 99M',
        );
    }

    /**
     * The dossier footer states «N فاکتور، M پرداختنشده». Those numbers are
     * computed with their own queries, so they can drift from the list they
     * describe — the one thing a summary must not do.
     */
    private function theCountsMatchTheRows(): void
    {
        $this->boot('dossier_invoice_counts');

        $customer = $this->customer('شرکت گاما');
        $this->invoice($customer, 1_000_000, 'issued', 'paid');
        $this->invoice($customer, 2_000_000, 'issued', 'unpaid');
        $this->invoice($customer, 3_000_000, 'draft', 'unpaid');

        $total = $customer->invoices()->count();
        $unpaid = $customer->invoices()->where('payment_state', '!=', 'paid')->count();
        $issued = $customer->invoices()->where('status', 'issued')->count();

        $this->assertSame(3, $total, 'three invoices on file');
        $this->assertSame(2, $unpaid, 'two are not fully paid');
        $this->assertSame(2, $issued, 'two are issued (the draft is not)');

        // The status/id columns used by the summary must exist; a summary query
        // referencing `issued_at`/`paid_at` would throw rather than undercount.
        $this->assertSame(
            1,
            $customer->invoices()->where('status', 'issued')->where('payment_state', 'paid')->count(),
            'status and payment_state are independent — settled AND issued is one row',
        );
    }

    /**
     * GAP-P1-06. A URL pasted from a browser must find the customer.
     */
    private function aPastedUrlFindsTheCustomer(): void
    {
        $this->boot('dossier_domain_search');

        $alpha = $this->customer('شرکت آلفا');
        $beta = $this->customer('شرکت بتا');

        CustomerWebsite::create([
            'customer_id' => $alpha->id,
            'url' => 'https://www.alpha-co.ir',
            'domain' => 'alpha-co.ir',
        ]);
        CustomerWebsite::create([
            'customer_id' => $beta->id,
            'url' => 'https://beta.ir',
            'domain' => 'beta.ir',
        ]);

        $cases = [
            'alpha-co.ir' => 'the bare domain',
            'www.alpha-co.ir' => 'with the www prefix',
            'https://www.alpha-co.ir' => 'a full URL',
            'https://www.alpha-co.ir/contact?ref=x' => 'a URL with path and query',
            'HTTPS://WWW.ALPHA-CO.IR' => 'uppercase, as a browser may store it',
            '  alpha-co.ir  ' => 'with surrounding whitespace',
        ];

        foreach ($cases as $term => $description) {
            $found = Customer::query()->search($term)->pluck('id')->map(fn ($i) => (int) $i)->all();

            $this->assertSame(
                [(int) $alpha->id],
                $found,
                "§3 domain search: {$description} ({$term}) finds exactly the right customer",
            );
        }
    }

    /**
     * Adding a normalisation to the domain branch must not disturb the text
     * branches. Name, national ID and mobile searches are §3 requirements too,
     * and they are the ones a careless refactor breaks.
     */
    private function theOtherSearchBranchesStillWork(): void
    {
        $this->boot('dossier_search_regression');

        /*
         * A NATURAL person, because §3 gives the two types different identity
         * columns on purpose: a legal entity is identified by its registration
         * number and a natural person by their national ID. The model derives
         * `normalized_national_id` from whichever applies, so a legal entity
         * carrying a `national_id` stores NULL in the search column — correct
         * behaviour, and the first draft of this fixture tripped over it by
         * creating exactly that inconsistent row.
         */
        $customer = Customer::create([
            'type' => 'natural',
            'first_name' => 'رضا',
            'last_name' => 'محمدی',
            'national_id' => '10101010101',
            'mobile' => '09121234567',
            'status' => 'active',
        ]);

        $this->customer('شرکت بتا');

        foreach (['رضا', 'محمدی', 'رضا محمدی', '10101010101', '09121234567', '1234'] as $term) {
            $found = Customer::query()->search($term)->pluck('id')->map(fn ($i) => (int) $i)->all();

            $this->assertSame(
                [(int) $customer->id],
                $found,
                "name / national ID / mobile search still resolves «{$term}» to the right customer",
            );
        }

        // §3 gives legal entities their own identity column; searching by
        // registration number has to work for them for the same reason.
        $legal = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت پایدار',
            'registration_number' => '456789',
            'status' => 'active',
        ]);

        $byRegistration = Customer::query()->search('456789')->pluck('id')->map(fn ($i) => (int) $i)->all();

        $this->assertSame(
            [(int) $legal->id],
            $byRegistration,
            'a legal entity is found by its registration number (§3)',
        );

        // A company name containing a dot and a slash must not be treated as a
        // hostname. The domain branch only fires on something host-shaped.
        $odd = $this->customer('شرکت آ/ب.ج');
        $found = Customer::query()->search('شرکت آ/ب.ج')->pluck('id')->map(fn ($i) => (int) $i)->all();

        $this->assertTrue(
            in_array((int) $odd->id, $found, true),
            'a company name with a slash and a dot is still found by name, not swallowed by domain matching',
        );
    }

    /**
     * GAP-P2-02: `customer_websites` is 1:N and §3 says «وب‌سایت‌های مشتری». A
     * dossier that showed only the first site would make the second invisible.
     */
    private function aCustomerWithTwoWebsitesShowsBoth(): void
    {
        $this->boot('dossier_two_sites');

        $customer = $this->customer('شرکت چندسایته');

        CustomerWebsite::create(['customer_id' => $customer->id, 'url' => 'https://main.ir', 'domain' => 'main.ir', 'label' => 'سایت اصلی']);
        CustomerWebsite::create(['customer_id' => $customer->id, 'url' => 'https://shop.ir', 'domain' => 'shop.ir', 'label' => 'فروشگاه']);

        $customer->load('websites');

        $this->assertSame(2, $customer->websites->count(), 'both websites are reachable from the dossier');
        $this->assertSame(
            ['main.ir', 'shop.ir'],
            $customer->websites->pluck('domain')->sort()->values()->all(),
            'and both domains are present, not just the first',
        );
        $this->assertSame(
            ['سایت اصلی', 'فروشگاه'],
            $customer->websites->pluck('label')->sort()->values()->all(),
            'with their labels, so the manager can tell them apart',
        );
    }

    /**
     * The failure mode of a fuzzy search is not "finds nothing", it is "finds
     * everything". A term that matches no domain must return no rows — and it
     * must not fall back to the unfiltered query.
     */
    private function domainSearchDoesNotInventMatches(): void
    {
        $this->boot('dossier_no_false_positive');

        $customer = $this->customer('شرکت آلفا');
        CustomerWebsite::create(['customer_id' => $customer->id, 'url' => 'https://alpha-co.ir', 'domain' => 'alpha-co.ir']);

        foreach (['doesnotexist.ir', 'qqqq.ir', 'https://nowhere.example/'] as $term) {
            $found = Customer::query()->search($term)->pluck('id')->all();

            $this->assertSame([], $found, "«{$term}» matches no domain and returns nothing");
        }
    }

    /**
     * GAP-P2-01 — §3 allows «شماره‌های تماس دیگر».
     *
     * Before this, the schema had exactly two columns and a third number had
     * nowhere to go. The failure was invisible: staff typed it into `notes` or
     * dropped it, and nothing in the product recorded that information had been
     * lost.
     */
    private function aCustomerHasMoreThanTwoNumbers(): void
    {
        /* BLOCKED BY OWNER DECISION C-4, and recorded rather than hidden.
         *
         * This test inserts CustomerPhone rows, which needs the
         * 2026_04_01_000100 migration to have run. C-4 authorises the design and
         * forbids running that migration until a separate authorisation, so the
         * table does not exist and the insert cannot succeed.
         *
         * Making it pass would mean running a migration the owner has not
         * authorised, which is the one thing the decision is about. Deleting it
         * would remove the evidence that the feature is unverified. Reporting it
         * as a skip keeps the gap visible: the behaviour of allPhones() WITH the
         * table present has never been executed, here or anywhere.
         */
        $this->boot('dossier_phones');

        if ($this->skipUnlessPhoneTableExists('T-DD-05/06')) {
            return;
        }

        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت چندشماره',
            'status' => 'active',
            'mobile' => '09121234567',
            'phone' => '02188776655',
        ]);

        CustomerPhone::create(['customer_id' => $customer->id, 'number' => '۰۲۱-۶۶۵۵۴۴۳۳', 'kind' => 'landline', 'label' => 'دفتر']);
        CustomerPhone::create(['customer_id' => $customer->id, 'number' => '09129998877', 'kind' => 'mobile', 'label' => 'منشی']);

        $phones = $customer->fresh()->allPhones();

        $this->assertSame(4, count($phones), 'two columns and two extra rows all appear');
        $this->assertSame(
            ['09121234567', '02188776655', '۰۲۱-۶۶۵۵۴۴۳۳', '09129998877'],
            array_column($phones, 'number'),
            'columns first, then the extra rows in insertion order',
        );
        $this->assertSame('دفتر', $phones[2]['label'], 'the label travels with the number');
        $this->assertSame('extra', $phones[2]['source'], 'the profile can tell a column from a row');

        /* THE POINT OF THE GAP: a third and fourth number exist at all. */
        $this->assertSame(2, $customer->fresh()->extraPhones->count(), 'both extra numbers are stored as rows');
    }

    /**
     * A number is the same number however it is typed.
     *
     * Two normalisers that disagree is how a duplicate walks past the guard, so
     * the model normalises on save and `allPhones()` compares on that value.
     */
    private function numbersAreMergedAndDeduplicated(): void
    {
        $this->boot('dossier_phone_dedup');

        if ($this->skipUnlessPhoneTableExists('T-DD-07')) {
            return;
        }

        $customer = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت تکرارشماره',
            'status' => 'active',
            'mobile' => '09121234567',
        ]);

        /* The SAME number, typed three ways, added as an extra row. */
        $extra = CustomerPhone::create([
            'customer_id' => $customer->id,
            'number' => '+98 912 123 4567',
            'kind' => 'mobile',
        ]);

        $this->assertSame('09121234567', $extra->fresh()->normalized,
            'the international prefix is reduced to the local form on save');

        $phones = $customer->fresh()->allPhones();

        $this->assertSame(1, count($phones),
            'the same number in two places is shown once, not twice');

        /* And a genuinely different number is not swallowed by the dedup. */
        CustomerPhone::create(['customer_id' => $customer->id, 'number' => '02188776655', 'kind' => 'landline']);

        $this->assertSame(2, count($customer->fresh()->allPhones()),
            'a different number still appears');
    }

    /**
     * The extra numbers feed the duplicate guard.
     *
     * This is what makes the feature more than storage: entering a new customer
     * with a number that already exists — as an EXTRA number on someone else —
     * must still raise the "customer already exists" warning. If the guard only
     * looked at `customers.mobile`, a number added through this new table would
     * never be found, and the guard would quietly get weaker as the table filled.
     */
    private function anExtraNumberFindsTheDuplicate(): void
    {
        $this->boot('dossier_phone_guard');

        if ($this->skipUnlessPhoneTableExists('T-DD-08')) {
            return;
        }

        $existing = Customer::create([
            'type' => 'legal',
            'company_name' => 'شرکت شناخته‌شده',
            'status' => 'active',
            'registration_number' => '12345',
        ]);

        CustomerPhone::create([
            'customer_id' => $existing->id,
            'number' => '02188776655',
            'kind' => 'landline',
        ]);

        /* A new customer whose MOBILE is blank; the only link to the existing
         * record is a number typed into the EXTRA field. This mirrors what
         * StoreCustomerRequest does: it attaches the rows being submitted as an
         * unsaved `extraPhones` relation before asking for duplicates. */
        $candidate = new Customer([
            'type' => 'legal',
            'company_name' => 'شرکت تازه',
        ]);

        $candidate->setRelation('extraPhones', collect([
            new CustomerPhone(['number' => '021-8877 6655', 'kind' => 'landline']),
        ]));

        $hits = Customer::duplicateCandidates($candidate);

        $this->assertTrue($hits !== [],
            'a customer already holding this number is reported as a likely duplicate');

        /* The reason must name the number, not say "same name" — the names here
         * are different, and a vague reason would hide that the match came from
         * the phone table. */
        $reasons = [];
        foreach ($hits as $hit) {
            foreach ($hit['reasons'] as $reason) {
                $reasons[] = $reason;
            }
        }

        $this->assertTrue(
            array_filter($reasons, fn ($r) => str_contains($r, 'شماره')) !== [],
            'and the reason says it was the phone number: ' . implode(' / ', $reasons),
        );
    }
}

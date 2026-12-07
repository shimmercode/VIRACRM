<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\CustomerWebsite;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * CR-03-04 and CR-03-05 — duplicate prevention and four-axis search.
 *
 * THE TWO NOTES THIS TEST REPLACES, AND WHY BOTH WERE WRONG
 * ---------------------------------------------------------
 * The matrix carried these as PARTIAL for several passes, with notes written from
 * reading rather than running:
 *
 *   CR-03-05  "search covers name, phone and national id, but not the fourth axis
 *              — website domain"
 *              FALSE. scopeSearch() has two domain branches and normalises a
 *              pasted URL. The axis was there the whole time.
 *
 *   CR-03-04  "the edit path and concurrent inserts are not guarded"
 *              HALF FALSE. The update request runs the same candidate check. The
 *              concurrency question is real but the answer is not "unguarded" — it
 *              is "deliberately not a hard constraint", see below.
 *
 * A note written from source-reading is a hypothesis. These assertions are the
 * evidence, and they are written so that a regression in either direction fails:
 * a guard that stops detecting duplicates, AND a guard that starts blocking
 * legitimate ones.
 *
 * «تا حد امکان» IS THE CONTRACT, NOT A GAP
 * ----------------------------------------
 * §3 says prevent duplicates «as far as possible». A warning plus an explicit
 * confirmation is that. A unique constraint that makes a claimed national id
 * un-reusable is a STRONGER obligation the client did not ask for, and it would
 * block the real case of a mistyped id being corrected by creating the record again.
 */
final class CustomerDedupAndSearchTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private int $tagCounter = 0;

    private function boot(): void
    {
        $this->harness = DatabaseHarness::boot('customer-dedup')->migrate();
    }

    private function tag(): string
    {
        return substr(hash('sha256', (string) microtime(true) . (++$this->tagCounter)), 0, 6);
    }

    private function naturalCustomer(array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'type' => 'natural',
            'first_name' => 'علی',
            'last_name' => 'رضایی-' . $this->tag(),
            'mobile' => '0912' . random_int(1000000, 9999999),
            'national_id' => '0499370899',
            'status' => 'active',
        ], $overrides));
    }

    private function legalCustomer(array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'type' => 'legal',
            'company_name' => 'شرکت آزمون ' . $this->tag(),
            'mobile' => '0935' . random_int(1000000, 9999999),
            'status' => 'active',
        ], $overrides));
    }

    public function run(): void
    {
        $this->boot();

        /* ══ CR-03-04 — duplicate detection ═══════════════════════════════ */

        $holder = $this->naturalCustomer(['national_id' => '0499370899']);

        $candidate = new Customer([
            'type' => 'natural',
            'first_name' => 'نام دیگر',
            'last_name' => 'نام خانوادگی دیگر',
            'national_id' => '0499370899',
            'mobile' => '0999' . random_int(1000000, 9999999),
        ]);

        $hits = Customer::duplicateCandidates($candidate);
        $reasons = collect($hits)->flatMap(fn ($h) => $h['reasons'])->unique()->values()->all();

        $this->assertTrue(count($hits) > 0, 'a shared national id must produce a warning');
        $this->assertTrue(
            in_array('کد ملی / شناسه ملی یکسان', $reasons, true),
            'the reason must name the identity field',
        );

        /* mobile match with a different name */
        $mobileHolder = $this->naturalCustomer(['national_id' => null]);
        $byMobile = new Customer([
            'type' => 'natural',
            'first_name' => 'الف',
            'last_name' => 'ب',
            'mobile' => $mobileHolder->mobile,
        ]);

        $mobileHits = Customer::duplicateCandidates($byMobile);
        $mobileReasons = collect($mobileHits)->flatMap(fn ($h) => $h['reasons'])->unique()->values()->all();

        $this->assertTrue(count($mobileHits) > 0, 'a shared mobile must produce a warning');
        $this->assertTrue(
            in_array('شماره تماس یکسان', $mobileReasons, true),
            'the reason must name the phone field',
        );

        /* a genuinely new customer must NOT be flagged — the false-positive case */
        $fresh = new Customer([
            'type' => 'natural',
            'first_name' => 'شخص',
            'last_name' => 'تازه',
            'mobile' => '0901' . random_int(1000000, 9999999),
            'national_id' => '0084575948',
        ]);

        $this->assertSame(
            [],
            Customer::duplicateCandidates($fresh),
            'a new customer must not be flagged, or the warning becomes noise and gets ignored',
        );

        /* an existing customer must not match itself */
        $selfHits = Customer::duplicateCandidates($holder);

        $this->assertFalse(
            collect($selfHits)->contains(fn ($h) => $h['customer']->id === $holder->id),
            'editing a customer must not warn about itself',
        );

        /* the extra-phone path — where the guard silently regressed before */
        if (DB::getSchemaBuilder()->hasTable('customer_phones')) {
            $withExtra = $this->legalCustomer();
            $extraNumber = '021' . random_int(10000000, 99999999);

            CustomerPhone::create([
                'customer_id' => $withExtra->id,
                'number' => $extraNumber,
                'kind' => 'office',
                'label' => 'دفتر',
            ]);

            $probe = new Customer([
                'type' => 'legal',
                'company_name' => 'شرکت تازه ' . $this->tag(),
                'mobile' => '0936' . random_int(1000000, 9999999),
            ]);
            $probe->setRelation('extraPhones', collect([['number' => $extraNumber]]));

            $this->assertTrue(
                count(Customer::duplicateCandidates($probe)) > 0,
                'a number that exists only in the extra-phones table must still be found',
            );
        }

        /*
         * The decision, asserted rather than assumed: the index is NOT unique, so a
         * duplicate row CAN exist. That is the recorded behaviour — «index-only» in
         * the migration — and changing it would silently strengthen the contract.
         */
        $this->assertTrue(
            str_contains(
                /*
                 * `base_path()` is a Laravel helper that needs a fully bound
                 * container; the harness binds a minimal one, so it is unavailable
                 * here. A relative path from the test file is enough and does not
                 * add a dependency on container internals.
                 */
                file_get_contents(__DIR__ . '/../../database/migrations/2026_01_01_000200_create_customer_tables.php'),
                'index-only',
            ),
            'the migration states the dedup columns are index-only, not unique',
        );

        /* ══ CR-03-05 — search on four axes ═══════════════════════════════ */

        $tag = $this->tag();

        $searchable = $this->legalCustomer(['company_name' => 'شرکت جستجو ' . $tag]);
        $natural = $this->naturalCustomer(['national_id' => '10101010101']);

        CustomerWebsite::create([
            'customer_id' => $searchable->id,
            'url' => 'https://site-' . $tag . '.com',
            'domain' => 'site-' . $tag . '.com',
        ]);

        /* 1. name */
        $this->assertTrue(
            in_array($searchable->id, Customer::query()->search('شرکت جستجو ' . $tag)->pluck('id')->all(), true),
            'search by name',
        );

        /* 2. phone */
        $this->assertTrue(
            in_array($natural->id, Customer::query()->search((string) $natural->mobile)->pluck('id')->all(), true),
            'search by phone',
        );

        /* 3. national id */
        $this->assertTrue(
            in_array($natural->id, Customer::query()->search('10101010101')->pluck('id')->all(), true),
            'search by national id',
        );

        /* 4. domain — the axis a previous note recorded as missing */
        $this->assertTrue(
            in_array($searchable->id, Customer::query()->search('site-' . $tag . '.com')->pluck('id')->all(), true),
            'search by domain: the fourth axis is present',
        );

        /* a pasted URL, which is how a domain usually arrives */
        $this->assertTrue(
            in_array(
                $searchable->id,
                Customer::query()->search('https://www.site-' . $tag . '.com/contact')->pluck('id')->all(),
                true,
            ),
            'a pasted URL is normalised to its domain before matching',
        );

        /* nothing found is an empty result, not the whole table */
        $this->assertSame(
            0,
            Customer::query()->search('هیچ‌مشتری‌با‌این‌نام‌وجود‌ندارد')->count(),
            'an absent term returns nothing',
        );
    }
}

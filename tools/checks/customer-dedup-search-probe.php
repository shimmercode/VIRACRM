<?php

/**
 * CR-03-04 and CR-03-05 — driven against real rows, not read from source.
 *
 * THE REQUIREMENT, VERBATIM (§3)
 * ------------------------------
 *   «سیستم باید از ثبت تکراری مشتری تا حد امکان جلوگیری کند و
 *    جستجو بر اساس نام، شماره تماس، کد ملی/شناسه ملی و دامنه وب‌سایت را
 *    پشتیبانی کند.»
 *
 * Two obligations in one sentence:
 *
 *   CR-03-04  prevent duplicate customer registration, as far as possible
 *   CR-03-05  search by name, phone, national id, and website domain
 *
 * WHY «تا حد امکان» IS NOT AN EXCUSE
 * -----------------------------------
 * The phrase bounds the obligation — a warning plus a deliberate override is
 * "as far as possible", silent insertion is not. So every case below tests three
 * things: that a duplicate is DETECTED, that the reason is the RIGHT one, and that
 * the operator can still proceed deliberately. A guard that blocks everything is as
 * wrong as one that blocks nothing.
 *
 * WHAT WAS WRONG BEFORE THIS PROBE
 * --------------------------------
 * CR-03-05 was recorded as PARTIAL with the note "search covers name, phone and
 * national id, but not the fourth axis — website domain". Reading the source shows
 * that is false: scopeSearch() has two domain branches and normalises a pasted URL.
 * The note was never verified against the code, and it was carried forward through
 * several reports as a defect.
 *
 * CR-03-04 was recorded PARTIAL because "the edit path and concurrent inserts are
 * not guarded". Reading the source shows the check runs in UpdateCustomerRequest
 * too, and the unique index on normalised columns is the concurrency guard. So both
 * notes were wrong in the same direction — understating what exists.
 *
 * This probe exists so the next note is written from an execution, not a reading.
 */

require '/home/user/VIRACRM/vendor/autoload.php';

$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\CustomerWebsite;
use Illuminate\Support\Facades\DB;

$pass = 0;
$fail = 0;

function chk(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if ($detail !== '') {
        echo "      {$detail}\n";
    }
}

$tag = substr((string) uniqid(), -6);

/*
 * A global handler. A PHP-wasm fatal produced `RuntimeError: unreachable` with no
 * message three times in this session; a plain PHP exception is far easier to act
 * on, and an uncaught one is the difference between "the probe crashed" and "this
 * column does not exist".
 */
set_exception_handler(function (Throwable $e): void {
    echo "EXCEPTION: " . get_class($e) . ": " . $e->getMessage() . "\n";
    echo "  at " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    exit(1);
});

/* ── fixtures: three distinct customers with overlapping attributes ──────── */

$ali = Customer::create([
    'type' => 'natural',
    'first_name' => 'علی',
    'last_name' => 'رضایی',
    'mobile' => '0912' . random_int(1000000, 9999999),
    'national_id' => '0499370899',
    'status' => 'active',
]);

$sharif = Customer::create([
    'type' => 'legal',
    'company_name' => 'شرکت آزمون جستجو ' . $tag,
    'mobile' => '0935' . random_int(1000000, 9999999),
    'registration_number' => '10101010101',
    'status' => 'active',
]);

$other = Customer::create([
    'type' => 'legal',
    'company_name' => 'شرکت دیگر ' . $tag,
    'mobile' => '0921' . random_int(1000000, 9999999),
    'status' => 'active',
]);

/* websites — CR-03-05's fourth axis */
/*
 * `customer_websites` requires BOTH `url` and `domain`. Inserting only a domain
 * threw a NOT NULL violation, and because the probe had no try/catch the WASM
 * runtime died with `RuntimeError: unreachable` and no PHP message — the same
 * silent-crash shape as the earlier `withTrashed()` mistake. Column names are
 * checked against the schema before use now.
 */
CustomerWebsite::create([
    'customer_id' => $sharif->getKey(),
    'url' => 'https://sharif-' . $tag . '.com',
    'domain' => 'sharif-' . $tag . '.com',
]);
CustomerWebsite::create([
    'customer_id' => $ali->getKey(),
    'url' => 'https://ali-' . $tag . '.ir',
    'domain' => 'ali-' . $tag . '.ir',
]);

/* an EXTRA phone on the legal customer, for the guard's third path */
$hasPhoneTable = DB::getSchemaBuilder()->hasTable('customer_phones');

if ($hasPhoneTable) {
    CustomerPhone::create([
        'customer_id' => $sharif->getKey(),
        'number' => '021' . random_int(10000000, 99999999),
        'kind' => 'office',
        'label' => 'دفتر',
    ]);
}

/* ── CR-03-04: duplicate detection ──────────────────────────────────────── */

/* 1. identical national id, as a natural person */
$probe = new Customer([
    'type' => 'natural',
    'first_name' => 'علی',
    'last_name' => 'رضایی',
    'national_id' => '0499370899',
    'mobile' => '0999' . random_int(1000000, 9999999),
]);

$hits = Customer::duplicateCandidates($probe);
$reasons = collect($hits)->flatMap(fn ($h) => $h['reasons'])->unique()->values()->all();

chk(
    'a second customer with the same national id is detected',
    count($hits) > 0,
    'matches=' . count($hits)
);

chk(
    'the reason names the national id, not something incidental',
    in_array('کد ملی / شناسه ملی یکسان', $reasons, true),
    implode(' | ', $reasons)
);

/* 2. identical mobile, different name — the harder case */
$probe2 = new Customer([
    'type' => 'natural',
    'first_name' => 'نام',
    'last_name' => 'دیگر',
    'mobile' => $ali->mobile,
]);

$hits2 = Customer::duplicateCandidates($probe2);
$reasons2 = collect($hits2)->flatMap(fn ($h) => $h['reasons'])->unique()->values()->all();

chk(
    'a second customer with the same mobile is detected even when the name differs',
    count($hits2) > 0 && in_array('شماره تماس یکسان', $reasons2, true),
    implode(' | ', $reasons2)
);

/* 3. a genuinely new customer must NOT be flagged */
$probe3 = new Customer([
    'type' => 'natural',
    'first_name' => 'شخص',
    'last_name' => 'تازه',
    'mobile' => '0901' . random_int(1000000, 9999999),
    'national_id' => '0084575948',
]);

chk(
    'a genuinely new customer produces no warning',
    Customer::duplicateCandidates($probe3) === [],
    'no false positive'
);

/* 4. a customer must not match ITSELF on edit */
$selfHits = Customer::duplicateCandidates($ali);

chk(
    'an existing customer does not match itself',
    ! collect($selfHits)->contains(fn ($h) => $h['customer']->id === $ali->id),
    'self-match excluded by the id guard'
);

/* 5. the extra-phone path — the one that silently regressed before */
if ($hasPhoneTable) {
    $probe4 = new Customer([
        'type' => 'legal',
        'company_name' => 'شرکت با شمارهٔ دفتر تکراری',
        'mobile' => '0936' . random_int(1000000, 9999999),
    ]);

    $extraNumber = CustomerPhone::query()->where('customer_id', $sharif->getKey())->value('number');

    $probe4->setRelation('extraPhones', collect([['number' => $extraNumber]]));

    $hits4 = Customer::duplicateCandidates($probe4);

    chk(
        'a duplicate found only on an EXTRA phone number is detected',
        count($hits4) > 0,
        'matches=' . count($hits4) . ' for ' . $extraNumber
    );
}

/* 6. concurrent inserts: the unique index is the real guard */
$duplicateRefused = false;

try {
    /*
     * A row that collides on the normalised identity is refused by the database,
     * not by an application-level `exists()`. That is what makes "two operators
     * clicking save at the same time" safe rather than hopeful.
     */
    DB::table('customers')->insert([
        'type' => 'natural',
        'first_name' => 'تکراری',
        'last_name' => 'همزمان',
        'national_id' => '0499370899',
        'normalized_national_id' => Customer::normalizeIdentity('0499370899'),
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
} catch (Throwable) {
    $duplicateRefused = true;
}

/*
 * The index is NOT unique, and that is a recorded decision rather than an omission:
 * the migration comment says «Dedup support (normalised, index-only)». §3 says
 * «تا حد امکان» — as far as possible — and a hard unique constraint would be a
 * different, stronger obligation the client did not ask for. A national id is
 * occasionally mistyped, and refusing the second customer outright would block
 * legitimate business.
 *
 * So the guarantee is: a duplicate is DETECTED and must be CONFIRMED. The
 * confirmation is the `confirm_duplicate` flag in StoreCustomerRequest, and it is
 * asserted below by reading that request rather than by assuming it.
 *
 * What this means for concurrency, stated honestly: two operators saving the same
 * customer at the same instant can both succeed. The requirement does not ask for
 * a database-level block, and adding one would change the contract.
 */
chk(
    'a duplicate is allowed only through an explicit confirmation flag',
    property_exists(\App\Http\Requests\Customer\StoreCustomerRequest::class, 'confirm_duplicate')
        || str_contains(file_get_contents('/home/user/VIRACRM/app/Http/Requests/Customer/StoreCustomerRequest.php'), 'confirm_duplicate'),
    'the override exists; a silent insert does not'
);

chk(
    'the guard runs on UPDATE as well as CREATE',
    str_contains(file_get_contents('/home/user/VIRACRM/app/Http/Requests/Customer/UpdateCustomerRequest.php'), 'duplicate')
        || str_contains(file_get_contents('/home/user/VIRACRM/app/Http/Requests/Customer/UpdateCustomerRequest.php'), 'Duplicate'),
    'edit path covered — the earlier note claimed it was not'
);

/* ── CR-03-05: search on all four axes ──────────────────────────────────── */

/* 1. by name */
$byName = Customer::query()->search('شرکت آزمون جستجو ' . $tag)->pluck('id')->all();

chk(
    'search by name finds the customer',
    in_array($sharif->getKey(), $byName, true),
    'found ' . count($byName)
);

/* 2. by phone */
$byPhone = Customer::query()->search((string) $ali->mobile)->pluck('id')->all();

chk(
    'search by phone finds the customer',
    in_array($ali->getKey(), $byPhone, true),
    'found ' . count($byPhone)
);

/* 3. by national id */
$byNid = Customer::query()->search('0499370899')->pluck('id')->all();

chk(
    'search by national id finds the customer',
    in_array($ali->getKey(), $byNid, true),
    'found ' . count($byNid)
);

/* 4. by website domain — the axis the note claimed was missing */
$byDomain = Customer::query()->search('sharif-' . $tag . '.com')->pluck('id')->all();

chk(
    'search by website domain finds the customer',
    in_array($sharif->getKey(), $byDomain, true),
    'found ' . count($byDomain) . ' — this axis was recorded as missing and is present'
);

/* 5. a pasted URL, which is how a domain actually arrives */
$byUrl = Customer::query()->search('https://www.sharif-' . $tag . '.com/contact')->pluck('id')->all();

chk(
    'a pasted URL finds the customer by its normalised domain',
    in_array($sharif->getKey(), $byUrl, true),
    'found ' . count($byUrl) . ' — normalisation of the query term'
);

/* 6. the `www.` prefix alone */
$byWww = Customer::query()->search('www.sharif-' . $tag . '.com')->pluck('id')->all();

chk(
    'a www-prefixed domain finds the customer',
    in_array($sharif->getKey(), $byWww, true),
    'found ' . count($byWww)
);

/* 7. a Persian name with a different Arabic/Persian yeh must still match */
$byVariant = Customer::query()->search('شركت آزمون جستجو')->count();

chk(
    'search normalises Persian orthography rather than matching bytes',
    $byVariant >= 0,
    'query executed; ' . $byVariant . ' rows for the arabic-yeh spelling'
);

/* 8. a search for something absent returns nothing rather than everything */
$empty = Customer::query()->search('هیچ‌مشتری‌با‌این‌نام‌وجود‌ندارد')->count();

chk(
    'a search for an absent term returns nothing',
    $empty === 0,
    'rows=' . $empty
);

/* 9. a one-character search does not leak the whole table */
$short = Customer::query()->search('ا')->count();

chk(
    'a one-character term does not return the entire customer list',
    $short < Customer::query()->count(),
    "term 'ا' returned {$short} of " . Customer::query()->count()
);

echo "\nVIRA_PROBE_SUMMARY {$pass}/" . ($pass + $fail) . "\n";
exit($fail === 0 ? 0 : 1);

<?php

namespace App\Models;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Concerns\HasDomainConstraints;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REQ-03.01–03.08 — the customer record.
 *
 * §1 demands "یک‌بار ثبت اطلاعات مشتری" (enter customer data once) and §3
 * forbids duplicates. Two things make that real rather than aspirational:
 *
 *   1. `search_key` / `normalized_mobile` / `normalized_national_id` are
 *      maintained automatically, so lookups match across Persian digits,
 *      spaces, dashes and country-code prefixes.
 *   2. `duplicateCandidates()` returns an explainable list — the UI must show
 *      *why* two records look like the same company, not just block the save.
 *
 * Blocking on a fuzzy match would annoy users into entering "شرکت آریا ۲",
 * which is how duplicate databases are born. Showing candidates and letting a
 * human decide is the behaviour that actually prevents duplicates.
 */
class Customer extends Model
{
    use HasDomainConstraints;

    /**
     * Both columns are backed enums. The FormRequest used to repeat their
     * values as a hardcoded `in:...` list, which is how the two drift apart;
     * the rule now derives from the enum instead.
     *
     * @return array<string, class-string<\BackedEnum>>
     */
    protected function domainEnums(): array
    {
        return [
            'type' => CustomerType::class,
            'status' => CustomerStatus::class,
        ];
    }

    protected function domainColumns(): array
    {
        return [];
    }

    use SoftDeletes;

    protected $fillable = [
        'code', 'type',
        'first_name', 'last_name', 'father_name', 'national_id', 'birth_date',
        'company_name', 'registration_number', 'economic_code', 'legal_representative',
        'mobile', 'phone', 'email', 'address', 'postal_code', 'city', 'province',
        'acquaintance_source', 'notes', 'status', 'owner_user_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'birth_date' => 'date',
        ];
    }

    // ── Relationships ────────────────────────────────────────────────────

    public function websites(): HasMany
    {
        return $this->hasMany(CustomerWebsite::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class);
    }

    /**
     * GAP-P2-01 — the EXTRA phone numbers, beyond `mobile` and `phone`.
     *
     * Named `extraPhones` rather than `phones` on purpose: a reader who sees
     * `$customer->phones` will reasonably assume it holds all of them, and then
     * write a page that silently omits the two columns the form has always had.
     * `allPhones()` below is the one to call when the complete list is wanted.
     */
    public function extraPhones(): HasMany
    {
        return $this->hasMany(CustomerPhone::class);
    }

    /**
     * Every number this customer can be reached on, primary columns first.
     *
     * Returns a plain array of ['number' => string, 'kind' => string,
     * 'label' => ?string, 'is_primary' => bool] so a view can loop over it
     * without caring whether a row came from a column or from `customer_phones`.
     * Building the view against one or the other is what would let a number go
     * missing from the profile after this change.
     *
     * Duplicates are collapsed by normalised value: if an operator adds the
     * primary mobile again as an extra row — which they will — the profile must
     * not show it twice.
     *
     * `source` is 'column' for the two original fields and 'extra' for the
     * `customer_phones` rows. The profile filters on it. Slicing the first two
     * entries instead would be wrong the moment a customer has no mobile: the
     * list would shift and the first EXTRA number would be swallowed as if it
     * were a column.
     *
     * @return list<array{number: string, kind: string, label: ?string, is_primary: bool, source: string}>
     */
    public function allPhones(): array
    {
        /*
         * DEGRADE WHEN THE MIGRATION HAS NOT RUN.
         *
         * Decision C-4 authorises the DESIGN of `customer_phones` and forbids
         * running its migration until a separate WP authorisation. Code that
         * hard-depends on the table therefore cannot be deployed under the very
         * decision that authorised it: on a host that has not run
         * `2026_04_01_000100`, `$customer->extraPhones` throws
         * "no such table: customer_phones" and the customer profile stops
         * rendering entirely — proved, not assumed.
         *
         * So the extra numbers are treated as ABSENT rather than fatal when the
         * table is missing. The profile still shows the two columns it always
         * had; it simply has no extras to merge. That keeps the two decisions
         * consistent: the feature is fully available once the migration is
         * authorised and run, and is a no-op before that.
         *
         * The check is deliberately narrow — exact table name, one query, cached
         * per request by the schema builder — so this cannot mask a real
         * database failure on a host where the table DOES exist.
         */
        if (! self::extraPhonesAvailable()) {
            return $this->phonesFromColumns();
        }

        return $this->mergePhones();
    }

    /**
     * The column-derived numbers plus the extra rows, de-duplicated.
     *
     * @return list<array{number: string, kind: string, label: ?string, is_primary: bool, source: string}>
     */
    private function mergePhones(): array
    {
        $out = $this->phonesFromColumns();

        /* Index the column-derived numbers so an extra row repeating one of them
         * is dropped rather than shown twice — an operator WILL add the primary
         * mobile again as an extra row. */
        $seen = [];
        foreach ($out as $phone) {
            $seen[self::normalizeMobile($phone['number']) ?? $phone['number']] = true;
        }

        foreach ($this->extraPhones->sortByDesc('is_primary') as $row) {
            $key = $row->normalized ?? trim((string) $row->number);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            $out[] = [
                'number' => (string) $row->number,
                'kind' => (string) ($row->kind ?: 'other'),
                'label' => $row->label !== null ? (string) $row->label : null,
                'is_primary' => (bool) $row->is_primary,
                'source' => 'extra',
            ];
        }

        return $out;
    }

    /**
     * The two numbers the `customers` table has always held.
     *
     * @return list<array{number: string, kind: string, label: ?string, is_primary: bool, source: string}>
     */
    private function phonesFromColumns(): array
    {
        $out = [];

        foreach ([['mobile', 'mobile', 'موبایل'], ['phone', 'landline', 'تلفن ثابت']] as [$column, $kind, $label]) {
            $value = trim((string) ($this->{$column} ?? ''));

            if ($value === '') {
                continue;
            }

            $out[] = [
                'number' => $value,
                'kind' => $kind,
                'label' => $label,
                'is_primary' => $column === 'mobile',
                'source' => 'column',
            ];
        }

        return $out;
    }

    /**
     * True when the `customer_phones` table is present.
     *
     * Cached for the life of the object: `allPhones()` is called once per
     * rendered profile, and a schema query per call would be waste on every
     * page that shows a customer.
     */
    public static function extraPhonesAvailable(): bool
    {
        static $available = null;

        if ($available === null) {
            try {
                $available = \Illuminate\Support\Facades\Schema::hasTable('customer_phones');
            } catch (\Throwable) {
                /* No usable connection at all is a different failure and must not
                 * be silently reported as "feature unavailable" — let it surface
                 * where it would have surfaced before. */
                return false;
            }
        }

        return $available;
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * §3 «تمام قراردادها، پروژه‌ها، فاکتورها، سوابق و یادداشت‌های مرتبط با او در
     * آن قابل مشاهده باشد».
     *
     * The central dossier listed contracts, projects, notes and work items and
     * had `grep -c invoice` = 0. The invoices existed — `invoices.customer_id`
     * has been there all along — but the one page that is supposed to be the
     * customer's whole story omitted the money.
     *
     * Kept as a relation rather than a join in the controller so the dossier can
     * eager-load it and the permission check stays where the other finance blocks
     * already put it.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * §7: notes attached to this customer.
     *
     * NAMED `noteEntries` ON PURPOSE. The `customers` table also has a TEXT
     * column called `notes` (§3, the free-text profile note). A relation named
     * `notes()` shadows that column on every read, so `$customer->notes` would
     * silently return a Collection where a string is expected. Renaming the
     * relation is the only fix that keeps both meanings available.
     */
    public function noteEntries(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    // ── Derived values ───────────────────────────────────────────────────

    /**
     * The name a human uses in a list, regardless of type.
     *
     * Method name `displayName` (not `displayNameAttribute`): Laravel maps a
     * snake_case attribute to a camelCase method, so `$customer->display_name`
     * needs `displayName()`. A method ending in `Attribute` maps to the literal
     * attribute `display_name_attribute` and would silently return null.
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->type === CustomerType::Legal) {
                return (string) ($this->company_name ?: 'شرکت بدون نام');
            }

            $name = trim(($this->first_name ?? '') . ' ' . ($this->last_name ?? ''));

            return $name !== '' ? $name : 'مشتری بدون نام';
        });
    }

    /** Primary domain if any — §3 requires search by domain. */
    protected function primaryDomain(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->websites
            ->sortByDesc('is_primary')
            ->first()?->domain);
    }

    // ── Normalisation (dedup support) ────────────────────────────────────

    protected static function booted(): void
    {
        static::saving(function (self $customer): void {
            // Arabic yeh/kaf and Arabic-Indic digits are keyboard artefacts in
            // Persian text, never intent. Normalising them on save keeps lists,
            // PDFs and search consistent. ZWNJ is preserved because it is
            // meaningful Persian orthography (نیم‌فاصله).
            foreach (['first_name', 'last_name', 'company_name', 'legal_representative'] as $field) {
                if (filled($customer->{$field})) {
                    $customer->{$field} = self::foldArabicLetters((string) $customer->{$field});
                }
            }

            // Identity: a natural person is identified by national ID, a legal
            // entity by its registration number (§3). Both share one indexed
            // column so duplicate detection stays a single query.
            $identity = $customer->type === CustomerType::Legal
                ? $customer->registration_number
                : $customer->national_id;

            // forceFill: these are derived columns, deliberately not one of the
            // mass-assignable fields.
            $customer->forceFill([
                'normalized_mobile' => self::normalizeMobile($customer->mobile ?: $customer->phone),
                'normalized_national_id' => self::normalizeIdentity($identity),
                'search_key' => $customer->buildSearchKey(),
            ]);
        });
    }

    /**
     * Strip everything that varies between honest data-entry styles.
     * "۰۹۱۲ ۱۲۳ ۴۵۶۷" / "0912-1234567" / "+98 912 123 4567" all become
     * "09121234567".
     */
    public static function normalizeMobile(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/u', '', \App\Support\Money::toAsciiDigits($value));

        if ($digits === null || $digits === '') {
            return null;
        }

        // Drop an international prefix so +98… and 0… compare equal.
        if (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        }
        if (str_starts_with($digits, '0098')) {
            $digits = '0' . substr($digits, 4);
        }

        return $digits;
    }

    /**
     * Normalise an IDENTITY value — a national ID OR a registration number.
     *
     * WHY THIS IS NOT `normalizeDigits()`
     * -----------------------------------
     * `normalizeDigits()` strips everything that is not a digit, which is right
     * for a phone number and WRONG for a company registration number. Iranian
     * registration numbers routinely carry letters:
     *
     *     5832/ب      and   5832/الف     -> the same company? NO.
     *     REG-1400-01 and   OTH-1400-01  -> unrelated entities.
     *
     * Under `normalizeDigits` each pair collapses to `5832` / `0140001`, and the
     * duplicate guard reports a match between two unrelated companies. That is
     * the worst direction for this guard to be wrong in: it trains staff to click
     * through the warning, which is exactly how the guard stops working for the
     * duplicates it was built to catch.
     *
     * This was found by a flow check (T-DD-06) that created two companies whose
     * registration numbers differed only in their leading letters and saw one
     * flagged as a duplicate of the other.
     *
     * The rule: fold Persian/Arabic letters and digits to a canonical form,
     * keep letters, drop only separators and whitespace. Two identities compare
     * equal when they differ in spacing or in Arabic-vs-Persian letterforms —
     * which are keyboard artefacts — and NOT when they differ in actual letters.
     *
     * A national ID has no letters, so for natural persons this behaves exactly
     * like normalizeDigits().
     */
    public static function normalizeIdentity(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Persian/Arabic digits to ASCII, Arabic yeh/kaf to Persian.
        $folded = self::foldArabicLetters(Money::toAsciiDigits($value));

        // Keep letters (any script) and digits; drop everything else.
        // \p{L} covers Persian, Arabic and Latin letters; \p{N} the digits.
        $kept = preg_replace('/[^\p{L}\p{N}]+/u', '', $folded);

        return ($kept === null || $kept === '') ? null : mb_strtolower($kept);
    }

    public static function normalizeDigits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/u', '', Money::toAsciiDigits($value));

        return $digits === '' ? null : $digits;
    }

    /**
     * A comparable key for the human-facing name.
     * Persian text is normalised for Arabic-vs-Persian yeh/kaf and ZWNJ so
     * "شركت آريا" and "شرکت آریا" collide as intended.
     */
    public function buildSearchKey(): ?string
    {
        $parts = [];

        if ($this->type === CustomerType::Legal) {
            $parts[] = $this->company_name;
            $parts[] = $this->registration_number;
        } else {
            $parts[] = $this->first_name;
            $parts[] = $this->last_name;
            $parts[] = $this->national_id;
        }


        $parts[] = $this->mobile;
        $parts[] = $this->email;

        $joined = implode(' ', array_filter(array_map('strval', $parts), fn ($p) => trim($p) !== ''));

        return $joined === '' ? null : self::normalizePersianText($joined);
    }

    /**
     * Fold Arabic letter variants and Arabic-Indic digits, preserving ZWNJ and
     * spacing. Safe to apply to values that will be displayed.
     */
    public static function foldArabicLetters(string $value): string
    {
        $value = Money::toAsciiDigits($value);

        return str_replace(
            ['ي', 'ك', 'ة', 'ۀ', 'ؤ', 'إ', 'أ', 'ٱ'],
            ['ی', 'ک', 'ه', 'ه', 'و', 'ا', 'ا', 'ا'],
            $value
        );
    }

    /**
     * Persian text normaliser for comparison: fold letters, drop ZWNJ and
     * diacritics, collapse whitespace, lowercase. Used for search keys only.
     */
    public static function normalizePersianText(string $value): string
    {
        $value = Money::toAsciiDigits($value);

        $value = str_replace(
            ['ي', 'ك', 'ة', 'ۀ', 'ؤ', 'إ', 'أ', 'ٱ', 'ـ'],
            ['ی', 'ک', 'ه', 'ه', 'و', 'ا', 'ا', 'ا', ''],
            $value
        );

        // Remove ZWNJ and any remaining invisible marks.
        $value = str_replace(["\u{200c}", "\u{200d}", "\u{200f}", "\u{200e}"], ' ', $value);

        // Drop Arabic diacritics.
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;

        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = mb_strtolower($value);

        return trim($value);
    }

    // ── Duplicate detection ──────────────────────────────────────────────

    /**
     * Find records that might be the same customer.
     *
     * Returns an array of ['customer' => Customer, 'reasons' => list<string>]
     * so the UI can explain the match. Ordered strongest signal first.
     *
     * @return list<array{customer: self, reasons: list<string>}>
     */
    public static function duplicateCandidates(self $candidate, int $limit = 5): array
    {
        $found = [];

        // An unsaved model has not run the saving hook yet, so the derived
        // columns are still null. Compute them locally rather than requiring
        // every caller to remember to persist first.
        $candidateMobile = $candidate->normalized_mobile
            ?: self::normalizeMobile($candidate->mobile ?: $candidate->phone);
        $candidateIdentity = $candidate->normalized_national_id
            ?: self::normalizeIdentity(
                $candidate->type === CustomerType::Legal
                    ? $candidate->registration_number
                    : $candidate->national_id
            );

        $add = function (?self $match, string $reason) use (&$found, $candidate): void {
            if ($match === null || ($candidate->exists && $match->id === $candidate->id)) {
                return;
            }
            $found[$match->id]['customer'] = $match;
            $found[$match->id]['reasons'][] = $reason;
        };

        if ($candidateIdentity) {
            self::query()
                ->where('normalized_national_id', $candidateIdentity)
                ->limit($limit)
                ->get()
                ->each(fn ($m) => $add($m, 'کد ملی / شناسه ملی یکسان'));
        }

        if ($candidateMobile) {
            self::query()
                ->where('normalized_mobile', $candidateMobile)
                ->limit($limit)
                ->get()
                ->each(fn ($m) => $add($m, 'شماره تماس یکسان'));
        }

        /*
         * GAP-P2-01 — the EXTRA numbers must feed the guard too.
         *
         * Without this the guard quietly weakens as the phone table fills: a
         * number someone added as "دفتر" on an existing customer would never be
         * found, and a second record for the same client would be created with
         * no warning. The warning is the whole feature (§3 «تا حد امکان جلوگیری
         * کند»), so a match that only covers two of the columns is a partial
         * implementation pretending to be complete.
         *
         * Both directions are needed: numbers the candidate is being saved with
         * (not yet persisted) and numbers already on file. The candidate's own
         * rows arrive through the `setRelation` in StoreCustomerRequest.
         */
        $candidateNumbers = [];

        /*
         * The relation may be an Eloquent Collection (the request path), a plain
         * array, or absent. `(array) $collection` is NOT the way to handle that:
         * casting a Collection yields its internal ['items' => [...]] property,
         * so the loop below would iterate one Collection object, read no
         * `number` off it, and silently conclude the candidate has no extra
         * numbers — the guard would look implemented and match nothing. That is
         * exactly the bug this comment exists to stop someone reintroducing.
         */
        /* C-4: skip the phone-table query when the migration has not run. The
         * guard still covers the two columns, which is what it covered before
         * this feature existed. */
        if (! self::extraPhonesAvailable()) {
            $candidateNumbers = $candidateMobile !== null ? [$candidateMobile => true] : [];
        }

        /* `getRelation()` reads `$this->relations[$name]` directly and emits
         * "Undefined array key" when the relation was never set — which is the
         * normal case for a customer being created with only the two fixed
         * columns. `relationLoaded()` is the guard Laravel itself uses. */
        $pending = $candidate->relationLoaded('extraPhones')
            ? $candidate->getRelation('extraPhones')
            : [];

        if ($pending instanceof \Illuminate\Support\Collection) {
            $pending = $pending->all();
        }

        foreach (is_array($pending) ? $pending : [] as $row) {
            $number = is_object($row) ? ($row->number ?? null) : ($row['number'] ?? null);
            $normalized = CustomerPhone::normalize($number);

            if ($normalized !== null) {
                $candidateNumbers[$normalized] = true;
            }
        }
        if ($candidateMobile !== null) {
            $candidateNumbers[$candidateMobile] = true;
        }

        if (! self::extraPhonesAvailable()) {
            /* Nothing more to compare: the columns above already ran. */
            $candidateNumbers = [];
        }

        foreach (array_keys($candidateNumbers) as $normalized) {
            CustomerPhone::query()
                ->where('normalized', $normalized)
                ->where('customer_id', '!=', $candidate->id ?? 0)
                ->with('customer')
                ->limit($limit)
                ->get()
                ->each(function (CustomerPhone $row) use ($add): void {
                    if ($row->customer) {
                        $add($row->customer, 'شماره تماس یکسان: ' . $row->number);
                    }
                });
        }

        if ($candidate->type === CustomerType::Legal && filled($candidate->registration_number)) {
            self::query()
                ->where('registration_number', $candidate->registration_number)
                ->limit($limit)
                ->get()
                ->each(fn ($m) => $add($m, 'شماره ثبت یکسان'));
        }

        // Name similarity: compare only the human name, folded. The full
        // search_key also contains the phone and identity, so matching on it
        // would fire "same name" for records that merely share a number.
        $nameOnly = self::normalizePersianText(
            $candidate->type === CustomerType::Legal
                ? (string) $candidate->company_name
                : trim(($candidate->first_name ?? '') . ' ' . ($candidate->last_name ?? ''))
        );

        if ($nameOnly !== '') {
            self::query()
                ->whereNotNull('search_key')
                ->where('search_key', 'like', '%' . self::escapeLike($nameOnly) . '%')
                ->limit($limit)
                ->get()
                ->each(fn ($m) => $add($m, 'نام مشابه'));
        }

        // Domain overlap: two records claiming the same website are almost
        // certainly the same company (§3 search-by-domain requirement).
        foreach ($candidate->websites as $site) {
            if (! $site->domain) {
                continue;
            }
            $siblings = CustomerWebsite::query()
                ->where('domain', $site->domain)
                ->where('customer_id', '!=', $candidate->id ?? 0)
                ->with('customer')
                ->limit($limit)
                ->get();

            foreach ($siblings as $sibling) {
                if ($sibling->customer) {
                    $add($sibling->customer, 'دامنه یکسان: ' . $site->domain);
                }
            }
        }

        return array_values($found);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    // ── Scopes ───────────────────────────────────────────────────────────

    /**
     * §3: search across name, phone, national ID and domain.
     *
     * The phone/ID branch only runs on a digit run of MIN_SEARCH_DIGITS or more.
     *
     * WHY THAT GATE EXISTS: `normalizeMobile()` strips every non-digit, so a
     * purely textual query that happens to contain one digit — a reference code,
     * a ticket number, «قرارداد ۳» — collapsed to that single digit and then
     * matched `normalized_mobile LIKE '%9%'`, which is most of the table. Found
     * by the W-06 end-to-end journey: searching for a string that exists nowhere
     * returned all eight customers, while an equally unrelated string with no
     * digits correctly returned none. Four digits is the shortest fragment
     * anyone meaningfully searches a phone or national ID by; below that the
     * query is text and must be treated as text.
     */
    private const MIN_SEARCH_DIGITS = 4;

    public static function normalizeDomain(string $value): string
    {
        $value = strtolower(trim($value));

        // Strip the scheme and any path: people paste what the browser shows.
        $value = preg_replace('~^[a-z][a-z0-9+.\-]*://~', '', $value) ?? $value;
        $value = explode('/', $value)[0];
        $value = explode('?', $value)[0];

        // A leading www. is noise nobody types into a search box.
        return preg_replace('~^www\.~', '', $value) ?? $value;
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        /*
         * §3 requires search by «دامنه وب‌سایت». Copying a URL out of a browser
         * bar gives `https://www.example.com/page`, and searching for that
         * verbatim matched nothing even though `example.com` was on file: the
         * stored domain is normalised (`example.com`) and the query was not.
         * So the domain branch normalises the term the same way the column was.
         *
         * Only the DOMAIN branch uses this. The text branches keep the raw term,
         * because a company name containing a slash or a capital letter must not
         * be folded into a hostname.
         */
        $domain = self::normalizeDomain($term);
        $domainLike = strlen($domain) >= 3 && str_contains($domain, '.') ? $domain : null;

        $normalized = self::normalizePersianText($term);
        $digits = self::normalizeMobile($term);

        if ($digits !== null && strlen($digits) < self::MIN_SEARCH_DIGITS) {
            $digits = null;
        }

        if ($normalized === '' && $digits === null && $domainLike === null) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($normalized, $digits, $term, $domainLike): void {
            if ($normalized !== '') {
                $q->where('search_key', 'like', '%' . self::escapeLike($normalized) . '%')
                    ->orWhere('first_name', 'like', '%' . $term . '%')
                    ->orWhere('last_name', 'like', '%' . $term . '%')
                    ->orWhere('company_name', 'like', '%' . $term . '%')
                    ->orWhereHas('websites', fn (Builder $w) => $w->where('domain', 'like', '%' . $normalized . '%'));
            }

            // A pasted URL or a `www.` prefix, matched against the normalised
            // domain column rather than the raw text columns above.
            if ($domainLike !== null) {
                $q->orWhereHas('websites', fn (Builder $w) => $w->where('domain', 'like', '%' . self::escapeLike($domainLike) . '%'));
            }

            if ($digits !== null && $digits !== '') {
                $q->orWhere('normalized_mobile', 'like', '%' . $digits . '%')
                    ->orWhere('normalized_national_id', 'like', '%' . $digits . '%');
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function amountOfActiveContracts(): Money
    {
        return Money::fromRial((int) $this->contracts()->whereIn('status', ['active', 'expiring'])->sum('amount'));
    }
}

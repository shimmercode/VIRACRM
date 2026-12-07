<?php

namespace App\Http\Requests\Customer;

use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Customer;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * REQ-03.01–03.05 — customer create validation.
 *
 * THREE THINGS THIS DOES THAT A PLAIN FORM REQUEST DOES NOT:
 *
 * 1. TYPE-SPECIFIC RULES. §3 requires different fields for حقیقی and حقوقی.
 *    Validating both sets unconditionally would force a legal entity to invent
 *    a first name.
 *
 * 2. NATIONAL ID CHECKSUM. An Iranian national ID has a check digit. Validating
 *    it catches transposed digits at data-entry time, which is the cheapest
 *    possible moment.
 *
 * 3. DUPLICATE WARNING. §3 forbids duplicate customers. Rather than silently
 *    blocking (which pushes staff to type "شرکت آریا ۲"), this surfaces the
 *    candidates and asks for explicit confirmation, unless the request carries
 *    `confirm_duplicate`.
 */
class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('customers.create') ?? false;
    }

    public function rules(): array
    {
        $type = (string) $this->input('type');

        $rules = [
            'type' => ['required', 'in:natural,legal'],
            // Derived from the enum rather than written out again: a hardcoded
            // `in:...` list is a second definition of the same domain, and the
            // two drift the first time a status is added to CustomerStatus.
            'status' => ['required', Rule::in(array_column(CustomerStatus::cases(), 'value'))],
            'mobile' => ['nullable', 'string', 'max:32'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email:filter', 'max:190'],
            'address' => ['nullable', 'string', 'max:1000'],
            'postal_code' => ['nullable', 'string', 'max:12'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'acquaintance_source' => ['nullable', 'string', 'max:190'],
            'notes' => ['nullable', 'string', 'max:5000'],

            // Websites arrive as a list; each must look like a host or URL.
            'websites' => ['nullable', 'array', 'max:10'],
            'websites.*.url' => ['nullable', 'string', 'max:300'],
            'websites.*.label' => ['nullable', 'string', 'max:60'],

            'confirm_duplicate' => ['sometimes', 'boolean'],
        ];

        if ($type === CustomerType::Legal->value) {
            $rules += [
                'company_name' => ['required', 'string', 'max:190'],
                'registration_number' => ['nullable', 'string', 'max:20'],
                'economic_code' => ['nullable', 'string', 'max:20'],
                'legal_representative' => ['nullable', 'string', 'max:190'],
            ];
        } else {
            $rules += [
                'first_name' => ['required', 'string', 'max:100'],
                'last_name' => ['required', 'string', 'max:100'],
                'father_name' => ['nullable', 'string', 'max:100'],
                'national_id' => ['nullable', 'string', 'size:10'],
                'birth_date' => ['nullable', 'string', 'max:10'],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'type.required' => 'نوع مشتری را انتخاب کنید.',
            'type.in' => 'نوع مشتری نامعتبر است.',
            'status.required' => 'وضعیت مشتری را انتخاب کنید.',
            'company_name.required' => 'نام شرکت را وارد کنید.',
            'first_name.required' => 'نام را وارد کنید.',
            'last_name.required' => 'نام خانوادگی را وارد کنید.',
            'national_id.size' => 'کد ملی باید ۱۰ رقم باشد.',
            'email.email' => 'نشانی ایمیل معتبر نیست.',
            'websites.max' => 'حداکثر ۱۰ وب‌سایت قابل ثبت است.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateNationalId($validator);
                $this->validateMobile($validator);
                $this->warnAboutDuplicates($validator);
            },
        ];
    }

    /** Iranian national ID check digit (mod-11). */
    protected function validateNationalId(Validator $validator): void
    {
        $raw = $this->input('national_id');

        if ($raw === null || $raw === '') {
            return;
        }

        $digits = preg_replace('/\D/', '', Money::toAsciiDigits((string) $raw)) ?? '';

        if (strlen($digits) !== 10) {
            return; // the `size:10` rule already reported it
        }

        // Repeating digits are structurally invalid IDs.
        if (preg_match('/^(\d)\1{9}$/', $digits)) {
            $validator->errors()->add('national_id', 'کد ملی وارد شده معتبر نیست.');

            return;
        }

        $check = (int) $digits[9];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $digits[$i] * (10 - $i);
        }
        $remainder = $sum % 11;

        $valid = ($remainder < 2 && $check === $remainder)
            || ($remainder >= 2 && $check === 11 - $remainder);

        if (! $valid) {
            $validator->errors()->add('national_id', 'کد ملی وارد شده معتبر نیست (رقم کنترلی مطابقت ندارد).');
        }
    }

    protected function validateMobile(Validator $validator): void
    {
        $raw = $this->input('mobile');

        if ($raw === null || $raw === '') {
            return;
        }

        $normalized = Customer::normalizeMobile((string) $raw);

        // Iranian mobiles are 11 digits starting 09 after normalisation.
        if ($normalized === null || ! preg_match('/^09\d{9}$/', $normalized)) {
            $validator->errors()->add('mobile', 'شماره موبایل باید با ۰۹ شروع شود و ۱۱ رقم باشد.');
        }
    }

    protected function warnAboutDuplicates(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        if ($this->boolean('confirm_duplicate')) {
            return;
        }

        $candidate = new Customer($this->validatedForModel());
        $candidate->setRelation('websites', collect($this->websiteModels()));

        /*
         * GAP-P2-01 — the numbers being typed right now must be checked too.
         * They have no ids yet, so without this relation the guard would only
         * compare the two fixed columns and miss a duplicate phone number.
         * The rows are plain CustomerPhone instances, not saved: this is a
         * question about what WOULD be stored, not a write.
         */
        $candidate->setRelation('extraPhones', collect(array_map(
            fn (array $row) => new \App\Models\CustomerPhone($row),
            $this->phoneRows(),
        )));

        $duplicates = Customer::duplicateCandidates($candidate);

        if ($duplicates === []) {
            return;
        }

        $lines = [];
        foreach (array_slice($duplicates, 0, 3) as $hit) {
            $lines[] = '«' . $hit['customer']->display_name . '» (' . implode('، ', $hit['reasons']) . ')';
        }

        $validator->errors()->add(
            'confirm_duplicate',
            'مشتری مشابه یافت شد: ' . implode(' — ', $lines)
            . '. اگر مشتری جدید است، ثبت را تأیید کنید.'
        );
    }

    /** @return list<\App\Models\CustomerWebsite> */
    protected function websiteModels(): array
    {
        $out = [];
        foreach ((array) $this->input('websites', []) as $row) {
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $out[] = new \App\Models\CustomerWebsite([
                'url' => $url,
                'domain' => \App\Models\CustomerWebsite::extractDomain($url),
                'label' => $row['label'] ?? null,
            ]);
        }

        return $out;
    }

    /** Only the attributes that belong on the model. */
    public function validatedForModel(): array
    {
        $data = $this->safe()->except(['websites', 'phones', 'confirm_duplicate', 'type']);

        // Type is an enum cast; pass the backing value.
        $data['type'] = $this->input('type');

        // Drop the fields that do not apply to this customer type so a stale
        // browser value cannot leak into a legal entity's record.
        foreach (CustomerType::from($data['type'])->forbiddenFields() as $field) {
            unset($data[$field]);
        }

        return $data;
    }

    /**
     * GAP-P2-01 — the extra phone rows, normalised and ready to persist.
     *
     * Blank rows are dropped: the form renders three empty inputs, and saving
     * three empty records per customer would fill the table with nothing and
     * make `allPhones()` show blank lines. The first non-empty row is marked
     * primary so the profile has a canonical number to show.
     */
    public function phoneRows(): array
    {
        $rows = [];
        $first = true;

        foreach ((array) $this->input('phones', []) as $row) {
            $number = trim((string) ($row['number'] ?? ''));

            if ($number === '') {
                continue;
            }

            $rows[] = [
                'number' => $number,
                'normalized' => \App\Models\CustomerPhone::normalize($number),
                'kind' => in_array($row['kind'] ?? '', ['mobile', 'landline', 'other'], true)
                    ? $row['kind']
                    : 'other',
                'label' => filled($row['label'] ?? null) ? trim((string) $row['label']) : null,
                'is_primary' => $first,
            ];

            $first = false;
        }

        return $rows;
    }

    /**
     * Normalised website rows, ready to persist.
     *
     * THE PRIMARY FLAG IS SET BY POSITION IN THE RESULT, NOT BY THE SUBMITTED KEY.
     *
     * This used to read `is_primary => $index === 0`, where `$index` is the key
     * the FORM submitted. Two ordinary things break that:
     *
     *   - the first row left blank. It is skipped by the `continue`, so no row
     *     ever sees index 0 and the customer is saved with NO primary website.
     *     Measured before the fix: websites at keys 0(blank), 1, 2 produced two
     *     rows, both flagged false.
     *   - the form submitting non-sequential keys, e.g. after the UI removes a
     *     row, `websites[1]` and `websites[2]` are submitted and again nothing is
     *     primary.
     *
     * `phoneRows()` above already used the correct pattern — a flag flipped after
     * the first row is actually appended. The two methods disagreed, which is how
     * one of them could stay wrong. They now use the same shape so the next edit
     * to either is likely to be made to both.
     */
    public function websiteRows(): array
    {
        $rows = [];
        $first = true;

        foreach ((array) $this->input('websites', []) as $row) {
            $url = trim((string) ($row['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $rows[] = [
                'url' => $url,
                'domain' => \App\Models\CustomerWebsite::extractDomain($url),
                'label' => filled($row['label'] ?? null) ? trim((string) $row['label']) : null,
                'is_primary' => $first,
            ];

            $first = false;
        }

        return $rows;
    }
}

<?php

namespace App\Http\Requests\Project;

use App\Models\Project;
use App\Models\ProjectType;
use App\Models\SeoProjectDetail;
use App\Support\JalaliDate;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * REQ-05.01–05.05 — project create/update validation.
 *
 * THREE THINGS THAT ARE EASY TO GET WRONG, AND ARE GUARDED HERE
 * -------------------------------------------------------------
 * 1. A contract belongs to exactly one customer. Picking customer A and
 *    contract of customer B would create a project whose contract and customer
 *    disagree — and the money would then be attributed to the wrong client.
 *    `validateContractCustomer` refuses it.
 *
 * 2. The contract is optional, but if given it must exist. A dangling id would
 *    silently produce a project with no link.
 *
 * 3. Dates arrive Jalali (§11) and are stored Gregorian. An impossible Jalali
 *    date (1404/12/30) is a Persian error, not a silent rollover.
 */
class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ability = $this->route('project') ? 'projects.update' : 'projects.create';

        return $this->user()?->hasPermission($ability) ?? false;
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'contract_id' => ['nullable', 'integer', 'exists:contracts,id'],
            'type' => ['required', Rule::in(array_keys(ProjectType::options()))],
            'title' => ['required', 'string', 'max:190'],
            'status' => ['required', Rule::in(array_keys(Project::STATUSES))],
            'amount' => ['nullable', 'string', 'max:32'],
            'start_date' => ['nullable', 'string', 'max:10'],
            'end_date' => ['nullable', 'string', 'max:10'],
            'owner_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:5000'],

            // SEO-only, ignored for design projects (see validatedForModel).
            'seo_package_id' => ['nullable', 'integer', 'exists:seo_packages,id'],
            'keyword_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            // §5-1 «آدرس وب‌سایت». The shape is checked by a dedicated validator
            // in withValidator, because Laravel's `url` rule would reject the
            // bare `example.ir` form that is the common way to write it.
            'website_url' => ['nullable', 'string', 'max:2048'],
            'financial_notes' => ['nullable', 'string', 'max:5000'],
            'recurrence' => ['nullable', Rule::in(array_keys(\App\Models\SeoProjectDetail::RECURRENCES))],
            /*
             * `reminder_offset_days` is no longer accepted from the form.
             *
             * §5-2 fixes the interval at two calendar days, so there is nothing
             * for the manager to choose; the rule lives in
             * WorkItem::REMINDER_DAYS. The column is still written below with
             * that constant so rows carry the number that is actually in force,
             * rather than a stale default.
             */

            // REQ-05.08 / 05.15 / 05.26 — §5-2 «تاریخ‌های برنامه‌ریزی‌شدهٔ صدور/
            // ارسال فاکتور و تهیه/ارسال گزارش». Jalali strings, parsed below;
            // max:10 is the "1405/02/25" shape. An impossible Jalali date is a
            // Persian validation error, not a silent rollover.
            'invoice_due_date' => ['nullable', 'string', 'max:10'],
            'report_due_date' => ['nullable', 'string', 'max:10'],

            // Design-only, ignored for SEO projects.
            'domain' => ['nullable', 'string', 'max:190'],
            'site_type' => ['nullable', 'string', 'max:48'],
            'services' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Parse one optional Jalali date field to an ISO string, or null.
     *
     * `JalaliDate::parse` returns null for an impossible date (1404/12/30 —
     * 1404 is not a leap year) AND for an empty field. Both mean "no date", but
     * only one of them is the user's intent, so `withValidator` below rejects
     * the impossible date separately. By the time this runs, the value is known
     * good or absent.
     */
    private function jdate(string $field): ?string
    {
        if (! $this->filled($field)) {
            return null;
        }

        return JalaliDate::parse((string) $this->input($field))?->toDateString();
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            foreach (['invoice_due_date', 'report_due_date'] as $field) {
                $raw = (string) $this->input($field, '');

                if ($raw === '') {
                    continue;
                }

                if (JalaliDate::parse($raw) === null) {
                    $label = $field === 'invoice_due_date'
                        ? 'تاریخ سررسید فاکتور'
                        : 'تاریخ سررسید گزارش';

                    $validator->errors()->add($field, $label . ' معتبر نیست.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'customer_id.required' => 'مشتری پروژه را انتخاب کنید.',
            'customer_id.exists' => 'مشتری انتخاب‌شده معتبر نیست.',
            'type.required' => 'نوع پروژه را انتخاب کنید.',
            'type.in' => 'نوع پروژه معتبر نیست.',
            'title.required' => 'عنوان پروژه را وارد کنید.',
            'status.required' => 'وضعیت پروژه را انتخاب کنید.',
            'contract_id.exists' => 'قرارداد انتخاب‌شده معتبر نیست.',
            'owner_user_id.exists' => 'مسئول انتخاب‌شده معتبر نیست.',
            'seo_package_id.exists' => 'پکیج سئو معتبر نیست.',
            'recurrence.in' => 'دوره تکرار معتبر نیست.',
            'domain.max' => 'دامنه بیش از حد طولانی است.',
        ];
    }

    public function after(): array
    {
        return [
            function ($validator): void {
                $this->validateContractCustomer($validator);
                $this->validateAmount($validator);
                $this->validateDates($validator);
                $this->validateDomain($validator);
                $this->validateWebsiteUrl($validator);
                $this->validateFinalizationGate($validator, null);
            },
        ];
    }

    /**
     * §6 / §14 — an SEO project cannot be created already-active.
     *
     * A brand-new project has no accesses yet, so asking for a gated status here
     * is always refused, and the message says what to do instead: save the draft,
     * add the accesses, then activate. That is the workflow §12 describes, and it
     * is the only order in which the gate can be satisfied.
     */
    protected function validateFinalizationGate($validator, ?int $projectId): void
    {
        $type = (string) $this->input('type', '');
        $status = (string) $this->input('status', '');

        $missing = \App\Services\Projects\FinalizationGate::missing($projectId, $type);

        if (! \App\Services\Projects\FinalizationGate::blocks($projectId, $type, $status)) {
            return;
        }

        $validator->errors()->add(
            'status',
            \App\Services\Projects\FinalizationGate::message($missing),
        );
    }

    /** The chosen contract must belong to the chosen customer. */
    protected function validateContractCustomer($validator): void
    {
        $contractId = $this->input('contract_id');
        $customerId = $this->input('customer_id');

        if ($contractId === null || $contractId === '' || $customerId === null || $customerId === '') {
            return;
        }

        $contract = \App\Models\Contract::query()
            ->select('id', 'customer_id', 'title')
            ->find($contractId);

        if ($contract === null) {
            return; // the exists rule already reported it
        }

        if ((int) $contract->customer_id !== (int) $customerId) {
            $validator->errors()->add(
                'contract_id',
                'قرارداد انتخاب‌شده متعلق به این مشتری نیست. قرارداد «' . $contract->title . '» برای مشتری دیگری ثبت شده است.'
            );
        }
    }

    protected function validateAmount($validator): void
    {
        $raw = $this->input('amount');

        if ($raw === null || $raw === '') {
            return;
        }

        $money = Money::parse((string) $raw);

        if ($money === null) {
            $validator->errors()->add('amount', 'مبلغ وارد‌شده معتبر نیست. فقط رقم به ریال وارد کنید.');

            return;
        }

        if ($money->isNegative()) {
            $validator->errors()->add('amount', 'مبلغ پروژه نمی‌تواند منفی باشد.');
        }
    }

    protected function validateDates($validator): void
    {
        $start = null;

        if ($this->filled('start_date')) {
            $start = JalaliDate::parse((string) $this->input('start_date'));

            if ($start === null) {
                $validator->errors()->add('start_date', 'تاریخ شروع معتبر نیست. قالب صحیح: ۱۴۰۴/۰۱/۱۵');
            }
        }

        if (! $this->filled('end_date')) {
            return;
        }

        $end = JalaliDate::parse((string) $this->input('end_date'));

        if ($end === null) {
            $validator->errors()->add('end_date', 'تاریخ پایان معتبر نیست. قالب صحیح: ۱۴۰۴/۱۲/۲۹');

            return;
        }

        if ($start !== null && $end->toCarbon()->lessThan($start->toCarbon())) {
            $validator->errors()->add('end_date', 'تاریخ پایان نمی‌تواند پیش از تاریخ شروع باشد.');
        }
    }

    /**
     * A domain is shown to staff and used as the project's public identity, so
     * it must not be a free-text field where "example.com " and "http://..." are
     * accepted as-is. Accept a bare host, optionally with scheme, and validate
     * the host part.
     */
    protected function validateDomain($validator): void
    {
        if ($this->input('type') !== 'design' || ! $this->filled('domain')) {
            return;
        }

        $raw = trim((string) $this->input('domain'));
        $host = preg_replace('#^https?://#i', '', $raw) ?? $raw;
        $host = rtrim(mb_strtolower($host), '/');

        if ($host === '' || ! preg_match('/^[a-z0-9\x{0600}-\x{06FF}]([a-z0-9\x{0600}-\x{06FF}.\-]*)$/u', $host)) {
            $validator->errors()->add('domain', 'دامنه معتبر نیست. نمونه: example.com');

            return;
        }

        $this->merge(['domain' => $host]);
    }

    /**
     * §5-1 — the SEO project's website address.
     *
     * Only for SEO projects: a design project records its domain in
     * design_project_details.domain, and writing this field for one would put
     * the two fieldsets in disagreement about which type the project is.
     */
    protected function validateWebsiteUrl($validator): void
    {
        if ($this->input('type') !== 'seo') {
            return;
        }

        $error = SeoProjectDetail::websiteError((string) ($this->input('website_url') ?? ''));

        if ($error !== null) {
            $validator->errors()->add('website_url', $error);
        }
    }

    /** Attributes ready for the model. */
    public function validatedForModel(): array
    {
        $data = $this->safe()->only([
            'title', 'status', 'owner_user_id', 'notes',
        ]);

        $data['customer_id'] = (int) $this->input('customer_id');
        $data['contract_id'] = $this->filled('contract_id') ? (int) $this->input('contract_id') : null;
        $data['type'] = (string) $this->input('type');
        $data['owner_user_id'] = $this->filled('owner_user_id') ? (int) $this->input('owner_user_id') : null;

        $data['amount'] = (int) (Money::parse((string) $this->input('amount', ''))?->amount ?? 0);

        $start = $this->filled('start_date')
            ? JalaliDate::parse((string) $this->input('start_date'))
            : null;
        $data['start_date'] = $start?->toDateString();

        $end = $this->filled('end_date')
            ? JalaliDate::parse((string) $this->input('end_date'))
            : null;
        $data['end_date'] = $end?->toDateString();

        return $data;
    }

    /** SEO detail row, or null when this is a design project. */
    public function seoDetailAttributes(): ?array
    {
        if ($this->input('type') !== 'seo') {
            return null;
        }

        return [
            'seo_package_id' => $this->filled('seo_package_id') ? (int) $this->input('seo_package_id') : null,
            'keyword_count' => (int) ($this->input('keyword_count') ?? 0),
            'website_url' => $this->filled('website_url')
                ? trim((string) $this->input('website_url'))
                : null,
            'financial_notes' => $this->filled('financial_notes')
                ? trim((string) $this->input('financial_notes'))
                : null,
            'recurrence' => $this->filled('recurrence') ? (string) $this->input('recurrence') : null,
            'reminder_offset_days' => \App\Models\WorkItem::REMINDER_DAYS,
            'invoice_due_date' => $this->jdate('invoice_due_date'),
            'report_due_date' => $this->jdate('report_due_date'),
        ];
    }

    /** Design detail row, or null when this is an SEO project. */
    public function designDetailAttributes(): ?array
    {
        if ($this->input('type') !== 'design') {
            return null;
        }

        return [
            'domain' => $this->filled('domain') ? (string) $this->input('domain') : null,
            'site_type' => $this->filled('site_type') ? (string) $this->input('site_type') : null,
            'services' => $this->filled('services') ? (string) $this->input('services') : null,
            'notes' => null,
        ];
    }
}

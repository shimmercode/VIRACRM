@php
    use App\Support\JalaliDate;
    use App\Support\Money;

    /**
     * REQ-05.01–05.05 — shared create/edit project form.
     *
     * THE TYPE SWITCH
     * ---------------
     * §5 gives SEO projects a package and a keyword count, and design projects
     * a domain and a site type. Both sets of fields are in this form but shown
     * one at a time: changing the type select toggles which fieldset is
     * visible. The hidden one is also `disabled` via JS so the browser does not
     * submit it — a server that receives a stray `seo_package_id` on a design
     * project would ignore it (the request strips it by type), but not sending
     * it at all is cleaner and avoids a confusing "why is this filled in" when
     * the user switches back.
     *
     * No-JS behaviour: both fieldsets render and the server still ignores the
     * irrelevant one. Nothing is lost except the visual filtering.
     */
    $isEdit = $project->exists;

    $jalali = function (string $field) use ($project): string {
        $old = old($field);
        if ($old !== null) {
            return (string) $old;
        }

        $date = $project->{$field} ?? null;
        if ($date === null) {
            return '';
        }

        return Money::toPersianDigits(
            JalaliDate::fromCarbon(\Carbon\CarbonImmutable::parse($date))->formatAscii()
        );
    };

    $val = fn (string $f) => old($f, $project->{$f} ?? '');
    $err = fn (string $f) => $errors->has($f) ? ' is-invalid' : '';

    $currentType = (string) old('type', $project->type ?? 'seo');
    $seo = $project->seoDetails;

    /*
     * The two schedule dates live on seo_project_details, not on projects, so
     * $jalali above cannot render them — it reads $project->{$field}. This is
     * the same conversion against the detail row.
     */
    $seoJalali = function (string $field) use ($seo): string {
        $old = old($field);
        if ($old !== null && $old !== '') {
            return (string) $old;
        }

        $date = $seo?->{$field} ?? null;
        if ($date === null) {
            return '';
        }

        $asCarbon = $date instanceof \DateTimeInterface
            ? \Carbon\CarbonImmutable::instance($date)->toDateString()
            : (string) $date;

        return Money::toPersianDigits(
            JalaliDate::fromCarbon(\Carbon\CarbonImmutable::parse($asCarbon))->formatAscii()
        );
    };

    $design = $project->designDetails;
@endphp

<div class="v-form">
    {{-- ── Section: identity ─────────────────────────────────────────── --}}
    <fieldset class="v-fsection">
        <legend class="v-fsection__legend">مشخصات پروژه</legend>

        <div class="v-grid v-grid--2">
            <div class="v-field">
                <label class="v-label" for="customer_id">
                    مشتری <span class="v-req" aria-hidden="true">*</span>
                </label>
                <select id="customer_id" name="customer_id" class="v-select{{ $err('customer_id') }}" required>
                    <option value="">— انتخاب مشتری —</option>
                    @foreach ($customers as $option)
                        <option value="{{ $option->id }}"
                            @selected((string) old('customer_id', $project->customer_id ?? $preselectedCustomer ?? '') === (string) $option->id)>
                            {{ $option->display_name }}
                        </option>
                    @endforeach
                </select>
                @error('customer_id')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="contract_id">قرارداد مرتبط</label>
                <select id="contract_id" name="contract_id" class="v-select{{ $err('contract_id') }}"
                        aria-describedby="contract_id-hint">
                    <option value="">— بدون قرارداد —</option>
                </select>
                <p class="v-hint" id="contract_id-hint">
                    فهرست پس از انتخاب مشتری پر می‌شود. قرارداد باید متعلق به همان مشتری باشد.
                </p>
                @error('contract_id')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="type">
                    نوع پروژه <span class="v-req" aria-hidden="true">*</span>
                </label>
                <select id="type" name="type" class="v-select{{ $err('type') }}" required data-project-type>
                    @foreach ($types as $value => $label)
                        <option value="{{ $value }}" @selected($currentType === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('type')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="status">
                    وضعیت <span class="v-req" aria-hidden="true">*</span>
                </label>
                <select id="status" name="status" class="v-select{{ $err('status') }}" required>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected(old('status', $project->status ?? 'draft') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('status')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field v-field--span2">
                <label class="v-label" for="title">
                    عنوان پروژه <span class="v-req" aria-hidden="true">*</span>
                </label>
                <input id="title" name="title" type="text" class="v-input{{ $err('title') }}"
                       value="{{ $val('title') }}" required maxlength="190"
                       placeholder="مثلاً: سئو و بهینه‌سازی فروشگاه اینترنتی">
                @error('title')<p class="v-error">{{ $message }}</p>@enderror
            </div>
        </div>
    </fieldset>

    {{-- ── Section: SEO-only ────────────────────────────────────────── --}}
    <fieldset class="v-fsection" data-type-section="seo"
              @if ($currentType !== 'seo') hidden @endif>
        <legend class="v-fsection__legend">مشخصات پروژه سئو</legend>

        <div class="v-grid v-grid--2">
            <div class="v-field">
                <label class="v-label" for="seo_package_id">پکیج سئو</label>
                <select id="seo_package_id" name="seo_package_id" class="v-select{{ $err('seo_package_id') }}">
                    <option value="">— بدون پکیج —</option>
                    @foreach ($packages as $package)
                        <option value="{{ $package->id }}"
                            @selected((string) old('seo_package_id', $seo->seo_package_id ?? '') === (string) $package->id)>
                            {{ $package->title }}@if ($package->keyword_limit) ({{ Money::toPersianDigits((string) $package->keyword_limit) }} کلمه)@endif
                        </option>
                    @endforeach
                </select>
                @error('seo_package_id')<p class="v-error">{{ $message }}</p>@enderror
                @if ($packages->isEmpty())
                    <p class="v-hint">هنوز پکیج سئویی تعریف نشده است؛ می‌توانید بدون پکیج ادامه دهید.</p>
                @endif
            </div>

            {{-- §5-1 «آدرس وب‌سایت». Lives in the SEO fieldset only: the design
                 project has its own domain field, and the two must not share a
                 column or the type-specific fieldsets stop meaning anything. --}}
            <div class="v-field v-field--span2">
                <label class="v-label" for="website_url">آدرس وب‌سایت</label>
                <input id="website_url" name="website_url" type="text"
                       class="v-input{{ $err('website_url') }}" dir="ltr" maxlength="2048"
                       value="{{ $val('website_url') ?: ($seo->website_url ?? '') }}"
                       placeholder="example.ir یا https://example.ir/blog"
                       aria-describedby="website_url-hint">
                <p class="v-hint" id="website_url-hint">با یا بدون https:// — آدرس کامل صفحه نیز پذیرفته می‌شود.</p>
                @error('website_url')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="keyword_count">تعداد کلمات کلیدی</label>
                <input id="keyword_count" name="keyword_count" type="number" min="0" step="1"
                       class="v-input{{ $err('keyword_count') }}" dir="ltr"
                       value="{{ $val('keyword_count') ?: ($seo->keyword_count ?? '') }}">
                @error('keyword_count')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            {{-- §5-1 «مبلغ قرارداد و توضیحات مالی مرتبط». Distinct from the
                 internal note further down: one is about money, the other is
                 about the work, and the document names both. --}}
            <div class="v-field v-field--span2">
                <label class="v-label" for="financial_notes">توضیحات مالی</label>
                <textarea id="financial_notes" name="financial_notes" rows="2"
                          class="v-input{{ $err('financial_notes') }}" maxlength="5000"
                          aria-describedby="financial_notes-hint">{{ $val('financial_notes') ?: ($seo->financial_notes ?? '') }}</textarea>
                <p class="v-hint" id="financial_notes-hint">توافق مالی مربوط به این پروژه؛ با یادداشت داخلی تفاوت دارد.</p>
                @error('financial_notes')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="invoice_due_date">تاریخ سررسید فاکتور</label>
                <input id="invoice_due_date" name="invoice_due_date" type="text"
                       class="v-input{{ $err('invoice_due_date') }}"
                       value="{{ $seoJalali('invoice_due_date') }}" data-jalali inputmode="numeric"
                       placeholder="۱۴۰۵/۰۹/۲۵" aria-describedby="invoice_due_date-hint">
                <p class="v-hint" id="invoice_due_date-hint">
                    §5-2 — تاریخ برنامه‌ریزی‌شدهٔ صدور/ارسال فاکتور. با ذخیرهٔ پروژه، مورد کارتابل ساخته می‌شود.
                </p>
                @error('invoice_due_date')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="report_due_date">تاریخ سررسید گزارش</label>
                <input id="report_due_date" name="report_due_date" type="text"
                       class="v-input{{ $err('report_due_date') }}"
                       value="{{ $seoJalali('report_due_date') }}" data-jalali inputmode="numeric"
                       placeholder="۱۴۰۵/۱۰/۰۵" aria-describedby="report_due_date-hint">
                <p class="v-hint" id="report_due_date-hint">
                    §5-2 — مستقل از فاکتور؛ بستن یکی، دیگری را نمی‌بندد.
                </p>
                @error('report_due_date')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="recurrence">دورهٔ تکرار فاکتور/گزارش</label>
                <select id="recurrence" name="recurrence" class="v-select{{ $err('recurrence') }}">
                    <option value="">— بدون تکرار —</option>
                    @foreach (\App\Models\SeoProjectDetail::RECURRENCES as $value => $label)
                        <option value="{{ $value }}"
                            @selected(old('recurrence', $seo->recurrence ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('recurrence')<p class="v-error">{{ $message }}</p>@enderror
                {{--
                    This hint used to say «تعیین دوره، تولید خودکار کارهای فاکتور
                    و گزارش را ممکن می‌کند» — which was true only of a class no
                    request ever called. Choosing «ماهانه» produced nothing.
                    Now it states the actual dependency: the period needs a date
                    to step from, and the next period appears when this one is
                    closed.
                --}}
                <p class="v-hint">
                    تکرار فقط وقتی آغاز می‌شود که تاریخ سررسید ثبت شده باشد؛
                    با بستن هر نوبت، نوبت بعدی ساخته می‌شود.
                </p>
            </div>

            <div class="v-field">
                {{--
                    This was an editable «یادآوری چند روز قبل» number input.

                    It was wrong twice over. The client document fixes the rule
                    in four places — «دو روز تقویمی پیش از تاریخ ثبت‌شده»,
                    §5-2 and REQ-12.01–12.02 — so the interval is not the
                    manager's to configure; offering the control invited a
                    setting the requirement does not permit. And the value was
                    stored, validated, copied onto every generated work item and
                    then read nowhere, so whatever was entered changed nothing at
                    all.

                    The column still exists and is still written on new rows; a
                    migration to drop it is schema change on a live table and
                    needs the authorisation §5.3 withholds. What it can no longer
                    do is pretend to be a working setting. The behaviour now
                    comes from WorkItem::REMINDER_DAYS, and this text states it.
                --}}
                <label class="v-label" for="reminder_rule_static">یادآوری</label>
                <p class="v-input" id="reminder_rule_static" dir="rtl" aria-readonly="true">
                    دو روز تقویمی پیش از موعد، ثابت طبق §5-2
                </p>
                <p class="v-hint">
                    کارتابل و داشبورد فاکتور و گزارش را از دو روز پیش از موعد
                    نشان می‌دهند و تا ثبت وضعیت باقی می‌مانند. این فاصله تنظیم‌شدنی نیست.
                </p>
            </div>
        </div>
    </fieldset>

    {{-- ── Section: design-only ─────────────────────────────────────── --}}
    <fieldset class="v-fsection" data-type-section="design"
              @if ($currentType !== 'design') hidden @endif>
        <legend class="v-fsection__legend">مشخصات پروژه طراحی</legend>

        <div class="v-grid v-grid--2">
            <div class="v-field">
                <label class="v-label" for="domain">دامنه سایت</label>
                <input id="domain" name="domain" type="text" class="v-input{{ $err('domain') }}" dir="ltr"
                       value="{{ $val('domain') ?: ($design->domain ?? '') }}"
                       placeholder="example.com" aria-describedby="domain-hint">
                <p class="v-hint" id="domain-hint">بدون http؛ نمونه: example.com</p>
                @error('domain')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="site_type">نوع سایت</label>
                <input id="site_type" name="site_type" type="text" class="v-input{{ $err('site_type') }}"
                       list="site-type-options" maxlength="48"
                       value="{{ $val('site_type') ?: ($design->site_type ?? '') }}"
                       placeholder="فروشگاهی، شرکتی، …">
                <datalist id="site-type-options">
                    <option value="فروشگاهی"></option>
                    <option value="شرکتی"></option>
                    <option value="خبری"></option>
                    <option value="پرتفولیو"></option>
                    <option value="زمینه‌ای"></option>
                </datalist>
                @error('site_type')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field v-field--span2">
                <label class="v-label" for="services">دامنهٔ خدمات</label>
                <textarea id="services" name="services" rows="3"
                          class="v-textarea{{ $err('services') }}">{{ $val('services') ?: ($design->services ?? '') }}</textarea>
                @error('services')<p class="v-error">{{ $message }}</p>@enderror
            </div>
        </div>
    </fieldset>

    {{-- ── Section: money, dates, owner ─────────────────────────────── --}}
    <fieldset class="v-fsection">
        <legend class="v-fsection__legend">مبلغ، زمان‌بندی و مسئول</legend>

        <div class="v-grid v-grid--2">
            <div class="v-field">
                <label class="v-label" for="amount">مبلغ پروژه (ریال)</label>
                <input id="amount" name="amount" type="text" class="v-input{{ $err('amount') }}"
                       value="{{ $val('amount') }}" inputmode="numeric" dir="ltr"
                       aria-describedby="amount-hint">
                <p class="v-hint" id="amount-hint">فقط رقم؛ جداکنندهٔ هزارگان اختیاری است.</p>
                @error('amount')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="owner_user_id">مسئول پروژه</label>
                <select id="owner_user_id" name="owner_user_id" class="v-select{{ $err('owner_user_id') }}">
                    <option value="">— خودم —</option>
                    @foreach ($users as $user)
                        <option value="{{ $user->id }}"
                            @selected((string) old('owner_user_id', $project->owner_user_id ?? '') === (string) $user->id)>
                            {{ $user->name }}
                        </option>
                    @endforeach
                </select>
                @error('owner_user_id')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="start_date">تاریخ شروع</label>
                <input id="start_date" name="start_date" type="text" class="v-input{{ $err('start_date') }}"
                       value="{{ $jalali('start_date') }}" data-jalali inputmode="numeric"
                       placeholder="۱۴۰۴/۰۱/۱۵" aria-describedby="start_date-hint">
                <p class="v-hint" id="start_date-hint">شمسی، به شکل ۱۴۰۴/۰۱/۱۵</p>
                @error('start_date')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field">
                <label class="v-label" for="end_date">تاریخ پایان</label>
                <input id="end_date" name="end_date" type="text" class="v-input{{ $err('end_date') }}"
                       value="{{ $jalali('end_date') }}" data-jalali inputmode="numeric"
                       placeholder="۱۴۰۵/۰۱/۱۴" aria-describedby="end_date-hint">
                <p class="v-hint" id="end_date-hint">خالی بگذارید اگر پایان باز دارد.</p>
                @error('end_date')<p class="v-error">{{ $message }}</p>@enderror
            </div>

            <div class="v-field v-field--span2">
                <label class="v-label" for="notes">یادداشت داخلی</label>
                <textarea id="notes" name="notes" rows="3"
                          class="v-textarea{{ $err('notes') }}">{{ $val('notes') }}</textarea>
                @error('notes')<p class="v-error">{{ $message }}</p>@enderror
            </div>
        </div>
    </fieldset>

    <div class="v-formactions">
        <a href="{{ $isEdit ? route('projects.show', $project) : route('projects.index') }}"
           class="v-btn v-btn--ghost">انصراف</a>
        <button type="submit" class="v-btn v-btn--primary" data-guard>
            {{ $isEdit ? 'ذخیره تغییرات' : 'ثبت پروژه' }}
        </button>
    </div>
</div>

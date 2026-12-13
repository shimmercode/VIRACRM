@extends('install.layout')

@section('install-content')
    <h1 class="v-auth__title">اتصال به دیتابیس</h1>
    <p class="v-auth__lead">
        اطلاعات دیتابیسی که در cPanel ساختید را وارد کنید. اتصال ابتدا آزمایش می‌شود و
        تا زمانی که برقرار نشود، هیچ فایلی نوشته نمی‌شود.
    </p>

    @if ($errors->any())
        <x-alert type="danger">{{ $errors->first() }}</x-alert>
    @endif

    <form method="POST" action="{{ route('install.database.store') }}" class="v-auth__form" data-guard>
        @csrf

        <div class="v-field">
            <label class="v-label" for="db_host">میزبان دیتابیس</label>
            <input id="db_host" name="db_host" type="text" dir="ltr"
                   class="v-input @error('db_host') is-invalid @enderror"
                   value="{{ old('db_host', $defaults['host']) }}" required>
            @error('db_host')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">در اکثر هاست‌های cPanel مقدار <code dir="ltr">localhost</code> درست است.</p>
        </div>

        <div class="v-field">
            <label class="v-label" for="db_port">درگاه</label>
            <input id="db_port" name="db_port" type="number" dir="ltr" min="1" max="65535"
                   class="v-input @error('db_port') is-invalid @enderror"
                   value="{{ old('db_port', $defaults['port']) }}" required>
            @error('db_port')<p class="v-error">{{ $message }}</p>@enderror
        </div>

        <div class="v-field">
            <label class="v-label" for="db_name">نام دیتابیس</label>
            <input id="db_name" name="db_name" type="text" dir="ltr"
                   class="v-input @error('db_name') is-invalid @enderror"
                   value="{{ old('db_name', $defaults['database']) }}" required>
            @error('db_name')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">
                در cPanel نام دیتابیس معمولاً با پیشوند حساب کاربری شروع می‌شود، مانند
                <code dir="ltr">myaccount_viracrm</code>. دیتابیس باید <strong>خالی</strong> باشد.
            </p>
        </div>

        <div class="v-field">
            <label class="v-label" for="db_user">نام کاربری دیتابیس</label>
            <input id="db_user" name="db_user" type="text" dir="ltr"
                   class="v-input @error('db_user') is-invalid @enderror"
                   value="{{ old('db_user', $defaults['username']) }}" required>
            @error('db_user')<p class="v-error">{{ $message }}</p>@enderror
        </div>

        <div class="v-field">
            <label class="v-label" for="db_pass">رمز عبور دیتابیس</label>
            <input id="db_pass" name="db_pass" type="password" dir="ltr" autocomplete="new-password"
                   class="v-input @error('db_pass') is-invalid @enderror">
            @error('db_pass')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">رمز فقط در فایل <code dir="ltr">.env</code> ذخیره می‌شود و در هیچ URL یا لاگی نوشته نمی‌شود.</p>
        </div>

        <div class="v-field">
            <label class="v-label" for="app_url">نشانی سایت</label>
            <input id="app_url" name="app_url" type="url" dir="ltr"
                   class="v-input @error('app_url') is-invalid @enderror"
                   value="{{ old('app_url', url('/')) }}" required>
            @error('app_url')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">با https، بدون اسلش انتهایی.</p>
        </div>

        {{--
            TIMEZONE IS THE OWNER'S DECISION, SO THE INSTALLER ASKS FOR IT.

            config/app.php shipped `'timezone' => 'UTC'` as a hardcoded literal,
            which meant every Persian user saw Gregorian timestamps offset from
            their working day and no deploy could change it without editing a
            tracked file. The value is a business decision — the client's working
            hours, their backup window, and what "today" means in a report all
            depend on it — so it is neither guessed here nor left at UTC.

            The list is a fixed shortlist rather than all ~600 IANA zones: this
            screen is used once, by an operator, and a dropdown of 600 entries is
            how the wrong one gets picked. `Asia/Tehran` is first because this is
            a Persian product, but it is NOT preselected — a default would be a
            decision made by the software, which is exactly what the requirement
            forbids.
        --}}
        <div class="v-field">
            <label class="v-label" for="timezone">منطقهٔ زمانی</label>
            <select id="timezone" name="timezone"
                    class="v-input @error('timezone') is-invalid @enderror" required>
                <option value="" disabled {{ old('timezone') ? '' : 'selected' }}>— انتخاب کنید —</option>
                @foreach (['Asia/Tehran' => 'تهران (Asia/Tehran)', 'Asia/Dubai' => 'دوبی (Asia/Dubai)', 'Asia/Istanbul' => 'استانبول (Asia/Istanbul)', 'Europe/London' => 'لندن (Europe/London)', 'Europe/Berlin' => 'برلین (Europe/Berlin)', 'UTC' => 'UTC'] as $tz => $label)
                    <option value="{{ $tz }}" {{ old('timezone') === $tz ? 'selected' : '' }}>{{ $label }}</option>
                @endforeach
            </select>
            @error('timezone')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">
                «امروز» در گزارش‌ها، پنجرهٔ یادآوری‌ها و ساعت اجرای پشتیبان‌گیری به این مقدار
                وابسته است. بعد از نصب از «تنظیمات» هم قابل تغییر است.
            </p>
        </div>

        {{--
            BACKUP RETENTION — three counts, deliberately blank.

            The old default lived in config/vira.php as 7/4/6 while the decision
            register recorded 30/15/7/3; neither was ever approved by the owner,
            and the two contradict each other. Shipping either as a default would
            silently decide how long the client's data is kept — a retention
            decision is a compliance question, not a housekeeping one.

            So the operator types the numbers. They are validated as integers and
            written to `settings`, where the settings screen can change them later
            like every other §15 value. No placeholder is prefilled.
        --}}
        <fieldset class="v-field" style="border:0;padding:0;margin:0">
            <legend class="v-label">نگهداری پشتیبان (تعداد نسخه)</legend>
            <div style="display:flex;gap:.75rem;flex-wrap:wrap;margin-top:.4rem">
                @foreach (['daily' => 'روزانه', 'weekly' => 'هفتگی', 'monthly' => 'ماهانه'] as $key => $label)
                    <label style="flex:1 1 8rem">
                        <span class="v-auth__help">{{ $label }}</span>
                        <input name="retention_{{ $key }}" type="number" min="0" max="365" required
                               dir="ltr" class="v-input @error('retention_' . $key) is-invalid @enderror"
                               value="{{ old('retention_' . $key) }}">
                    </label>
                @endforeach
            </div>
            @error('retention_daily')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">
                مثلاً ۳۰ / ۱۵ / ۷ به ترتیب ۳۰ نسخهٔ روزانه، ۱۵ هفتگی و ۷ ماهانه نگه می‌دارد.
                عدد ۰ یعنی آن سطح نگه داشته نشود. این کار پیش‌فرض انجام نمی‌شود چون مدت
                نگهداری دادهٔ مشتری تصمیم شماست، نه تنظیم کارخانه.
            </p>
        </fieldset>

        <button type="submit" class="v-btn v-btn--primary v-btn--block">آزمایش اتصال و ادامه</button>
    </form>
@endsection

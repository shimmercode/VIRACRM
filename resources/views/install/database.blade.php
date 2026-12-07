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

        <button type="submit" class="v-btn v-btn--primary v-btn--block">آزمایش اتصال و ادامه</button>
    </form>
@endsection

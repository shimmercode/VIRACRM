@extends('install.layout')

@section('install-content')
    <h1 class="v-auth__title">نصب با موفقیت انجام شد</h1>

    <x-alert type="success">
        سامانه آمادهٔ استفاده است. این صفحهٔ نصب برای همیشه بسته شد.
    </x-alert>

    <ul style="font-size:.875rem; line-height:2; padding-inline-start:1.25rem; margin:1rem 0;">
        @foreach ($steps as $s)
            <li>{{ $s }}</li>
        @endforeach
    </ul>

    <div class="v-inst__fix" style="margin-block:1rem;">
        <strong>نام کاربری شما:</strong> <span class="v-inst__token">{{ $username }}</span>
    </div>

    <p class="v-auth__help">
        فایل <code dir="ltr">storage/installer.lock</code> ساخته شد. تا زمانی که این فایل وجود دارد،
        اجرای دوبارهٔ نصب‌کننده مسدود است و هیچ Migrationی دوباره اجرا نمی‌شود.
    </p>

    <x-alert type="warning">
        <strong>پیش از رفتن به پنل:</strong>
        در cPanel یک Cron Job برای اجرای <code dir="ltr">php artisan schedule:run</code> هر دقیقه بسازید،
        وگرنه یادآوری‌های خودکار اجرا نمی‌شوند. راهنمای کامل در
        <code dir="ltr">docs/INSTALLATION_GUIDE_FA.md</code> است.
    </x-alert>

    <a href="{{ url('/login') }}" class="v-btn v-btn--primary v-btn--block">ورود به پنل</a>
@endsection

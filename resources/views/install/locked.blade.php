@extends('install.layout')

@section('install-content')
    <h1 class="v-auth__title">نصب قبلاً انجام شده است</h1>

    <x-alert type="info">
        این سامانه قبلاً نصب شده و نصب‌کننده بسته شده است. اجرای دوبارهٔ آن برای محافظت از
        داده‌های شما مسدود است.
    </x-alert>

    <p class="v-auth__help">
        اگر واقعاً می‌خواهید نصب را از نو انجام دهید، ابتدا از دیتابیس پشتیبان بگیرید و سپس
        فایل <code dir="ltr">storage/installer.lock</code> را حذف کنید. پس از حذف، نصب‌کننده
        دوباره فعال می‌شود — اما هیچ داده‌ای پاک نمی‌شود و Migrationهای اجراشده دوباره اجرا
        نخواهند شد.
    </p>

    <a href="{{ url('/login') }}" class="v-btn v-btn--primary v-btn--block">ورود به پنل</a>
@endsection

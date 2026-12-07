@extends('install.layout')

@section('install-content')
    <h1 class="v-auth__title">حساب مدیر</h1>
    <p class="v-auth__lead">
        آخرین مرحله: ساخت حساب مدیر و آماده‌سازی دیتابیس. جدول‌ها ساخته می‌شوند و داده‌های
        پایه (نقش‌ها، مجوزها، تنظیمات) ایجاد می‌شوند — بدون هیچ دادهٔ نمونه.
    </p>

    @if (isset($failure))
        <x-alert type="danger">{{ $failure }}</x-alert>
        @if (! empty($output))
            <pre class="v-inst__out">{{ $output }}</pre>
        @endif
        <p class="v-auth__help">
            نصب متوقف شد ولی چیزی از بین نرفته است. پس از رفع علت، همین فرم را دوباره ارسال کنید.
        </p>
    @endif

    @if ($errors->any())
        <x-alert type="danger">{{ $errors->first() }}</x-alert>
    @endif

    <form method="POST" action="{{ route('install.finish') }}" class="v-auth__form" data-guard>
        @csrf

        <div class="v-field">
            <label class="v-label" for="name">نام و نام خانوادگی</label>
            <input id="name" name="name" type="text"
                   class="v-input @error('name') is-invalid @enderror"
                   value="{{ old('name') }}" required>
            @error('name')<p class="v-error">{{ $message }}</p>@enderror
        </div>

        <div class="v-field">
            <label class="v-label" for="username">نام کاربری</label>
            <input id="username" name="username" type="text" dir="ltr"
                   class="v-input @error('username') is-invalid @enderror"
                   value="{{ old('username') }}" autocomplete="username"
                   autocapitalize="none" spellcheck="false" required>
            @error('username')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">۳ تا ۳۲ نویسه: حروف کوچک انگلیسی، رقم، نقطه، خط تیره یا زیرخط.</p>
        </div>

        <div class="v-field">
            <label class="v-label" for="password">رمز عبور</label>
            <input id="password" name="password" type="password" dir="ltr" autocomplete="new-password"
                   class="v-input @error('password') is-invalid @enderror" required>
            @error('password')<p class="v-error">{{ $message }}</p>@enderror
            <p class="v-auth__help">حداقل ۱۲ نویسه.</p>
        </div>

        <div class="v-field">
            <label class="v-label" for="password_confirmation">تکرار رمز عبور</label>
            <input id="password_confirmation" name="password_confirmation" type="password" dir="ltr"
                   autocomplete="new-password" class="v-input" required>
        </div>

        <button type="submit" class="v-btn v-btn--primary v-btn--block">پایان نصب</button>
    </form>
@endsection

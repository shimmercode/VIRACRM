@extends('layouts.app')

@section('title', 'رمز PDF محرمانه')

@section('content')
    <nav class="v-breadcrumb" aria-label="مسیر">
        <a href="{{ route('dashboard') }}">داشبورد</a>
        <x-icon name="chevron" :size="12" />
        <a href="{{ route('projects.index') }}">پروژه‌ها</a>
        <x-icon name="chevron" :size="12" />
        <a href="{{ route('projects.show', $project) }}">{{ $project->title }}</a>
        <x-icon name="chevron" :size="12" />
        <span aria-current="page">رمز PDF</span>
    </nav>

    <header class="v-pagehead">
        <div class="v-pagehead__text">
            <h1 class="v-pagehead__title">رمز فایل PDF محرمانه</h1>
            <p class="v-pagehead__desc">
                این رمز، سندِ محرمانهٔ <strong>{{ $project->title }}</strong> را باز می‌کند.
                فایل بدون این رمز باز نمی‌شود.
            </p>
        </div>
    </header>

    <div class="v-card">
        <div class="v-card__body">
            <p class="v-muted" style="margin-block-start:0">
                رمز فقط همین یک بار نمایش داده می‌شود. آن را از مسیر دیگری
                (نه همراه با همان فایل) به دریافت‌کننده برسانید — اگر رمز و فایل
                با هم فرستاده شوند، رمزگذاری کاری نمی‌کند.
            </p>

            {{--
                The password is rendered as a selectable, monospaced run rather
                than an <input>. An input invites the browser to offer to save
                it, and there is nothing to submit here — the value is derived
                again on demand, never stored.
            --}}
            <div class="v-secret" data-pdf-password="{{ $docType }}">
                <code style="font-size:1.5rem;letter-spacing:.12em;user-select:all">{{ $display }}</code>
            </div>

            <p class="v-muted">
                گروه‌بندی با خط تیره فقط برای خوانایی است؛ هنگام وارد کردن، خط تیره‌ها
                اختیاری‌اند. حروف بزرگ‌اند و به بزرگی/کوچکی حساس نیستند.
            </p>

            <x-alert type="warning">
                این رمز در هیچ‌کجا ذخیره نشده و قابل بازیابی نیست — از کلید سرور
                بازتولید می‌شود. اگر کلید عوض شود، اسناد قبلی با رمز قدیمی باز
                می‌شوند و رمز جدید برای آن‌ها کار نمی‌کند.
            </x-alert>

            <div class="v-pagehead__actions" style="margin-block-start:1rem">
                <a href="{{ route('credentials.index', $project) }}" class="v-btn v-btn--ghost">
                    بازگشت به دسترسی‌ها
                </a>
            </div>
        </div>
    </div>
@endsection

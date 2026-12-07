@extends('install.layout')

@section('install-content')
    <h1 class="v-auth__title">بررسی پیش‌نیازها</h1>
    <p class="v-auth__lead">
        پیش از هر تغییری، وضعیت این سرور بررسی می‌شود. در این مرحله هیچ فایل و هیچ داده‌ای نوشته نمی‌شود.
    </p>

    @if ($blocking !== [])
        <x-alert type="danger">
            {{ count($blocking) }} مورد باید پیش از ادامه رفع شود.
        </x-alert>
    @elseif ($warnings !== [])
        <x-alert type="warning">
            همهٔ پیش‌نیازهای الزامی برقرار است. {{ count($warnings) }} هشدار وجود دارد — پیش از ادامه بخوانید.
        </x-alert>
    @else
        <x-alert type="success">همهٔ پیش‌نیازها برقرار است.</x-alert>
    @endif

    <div>
        @foreach ($checks as $c)
            <div class="v-inst__check">
                <span>{{ $c['label'] }}</span>
                <span class="v-inst__pill v-inst__pill--{{ $c['status'] }}">
                    {{ $c['status'] === 'PASS' ? 'برقرار' : ($c['status'] === 'WARN' ? 'هشدار' : 'نقص') }}
                </span>
                <p class="v-inst__check-detail">{{ $c['detail'] }}</p>
                @if ($c['status'] !== 'PASS')
                    <p class="v-inst__fix">{{ $c['fix'] }}</p>
                @endif
            </div>
        @endforeach
    </div>

    @if ($errors->any())
        <x-alert type="danger">{{ $errors->first() }}</x-alert>
    @endif

    @if (! $hasToken)
        <x-alert type="danger">
            توکن نصب ساخته نشد. پوشهٔ <code>storage</code> باید برای PHP قابل نوشتن باشد.
        </x-alert>
    @elseif ($blocking === [])
        {{--
            THE TOKEN IS NOT PRINTED HERE, ON PURPOSE.

            Printing it would make the page self-authorising: anyone who reached
            it could read the token and complete the install, claiming the
            superadmin account before the operator arrived. It is on the
            filesystem, which is the one place an attacker with only HTTP access
            cannot read.
        --}}
        <form method="POST" action="{{ route('install.token') }}" class="v-auth__form" data-guard>
            @csrf

            <div class="v-field">
                <label class="v-label" for="token">توکن نصب</label>
                <input
                    id="token"
                    name="token"
                    type="text"
                    class="v-input @error('token') is-invalid @enderror"
                    autocomplete="off"
                    spellcheck="false"
                    dir="ltr"
                    required
                    autofocus
                    @error('token') aria-invalid="true" aria-describedby="token-error" @enderror
                >
                @error('token')
                    <p class="v-error" id="token-error">{{ $message }}</p>
                @enderror
                <p class="v-auth__help">
                    توکن در فایل <span class="v-inst__token">storage/installer.token</span> قرار دارد.
                    در cPanel از File Manager باز کنید و محتوای آن را اینجا وارد کنید.
                    اگر فایل وجود ندارد، یک‌بار صفحه را دوباره باز کنید تا ساخته شود.
                </p>
            </div>

            <button type="submit" class="v-btn v-btn--primary v-btn--block">ادامه</button>
        </form>
    @endif
@endsection

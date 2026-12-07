<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- An installer must never be indexed. It is reachable only until it locks,
         but the window is exactly when it matters. --}}
    <meta name="robots" content="noindex, nofollow">
    <title>نصب · ويرا</title>
    <link rel="stylesheet" href="{{ asset('build/css/app.css') }}?v={{ @filemtime(public_path('build/css/app.css')) }}">
    <style>
        /* The installer reuses the auth shell; these rules only add what a
           three-step wizard needs and the login page does not. Kept here rather
           than in the compiled stylesheet so the product CSS never grows a
           class that only exists for one page that ships disabled.

           WHY THESE ARE TOKENS AND NOT HEX
           -------------------------------
           They used to be literals (#450073, #F6F5F8, #211B2B…), which dragged
           in three problems that only show up on a customer's screen:

             1. The product palette lives in --vira-* (tokens.css). A literal
                copy silently keeps the OLD colour the day the palette changes,
                and nobody re-reads an installer to check.
             2. #211B2B was used as text in one rule and as a BACKGROUND in
                .v-inst__out. Both happened to look right, but only by luck —
                inverting a pair like that is how a dark terminal block ends up
                unreadable.
             3. .v-inst__pill--PASS used #E6F4EA, which is not the product's
                --vira-success-soft (#e6f4ee). Two greens half a shade apart in
                the same product is exactly what a design token exists to stop.

           The tokens are defined on :root, so they are inherited here. - DesignSystemTest T-DS-11. */
        .v-inst__steps { display: flex; gap: .5rem; margin: 0 0 1.5rem; padding: 0; list-style: none; }
        .v-inst__steps li { flex: 1; text-align: center; font-size: .8rem; padding: .5rem .25rem; border-radius: .5rem;
                            background: var(--vira-bg); color: var(--vira-text); opacity: .55; border: 1px solid transparent; }
        .v-inst__steps li.is-active { opacity: 1; background: var(--vira-surface); border-color: var(--vira-primary); color: var(--vira-primary); font-weight: 600; }
        .v-inst__steps li.is-done { opacity: 1; background: var(--vira-surface); border-color: var(--vira-gold); color: var(--vira-text); }
        .v-inst__check { display: grid; grid-template-columns: 1fr auto; gap: .35rem .75rem; padding: .6rem 0;
                         border-bottom: 1px solid var(--vira-border); font-size: .875rem; align-items: start; }
        .v-inst__check:last-child { border-bottom: 0; }
        .v-inst__check-detail { grid-column: 1 / -1; font-size: .78rem; color: var(--vira-text-muted); margin: 0; }
        .v-inst__pill { font-size: .7rem; font-weight: 700; padding: .15rem .5rem; border-radius: 999px; white-space: nowrap; }
        .v-inst__pill--PASS { background: var(--vira-success-soft); color: var(--vira-success); }
        .v-inst__pill--WARN { background: var(--vira-warning-soft); color: var(--vira-warning); }
        .v-inst__pill--FAIL { background: var(--vira-danger-soft); color: var(--vira-danger); }
        .v-inst__fix { grid-column: 1 / -1; font-size: .78rem; background: var(--vira-bg); border-radius: .4rem; padding: .45rem .6rem; margin: .1rem 0 0; }
        /* The one deliberately inverted block: a terminal transcript reads better
           dark. Pairing --vira-text with --vira-bg makes the inversion explicit,
           so it stays legible if either token is ever tuned. */
        .v-inst__out { white-space: pre-wrap; direction: ltr; text-align: left; font-size: .78rem;
                       background: var(--vira-text); color: var(--vira-bg);
                       padding: .75rem; border-radius: .5rem; max-height: 16rem; overflow: auto; margin: .75rem 0 0; }
        .v-inst__token { font-family: var(--vira-font-mono); direction: ltr; unicode-bidi: embed; background: var(--vira-bg);
                         padding: .5rem .75rem; border-radius: .4rem; display: inline-block; letter-spacing: .05em; }
    </style>
</head>
<body class="v-auth">
<main class="v-auth__layout">
    <section class="v-auth__aside" aria-hidden="true">
        <div class="v-auth__brand">
            <span class="v-brand__mark v-brand__mark--lg">و</span>
            <span class="v-brand__name v-brand__name--lg">ویرا</span>
        </div>
        <p class="v-auth__tagline">نصب و راه‌اندازی<br>سامانهٔ مدیریت ارتباط با مشتری.</p>
        <div class="v-auth__rule"></div>
        <p class="v-auth__foot">این صفحه فقط تا پایان نصب فعال است.</p>
    </section>

    <section class="v-auth__panel">
        <div class="v-auth__box">
            <div class="v-auth__mobile-brand">
                <span class="v-brand__mark">و</span>
                <span class="v-brand__name">ویرا</span>
            </div>

            {{-- ═══ STEP INDICATOR ═══════════════════════════════════════════ --}}
            @php
                $current = $step ?? 1;
                $labels = [1 => 'بررسی پیش‌نیازها', 2 => 'اتصال دیتابیس', 3 => 'حساب مدیر'];
            @endphp
            <ol class="v-inst__steps" aria-label="مراحل نصب">
                @foreach ($labels as $n => $label)
                    <li class="{{ $n === $current ? 'is-active' : ($n < $current ? 'is-done' : '') }}"
                        @if ($n === $current) aria-current="step" @endif>{{ $label }}</li>
                @endforeach
            </ol>

            @yield('install-content')
        </div>
    </section>
</main>
</body>
</html>

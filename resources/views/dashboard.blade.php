@extends('layouts.app')

@section('title', 'داشبورد')

@section('content')
    <x-breadcrumb :items="[
        ['label' => 'داشبورد', 'url' => route('dashboard')],
        ['label' => 'داشبورد'],
    ]" />

    @php
        use App\Support\Money;

        $persian = fn ($n) => $n === null ? null : Money::toPersianDigits((string) $n);
    @endphp

    {{-- §2: greeting and the day, both real values. The date comes from the
         Jalali converter, not from the browser clock. --}}
    <header class="v-pagehead">
        <div class="v-pagehead__text">
            <h1 class="v-pagehead__title">{{ $greeting }}، {{ auth()->user()->displayName() }}</h1>
            <p class="v-pagehead__desc">{{ $todayJalali }}</p>
        </div>
    </header>

    {{-- §2 The five counts. A count the user may not see is omitted entirely
         rather than shown as zero, which would be a lie. --}}
    <section class="v-stats" aria-label="خلاصه وضعیت">
        @if ($counts['customers'] !== null)
            <a class="v-stat" href="{{ route('customers.index') }}">
                <span class="v-stat__label">مشتریان</span>
                <span class="v-stat__value">{{ $persian($counts['customers']) }}</span>
                <span class="v-stat__hint">مجموع مشتریان ثبت‌شده</span>
            </a>
        @endif

        @if ($counts['active_contracts'] !== null)
            <a class="v-stat" href="{{ route('contracts.index', ['status' => 'active']) }}">
                <span class="v-stat__label">قراردادهای فعال</span>
                <span class="v-stat__value">{{ $persian($counts['active_contracts']) }}</span>
                <span class="v-stat__hint">در حال اجرا</span>
            </a>
        @endif

        @if ($counts['expiring_contracts'] !== null)
            <a class="v-stat {{ $counts['expiring_contracts'] > 0 ? 'v-stat--warn' : '' }}"
               href="{{ route('contracts.index', ['status' => 'active']) }}">
                <span class="v-stat__label">نزدیک به انقضا</span>
                <span class="v-stat__value">{{ $persian($counts['expiring_contracts']) }}</span>
                <span class="v-stat__hint">تا {{ $persian($warningDays) }} روز آینده</span>
            </a>
        @endif

        @if ($counts['active_projects'] !== null)
            <div class="v-stat v-stat--static">
                <span class="v-stat__label">پروژه‌های فعال</span>
                <span class="v-stat__value">{{ $persian($counts['active_projects']) }}</span>
                <span class="v-stat__hint">در حال انجام</span>
            </div>
        @endif

        @if ($counts['due_today_work'] !== null)
            <div class="v-stat v-stat--static">
                <span class="v-stat__label">سررسید امروز</span>
                <span class="v-stat__value">{{ $persian($counts['due_today_work']) }}</span>
                <span class="v-stat__hint">مهلت امروز، هنوز دیر نشده</span>
            </div>
        @endif

        @if ($counts['overdue_tasks'] !== null)
            <div class="v-stat {{ $counts['overdue_tasks'] > 0 ? 'v-stat--danger' : '' }} v-stat--static">
                <span class="v-stat__label">کارهای عقب‌افتاده</span>
                <span class="v-stat__value">{{ $persian($counts['overdue_tasks']) }}</span>
                <span class="v-stat__hint">مهلت گذشته</span>
            </div>
        @endif

        {{--
            The five cards below complete §2's list. Each is @if-guarded on null,
            because null means "you may not see this", not "zero". Printing ۰ for
            a permission the user lacks would be a false statement about the data.
        --}}

        @if ($counts['overdue_invoices'] !== null)
            <div class="v-stat {{ $counts['overdue_invoices'] > 0 ? 'v-stat--danger' : '' }} v-stat--static">
                <span class="v-stat__label">فاکتورهای موعددار</span>
                <span class="v-stat__value">{{ $persian($counts['overdue_invoices']) }}</span>
                <span class="v-stat__hint">صادرشده، پرداخت‌نشده، گذشته از مهلت</span>
            </div>
        @endif

        @if ($counts['overdue_reports'] !== null)
            <div class="v-stat {{ $counts['overdue_reports'] > 0 ? 'v-stat--danger' : '' }} v-stat--static">
                <span class="v-stat__label">گزارش‌های موعددار</span>
                <span class="v-stat__value">{{ $persian($counts['overdue_reports']) }}</span>
                <span class="v-stat__hint">گزارش ماهانهٔ ارسال‌نشده</span>
            </div>
        @endif

        @if ($counts['open_notes'] !== null)
            <div class="v-stat v-stat--static">
                <span class="v-stat__label">یادداشت‌های باز</span>
                <span class="v-stat__value">{{ $persian($counts['open_notes']) }}</span>
                <span class="v-stat__hint">هنوز بسته نشده</span>
            </div>
        @endif

        @if ($counts['completed_actions'] !== null)
            <div class="v-stat v-stat--static">
                <span class="v-stat__label">اقدامات انجام‌شده</span>
                <span class="v-stat__value">{{ $persian($counts['completed_actions']) }}</span>
                <span class="v-stat__hint">کل کارهای تمام‌شده</span>
            </div>
        @endif
    </section>

        <div class="v-dash-grid">
            <div class="v-dash-grid__col">
        <section class="v-card">
            <header class="v-card__head">
                <h2 class="v-card__title">کارتابل</h2>
                <span class="v-card__meta">{{ $persian($doneThisMonth) }} انجام‌شده در این ماه</span>
            </header>

            <div class="v-card__body v-card__body--flush">
                @php
                    /*
                     * «پیش رو» is split into «یادآوری» (within the two-day
                     * window of §5-2) and «زمان‌بندی‌شده» (further out). Both are
                     * rendered: the requirement says a registered due date must
                     * never be hidden from the manager, so the far-future item
                     * keeps its place in a quieter group rather than vanishing.
                     */
                    $groups = [
                        ['key' => 'overdue', 'label' => 'عقب‌افتاده', 'tone' => 'danger'],
                        ['key' => 'today', 'label' => 'امروز', 'tone' => 'primary'],
                        ['key' => 'reminder', 'label' => 'یادآوری (دو روز پیش از موعد)', 'tone' => 'warning'],
                        ['key' => 'scheduled', 'label' => 'زمان‌بندی‌شده', 'tone' => 'neutral'],
                    ];
                    $hasAny = $buckets['overdue']->isNotEmpty()
                        || $buckets['today']->isNotEmpty()
                        || $buckets['reminder']->isNotEmpty()
                        || $buckets['scheduled']->isNotEmpty();
                @endphp

                @if (! $hasAny)
                    <x-empty-state
                        title="کاری در کارتابل نیست"
                        description="کارهای باز پروژه‌ها اینجا نمایش داده می‌شود. فاکتور و گزارش هر پروژه دو روز پیش از موعد در همین کارتابل ظاهر می‌شود."
                        icon="check"
                    />
                @else
                    @foreach ($groups as $group)
                        @php $items = $buckets[$group['key']]; @endphp
                        @continue($items->isEmpty())

                        <div class="v-taskgroup">
                            <div class="v-taskgroup__head">
                                <span class="v-taskgroup__label">{{ $group['label'] }}</span>
                                <x-badge :tone="$group['tone']">{{ $persian($items->count()) }}</x-badge>
                            </div>

                            <ul class="v-tasklist">
                                @foreach ($items->take(6) as $item)
                                    {{-- §2-3 «کلیک روی هر اعلان کاربر را به پروندهٔ
                                         مرتبط منتقل کند». These were plain text, so the
                                         one thing the کارتابل could not do was take you
                                         to the work it was telling you about. --}}
                                    <li class="v-task">
                                        <a class="v-task__link" href="{{ route('work-items.show', $item) }}">
                                            <span class="v-task__dot" aria-hidden="true"></span>
                                            <div class="v-task__body">
                                                <span class="v-task__title">{{ $item->title }}</span>
                                                @if ($item->project)
                                                    <span class="v-task__meta">
                                                        {{ $item->project->customer?->display_name ?? '—' }}
                                                    </span>
                                                @endif
                                                {{--
                                                    §5-2 requires the amount (or the
                                                    financial note) on the
                                                    notification itself. Before this
                                                    the row carried a customer, a
                                                    project and a date and nothing
                                                    financial at all — the manager had
                                                    to open the project to find out
                                                    what the invoice was supposed to
                                                    be worth.
                                                --}}
                                                @if ($item->financialSummary())
                                                    <span class="v-task__meta v-task__meta--money">
                                                        {{ $item->financialSummary() }}
                                                    </span>
                                                @endif
                                            </div>
                                            <span class="v-task__date">
                                                {{ $item->due_date
                                                    ? \App\Support\JalaliDate::fromCarbon(\Carbon\CarbonImmutable::parse($item->due_date))->formatPersian()
                                                    : '—' }}
                                            </span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                @endif
            </div>
        </section>
            </div>
            <div class="v-dash-grid__col">

        {{-- §2 contract expiry warnings — the real warning list. --}}
        @if ($counts['active_contracts'] !== null)
            <section class="v-card">
                <header class="v-card__head">
                    <h2 class="v-card__title">قراردادهای نزدیک به انقضا</h2>
                    <a class="v-card__link" href="{{ route('contracts.index') }}">
                        همه قراردادها <x-icon name="chevron" :size="14" />
                    </a>
                </header>

                <div class="v-card__body v-card__body--flush">
                    @if ($expiring->isEmpty())
                        <x-empty-state
                            title="قراردادی در آستانه انقضا نیست"
                            description="قراردادهایی که تا {{ $persian($warningDays) }} روز آینده به پایان می‌رسند اینجا هشدار داده می‌شوند."
                            icon="check"
                        />
                    @else
                        <ul class="v-list">
                            @foreach ($expiring as $contract)
                                <li class="v-list__item">
                                    <a class="v-list__main" href="{{ route('contracts.show', $contract) }}">
                                        <span class="v-list__title">{{ $contract->title }}</span>
                                        <span class="v-list__meta">{{ $contract->customer?->display_name ?? '—' }}</span>
                                    </a>
                                    <span class="v-list__aside v-list__aside--warn">
                                        {{ $persian($contract->days_to_expiry) }} روز
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        @endif

        {{-- §8 — open notes with their deadlines. Scheduled invoices and reports
             have the کارتابل above; a free note the manager typed has a due date
             and a priority too, and before this it appeared nowhere on the
             landing page. --}}
        @if (auth()->user()->hasPermission('notes.view'))
            <section class="v-card">
                <header class="v-card__head">
                    <h2 class="v-card__title">یادداشت‌های باز</h2>
                    <a class="v-btn v-btn--ghost v-btn--sm" href="{{ route('notes.index') }}">همهٔ یادداشت‌ها</a>
                </header>
                <div class="v-card__body">
                    @if ($openNotes->isEmpty())
                        <x-empty-state
                            title="یادداشت بازی نیست"
                            description="یادداشت تازه را از صفحهٔ یادداشت‌ها ثبت کنید."
                            icon="document"
                        />
                    @else
                        <ul class="v-list">
                            @foreach ($openNotes as $note)
                                <li>
                                    <a href="{{ route('notes.edit', $note) }}">{{ $note->title }}</a>
                                    @if ($note->due_date)
                                        <span class="v-badge {{ $note->due_date->lt(now()->startOfDay()) ? 'v-badge--danger' : 'v-badge--neutral' }}">
                                            <x-fa-date :value="$note->due_date" />
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            @endif

            {{-- §12 — the reminders that are live today.

                 The controller has built $activeReminders since the reminder engine
                 was added, and this view never rendered it. So the Reminder service
                 computed exactly the right date, the command wrote the right row, the
                 probe passed — and the manager could not see any of it. A reminder
                 nobody is shown is not a reminder; it is a database row.

                 Ordered by due date, overdue first, and the overdue ones carry the
                 danger badge. §12 says an overdue item must stay visible rather than
                 disappear, so nothing here filters on `isOverdue()`. --}}
            @if (isset($activeReminders) && $activeReminders->isNotEmpty())
                <section class="v-card">
                    <header class="v-card__head">
                        <h2 class="v-card__title">یادآوری‌های فعال</h2>
                        @if ($reminderCounts['overdue'] > 0)
                            <span class="v-badge v-badge--danger">
                                {{ $reminderCounts['overdue'] }} مورد گذشته از موعد
                            </span>
                        @endif
                    </header>
                    <div class="v-card__body">
                        <ul class="v-list">
                            @foreach ($activeReminders as $reminder)
                                <li>
                                    <a href="{{ route('work-items.show', $reminder->workItem) }}">
                                        {{ $reminder->workItem->title }}
                                    </a>
                                    <span class="v-badge {{ $reminder->isOverdue() ? 'v-badge--danger' : 'v-badge--neutral' }}">
                                        <x-fa-date :value="$reminder->due_date" />
                                    </span>
                                    @if ($reminder->due_date && $reminder->workItem->due_date && $reminder->due_date->ne($reminder->workItem->due_date))
                                        {{-- A reminder whose date no longer matches its work item is
                                             the bulk-update case: Eloquent mass updates fire no model
                                             events, so the date moved and the reminder did not. Saying
                                             so is better than showing a date that is quietly wrong. --}}
                                        <span class="v-badge v-badge--warning" title="تاریخ یادآوری با تاریخ وظیفه هم‌خوان نیست">
                                            تاریخ وظیفه: <x-fa-date :value="$reminder->workItem->due_date" />
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif
            </div>
        </div>
    </div>
@endsection

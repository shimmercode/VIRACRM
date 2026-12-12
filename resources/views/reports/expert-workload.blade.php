@extends('layouts.app')

@section('title', 'گزارش بار کاری کارشناسان')

@section('content')
    <x-breadcrumb :items="[
        ['label' => 'داشبورد', 'url' => route('dashboard')],
        ['label' => 'گزارش بار کاری کارشناسان'],
    ]" />

    <header class="v-pagehead">
        <div class="v-pagehead__text">
            <h1 class="v-pagehead__title">بار کاری کارشناسان</h1>
            <p class="v-pagehead__desc">
                تعداد پروژه‌های هر کارشناس و اقلام لازم برای محاسبهٔ حقوق.
                معیار شمارش: انتساب فعال روی پروژه‌ای با وضعیت
                <strong>{{ $filters['status'] === 'active' ? 'در حال اجرا' : $filters['status'] }}</strong>.
                پروژه‌ای که چند کارشناس دارد، برای هر کدام یک بار شمرده می‌شود؛
                بنابراین جمع ستون زیر از تعداد کل پروژه‌ها بیشتر است.
            </p>
        </div>
    </header>

    <form class="v-filterbar" method="GET" action="{{ route('reports.expert-workload') }}">
        <div class="v-filterbar__search">
            <x-icon name="search" :size="18" class="v-filterbar__icon" />
            <input type="search" name="q" value="{{ $filters['q'] }}"
                   placeholder="نام کارشناس یا کد پرسنلی…" aria-label="جست‌وجوی کارشناس">
        </div>

        {{-- Each control is wrapped in a group. As bare children of the flex
             bar, a label and its select each claimed a full row: the select
             measured 1087px inside a 1121px bar and the filter area became
             nine stacked rows instead of one line. Every other list page
             already used .v-filterbar__group; this one did not. --}}
        <div class="v-filterbar__group">
            <label class="v-filterbar__label" for="f-status">وضعیت پروژه</label>
            <select id="f-status" name="status" class="v-select v-select--sm">
                @foreach ($statusOptions as $option)
                    {{-- The value stays the stored English token; only the label is
                         Persian. These rendered raw — «active», «draft», «completed» —
                         in a Persian filter bar, which is the same defect as the file
                         picker speaking English. Project::STATUSES already holds the
                         translations; the controller was passing keys only. --}}
                    <option value="{{ $option }}" @selected($filters['status'] === $option)>
                        {{ \App\Models\Project::STATUSES[$option] ?? $option }}
                    </option>
                @endforeach
            </select>
        </div>

        <div class="v-filterbar__group">
            <label class="v-filterbar__label" for="f-estatus">وضعیت همکاری</label>
            <select id="f-estatus" name="employee_status" class="v-select v-select--sm">
                @foreach ($employeeStatuses as $option)
                    <option value="{{ $option }}" @selected($filters['employee_status'] === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>

        <div class="v-filterbar__group">
            <label class="v-filterbar__label" for="f-sort">مرتب‌سازی</label>
            <select id="f-sort" name="sort" class="v-select v-select--sm">
                <option value="projects" @selected($filters['sort'] === 'projects')>بیشترین پروژه</option>
                <option value="name" @selected($filters['sort'] === 'name')>نام کارشناس</option>
                <option value="all" @selected($filters['sort'] === 'all')>همهٔ انتساب‌ها</option>
            </select>
        </div>

        <input type="hidden" name="dir" value="{{ $filters['dir'] }}">

        <button type="submit" class="v-btn v-btn--sm">اعمال فیلتر</button>
    </form>

    {{-- Two figures, so the counting basis is checkable on the page itself:
         the sum of the column below is deliberately larger than the project
         total whenever a project has more than one expert. --}}
    <div class="v-stats">
        <div class="v-stat">
            <span class="v-stat__label">کارشناسان</span>
            <span class="v-stat__value">{{ $pd($totals['experts']) }}</span>
        </div>
        <div class="v-stat">
            <span class="v-stat__label">پروژه‌های یکتا</span>
            <span class="v-stat__value">{{ $pd($totals['projects']) }}</span>
            <span class="v-stat__hint">بدون شمارش چندکارشناس</span>
        </div>
    </div>

    @if ($rows->isEmpty())
        <x-empty-state
            title="انتسابی با این فیلترها یافت نشد"
            description="هیچ کارشناسی با وضعیت همکاری انتخاب‌شده روی پروژه‌ای با این وضعیت کار نمی‌کند. برای دیدن سوابق، وضعیت همکاری یا وضعیت پروژه را تغییر دهید." />
    @else
        {{--
            The chart comes first and the table stays.

            Workload comparison is a shape question — "who is carrying the most?"
            — and that reading is a glance in a chart and a scan in a table. The
            table is not redundant: it carries the exact figures, the position
            and the money column, and it is the accessible representation, since
            a bar made of CSS has no text of its own beyond the value beside it.

            Only the project count is charted, not the money. Two bars of
            different units in one chart would be a scale that means nothing.
        --}}
        <x-bar-chart
            :rows="$rows->map(fn ($r) => [
                'label' => $r->employee_name,
                'value' => (int) $r->active_projects,
                'total' => (int) $r->total_assignments,
            ])"
            label-key="label"
            value-key="value"
            :title="'پروژه‌های ' . (\App\Models\Project::STATUSES[$filters['status']] ?? $filters['status']) . ' به تفکیک کارشناس'" />

        <div class="v-tablewrap">
            <table class="v-table">
                <thead>
                    <tr>
                        <th>کارشناس</th>
                        <th>سمت</th>
                        <th class="v-table__num">پروژه‌های {{ \App\Models\Project::STATUSES[$filters['status']] ?? $filters['status'] }}</th>
                        <th class="v-table__num">همهٔ انتساب‌ها</th>
                        @if ($canSeeAmounts)
                            <th class="v-table__num">مبلغ مؤثر (ریال)</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>
                                <span class="v-table__primary">{{ $row->employee_name }}</span>
                                <span class="v-table__sub" dir="ltr">{{ $row->employee_code }}</span>
                            </td>
                            <td>{{ $row->employee_position ?? '—' }}</td>
                            <td class="v-table__num">{{ $pd($row->active_projects) }}</td>
                            <td class="v-table__num">{{ $pd($row->total_assignments) }}</td>
                            @if ($canSeeAmounts)
                                {{-- Money is gated on projects.view_financials, not on
                                     reports.view: workload is operational, pay is not. --}}
                                <td class="v-table__num v-money" dir="ltr">{{ $pd((int) $row->earned_amount) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$rows" />
    @endif
@endsection

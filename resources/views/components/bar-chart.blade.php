@props([
    'rows' => [],
    'labelKey' => 'label',
    'valueKey' => 'value',
    'secondaryKey' => null,
    'secondaryLabel' => null,
    'title' => null,
    'valueSuffix' => '',
])

{{--
    A horizontal bar chart with no charting library and no SVG.

    Bars are block elements with a percentage width, laid out by CSS. That is
    enough for this job and it buys four things a canvas or SVG chart does not:

      - It renders in the first HTML response and works with JavaScript off.
      - Direction is CSS direction, so in this RTL page bars grow from the right
        without a single mirrored transform.
      - Every value is real text in the DOM, so it can be selected, printed and
        read by a screen reader. The visual bar is marked aria-hidden and the
        value beside it is not, because a length is not a number to a reader
        that cannot see length.
      - No dependency to audit, upgrade or fail to load.

    `--vira-bar-pct` is set per row from PHP, so there is no client-side layout
    pass and nothing shifts after paint.
--}}

@php
    use App\Support\Money;
    $rows = collect($rows)->values();
    $val = fn ($r, $k) => (float) (is_array($r) ? ($r[$k] ?? 0) : ($r->{$k} ?? 0));
    $peak = max(1, (float) $rows->map(fn ($r) => $val($r, $valueKey))->max());
@endphp

@if ($rows->isNotEmpty())
    <div class="v-barchart">
        @if ($title)
            <p class="v-barchart__title">{{ $title }}</p>
        @endif

        <ol class="v-barchart__list">
            @foreach ($rows as $i => $row)
                @php
                    $label = is_array($row) ? ($row[$labelKey] ?? '') : ($row->{$labelKey} ?? '');
                    $value = $val($row, $valueKey);
                    $pct = max(1.5, $value / $peak * 100);
                    $secondVal = $secondaryKey ? $val($row, $secondaryKey) : null;
                    $secondPct = $secondaryKey ? max(1.5, $secondVal / $peak * 100) : null;
                @endphp
                <li class="v-barchart__row" style="--vira-bar-delay: {{ $i * 45 }}ms">
                    <span class="v-barchart__name">{{ $label }}</span>

                    <span class="v-barchart__track" aria-hidden="true">
                        <span class="v-barchart__fill" style="--vira-bar-pct: {{ round($pct, 2) }}%"></span>
                        @if ($secondPct !== null)
                            <span class="v-barchart__fill v-barchart__fill--secondary"
                                  style="--vira-bar-pct: {{ round($secondPct, 2) }}%"></span>
                        @endif
                    </span>

                    <span class="v-barchart__value">
                        {{ Money::toPersianDigits((string) (int) $value) }}{{ $valueSuffix }}
                    </span>
                </li>
            @endforeach
        </ol>

        @if ($secondaryKey && $secondaryLabel)
            <p class="v-barchart__legend">
                <span class="v-barchart__swatch" aria-hidden="true"></span>
                {{ $secondaryLabel }}
            </p>
        @endif
    </div>
@endif

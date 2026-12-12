@props(['items' => []])

{{--
    SHARED BREADCRUMB — REQ-11.05, "ناوبری واضح".

    WHY A COMPONENT AND NOT 53 COPIES OF THE SAME MARKUP
    ----------------------------------------------------
    Before this existed, the pages that had a breadcrumb each wrote it out by
    hand, with the same five lines and the same chevron icon. That is why 53
    pages had none: adding one meant remembering the exact markup, and nobody
    did. A component makes the correct thing the easy thing.

    The trail is passed as an array of [label, url]. The LAST item is rendered as
    plain text with aria-current="page" — it is where you are, not somewhere to
    go. A link to the current page is a dead link that looks alive.

    @usage
        <x-breadcrumb :items="[
            ['label' => 'داشبورد', 'url' => route('dashboard')],
            ['label' => 'حسابداری'],
        ]" />

    The last item having no `url` is how "you are here" is expressed. An earlier
    version took the last item regardless and would have made it a link when a
    caller supplied one; requiring the caller to omit `url` is explicit.
--}}

@if (count($items) > 0)
    <nav class="v-breadcrumb" aria-label="مسیر">
        @foreach ($items as $i => $item)
            @if ($i > 0)
                <x-icon name="chevron" :size="12" />
            @endif

            @if (! empty($item['url']) && $i < count($items) - 1)
                <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
            @else
                <span @if ($i === count($items) - 1) aria-current="page" @endif>{{ $item['label'] }}</span>
            @endif
        @endforeach
    </nav>
@endif

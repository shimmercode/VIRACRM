@props([
    'id',
    'name' => 'file',
    'accept' => null,
    'required' => false,
    'buttonLabel' => 'انتخاب فایل',
    'describedby' => null,
])

{{--
    A file input that speaks the page's language.

    The browser draws its own file control with its own wording — "Choose File"
    and "No file chosen" — inside an otherwise Persian, RTL page. That text
    cannot be set from CSS: Chromium does not support a pseudo-element on
    ::file-selector-button, verified with computedStyle(input,
    '::file-selector-button', '::after').content returning "normal".

    So the real input is visually hidden but left focusable and operable, and a
    <label for> stands in as the visible control. Clicking it opens the native
    picker; the input keeps the label as its accessible name; keyboard focus
    still reaches the input, and the button shows that focus via a sibling
    selector. app.js fills [data-file-name] with the chosen filename.

    Without JavaScript the input still submits — it simply reverts to the
    browser's own rendering, which is the correct fallback rather than a broken
    control.
--}}
<div {{ $attributes->class(['v-filefield']) }}>
    <input id="{{ $id }}" name="{{ $name }}" type="file"
           @if ($accept) accept="{{ $accept }}" @endif
           @if ($required) required @endif
           aria-label="{{ $buttonLabel }}"
           @if ($describedby) aria-describedby="{{ $describedby }}" @endif
           @error($name) aria-invalid="true" @enderror>
    <label class="v-filefield__button" for="{{ $id }}">
        <x-icon name="plus" :size="14" />
        {{ $buttonLabel }}
    </label>
    <span class="v-filefield__name" data-file-name aria-live="polite"></span>
</div>

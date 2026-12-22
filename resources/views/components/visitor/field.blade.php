@props([
    'label' => null,
    'for' => null,
    'hint' => null,
    'error' => null,
    'required' => false,
])

{{--
    A labelled field for the public form.

    THE LABEL IS ALWAYS VISIBLE and never a placeholder. A placeholder
    disappears the moment someone types, so a visitor who looks away mid-form -
    which, at an exhibition stand, is most of them - comes back to an input
    with no idea what it wanted.

    "Required" is spelled out for a screen reader rather than left as a bare
    asterisk, which is announced as "star" or skipped entirely.
--}}
<div {{ $attributes->merge(['class' => 'space-y-1.5']) }}>
    @if ($label)
        <label @if ($for) for="{{ $for }}" @endif class="block text-sm font-medium text-ink">
            {{ $label }}
            @if ($required)
                <span class="text-danger" aria-hidden="true">*</span>
                <span class="sr-only">(required)</span>
            @endif
        </label>
    @endif

    {{ $slot }}

    @if ($hint && ! $error)
        <p class="text-xs text-ink-3">{{ $hint }}</p>
    @endif

    @if ($error)
        <p class="text-sm font-medium text-danger">{{ $error }}</p>
    @endif
</div>

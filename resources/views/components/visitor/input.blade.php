@props(['type' => 'text'])

{{--
    A text control for the public form.

    SIXTEEN PIXELS, DELIBERATELY. The CRM's x-ui.input is 14px, which is right
    at a desk and wrong here: iOS zooms the viewport whenever a focused control
    is under 16px, so on a phone the CRM control would jump the page sideways
    on the first tap of every one of these fields and leave the visitor
    pinch-zooming back out. That single number is the whole reason this is a
    separate component rather than a reuse.
--}}
<input type="{{ $type }}"
       {{ $attributes->merge(['class' => 'block w-full rounded-lg border-0 bg-raised px-3.5 py-2.5 text-base text-ink ring-1 ring-inset ring-line-strong transition placeholder:text-ink-3 focus:ring-2 focus:ring-inset focus:ring-ink']) }}>

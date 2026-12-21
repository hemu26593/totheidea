{{--
    The instrument has not been published on this deployment.

    A printed QR code cannot be recalled, so this is a page and not an
    exception: somebody scanning a banner is told the form is not ready rather
    than shown a stack trace. It names no fix, because the person reading it is
    not the person who can apply one.
--}}
<x-layouts.visitor :title="$title">
    <div class="rounded-lg bg-surface p-6 text-center ring-1 ring-line">
        <h1 class="text-base font-semibold tracking-tight text-ink">This assessment is not available right now</h1>

        <p class="mt-2 text-sm text-ink-2">
            Please try again shortly, or contact {{ config('app.name') }} and we will send you the
            assessment directly.
        </p>
    </div>
</x-layouts.visitor>

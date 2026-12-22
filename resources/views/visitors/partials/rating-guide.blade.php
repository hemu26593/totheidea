{{--
    What the six numbers mean, reachable from wherever the visitor is.

    A <details>, NOT A MODAL AND NOT JAVASCRIPT. It opens and closes natively,
    it is in the tab order, screen readers announce its state, and it still
    works on the page served with scripting switched off. On a phone the
    visitor is thirty questions deep and must not have to scroll back to the
    top to remember whether 2 is better than 1.

    It is CLOSED by default so it costs nothing to the visitor who has already
    learnt the scale, which after five questions is most of them.
--}}
<details class="group rounded-lg bg-gold-wash ring-1 ring-inset ring-gold-line">
    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 rounded-lg px-3.5 py-2.5 text-sm font-medium text-ink">
        <span>Rating guide — what 0 to 5 mean</span>
        <svg class="h-4 w-4 shrink-0 text-ink-3 transition group-open:rotate-180" viewBox="0 0 20 20"
             fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
            <path d="M5 8l5 5 5-5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </summary>

    <dl class="grid gap-x-5 gap-y-1.5 px-3.5 pb-3.5 pt-1 text-sm sm:grid-cols-2">
        @foreach ($scale as $value => $label)
            <div class="flex gap-2.5">
                <dt class="w-4 shrink-0 font-semibold tabular-nums text-ink">{{ $value }}</dt>
                <dd class="text-ink-2">{{ $label }}</dd>
            </div>
        @endforeach
    </dl>

    <p class="px-3.5 pb-3.5 text-xs text-ink-3">
        0 is a real answer — it means the system does not exist in your business yet.
    </p>
</details>

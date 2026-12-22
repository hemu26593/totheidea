{{--
    The end of the road for a visitor (ADR-020).

    ONE SENTENCE, AND NOTHING ELSE. No score, no band, no department
    breakdown, no copy of their answers, no "we already have you on file", and
    no link anywhere into the application.

    That is not minimalism for its own sake. What the assessment says about a
    business is reviewed by a person before anybody is told anything - that
    sequence is what the whole module is for - so a page that showed a figure
    here would be the one place the review could be bypassed.

    Reloading this page re-posts the form, which carries the same submission
    token, which has already been recorded. So a reload shows this same page
    and writes nothing.
--}}
<x-layouts.visitor title="Assessment submitted">
    <div class="mx-auto max-w-md py-10 text-center sm:py-16">
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-success-wash ring-1 ring-success-line">
            <svg class="h-7 w-7 text-success" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                 stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M4.5 12.5l5 5 10-10" />
            </svg>
        </div>

        {{-- THE SENTENCE IS THE PAGE. It is asserted verbatim by a test, and
             nothing may be added beside it that hints at a result: no score,
             no band, no percentage, no download, and no sign that the
             application recognised this company. --}}
        <h1 class="mt-5 text-xl font-semibold leading-snug tracking-tight text-ink">
            {{ $confirmation }}
        </h1>

        <p class="mt-3 text-[15px] leading-relaxed text-ink-2">
            Your answers have been recorded. A member of the team will review them.
        </p>

        {{-- No link onward. There is nothing a visitor may open from here, and
             a button that went anywhere would be a doorway into an
             application they have no account on. --}}
        <p class="mt-8 border-t border-line pt-5 text-xs text-ink-3">
            You can close this page.
        </p>
    </div>
</x-layouts.visitor>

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
    <div class="rounded-lg bg-surface p-6 text-center ring-1 ring-line">
        <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-success-wash text-success ring-1 ring-success-line">
            <span aria-hidden="true" class="text-lg leading-none">&check;</span>
        </div>

        <h1 class="mt-3 text-base font-semibold tracking-tight text-ink">{{ $confirmation }}</h1>
    </div>
</x-layouts.visitor>

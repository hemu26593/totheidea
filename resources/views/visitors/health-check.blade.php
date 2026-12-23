@php
    use App\Domain\Visitors\ManufacturingHealthCheck;

    $departmentCount = count($steps);
    $questionCount = $questions->count();

    // The decorative wheel: seven equal arcs on one circle, drawn with a dash
    // pattern rather than seven computed arc paths.
    $wheelRadius = 26;
    $wheelCircumference = 2 * M_PI * $wheelRadius;
    $wheelSegment = $wheelCircumference / max($departmentCount, 1);
    $wheelGap = 5;
@endphp

{{--
    The public Manufacturing Business Health Check 360° (ADR-020).

    PLAIN HTML, STILL. No Livewire, no fetch, no client-side framework. A
    visitor is on an unknown phone on an exhibition hall's WiFi; one POST that
    either lands or does not is far more survivable there than a stream of
    component updates. A Livewire component is also a set of callable
    endpoints, and exposing one to anonymous callers means every public method
    on it is a public endpoint forever. A form that posts once has one.

    THE STEPS ARE PROGRESSIVE ENHANCEMENT, NOT ARCHITECTURE. Every step is in
    this one <form>, rendered at once and all visible; the stepper hides all
    but the current one after it boots. So the page served to a visitor with
    scripting switched off is the long form it has always been - working, not
    degraded - and Back and Continue never touch the network. There is still
    exactly ONE POST, carrying the whole form, at the end.

    NOTHING INTERNAL IS RENDERED: no ids a visitor could act on, no staff, no
    score, no band, no other lead, and no hint that this company has been here
    before. A visitor is told their assessment arrived, and that is all.
--}}
<x-layouts.visitor :title="$title">
    {{-- ---------------------------------------------------------------
         The opening. Named once - the masthead deliberately does not
         repeat it - with the shape of the task stated in one line so a
         visitor can decide whether they have ten minutes before they
         start rather than after question twelve.
    ---------------------------------------------------------------- --}}
    {{-- THE HERO SHRINKS ONCE THE VISITOR STARTS. The explanation and the
         minute count are what someone needs to decide whether to begin; on
         department five they are five hundred pixels of a phone screen
         repeating something already acted on. The stepper folds the intro,
         the meta line and the wheel away past the first step and leaves the
         title as one quiet line, so the question is near the top of every
         screen. With no scripting none of it folds, which is correct: that
         page is one long form with one beginning. --}}
    <header class="mb-5 flex items-start gap-4" data-hc-hero>
        <div class="min-w-0 flex-1">
            {{-- THE PUBLIC NAME, WHICH IS NOT THE INSTRUMENT'S NAME.
                 ManufacturingHealthCheck::TITLE is what the instrument is
                 called in the data and in every report drafted from it, and a
                 report already approved carries that title inside its
                 immutable figures snapshot. This heading is what a visitor at
                 an exhibition stand reads. Changing one must not change the
                 other, so the public name is its own constant.

                 Both lines wrap: no truncate, no nowrap, no fixed height. On a
                 narrow phone the heading runs to three lines and the tagline to
                 two, and that is the intended result rather than a layout to be
                 defended against. --}}
            <h1 class="text-xl font-semibold leading-tight tracking-tight text-ink sm:text-2xl"
                data-hc-hero-title>
                {{ ManufacturingHealthCheck::PUBLIC_NAME }}
            </h1>

            <div data-hc-hero-detail>
            {{-- The tagline states the instrument's own shape. The numbers in
                 it are not interpolated, because the client wrote this line and
                 its rhythm is the point - but they are not unguarded either:
                 PublicHealthCheckLayoutTest asserts each one against the
                 published instrument, so a questionnaire that ever changed
                 shape would fail the suite rather than quietly leave a wrong
                 number on the page that sells it. --}}
            <p class="mt-2 text-[15px] font-medium leading-snug text-ink-2">
                {{ ManufacturingHealthCheck::PUBLIC_TAGLINE }}
            </p>

            <p class="mt-3 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs font-medium text-ink-3">
                <span>About 10 minutes</span>
            </p>
            </div>
        </div>

        {{-- DECORATIVE, AND UNFILLABLE. Seven arcs of identical length and
             weight, one per department, drawn the same whatever the visitor
             answers. There is no partial state it can be in, so it can never
             be mistaken for a result the visitor has already been given -
             which on a page that shows no score is the thing it must never
             imply. aria-hidden: it says nothing the heading has not. --}}
        <svg class="hc-wheel" viewBox="0 0 64 64" aria-hidden="true" focusable="false" data-hc-hero-detail>
            @foreach ($steps as $step)
                <circle cx="32" cy="32" r="{{ $wheelRadius }}"
                        fill="none"
                        stroke="{{ $step['accent'] }}"
                        stroke-width="5"
                        stroke-linecap="round"
                        stroke-dasharray="{{ round($wheelSegment - $wheelGap, 2) }} {{ round($wheelCircumference, 2) }}"
                        stroke-dashoffset="{{ round(-$wheelSegment * $loop->index, 2) }}"
                        transform="rotate(-90 32 32)"
                        opacity="0.9" />
            @endforeach
        </svg>
    </header>

    {{-- The summary of a refusal. The stepper also reopens the step the
         refusal is about and moves focus to the first question at fault, but
         this stays for the visitor with no scripting, who has one long page
         and needs to be told what to look for. --}}
    @if ($errors->any())
        <div class="mb-5 rounded-lg bg-danger-wash px-4 py-3.5 text-sm ring-1 ring-inset ring-danger-line"
             role="alert" tabindex="-1" data-hc-summary>
            <p class="font-semibold text-danger">Please check these before submitting</p>
            <ul class="mt-1.5 list-disc space-y-1 pl-5 text-ink-2">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST"
          action="{{ route('visitors.health-check.submit') }}"
          data-hc-form
          data-hc-initial-step="{{ $initialStep }}"
          data-hc-total-questions="{{ $questionCount }}"
          novalidate>
        @csrf

        {{-- The sitting. Server-issued, carried back so a double-tap or a
             retried POST is recognised as this submission rather than a second
             one. It authorises nothing. --}}
        <input type="hidden" name="submission_token" value="{{ $submissionToken }}">

        {{-- =========================================================
             Step 0 — the details
        ========================================================== --}}
        <section class="hc-step hc-dept" data-hc-step="0" aria-label="About your business">
            <div class="overflow-hidden rounded-xl bg-surface shadow-sm ring-1 ring-line">
                <div class="border-b border-line px-4 py-4 sm:px-5">
                    <h2 class="text-base font-semibold text-ink">About your business</h2>
                    {{-- ACCURATE ABOUT WHAT HAPPENS NEXT. This page promises
                         no report, no email and no score, because none is
                         sent: the assessment is reviewed internally and a
                         person decides what to do with it. --}}
                    <p class="mt-1 text-sm text-ink-2">
                        Your details help the {{ config('app.name') }} team identify and review your
                        assessment.
                    </p>
                </div>

                <div class="grid gap-4 px-4 py-5 sm:grid-cols-2 sm:px-5">
                    <x-visitor.field label="Your name" for="visitor_name" :required="true"
                                     :error="$errors->first('visitor_name')">
                        <x-visitor.input id="visitor_name" name="visitor_name" value="{{ old('visitor_name') }}"
                                         autocomplete="name" autocapitalize="words" maxlength="150" required />
                    </x-visitor.field>

                    <x-visitor.field label="Company name" for="company_name" :required="true"
                                     :error="$errors->first('company_name')">
                        <x-visitor.input id="company_name" name="company_name" value="{{ old('company_name') }}"
                                         autocomplete="organization" autocapitalize="words" maxlength="150" required />
                    </x-visitor.field>

                    {{-- inputmode and type together: type gives the right
                         keyboard and the right autofill, inputmode makes sure
                         a phone that ignores one honours the other. --}}
                    <x-visitor.field label="Mobile / WhatsApp" for="mobile" :required="true"
                                     :error="$errors->first('mobile')">
                        <x-visitor.input id="mobile" name="mobile" type="tel" value="{{ old('mobile') }}"
                                         autocomplete="tel" inputmode="tel" maxlength="30" required />
                    </x-visitor.field>

                    <x-visitor.field label="Email" for="email" :required="true"
                                     :error="$errors->first('email')">
                        <x-visitor.input id="email" name="email" type="email" value="{{ old('email') }}"
                                         autocomplete="email" inputmode="email" autocapitalize="off"
                                         spellcheck="false" maxlength="255" required />
                    </x-visitor.field>
                </div>

                {{-- THE OPTIONAL FIELDS ARE FOLDED AWAY. Five more inputs
                     above the first question is what makes a form look long
                     before it has asked anything. A <details> keeps them one
                     tap away, with no scripting and no loss to a screen
                     reader, and is forced open by the stepper if any of them
                     comes back with an error. --}}
                <details class="border-t border-line" data-hc-optional
                         @if ($errors->hasAny(['city', 'industry', 'annual_turnover_range', 'employee_count', 'years_in_operation'])) open @endif>
                    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3.5 text-sm font-medium text-ink sm:px-5">
                        <span>Additional business details <span class="font-normal text-ink-3">(optional)</span></span>
                        <svg class="h-4 w-4 shrink-0 text-ink-3" viewBox="0 0 20 20" fill="none"
                             stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                            <path d="M5 8l5 5 5-5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </summary>

                    <div class="grid gap-4 border-t border-line px-4 py-5 sm:grid-cols-2 sm:px-5">
                        <x-visitor.field label="City" for="city" :error="$errors->first('city')">
                            <x-visitor.input id="city" name="city" value="{{ old('city') }}"
                                             autocomplete="address-level2" maxlength="100" />
                        </x-visitor.field>

                        <x-visitor.field label="Industry" for="industry" :error="$errors->first('industry')">
                            <x-visitor.input id="industry" name="industry" value="{{ old('industry') }}"
                                             maxlength="120" placeholder="e.g. CNC machined components" />
                        </x-visitor.field>

                        <x-visitor.field label="Annual turnover range" for="annual_turnover_range"
                                         :error="$errors->first('annual_turnover_range')">
                            <x-visitor.input id="annual_turnover_range" name="annual_turnover_range"
                                             value="{{ old('annual_turnover_range') }}" maxlength="60"
                                             placeholder="e.g. 5–10 crore" />
                        </x-visitor.field>

                        <div class="grid grid-cols-2 gap-4">
                            <x-visitor.field label="Employees" for="employee_count"
                                             :error="$errors->first('employee_count')">
                                <x-visitor.input id="employee_count" name="employee_count" type="number"
                                                 min="0" step="1" inputmode="numeric"
                                                 value="{{ old('employee_count') }}" />
                            </x-visitor.field>

                            <x-visitor.field label="Years in operation" for="years_in_operation"
                                             :error="$errors->first('years_in_operation')">
                                <x-visitor.input id="years_in_operation" name="years_in_operation" type="number"
                                                 min="0" step="1" inputmode="numeric"
                                                 value="{{ old('years_in_operation') }}" />
                            </x-visitor.field>
                        </div>
                    </div>
                </details>
            </div>

            <p class="mt-3 px-1 text-xs leading-relaxed text-ink-3">{{ ManufacturingHealthCheck::CAVEAT }}</p>
        </section>

        {{-- =========================================================
             Steps 1..n — one department at a time
        ========================================================== --}}
        @foreach ($steps as $step)
            <section class="hc-step hc-dept"
                     style="--dept: {{ $step['accent'] }}"
                     data-hc-step="{{ $step['index'] }}"
                     aria-label="{{ $step['department'] }}">

                {{-- The step's own header. Colour is never alone here: the
                     department is named, numbered, and given a line icon with
                     a silhouette of its own, so none of it depends on telling
                     emerald from teal. --}}
                <div class="mb-3 flex items-start gap-3 px-1">
                    <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg"
                          style="background-color: color-mix(in srgb, var(--dept) 12%, transparent)"
                          aria-hidden="true">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="var(--dept)"
                             stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                            <path d="{{ $step['icon'] }}" />
                        </svg>
                    </span>

                    <div class="min-w-0 flex-1">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.12em]"
                           style="color: var(--dept)">
                            Department {{ $step['index'] }} of {{ $departmentCount }}
                        </p>
                        <h2 class="mt-0.5 text-lg font-semibold leading-tight tracking-tight text-ink">
                            {{ $step['department'] }}
                        </h2>
                    </div>

                    <div class="hc-dots mt-1.5 shrink-0" aria-hidden="true">
                        @foreach ($steps as $dot)
                            <span class="hc-dots__dot"
                                  data-state="{{ $dot['index'] === $step['index'] ? 'current' : ($dot['index'] < $step['index'] ? 'done' : 'todo') }}"></span>
                        @endforeach
                    </div>
                </div>

                <div class="mb-3">
                    @include('visitors.partials.rating-guide')
                </div>

                <div class="overflow-hidden rounded-xl bg-surface shadow-sm ring-1 ring-line">
                    @foreach ($step['questions'] as $question)
                        @include('visitors.partials.question')
                    @endforeach
                </div>
            </section>
        @endforeach

        {{-- =========================================================
             Navigation
        ========================================================== --}}

        {{-- STICKY, AND THE ONLY STICKY THING ON THE PAGE. A sticky header as
             well would leave a focused input sandwiched between two bars when
             the phone keyboard opens, with the error message under one of
             them. One short bar at the bottom keeps Continue a thumb away and
             leaves the question, the answer and any message in view.

             The counter is TRUTHFUL: the stepper counts radios that are
             actually checked, so moving between steps cannot inflate it and
             neither can skipping one. --}}
        <div class="hc-nav mt-6">
            <div class="flex items-center gap-3 py-3">
                <button type="button" data-hc-back
                        class="hidden shrink-0 rounded-lg px-3.5 py-2.5 text-sm font-medium text-ink-2 ring-1 ring-inset ring-line-strong transition hover:bg-elevated hover:text-ink">
                    Back
                </button>

                <p class="min-w-0 flex-1 text-xs text-ink-3" data-hc-count aria-live="polite">
                    <span class="font-medium text-ink-2">{{ $questionCount }}</span> questions in total
                </p>

                {{-- The one control that submits. Everything else on this bar
                     is type="button" and cannot: Back and Continue move
                     between steps in the browser and never touch the network,
                     so a visitor can change their mind at question thirty
                     without re-posting anything. --}}
                <button type="submit" data-hc-submit
                        class="shrink-0 rounded-lg bg-ink px-5 py-2.5 text-sm font-semibold text-canvas shadow-sm transition hover:bg-ink-2 disabled:cursor-not-allowed disabled:opacity-60">
                    Submit assessment
                </button>

                {{-- Shown by the stepper on every step but the last, in place
                     of Submit. Hidden by default so that the page with no
                     scripting - which is one long form with one ending -
                     offers only the control that actually finishes it. --}}
                <button type="button" data-hc-next
                        class="hidden shrink-0 rounded-lg bg-ink px-5 py-2.5 text-sm font-semibold text-canvas shadow-sm transition hover:bg-ink-2">
                    Continue
                </button>
            </div>
        </div>
    </form>
</x-layouts.visitor>

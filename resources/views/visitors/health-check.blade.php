@php
    use App\Domain\Visitors\ManufacturingHealthCheck;

    // Grouped for rendering only. The DEPARTMENT AND STAGE ON EACH QUESTION are
    // the authority - the same ones the scorer groups by - so this page cannot
    // file a question under a heading the scoring does not agree with.
    $byDepartment = $questions->groupBy(fn ($question) => $question->department->value);
@endphp

{{--
    The public Manufacturing Business Health Check 360° (ADR-020).

    PLAIN HTML. No Livewire, no fetch, no client-side state. A visitor is on an
    unknown phone on an exhibition hall's WiFi; one POST that either lands or
    does not is far more survivable there than a stream of component updates,
    and the form works with JavaScript switched off entirely.

    NOTHING IS PRESELECTED. Every rating starts empty, including nought, and
    the only thing that ever marks one is old() after a refusal - what the
    visitor themselves chose. Nought means "Not available", which is a real
    answer about a business, so defaulting to it would put a figure the visitor
    never gave into a report somebody then acts on.

    NOTHING INTERNAL IS RENDERED: no ids a visitor could act on, no staff, no
    score, no band, no other lead, and no hint that this company has been here
    before.
--}}
<x-layouts.visitor :title="$title">
    <div class="mb-5">
        <h1 class="text-lg font-semibold tracking-tight text-ink">{{ $title }}</h1>

        <p class="mt-2 text-sm text-ink-2">
            Thirty-five questions about how your business runs, across seven departments. Rate each
            one from 0 to 5. It takes about ten minutes, and there are no right answers — an honest
            low score is worth more to you than a flattering one.
        </p>

        <p class="mt-3 border-t border-line pt-3 text-xs text-ink-3">{{ ManufacturingHealthCheck::CAVEAT }}</p>
    </div>

    @if ($errors->any())
        <div class="mb-4 rounded-md bg-warning-wash px-4 py-3 text-sm text-warning ring-1 ring-inset ring-warning-line">
            <p class="font-medium">Please check these before submitting:</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-5">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('visitors.health-check.submit') }}" class="space-y-5"
          onsubmit="var b=this.querySelector('[data-submit]');if(b){b.disabled=true;b.textContent='Submitting…';}">
        @csrf

        {{-- The sitting. Server-issued, carried back so that a double-tap or a
             retried POST is recognised as this submission rather than a second
             one. It authorises nothing. --}}
        <input type="hidden" name="submission_token" value="{{ $submissionToken }}">

        <section class="min-w-0 rounded-lg bg-surface p-5 ring-1 ring-line">
            <h2 class="text-sm font-semibold text-ink">About you</h2>
            <p class="mt-1 text-xs text-ink-3">
                We need your name, business, number and email so we can send your results back.
                Everything else is optional.
            </p>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <x-ui.field label="Your name" for="visitor_name" :required="true" :error="$errors->first('visitor_name')">
                    <x-ui.input id="visitor_name" name="visitor_name" value="{{ old('visitor_name') }}"
                                autocomplete="name" required maxlength="150" />
                </x-ui.field>

                <x-ui.field label="Company name" for="company_name" :required="true" :error="$errors->first('company_name')">
                    <x-ui.input id="company_name" name="company_name" value="{{ old('company_name') }}"
                                autocomplete="organization" required maxlength="150" />
                </x-ui.field>

                <x-ui.field label="Mobile / WhatsApp" for="mobile" :required="true" :error="$errors->first('mobile')">
                    <x-ui.input id="mobile" name="mobile" type="tel" value="{{ old('mobile') }}"
                                autocomplete="tel" inputmode="tel" required maxlength="30" />
                </x-ui.field>

                <x-ui.field label="Email" for="email" :required="true" :error="$errors->first('email')">
                    <x-ui.input id="email" name="email" type="email" value="{{ old('email') }}"
                                autocomplete="email" inputmode="email" required maxlength="255" />
                </x-ui.field>

                <x-ui.field label="City" for="city" :error="$errors->first('city')">
                    <x-ui.input id="city" name="city" value="{{ old('city') }}"
                                autocomplete="address-level2" maxlength="100" />
                </x-ui.field>

                <x-ui.field label="Industry" for="industry" :error="$errors->first('industry')">
                    <x-ui.input id="industry" name="industry" value="{{ old('industry') }}"
                                maxlength="120" placeholder="e.g. CNC machined components" />
                </x-ui.field>

                <x-ui.field label="Annual turnover range" for="annual_turnover_range"
                            :error="$errors->first('annual_turnover_range')">
                    <x-ui.input id="annual_turnover_range" name="annual_turnover_range"
                                value="{{ old('annual_turnover_range') }}" maxlength="60"
                                placeholder="e.g. 5–10 crore" />
                </x-ui.field>

                <div class="grid grid-cols-2 gap-4">
                    <x-ui.field label="Employees" for="employee_count" :error="$errors->first('employee_count')">
                        <x-ui.input id="employee_count" name="employee_count" type="number" min="0" step="1"
                                    inputmode="numeric" value="{{ old('employee_count') }}" />
                    </x-ui.field>

                    <x-ui.field label="Years in operation" for="years_in_operation"
                                :error="$errors->first('years_in_operation')">
                        <x-ui.input id="years_in_operation" name="years_in_operation" type="number" min="0" step="1"
                                    inputmode="numeric" value="{{ old('years_in_operation') }}" />
                    </x-ui.field>
                </div>
            </div>
        </section>

        <section class="min-w-0 rounded-lg bg-gold-wash p-4 ring-1 ring-inset ring-gold-line">
            <h2 class="text-xs font-semibold uppercase tracking-wide text-gold">What the ratings mean</h2>

            <dl class="mt-2 grid gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                @foreach ($scale as $value => $label)
                    <div class="flex gap-2">
                        <dt class="w-4 shrink-0 font-semibold text-gold">{{ $value }}</dt>
                        <dd class="text-ink-2">{{ $label }}</dd>
                    </div>
                @endforeach
            </dl>

            <p class="mt-2 text-xs text-ink-3">
                0 is a real answer — it means the system does not exist in your business yet. Please
                answer every question.
            </p>
        </section>

        @foreach ($byDepartment as $department => $departmentQuestions)
            <section class="min-w-0 rounded-lg bg-surface p-5 ring-1 ring-line">
                <h2 class="text-sm font-semibold text-ink">{{ $department }}</h2>

                <div class="mt-4 space-y-5">
                    @foreach ($departmentQuestions as $question)
                        @php
                            $name = 'ratings['.$question->getKey().']';
                            $chosen = old('ratings.'.$question->getKey());
                            $error = $errors->first('ratings.'.$question->getKey());
                        @endphp

                        <fieldset class="min-w-0 border-t border-line pt-4 first:border-0 first:pt-0">
                            <legend class="sr-only">Question {{ $question->position }}</legend>

                            <p class="text-[11px] uppercase tracking-wide text-ink-3">
                                {{ $question->position }} &middot; {{ $question->stage->value }}
                            </p>

                            <p class="mt-1 text-sm text-ink" id="q{{ $question->getKey() }}-text">
                                {{ $question->text }}
                            </p>

                            {{-- Six tappable targets rather than a select, because a
                                 select on a phone opens a wheel and hides the scale.
                                 Each carries the full label for a screen reader; the
                                 numeral is what a sighted visitor taps. --}}
                            <div class="mt-2 grid grid-cols-6 gap-1.5" role="group"
                                 aria-labelledby="q{{ $question->getKey() }}-text">
                                @foreach ($scale as $value => $label)
                                    <label class="relative flex cursor-pointer items-center justify-center rounded-md bg-raised py-2.5 text-sm font-medium text-ink-2 ring-1 ring-inset ring-line transition hover:bg-elevated has-checked:bg-gold has-checked:text-canvas has-checked:ring-gold has-focus-visible:outline has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-gold">
                                        {{-- sr-only rather than a zero-sized,
                                             transparent input: a control with
                                             no size cannot show a focus ring,
                                             so a visitor moving through the
                                             scale with a keyboard would have
                                             no idea where they are. The ring
                                             is drawn on the label instead,
                                             which is the thing they see. --}}
                                        <input type="radio"
                                               class="sr-only"
                                               name="{{ $name }}"
                                               value="{{ $value }}"
                                               aria-label="{{ $value }} — {{ $label }}"
                                               @checked((string) $chosen === (string) $value)>
                                        <span aria-hidden="true">{{ $value }}</span>
                                    </label>
                                @endforeach
                            </div>

                            @if ($error)
                                <p class="mt-1.5 text-xs text-danger">{{ $error }}</p>
                            @endif
                        </fieldset>
                    @endforeach
                </div>
            </section>
        @endforeach

        <div class="flex flex-col gap-2 pb-6 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-xs text-ink-3">
                Submitting sends your answers to {{ config('app.name') }}. You will not see a score
                on this page — your results are reviewed before they are sent to you.
            </p>

            <x-ui.button type="submit" variant="primary" data-submit class="shrink-0">
                Submit assessment
            </x-ui.button>
        </div>
    </form>
</x-layouts.visitor>

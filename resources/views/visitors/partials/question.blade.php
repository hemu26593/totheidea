@php
    $key = $question->getKey();
    $name = 'ratings['.$key.']';
    $chosen = old('ratings.'.$key);
    $error = $errors->first('ratings.'.$key);
    $hasChoice = $chosen !== null && $chosen !== '' && array_key_exists((int) $chosen, $scale);
@endphp

{{--
    One question and its six ratings.

    NOTHING IS PRESELECTED. @checked only ever fires from old() - that is, from
    a value this visitor themselves chose on a submission that was refused.
    A fresh form carries no checked attribute at all, which a test asserts by
    regular expression against the rendered HTML. Nought means "Not available",
    a real statement about a business, so a default of nought would put a
    figure nobody gave into a report somebody then acts on.
--}}
<fieldset class="hc-q min-w-0 scroll-mt-24 border-t border-line px-4 py-5 first:border-t-0 sm:px-5 @if ($error) hc-q--missing @endif"
          data-hc-question="{{ $key }}"
          @if ($error) data-hc-invalid @endif>
    <legend class="sr-only">Question {{ $question->position }} of 35 — {{ $question->stage->value }}</legend>

    <p class="text-[11px] font-medium uppercase tracking-[0.12em] text-ink-3" aria-hidden="true">
        <span class="tabular-nums">{{ $question->position }}</span>
        <span class="px-1 text-line-strong">/</span>
        {{ $question->stage->value }}
    </p>

    <p class="mt-1.5 text-[15px] font-medium leading-snug text-ink" id="q{{ $key }}-text">
        {{ $question->text }}
    </p>

    {{-- Six tap targets rather than a select: a select on a phone opens a
         wheel that hides the question and the scale together. Each input
         carries the full label for a screen reader; the numeral is what a
         sighted visitor taps, and the meaning is echoed below on choosing. --}}
    <div class="hc-rate mt-3" role="group" aria-labelledby="q{{ $key }}-text">
        @foreach ($scale as $value => $label)
            <label class="hc-rate__opt">
                {{-- sr-only rather than a zero-sized transparent input: a
                     control with no size cannot show a focus ring, so a
                     visitor moving through the scale with a keyboard would
                     have no idea where they are. The ring is drawn on the
                     label, which is the thing they can see. --}}
                <input type="radio"
                       class="sr-only"
                       name="{{ $name }}"
                       value="{{ $value }}"
                       data-hc-rating
                       aria-label="{{ $value }} — {{ $label }}"
                       @checked((string) $chosen === (string) $value)>
                <span aria-hidden="true">{{ $value }}</span>
            </label>
        @endforeach
    </div>

    {{-- The chosen meaning, in words, beside the question that was answered.
         Rendered server-side when the visitor is returning to a refused form,
         and kept current by the stepper after that; aria-live so a screen
         reader hears the change without the focus moving. --}}
    <p class="mt-2 text-sm font-medium text-ink-2 @unless ($hasChoice) hidden @endunless"
       data-hc-chosen-for="{{ $key }}" aria-live="polite">
        @if ($hasChoice)
            {{ $chosen }} — {{ $scale[(int) $chosen] }}
        @endif
    </p>

    @if ($error)
        <p class="mt-2 text-sm font-medium text-danger" data-hc-error>{{ $error }}</p>
    @endif
</fieldset>

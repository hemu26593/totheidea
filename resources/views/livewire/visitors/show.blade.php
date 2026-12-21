@php
    use App\Enums\DepartmentPriority;
    use App\Enums\HealthBand;
    use App\Enums\StageInterpretation;

    // Presentation only. Every band shown on this page came from the stored
    // score; nothing here grades, re-bands or recomputes anything.
    $overallTone = static fn (?string $band): string => match ($band) {
        HealthBand::Critical->value, HealthBand::Weak->value => 'danger',
        HealthBand::Developing->value => 'warning',
        HealthBand::Good->value, HealthBand::Excellent->value => 'success',
        default => 'neutral',
    };

    $priorityTone = static fn (string $band): string => match ($band) {
        DepartmentPriority::High->value => 'danger',
        DepartmentPriority::Medium->value => 'warning',
        default => 'success',
    };

    $stageTone = static fn (string $band): string => match ($band) {
        StageInterpretation::NeedsAttention->value => 'danger',
        StageInterpretation::ImproveConsistency->value => 'warning',
        default => 'success',
    };
@endphp

<div>
    <x-ui.page-header :title="$assessment->company_name"
                      :subtitle="'Health check submitted '.$assessment->submitted_at?->format('d M Y').' at '.$assessment->submitted_at?->format('H:i')"
                      :breadcrumbs="['Visitors & leads' => route('visitors.index'), $assessment->company_name => null]" />

    <x-ui.flash />

    @error('domain')
        <x-ui.alert tone="danger" class="mb-4">{{ $message }}</x-ui.alert>
    @enderror

    {{-- Repeats and near-matches. A repeat is a FACT derived from the
         normalised company and email; a possible repeat is a QUESTION, and the
         answer is recorded in its own table rather than on the assessment. --}}
    @if ($matches->label())
        <x-ui.card :title="$matches->label()" class="mb-5"
                   :subtitle="$matches->isRepeat()
                        ? 'This business has been assessed before.'
                        : 'Same company and number, different email address. Is it the same business?'">
            @if ($matches->linkedTo())
                <p class="text-sm text-ink-2">
                    Previous assessment:
                    <a href="{{ route('visitors.show', $matches->linkedTo()) }}" class="font-medium text-gold hover:text-gold-bright">
                        {{ $matches->linkedTo()->company_name }}
                        &middot; {{ $matches->linkedTo()->submitted_at?->format('d M Y') }}
                        &middot; {{ $matches->linkedTo()->visitor_name }}
                    </a>
                </p>

                @if ($matches->ordinal > 1)
                    <p class="mt-1 text-xs text-ink-3">
                        This is assessment number {{ $matches->ordinal }} from this company and email
                        address. The link above is to the one immediately before it.
                    </p>
                @endif
            @endif

            @foreach ($matches->possible as $match)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-md bg-raised px-3 py-2 ring-1 ring-inset ring-line">
                    <div class="min-w-0">
                        <a href="{{ route('visitors.show', $match->assessment) }}"
                           class="text-sm font-medium text-ink transition hover:text-gold">
                            {{ $match->assessment->visitor_name }} &middot; {{ $match->assessment->email }}
                        </a>
                        <p class="text-xs text-ink-3">
                            Submitted {{ $match->assessment->submitted_at?->format('d M Y') }}
                            &middot; same number: {{ $match->assessment->mobile }}
                        </p>
                    </div>

                    <div class="flex shrink-0 items-center gap-2">
                        @if ($match->review)
                            <x-ui.badge :tone="$match->isConfirmed() ? 'accent' : 'neutral'">
                                {{ $match->review->decision->label() }}
                            </x-ui.badge>
                        @endif

                        @if ($canReview)
                            <x-ui.button size="sm"
                                         :variant="$match->isConfirmed() ? 'secondary' : 'primary'"
                                         wire:click="confirmMatch({{ $match->assessment->getKey() }})"
                                         wire:loading.attr="disabled">
                                Same business
                            </x-ui.button>

                            <x-ui.button size="sm"
                                         wire:click="dismissMatch({{ $match->assessment->getKey() }})"
                                         wire:loading.attr="disabled">
                                Different
                            </x-ui.button>
                        @endif
                    </div>
                </div>
            @endforeach

            @if ($matches->possible !== [] && ! $canReview)
                <p class="mt-3 border-t border-line pt-3 text-xs text-ink-3">
                    Confirming or dismissing a possible repeat needs the visitors.review permission.
                </p>
            @endif

            <p class="mt-3 border-t border-line pt-3 text-xs text-ink-3">
                A verdict here is recorded separately and changes nothing about either assessment:
                the answers and the scores stay exactly as the visitors left them.
            </p>
        </x-ui.card>
    @endif

    <div class="mb-5 grid gap-4 lg:grid-cols-3">
        <x-ui.card title="Visitor" class="lg:col-span-1">
            <dl class="divide-y divide-line">
                @foreach ($assessment->contactDetails() as $term => $value)
                    <x-ui.definition :term="$term">
                        @if ($value)
                            @if ($term === 'Email')
                                <a href="mailto:{{ $value }}" class="text-gold hover:text-gold-bright">{{ $value }}</a>
                            @elseif ($term === 'Mobile / WhatsApp')
                                <a href="tel:{{ $value }}" class="text-gold hover:text-gold-bright">{{ $value }}</a>
                            @else
                                {{ $value }}
                            @endif
                        @else
                            <span class="text-ink-3">Not given</span>
                        @endif
                    </x-ui.definition>
                @endforeach
            </dl>
        </x-ui.card>

        <div class="lg:col-span-2">
            @if ($scorecard)
                <div class="grid gap-4 sm:grid-cols-3">
                    <x-ui.metric label="Overall"
                                 :value="$scorecard->overall->raw.' / '.$scorecard->overall->max"
                                 :tone="$overallTone($scorecard->overall->band) === 'danger' ? 'danger' : ($overallTone($scorecard->overall->band) === 'warning' ? 'warning' : 'success')"
                                 :hint="$scorecard->overall->percentage().'%'" />

                    <x-ui.metric label="Band" :value="$scorecard->overall->band"
                                 hint="From the client's own workbook thresholds" />

                    <x-ui.metric label="Assessment date"
                                 :value="$assessment->assessment_date?->format('d M Y') ?? '—'"
                                 :hint="'Scheme '.$scorecard->schemeVersion" />
                </div>
            @else
                <x-ui.alert tone="warning">
                    This assessment has no stored scores. That should not happen — an assessment and
                    its scores are written in one transaction.
                </x-ui.alert>
            @endif
        </div>
    </div>

    @if ($scorecard)
        <div class="mb-5 grid gap-4 lg:grid-cols-2">
            <x-ui.card title="Departments" subtitle="Each out of 25. Priority is the workbook's own." :padding="false">
                <x-ui.table :headings="['Department', '>Score', 'Priority']">
                    @foreach ($departments as $department)
                        @php $line = $scorecard->departments[$department->value] ?? null; @endphp

                        @if ($line)
                            <tr>
                                <x-ui.td>{{ $department->value }}</x-ui.td>
                                <x-ui.td align="right">
                                    <span class="font-medium tabular-nums text-ink">{{ $line->raw }}</span>
                                    <span class="text-xs text-ink-3">/ {{ $line->max }}</span>
                                </x-ui.td>
                                <x-ui.td><x-ui.badge :tone="$priorityTone($line->band)">{{ $line->band }}</x-ui.badge></x-ui.td>
                            </tr>
                        @endif
                    @endforeach
                </x-ui.table>
            </x-ui.card>

            <x-ui.card title="Stages" subtitle="Each out of 35, across all seven departments." :padding="false">
                <x-ui.table :headings="['Stage', '>Score', 'Interpretation']">
                    @foreach ($stages as $stage)
                        @php $line = $scorecard->stages[$stage->value] ?? null; @endphp

                        @if ($line)
                            <tr>
                                <x-ui.td>{{ $stage->value }}</x-ui.td>
                                <x-ui.td align="right">
                                    <span class="font-medium tabular-nums text-ink">{{ $line->raw }}</span>
                                    <span class="text-xs text-ink-3">/ {{ $line->max }}</span>
                                </x-ui.td>
                                <x-ui.td><x-ui.badge :tone="$stageTone($line->band)">{{ $line->band }}</x-ui.badge></x-ui.td>
                            </tr>
                        @endif
                    @endforeach
                </x-ui.table>
            </x-ui.card>
        </div>
    @endif

    {{-- The answers themselves, under the department and stage names each
         question actually carries - the same ones the scorer grouped by. --}}
    @foreach ($answers as $department => $rows)
        <x-ui.card :title="$department" class="mb-4" :padding="false">
            <x-ui.table :headings="['#', 'Stage', 'Question', '>Rating']">
                @foreach ($rows as $row)
                    <tr>
                        <x-ui.td muted>{{ $row['question']->position }}</x-ui.td>
                        <x-ui.td muted>{{ $row['question']->stage->value }}</x-ui.td>
                        <x-ui.td>{{ $row['question']->text }}</x-ui.td>
                        <x-ui.td align="right">
                            @if ($row['rating'] === null)
                                <span class="text-xs text-ink-3">—</span>
                            @else
                                <span class="font-medium tabular-nums text-ink">{{ $row['rating'] }}</span>
                                <span class="block text-xs whitespace-nowrap text-ink-3">{{ $scale[$row['rating']] ?? '' }}</span>
                            @endif
                        </x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.card>
    @endforeach

    <p class="mt-4 border-t border-line pt-4 text-xs text-ink-3">{{ $caveat }}</p>
</div>

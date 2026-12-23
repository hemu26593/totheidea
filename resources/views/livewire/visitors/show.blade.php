@php
    use App\Enums\DepartmentPriority;
    use App\Enums\HealthBand;
    use App\Enums\StageInterpretation;
    use App\Enums\VisitorReportStatus;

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

    {{-- The report (ADR-023).

         WHAT IS SHOWN HERE IS READ, NEVER COMPUTED. The figures on a draft were
         snapshotted by the domain when the draft was requested and the prose was
         validated before it reached this page. The only thing this section
         decides is which button to offer, which is presentation.

         A DRAFT IS NOT A REPORT. Nothing is downloadable until somebody who did
         not request it has approved it, and the visitor is never told any of
         this exists. --}}
    @php
        $reportTone = static fn (VisitorReportStatus $status): string => match ($status) {
            VisitorReportStatus::Pending => 'info',
            VisitorReportStatus::Failed => 'danger',
            VisitorReportStatus::AwaitingApproval => 'warning',
            VisitorReportStatus::Approved => 'success',
            VisitorReportStatus::Rejected => 'neutral',
        };

        $current = $reportVersions->first();
        $approved = $reportVersions->first(fn ($version) => $version->isApproved());
    @endphp

    <x-ui.card title="Health check report" class="mb-5"
               subtitle="Drafted from the answers and the calculated scores, then approved by a second person before it can be downloaded.">
        <x-slot:actions>
            @if ($current)
                <x-ui.badge :tone="$reportTone($current->status)">
                    {{ $current->label() }} &middot; {{ $current->status->label() }}
                </x-ui.badge>
            @endif

            @if ($canGenerateReport)
                <x-ui.button size="sm"
                             :variant="$current === null || $current->status->invitesRetry() ? 'primary' : 'secondary'"
                             wire:click="generateReport"
                             wire:loading.attr="disabled"
                             wire:target="generateReport">
                    @if ($current === null)
                        Generate report
                    @elseif ($current->status === VisitorReportStatus::Failed)
                        Retry
                    @else
                        Draft again
                    @endif
                </x-ui.button>
            @endif
        </x-slot:actions>

        @if ($current === null)
            <x-ui.empty title="No report has been drafted yet"
                        description="This lead was assessed before report drafting existed, or its draft was never requested. Generating one sends the answers and the calculated figures to the configured provider - never the visitor's name, company, email or number." />
        @else
            @if ($current->status === VisitorReportStatus::Pending)
                <p class="text-sm text-ink-2">
                    A draft is being written. It will appear here for review when it is finished -
                    refresh the page in a minute.
                </p>
                <p class="mt-1 text-xs text-ink-3">
                    Nothing about the assessment changes while this runs, and nothing is shown to the
                    visitor either way.
                </p>
            @endif

            @if ($current->status === VisitorReportStatus::Failed)
                <x-ui.alert tone="danger">
                    <p class="font-medium">The draft could not be completed.</p>
                    <p class="mt-1 text-xs">{{ $current->failure_reason }}</p>
                </x-ui.alert>
                <p class="mt-3 text-xs text-ink-3">
                    The answers and every calculated score are unaffected. Retrying asks again and
                    creates the next version, so what failed stays on the record.
                </p>
            @endif

            {{-- READ FROM THE DECK, NOT FROM THE RAW CONTENT ARRAY.
                 $reportDeck is the same VisitorReportDeck the PDF and the
                 PowerPoint render, so a score, a tie or a cited question shown
                 here is the identical field a slide prints. It also already
                 knows the difference between a field a report never had and a
                 rating of zero, which is a distinction this template used to
                 have to make for itself with ?? '' - and got wrong for a
                 legitimate 0. --}}
            @if ($reportDeck?->hasNarrative)
                <h3 class="text-sm font-semibold text-ink">{{ $reportDeck->headline }}</h3>
                <p class="mt-2 text-sm leading-relaxed text-ink-2">{{ $reportDeck->overview }}</p>

                @if ($reportDeck->formatNote() !== '')
                    <p class="mt-2 rounded-md bg-raised px-3 py-2 text-xs text-ink-3">
                        {{ $reportDeck->formatNote() }}
                    </p>
                @endif

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    @foreach ([
                        'What is working' => $reportDeck->strengths,
                        'Where the risk sits' => $reportDeck->risks,
                    ] as $heading => $items)
                        @if ($items !== [])
                            <div>
                                <p class="text-xs font-semibold uppercase tracking-wide text-ink-3">{{ $heading }}</p>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($items as $item)
                                        <li class="text-sm text-ink-2">&middot; {{ $item }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endforeach
                </div>

                <details class="mt-4 rounded-md bg-raised px-3 py-2 ring-1 ring-inset ring-line">
                    <summary class="cursor-pointer text-sm font-medium text-ink">
                        Department findings, stage summary and consultation priorities
                    </summary>

                    @foreach ($reportDeck->departments as $section)
                        <div class="mt-3 border-t border-line pt-3 first:border-0 first:pt-0">
                            <p class="text-sm font-semibold text-ink">
                                {{ $section->name() }}
                                <span class="font-normal text-ink-3">
                                    &mdash; {{ $section->line->raw }} / {{ $section->line->max }} &middot; {{ $section->line->band }}
                                </span>
                            </p>

                            @if ($section->isUniform())
                                <p class="mt-2 text-xs text-ink-3">{{ $section->uniformNote() }}</p>
                            @else
                                <p class="mt-2 text-xs text-ink-3">
                                    Strongest {{ $section->strongest->ref }} ({{ $section->strongest->score() }})
                                    &middot;
                                    Weakest {{ $section->gap->ref }} ({{ $section->gap->score() }})
                                </p>
                            @endif

                            @foreach ($section->findings as $finding)
                                <p class="mt-2 text-sm text-ink-2">{{ $finding->observation }}</p>
                                @if ($finding->questionRefs !== [])
                                    <p class="text-xs text-ink-3">Based on {{ $finding->citation() }}</p>
                                @endif
                            @endforeach

                            @if ($section->discussionQuestion !== null)
                                <p class="mt-2 text-sm text-ink">&ldquo;{{ $section->discussionQuestion }}&rdquo;</p>
                            @endif

                            @if ($section->nextAction !== null)
                                <p class="mt-2 text-sm text-ink">{{ $section->nextAction }}</p>
                                @if ($section->nextActionWhyNow !== null)
                                    <p class="text-xs text-ink-3">Why now: {{ $section->nextActionWhyNow }}</p>
                                @endif
                            @endif
                        </div>
                    @endforeach

                    @foreach ($reportDeck->stages as $line)
                        @php $stageSummary = $reportDeck->stageSummaries[$line->dimension] ?? null; @endphp
                        <div class="mt-3 border-t border-line pt-3">
                            <p class="text-sm font-semibold text-ink">
                                {{ $line->dimension }}
                                <span class="font-normal text-ink-3">
                                    &mdash; {{ $line->raw }} / {{ $line->max }} &middot; {{ $line->band }}
                                </span>
                            </p>
                            @if ($stageSummary !== null)
                                <p class="mt-1 text-sm text-ink-2">{{ $stageSummary }}</p>
                            @endif
                        </div>
                    @endforeach

                    @if ($reportDeck->priorityActions !== [])
                        <div class="mt-3 border-t border-line pt-3">
                            <p class="text-xs font-semibold uppercase tracking-wide text-ink-3">
                                Priority actions
                            </p>
                            <ol class="mt-2 space-y-3">
                                @foreach ($reportDeck->priorityActions as $action)
                                    <li class="text-sm text-ink-2">
                                        <span class="text-ink">{{ $action->question }}</span>
                                        <span class="block text-xs text-ink-3">{{ $action->why }}</span>
                                        @if ($action->hasEvidence())
                                            <span class="block text-xs text-ink-3">Evidence: {{ $action->citation() }}</span>
                                        @endif
                                        @if ($action->ownerRole !== null)
                                            <span class="block text-xs text-ink-3">Suggested owner: {{ $action->ownerRole }}</span>
                                        @endif
                                        @if ($action->firstStep !== null)
                                            <span class="block text-xs text-ink-3">First step: {{ $action->firstStep }}</span>
                                        @endif
                                        @if ($action->followUpMeasure !== null)
                                            <span class="block text-xs text-ink-3">Follow-up: {{ $action->followUpMeasure }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                </details>
            @endif

            {{-- The decision. Offered only to somebody who may make it AND did
                 not ask for this draft - the policy refuses the rest, and the
                 service and the model refuse it again behind that. --}}
            @if ($current->isAwaitingApproval())
                @can('approve', $current)
                    <div class="mt-4 border-t border-line pt-4">
                        <x-ui.field label="Note for the record" for="decision-remark"
                                    hint="Optional. Kept with the decision and never sent to a provider.">
                            <x-ui.textarea id="decision-remark" rows="2" wire:model="decisionRemark" />
                        </x-ui.field>

                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-ui.button variant="primary"
                                         wire:click="approveReport({{ $current->getKey() }})"
                                         wire:loading.attr="disabled">
                                Approve
                            </x-ui.button>
                            <x-ui.button wire:click="rejectReport({{ $current->getKey() }})"
                                         wire:loading.attr="disabled">
                                Reject
                            </x-ui.button>
                        </div>
                    </div>
                @else
                    <p class="mt-4 border-t border-line pt-4 text-xs text-ink-3">
                        @if ($current->wasRequestedBy(auth()->user()))
                            You asked for this draft, so somebody else approves it. AI output is
                            reviewed by a second person - that holds for a Super Admin too.
                        @else
                            Approving or rejecting a draft needs the ai.forms.approve permission.
                        @endif
                    </p>
                @endcan
            @endif
        @endif

        {{-- Every draft ever made, so regenerating visibly leaves an earlier
             approved report in place rather than appearing to replace it. --}}
        @if ($reportVersions->count() > 0)
            <div class="mt-4 border-t border-line pt-4">
                <p class="text-xs font-semibold uppercase tracking-wide text-ink-3">Versions</p>

                <ul class="mt-2 divide-y divide-line">
                    @foreach ($reportVersions as $version)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <p class="text-sm text-ink">
                                    {{ $version->label() }}
                                    <span class="text-ink-3">&middot; {{ $version->status->label() }}</span>
                                </p>
                                <p class="text-xs text-ink-3">
                                    {{ $version->initiation?->label() }}
                                    @if ($version->requestedBy)
                                        by {{ $version->requestedBy->email }}
                                    @endif
                                    &middot; {{ $version->requested_at?->format('d M Y H:i') }}
                                    @if ($version->approval?->decidedBy)
                                        &middot; {{ $version->approval->isApproved() ? 'approved' : 'rejected' }}
                                        by {{ $version->approval->decidedBy->email }}
                                    @endif
                                </p>
                            </div>

                            @if ($version->isApproved())
                                <div class="flex shrink-0 gap-2">
                                    @foreach ($reportFormats as $format)
                                        <x-ui.button size="sm"
                                                     :href="route('visitors.reports.download', ['reportVersion' => $version, 'format' => $format])">
                                            {{ $format === 'pdf' ? 'Download PDF' : 'Download PowerPoint' }}
                                        </x-ui.button>
                                    @endforeach
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <p class="mt-4 border-t border-line pt-4 text-xs text-ink-3">
            Every score, band and priority in a report is calculated by this application; the written
            interpretation is drafted from those figures and the ratings alone. The visitor's name,
            company, email address and number are never sent to the provider - the business name is
            added to the file here. Reports are internal: the visitor is told only that their
            assessment was submitted.
        </p>
    </x-ui.card>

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

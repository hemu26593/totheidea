@php
    use App\Enums\HealthBand;

    // Band -> badge tone. Presentation only: the band itself came from the
    // stored score, computed by the domain, and nothing here recomputes or
    // re-grades anything.
    $toneFor = static fn (?string $band): string => match ($band) {
        HealthBand::Critical->value, HealthBand::Weak->value => 'danger',
        HealthBand::Developing->value => 'warning',
        HealthBand::Good->value, HealthBand::Excellent->value => 'success',
        default => 'neutral',
    };
@endphp

<div>
    <x-ui.page-header title="Visitors &amp; leads"
                      subtitle="Businesses that have completed the public Manufacturing Business Health Check 360&deg;." />

    <x-ui.flash />

    @error('domain')
        <x-ui.alert tone="danger" class="mb-4">{{ $message }}</x-ui.alert>
    @enderror

    {{-- The permanent public address, and the printable code for it. Shown
         here because this is the screen an operator is on when they need it,
         and shown together with the fact that it never changes - an operator
         who thinks a link might expire will not print it. --}}
    <x-ui.card title="The public assessment link"
               subtitle="One permanent address. Print the QR code; it keeps working when the questionnaire is reauthored."
               class="mb-5">
        @unless ($published)
            <x-ui.alert tone="warning" class="mb-3">
                The health check has not been published on this deployment, so the link below opens a
                "not available" page. Run <span class="font-mono text-xs">php artisan db:seed --class=ManufacturingHealthCheckSeeder</span>.
            </x-ui.alert>
        @endunless

        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
            <label class="sr-only" for="public-health-check-url">Public assessment link</label>

            <input id="public-health-check-url" type="text" readonly value="{{ $publicUrl }}"
                   onclick="this.select()"
                   class="block w-full min-w-0 rounded-md border-0 bg-raised px-3 py-2 font-mono text-xs text-ink ring-1 ring-inset ring-line">

            <div class="flex shrink-0 items-center gap-2">
                <button type="button" data-url="{{ $publicUrl }}"
                        onclick="var b=this;if(navigator.clipboard){navigator.clipboard.writeText(b.dataset.url).then(function(){b.textContent='Copied';});}else{document.getElementById('public-health-check-url').select();}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-md bg-gold px-3 py-2 text-sm font-medium text-canvas transition hover:bg-gold-bright">
                    Copy link
                </button>

                {{-- A plain link, not wire:click: a file download is a browser
                     navigation, and routing it through a component update
                     would give the browser nothing to save. --}}
                <a href="{{ route('visitors.qr-code') }}"
                   class="inline-flex items-center justify-center gap-1.5 rounded-md bg-raised px-3 py-2 text-sm font-medium text-ink-2 ring-1 ring-inset ring-line transition hover:bg-elevated hover:text-ink">
                    Download QR code
                </a>
            </div>
        </div>

        <p class="mt-3 border-t border-line pt-3 text-xs text-ink-3">
            The QR code is an SVG, so it can be printed at any size without going soft. It encodes
            this address and nothing else — no campaign tag, no version and no token — which is why
            printed material stays valid.
        </p>
    </x-ui.card>

    <x-ui.filters class="mb-4">
        <x-ui.search placeholder="Search company, name, email or number…" />
    </x-ui.filters>

    <x-ui.table :headings="['Submitted', 'Business', 'Contact', 'Overall', 'Band', '']">
        @forelse ($assessments as $assessment)
            @php
                $line = $overall[$assessment->getKey()] ?? null;
                $match = $matches[$assessment->getKey()] ?? null;
                $label = $match?->label();
            @endphp

            <tr class="transition hover:bg-elevated">
                <x-ui.td muted>
                    <span class="whitespace-nowrap">{{ $assessment->submitted_at?->format('d M Y') }}</span>
                    <span class="block text-xs text-ink-3">{{ $assessment->submitted_at?->format('H:i') }}</span>
                </x-ui.td>

                <x-ui.td>
                    <a href="{{ route('visitors.show', $assessment) }}"
                       class="font-medium text-ink transition hover:text-gold">{{ $assessment->company_name }}</a>

                    @if ($label)
                        <x-ui.badge :tone="$match->isRepeat() ? 'accent' : 'warning'" class="ml-1.5">{{ $label }}</x-ui.badge>
                    @endif

                    @if ($assessment->city)
                        <span class="block text-xs text-ink-3">{{ $assessment->city }}</span>
                    @endif
                </x-ui.td>

                <x-ui.td>
                    {{ $assessment->visitor_name }}
                    <span class="block text-xs text-ink-3">{{ $assessment->mobile }}</span>
                </x-ui.td>

                <x-ui.td align="right">
                    @if ($line)
                        <span class="font-medium tabular-nums text-ink">{{ $line->raw }}</span>
                        <span class="text-xs text-ink-3">/ {{ $line->max }}</span>
                    @else
                        <span class="text-xs text-ink-3">—</span>
                    @endif
                </x-ui.td>

                <x-ui.td>
                    @if ($line)
                        <x-ui.badge :tone="$toneFor($line->band)">{{ $line->band }}</x-ui.badge>
                    @endif
                </x-ui.td>

                <x-ui.td align="right">
                    <x-ui.button :href="route('visitors.show', $assessment)" size="sm">Open</x-ui.button>
                </x-ui.td>
            </tr>
        @empty
            <x-ui.empty-row :colspan="6"
                            title="No assessments yet"
                            description="Leads appear here as soon as a visitor completes the public form. Nothing is created on their behalf." />
        @endforelse
    </x-ui.table>

    <div class="mt-4">{{ $assessments->links() }}</div>

    <p class="mt-4 text-xs text-ink-3">
        {{ number_format($total) }} {{ Str::plural('assessment', $total) }} recorded. A visitor is a
        lead, not a customer: completing the health check creates no customer, enrolment, batch
        assignment or access grant.
    </p>
</div>

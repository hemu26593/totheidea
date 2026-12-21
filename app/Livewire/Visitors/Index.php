<?php

declare(strict_types=1);

namespace App\Livewire\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\PublicAssessmentLink;
use App\Domain\Visitors\RepeatAssessmentResolver;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorIdentity;
use App\Models\VisitorAssessment;
use App\Support\LikeTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Visitors and leads — everyone who has completed the public health check
 * (ADR-020).
 *
 * READ-ONLY. This screen offers no write at all: not an edit, not a delete,
 * not a "convert to customer", not even a note. An assessment is what a
 * visitor said, and the one judgement staff may record about it - whether it
 * is a repeat of an earlier one - belongs on the lead itself, where both
 * assessments can be seen side by side. So there is nothing here for a public
 * Livewire method to do, which is the simplest way to be sure none of them
 * does something unexpected.
 *
 * IT ALSO HANDS OUT THE PUBLIC LINK, because that is the first thing an
 * operator needs and there is nowhere else sensible to put it. The URL and its
 * QR code are deliberately shown together with the fact that they are
 * permanent: an operator who thinks the link might expire will not print it.
 *
 * NO CUSTOMER IS REACHABLE FROM HERE. There is no join, no relation and no
 * link to a Customer, an Enrollment or a batch anywhere on this screen,
 * because a visitor has none (ADR-019).
 */
class Index extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('viewAny', VisitorAssessment::class);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        // Re-authorized on every render, not only on mount: a component is
        // re-rendered by requests that never pass through mount() again.
        $this->authorize('viewAny', VisitorAssessment::class);

        $assessments = $this->results();
        $resolver = app(RepeatAssessmentResolver::class);

        return view('livewire.visitors.index', [
            'assessments' => $assessments,
            'overall' => app(VisitorAssessmentService::class)
                ->latestOverallScores($assessments->getCollection()->modelKeys()),
            'matches' => $resolver->resolveMany($assessments->getCollection()),
            'publicUrl' => app(PublicAssessmentLink::class)->url(),
            'published' => app(ManufacturingHealthCheck::class)->isAvailable(),
            'total' => VisitorAssessment::query()->count(),
        ])->layout('components.layouts.app', ['title' => 'Visitors & leads']);
    }

    /**
     * @return LengthAwarePaginator<int, VisitorAssessment>
     */
    private function results(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return VisitorAssessment::query()
            ->when($term !== '', function ($query) use ($term): void {
                // Searched on the NORMALISED keys as well as the raw fields,
                // so that typing a number the way the visitor did not is still
                // a hit. The same normalisation that decides a repeat decides
                // a search, which is the only way the two can agree.
                $identity = VisitorIdentity::of($term, $term, $term);

                // Through LikeTerm, which states the escape character: LIKE has
                // no default escape in SQLite and uses a backslash on MySQL, so
                // a hand-escaped pattern means two different things in
                // development and production (ADR-005, ADR-006).
                $pattern = LikeTerm::contains($term);

                $query->where(function ($query) use ($pattern, $identity): void {
                    LikeTerm::where($query, 'company_name', $pattern);
                    LikeTerm::orWhere($query, 'visitor_name', $pattern);
                    LikeTerm::orWhere($query, 'email', $pattern);
                    LikeTerm::orWhere($query, 'mobile', $pattern);
                    LikeTerm::orWhere($query, 'city', $pattern);

                    if ($identity->companyKey !== '') {
                        $query->orWhere('company_key', $identity->companyKey);
                    }

                    if ($identity->mobileKey !== '') {
                        $query->orWhere('mobile_key', $identity->mobileKey);
                    }
                });
            })
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->paginate(25);
    }
}

<?php

declare(strict_types=1);

namespace App\Livewire\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\PossibleMatch;
use App\Domain\Visitors\RepeatAssessmentResolver;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorMatchReviewService;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Enums\VisitorMatchDecision;
use App\Livewire\Concerns\ReportsDomainFailures;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One lead: who they are, what they answered, and what it scored (ADR-020).
 *
 * THE ONLY WRITE ON THIS SCREEN IS A VERDICT ON A NEAR-MATCH, and it does not
 * touch the assessment. Confirming or dismissing writes one row to
 * visitor_match_reviews carrying who decided and when; the ratings and the
 * scores are exactly as they were. That separation is what lets staff record a
 * judgement about a lead while the lead itself stays evidence of what the
 * visitor said.
 *
 * EVERY FIGURE IS READ BACK, NEVER RECOMPUTED. storedScorecard() returns the
 * scores AS COMPUTED when the assessment was taken, which is what a report
 * drafted from them will have used. Recomputing today could silently disagree
 * with what somebody was already told.
 *
 * NOTHING IS COMPUTED HERE THAT THE DOMAIN DOES NOT COMPUTE. No attendance-style
 * percentage of its own, no grade, no verdict, no recommendation, no
 * comparison against other leads. A screen that invents a figure the domain
 * does not have is a bug.
 *
 * A LIVEWIRE COMPONENT IS A SET OF HTTP ENDPOINTS. The assessment id is
 * #[Locked] and re-read from the database; mount() authorizes; render()
 * authorizes again; and each action authorizes `review` on the record itself.
 * The id of the OTHER assessment in a verdict is validated against the
 * candidates the resolver actually produced - not trusted because it arrived -
 * so no request can link two unrelated leads.
 */
class Show extends Component
{
    use ReportsDomainFailures;

    #[Locked]
    public int $assessmentId;

    public function mount(VisitorAssessment $assessment): void
    {
        $this->authorize('view', $assessment);

        $this->assessmentId = (int) $assessment->getKey();
    }

    /**
     * Record that this lead IS an earlier one.
     */
    public function confirmMatch(int $matchedId): void
    {
        $this->decide($matchedId, VisitorMatchDecision::Confirmed);
    }

    /**
     * Record that it is NOT - two people at one company, most often.
     */
    public function dismissMatch(int $matchedId): void
    {
        $this->decide($matchedId, VisitorMatchDecision::Dismissed);
    }

    public function render(): View
    {
        $assessment = $this->assessment();

        $this->authorize('view', $assessment);

        $scorecard = app(VisitorAssessmentService::class)->storedScorecard($assessment);

        return view('livewire.visitors.show', [
            'assessment' => $assessment,
            'scorecard' => $scorecard,
            'answers' => $this->answers($assessment),
            // cases() is already the supplied order (ADR-019).
            'departments' => HealthCheckDepartment::cases(),
            'stages' => ProductivityStage::cases(),
            'matches' => app(RepeatAssessmentResolver::class)->resolve($assessment),
            'scale' => ManufacturingHealthCheck::SCALE,
            'caveat' => ManufacturingHealthCheck::CAVEAT,
            'canReview' => auth()->user()?->can('review', $assessment) === true,
        ])->layout('components.layouts.app', [
            'title' => $assessment->company_name.' — health check',
        ]);
    }

    /**
     * The assessment, re-read on every request.
     *
     * Never carried in component state beyond its id: what a component holds
     * between requests arrives from the browser, and a record is not something
     * to take from there.
     */
    private function assessment(): VisitorAssessment
    {
        return VisitorAssessment::query()
            ->with('version')
            ->findOrFail($this->assessmentId);
    }

    private function decide(int $matchedId, VisitorMatchDecision $decision): void
    {
        $assessment = $this->assessment();

        $this->authorize('review', $assessment);

        // The candidate must be one the RULES produced, not one the request
        // named. Otherwise a crafted id would let anybody declare any two leads
        // related, and the leads screen would then show a chain nobody can
        // explain.
        $candidate = $this->candidate($assessment, $matchedId);

        if ($candidate === null) {
            $this->addError('domain', 'That assessment is not a possible repeat of this one.');

            return;
        }

        $this->runGuarded(function () use ($assessment, $candidate, $decision): void {
            app(VisitorMatchReviewService::class)->decide(
                assessment: $assessment,
                matched: $candidate->assessment,
                decision: $decision,
                actor: auth()->user(),
            );
        }, $decision === VisitorMatchDecision::Confirmed
            ? 'Recorded as the same business.'
            : 'Recorded as a different business.');
    }

    private function candidate(VisitorAssessment $assessment, int $matchedId): ?PossibleMatch
    {
        foreach (app(RepeatAssessmentResolver::class)->resolve($assessment)->possible as $match) {
            if ((int) $match->assessment->getKey() === $matchedId) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Every question with what this visitor rated it, in the instrument's own
     * order.
     *
     * Grouped by the DEPARTMENT AND STAGE ON EACH QUESTION, which are the same
     * ones the scorer groups by, so this screen cannot file an answer under a
     * heading the score disagrees with.
     *
     * @return array<string, array<int, array{question: VisitorAssessmentQuestion, rating: int|null}>>
     */
    private function answers(VisitorAssessment $assessment): array
    {
        $ratings = $assessment->ratings()
            ->get()
            ->keyBy('visitor_assessment_question_id');

        $grouped = [];

        foreach ($assessment->version->questions()->get() as $question) {
            $grouped[$question->department->value][] = [
                'question' => $question,
                'rating' => $ratings->get($question->getKey())?->rating,
            ];
        }

        return $grouped;
    }
}

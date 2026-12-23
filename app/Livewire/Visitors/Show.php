<?php

declare(strict_types=1);

namespace App\Livewire\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\PossibleMatch;
use App\Domain\Visitors\RepeatAssessmentResolver;
use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorMatchReviewService;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Enums\VisitorMatchDecision;
use App\Livewire\Concerns\ReportsDomainFailures;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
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
 * THE REPORT ACTIONS DO NOT BREAK EITHER RULE (ADR-023). Generating, approving
 * and rejecting all write to visitor_report_versions and never to the
 * assessment; and this screen computes nothing about a report either - the
 * figures on a draft were snapshotted by the domain when it was requested, and
 * the prose was written and validated before it got here. What the screen
 * decides is which BUTTON to show, which is presentation.
 *
 * APPROVING IS NOT OFFERED TO WHOEVER ASKED FOR THE DRAFT. The policy refuses
 * it, the service refuses it and the model refuses it; hiding the button is the
 * fourth and least of those, and is here only so an operator is not invited to
 * click something that will be refused.
 *
 * DOWNLOADS ARE LINKS TO A CONTROLLER, NOT ACTIONS HERE. A file needs its own
 * HTTP response with a content type and a disposition, which a Livewire round
 * trip is not.
 *
 * A LIVEWIRE COMPONENT IS A SET OF HTTP ENDPOINTS. The assessment id is
 * #[Locked] and re-read from the database; mount() authorizes; render()
 * authorizes again; and each action authorizes `review` on the record itself.
 * The id of the OTHER assessment in a verdict is validated against the
 * candidates the resolver actually produced - not trusted because it arrived -
 * so no request can link two unrelated leads. A report version id is checked
 * the same way: it must belong to THIS assessment, because a request body may
 * not nominate somebody else's report.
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

    /**
     * The note a reviewer may leave with a decision.
     *
     * Named so it cannot collide with a Livewire lifecycle hook: a private
     * helper called decisionRemark() would silently become one.
     */
    public string $decisionRemark = '';

    /**
     * Ask for a report draft, or ask again after a failure or a rejection.
     *
     * THIS IS THE HISTORICAL-ASSESSMENT PATH TOO. A lead recorded before this
     * module existed has no draft at all, and this is how it gets one - on
     * request, by a named person, never by a migration and never in bulk.
     */
    public function generateReport(): void
    {
        $assessment = $this->assessment();

        $this->authorize('generateReport', $assessment);

        $this->runGuarded(
            fn () => app(VisitorReportService::class)->request($assessment, auth()->user()),
            'Drafting the report. It will appear here for review shortly.',
        );
    }

    public function approveReport(int $versionId): void
    {
        $version = $this->reportVersion($versionId);

        if ($version === null) {
            return;
        }

        $this->authorize('approve', $version);

        $this->runGuarded(function () use ($version): void {
            app(VisitorReportApprovalService::class)->approve(
                version: $version,
                decider: auth()->user(),
                remark: $this->remark(),
            );
        }, 'Report approved. It can now be downloaded.');

        $this->decisionRemark = '';
    }

    public function rejectReport(int $versionId): void
    {
        $version = $this->reportVersion($versionId);

        if ($version === null) {
            return;
        }

        $this->authorize('reject', $version);

        $this->runGuarded(function () use ($version): void {
            app(VisitorReportApprovalService::class)->reject(
                version: $version,
                decider: auth()->user(),
                remark: $this->remark(),
            );
        }, 'Report rejected. Ask for a fresh draft when you are ready.');

        $this->decisionRemark = '';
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
            'canGenerateReport' => auth()->user()?->can('generateReport', $assessment) === true,
            // Every draft ever made for this lead, newest first. The history
            // is shown rather than only the latest, because regenerating must
            // visibly leave an earlier approved report in place rather than
            // appearing to replace it (ADR-023).
            'reportVersions' => $versions = app(VisitorReportService::class)->versionsFor($assessment),
            'reportFormats' => VisitorReportArtifact::FORMATS,
            // The SAME structure the PDF and the PowerPoint render from. The
            // preview used to walk $version->content itself, which made three
            // readings of one report and three chances to disagree about what
            // a missing field meant. Now a figure on this screen is the field
            // a slide prints.
            'reportDeck' => $this->deckFor($versions),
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

    /**
     * The deck for the newest version that has something to show.
     *
     * Built from the STORED figures and the STORED narrative, exactly as the
     * exporters build theirs - this screen computes nothing about a report,
     * which is the rule the class docblock above states and this keeps.
     *
     * Null when there is no version at all. A version that failed or is still
     * pending still produces a deck: it has figures, and showing a reviewer
     * the scorecard of a failed draft is more useful than showing them an
     * empty panel.
     *
     * @param  Collection<int, VisitorReportVersion>  $versions
     */
    private function deckFor($versions): ?VisitorReportDeck
    {
        $version = $versions->first();

        if ($version === null) {
            return null;
        }

        $figures = (array) $version->figures;

        if ($figures === []) {
            return null;
        }

        $content = (array) $version->content;

        return VisitorReportDeck::build(
            VisitorReportFigures::fromArray($figures),
            $content === [] ? null : VisitorReportNarrative::fromArray($content),
        );
    }

    /**
     * A report version of THIS assessment, re-read on every request.
     *
     * The id arrives in a request body, so it is never trusted to be one of
     * ours: a version belonging to another lead would otherwise be approvable
     * from this screen by anybody who could guess a number, and the approval
     * would look perfectly legitimate afterwards.
     */
    private function reportVersion(int $versionId): ?VisitorReportVersion
    {
        $version = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $this->assessmentId)
            ->with(['approval', 'requestedBy'])
            ->find($versionId);

        if ($version === null) {
            $this->addError('domain', 'That report draft does not belong to this lead.');

            return null;
        }

        return $version;
    }

    /**
     * The reviewer's note, or null when they left it blank.
     */
    private function remark(): ?string
    {
        $remark = trim($this->decisionRemark);

        return $remark === '' ? null : mb_substr($remark, 0, 500);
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

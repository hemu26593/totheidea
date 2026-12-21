<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\AuditAction;
use App\Events\VisitorAssessmentRecorded;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentRating;
use App\Models\VisitorAssessmentScore;
use App\Models\VisitorAssessmentVersion;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Recording a completed health check: the lead, its ratings and its scores.
 *
 * THE ONLY WRITER of visitor_assessment_ratings and visitor_assessment_scores,
 * which the score model enforces rather than trusts.
 *
 * ONE TRANSACTION. The assessment row, its thirty-five ratings and its
 * thirteen scores either all exist or none of them do. A half-written
 * assessment would be a lead whose report could be drafted from an incomplete
 * set of answers, and nothing downstream could tell.
 *
 * SCORES ARE COMPUTED HERE, NOT SUPPLIED. The caller passes ratings; it cannot
 * pass a total, a percentage or a band. That is the rule that keeps Laravel
 * authoritative for every figure a report rests on, and it is why the next
 * phase can hand a scorecard to a language model without the model being able
 * to change it.
 *
 * NOTHING ABOUT A CUSTOMER PASSES THROUGH THIS SERVICE. It takes no customer,
 * no enrolment and no internal user, because a visitor completing a public
 * assessment involves none of them. It therefore cannot be made to reach
 * customer-owned data, and it needs no dummy customer to exist (ADR-019).
 */
class VisitorAssessmentService
{
    public function __construct(
        private readonly ManufacturingHealthCheck $healthCheck,
        private readonly HealthCheckScorer $scorer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Record a visitor's completed assessment against the published version.
     *
     * @param  array<array-key, mixed>  $ratings  question id => rating
     * @param  string|null  $submissionToken  the sitting this came from; see recordAgainst()
     *
     * @throws RuntimeException when no version of the instrument is published
     * @throws \InvalidArgumentException when the ratings are incomplete or out of range
     */
    public function record(
        VisitorDetails $details,
        array $ratings,
        ?string $ip = null,
        ?string $submissionToken = null,
    ): VisitorAssessment {
        $version = $this->healthCheck->publishedVersion();

        if ($version === null) {
            throw new RuntimeException(
                'No version of the Manufacturing Business Health Check 360° is published. '
                .'Run `php artisan db:seed --class=ManufacturingHealthCheckSeeder` to publish it.'
            );
        }

        return $this->recordAgainst($version, $details, $ratings, $ip, $submissionToken);
    }

    /**
     * Record against an explicit version.
     *
     * The version is resolved by the caller from the database, never taken
     * from a request: which questions a visitor answered is decided
     * server-side, so there is nothing in a payload to substitute. Exposed so
     * the public form can resolve the version once, render it, and then record
     * against the same one it rendered.
     *
     * ONE ASSESSMENT PER SITTING. $submissionToken identifies the filling-in,
     * not the visitor: it is issued server-side when the form is rendered and
     * comes back with the answers. A double-tapped Submit button and a POST
     * the browser retried after a stalled connection both arrive carrying the
     * SAME token, and both must leave exactly one assessment behind.
     *
     * The guarantee is the UNIQUE INDEX, not the check below it. The check
     * saves the work in the ordinary case; the index is what holds when two
     * requests race, which is precisely the case a double-tap creates. On
     * losing that race the whole transaction rolls back - no orphan ratings,
     * no half-scored assessment - and the row the winner wrote is returned, so
     * the visitor sees one confirmation either way.
     *
     * Passing no token records unconditionally. That is the console and test
     * path: there is no sitting to be idempotent about.
     *
     * @param  array<array-key, mixed>  $ratings  question id => rating
     */
    public function recordAgainst(
        VisitorAssessmentVersion $version,
        VisitorDetails $details,
        array $ratings,
        ?string $ip = null,
        ?string $submissionToken = null,
    ): VisitorAssessment {
        if ($submissionToken !== null) {
            $already = $this->bySubmissionToken($submissionToken);

            if ($already !== null) {
                return $already;
            }
        }

        $questions = $version->questions()->get();

        // Validated BEFORE the transaction opens: a refusal here is a bad
        // request, not a failed write, and it should not have opened one.
        $sheet = RatingSheet::for($questions, $ratings);

        $scorecard = $this->scorer->score($questions, $sheet);

        try {
            return DB::transaction(function () use ($version, $details, $sheet, $scorecard, $questions, $ip, $submissionToken): VisitorAssessment {
                $assessment = new VisitorAssessment;
                $assessment->forceFill(array_merge(
                    $details->toAttributes(),
                    VisitorIdentity::for($details)->toAttributes(),
                    [
                        'visitor_assessment_version_id' => $version->getKey(),
                        'submitted_at' => now(),
                        'submitted_ip' => $ip,
                        'submission_token' => $submissionToken,
                    ],
                ))->save();

                $this->writeRatings($assessment, $questions, $sheet);
                $this->writeScores($assessment, $scorecard);

                // An unauthenticated write path with no trail is a blind spot.
                // There is no user and no grant here, so this is a System
                // entry - and the one thing worth recording about it is that a
                // lead arrived, from where, scoring what.
                $this->audit->log(
                    action: AuditAction::VisitorAssessmentRecorded,
                    auditable: $assessment,
                    newValues: [
                        'company_name' => $assessment->company_name,
                        'overall_score' => $scorecard->overall->raw,
                        'band' => $scorecard->overall->band,
                        'scheme_version' => $scorecard->schemeVersion,
                    ],
                );

                $fresh = $assessment->fresh();

                // DRAFTING IS NOT THIS SERVICE'S JOB, and the event is what
                // keeps it that way (ADR-023). It implements
                // ShouldDispatchAfterCommit, so the framework holds it until
                // this transaction commits and discards it if the transaction
                // unwinds - which is what happens to the loser of a race on
                // submission_token. A visitor therefore never waits on a model,
                // and a rolled-back submission queues nothing.
                VisitorAssessmentRecorded::dispatch($fresh);

                return $fresh;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Lost the race on submission_token. The other request wrote a
            // complete assessment; this one wrote nothing.
            $winner = $submissionToken === null ? null : $this->bySubmissionToken($submissionToken);

            if ($winner !== null) {
                return $winner;
            }

            // A unique violation on anything else is a real fault and is not
            // this method's to swallow.
            throw $e;
        }
    }

    /**
     * The assessment already recorded for a sitting, if there is one.
     */
    public function bySubmissionToken(string $submissionToken): ?VisitorAssessment
    {
        if (trim($submissionToken) === '') {
            return null;
        }

        return VisitorAssessment::query()
            ->where('submission_token', $submissionToken)
            ->first();
    }

    /**
     * Recompute and APPEND a fresh set of scores for an assessment.
     *
     * Appends rather than overwrites, for the same reason submission_scores is
     * append-only: a report drafted from the earlier figures has already been
     * delivered, and a correction to the rules must not rewrite what the
     * visitor was told. "The current scorecard" is the newest computation.
     */
    public function rescore(VisitorAssessment $assessment): Scorecard
    {
        $version = $assessment->version;
        $questions = $version->questions()->get();

        $ratings = $assessment->ratings()
            ->get()
            ->mapWithKeys(fn (VisitorAssessmentRating $r): array => [
                (int) $r->visitor_assessment_question_id => (int) $r->rating,
            ])
            ->all();

        $scorecard = $this->scorer->score($questions, RatingSheet::for($questions, $ratings));

        DB::transaction(function () use ($assessment, $scorecard): void {
            $this->writeScores($assessment, $scorecard);
        });

        return $scorecard;
    }

    /**
     * The newest computed scorecard for an assessment, read back from the
     * stored rows rather than recomputed.
     *
     * This is what a report must read: the figures and the verdicts AS
     * DELIVERED, which recomputing today would not necessarily reproduce.
     */
    public function storedScorecard(VisitorAssessment $assessment): ?Scorecard
    {
        $rows = $assessment->scores()
            ->orderByDesc('computed_at')
            ->orderByDesc('id')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $latest = $rows->first()->computed_at;
        $current = $rows->filter(
            fn (VisitorAssessmentScore $s): bool => $s->computed_at?->equalTo($latest) === true
        );

        $overall = $current->firstWhere('scope', 'overall');

        if ($overall === null) {
            return null;
        }

        $line = static fn (VisitorAssessmentScore $s): ScoreLine => new ScoreLine(
            scope: (string) $s->scope,
            dimension: $s->dimension === null ? null : (string) $s->dimension,
            raw: (int) $s->raw_score,
            max: (int) $s->max_score,
            band: (string) $s->band,
        );

        return new Scorecard(
            overall: $line($overall),
            departments: $current->where('scope', 'department')
                ->mapWithKeys(fn (VisitorAssessmentScore $s): array => [(string) $s->dimension => $line($s)])
                ->all(),
            stages: $current->where('scope', 'stage')
                ->mapWithKeys(fn (VisitorAssessmentScore $s): array => [(string) $s->dimension => $line($s)])
                ->all(),
            schemeVersion: (string) $overall->scheme_version,
        );
    }

    /**
     * The newest OVERALL score for each of several assessments, for the leads
     * list.
     *
     * Here rather than in the component for the same reason storedScorecard()
     * is: "the current score" means "the newest computation", and a screen
     * that picked a row by any other rule would quietly disagree with the
     * detail page next to it. Two queries, no join - portable, and the
     * newest-wins rule is applied in one place.
     *
     * @param  array<int, int>  $assessmentIds
     * @return array<int, ScoreLine> keyed by assessment id
     */
    public function latestOverallScores(array $assessmentIds): array
    {
        if ($assessmentIds === []) {
            return [];
        }

        $rows = VisitorAssessmentScore::query()
            ->whereIn('visitor_assessment_id', $assessmentIds)
            ->where('scope', 'overall')
            ->orderByDesc('computed_at')
            ->orderByDesc('id')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row->visitor_assessment_id;

            // Ordered newest first, so the first one seen for an assessment is
            // the current one and later rows are superseded computations.
            if (array_key_exists($id, $out)) {
                continue;
            }

            $out[$id] = new ScoreLine(
                scope: (string) $row->scope,
                dimension: $row->dimension === null ? null : (string) $row->dimension,
                raw: (int) $row->raw_score,
                max: (int) $row->max_score,
                band: (string) $row->band,
            );
        }

        return $out;
    }

    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     */
    private function writeRatings(VisitorAssessment $assessment, $questions, RatingSheet $sheet): void
    {
        foreach ($questions as $question) {
            $rating = new VisitorAssessmentRating;
            $rating->forceFill([
                'visitor_assessment_id' => $assessment->getKey(),
                'visitor_assessment_question_id' => $question->getKey(),
                'rating' => $sheet->forQuestion($question),
            ])->save();
        }
    }

    private function writeScores(VisitorAssessment $assessment, Scorecard $scorecard): void
    {
        // One timestamp for the whole computation, so the thirteen rows of a
        // single scorecard are identifiable as one set rather than as thirteen
        // that happen to be near each other.
        $computedAt = now();

        VisitorAssessmentScore::writeThrough(function () use ($assessment, $scorecard, $computedAt): void {
            foreach ($scorecard->lines() as $line) {
                $score = new VisitorAssessmentScore;
                $score->forceFill([
                    'visitor_assessment_id' => $assessment->getKey(),
                    'scope' => $line->scope,
                    'dimension' => $line->dimension,
                    'raw_score' => $line->raw,
                    'max_score' => $line->max,
                    'band' => $line->band,
                    'scheme_version' => $scorecard->schemeVersion,
                    'computed_at' => $computedAt,
                ])->save();
            }
        });
    }
}

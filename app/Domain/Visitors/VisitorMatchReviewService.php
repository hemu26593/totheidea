<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\AuditAction;
use App\Enums\VisitorMatchDecision;
use App\Models\User;
use App\Models\VisitorAssessment;
use App\Models\VisitorMatchReview;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recording a person's verdict on a possible repeat (ADR-020).
 *
 * THE ONLY WRITER of visitor_match_reviews, and it writes NOTHING ELSE. In
 * particular it never touches the two assessments it is asked about: not a
 * flag, not a status, not a timestamp. An assessment is the record of what a
 * visitor said, and a staff conclusion about it is a different fact with a
 * different author - so it lives in a different row.
 *
 * NOT A MERGE. Confirming does not combine two leads, copy answers between
 * them, or retire either one. It records that they are the same business, and
 * the leads screen then shows the chain. Merging would destroy the thing that
 * makes a repeat interesting: two separate sittings to compare.
 *
 * A VERDICT CAN BE CHANGED, and the change is audited rather than hidden. One
 * row per pair, so the current verdict is unambiguous, and AuditLogger holds
 * what it was before.
 */
class VisitorMatchReviewService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Record (or change) the verdict on one pair.
     *
     * @throws InvalidArgumentException when asked to relate an assessment to
     *                                  itself, or to a later one
     */
    public function decide(
        VisitorAssessment $assessment,
        VisitorAssessment $matched,
        VisitorMatchDecision $decision,
        User $actor,
        ?string $note = null,
    ): VisitorMatchReview {
        if ($assessment->is($matched)) {
            throw new InvalidArgumentException('An assessment cannot be a repeat of itself.');
        }

        // The relation points backwards in time, always. Allowing it both ways
        // would let two assessments each claim to be the repeat of the other,
        // and no screen could then say which came first.
        if ($this->isNotEarlier($matched, $assessment)) {
            throw new InvalidArgumentException(
                'A repeat points at the EARLIER assessment. '
                .'This one was submitted after the assessment being reviewed.'
            );
        }

        return DB::transaction(function () use ($assessment, $matched, $decision, $actor, $note): VisitorMatchReview {
            $review = VisitorMatchReview::query()
                ->where('visitor_assessment_id', $assessment->getKey())
                ->where('matched_visitor_assessment_id', $matched->getKey())
                ->lockForUpdate()
                ->first();

            $previous = $review?->decision;

            $review ??= new VisitorMatchReview;

            $review->forceFill([
                'visitor_assessment_id' => $assessment->getKey(),
                'matched_visitor_assessment_id' => $matched->getKey(),
                'decision' => $decision->value,
                'decided_by' => $actor->getKey(),
                'decided_at' => now(),
                'note' => $note === null ? null : (trim($note) ?: null),
            ])->save();

            $this->audit->log(
                action: AuditAction::VisitorMatchReviewed,
                auditable: $review,
                oldValues: $previous === null ? null : ['decision' => $previous->value],
                newValues: [
                    'decision' => $decision->value,
                    'visitor_assessment_id' => (int) $assessment->getKey(),
                    'matched_visitor_assessment_id' => (int) $matched->getKey(),
                ],
                actor: $actor,
            );

            return $review->fresh();
        });
    }

    private function isNotEarlier(VisitorAssessment $earlier, VisitorAssessment $later): bool
    {
        $a = $earlier->submitted_at;
        $b = $later->submitted_at;

        if ($a === null || $b === null) {
            return (int) $earlier->getKey() > (int) $later->getKey();
        }

        if ($a->equalTo($b)) {
            return (int) $earlier->getKey() > (int) $later->getKey();
        }

        return $a->greaterThan($b);
    }
}

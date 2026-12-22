<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Models\VisitorAssessment;
use App\Models\VisitorMatchReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which earlier assessments an assessment is related to (ADR-020).
 *
 * READ-ONLY. Nothing here writes, and in particular nothing here writes to the
 * assessment it is asked about: a repeat is RECOGNISED, never recorded onto
 * the answers. That is what keeps a rating and a score as the visitor left
 * them while the leads screen still shows who has been here before.
 *
 * THE TWO RULES, and the reason they are not one rule:
 *
 *   SAME COMPANY + SAME EMAIL  ->  a repeat. One address at one company is
 *   one person; nobody needs to confirm it, so nothing is stored.
 *
 *   SAME COMPANY + SAME PHONE, DIFFERENT EMAIL  ->  a possible repeat. This
 *   is the owner who used a personal address the second time, OR it is two
 *   employees who share the office number. The data cannot tell those apart,
 *   so the resolver refuses to: it reports the candidates and a person
 *   decides.
 *
 * Company alone is never a match. Two employees of the same firm with
 * different addresses and different phones are two leads, which is correct -
 * a firm can have more than one person enquire.
 *
 * ALWAYS STRICTLY EARLIER. Ordered by submitted_at then id, and bounded by
 * this assessment's own id, so the third assessment from a business links to
 * the second rather than the first and a later one never attaches itself to
 * something that came after it.
 */
class RepeatAssessmentResolver
{
    public function resolve(VisitorAssessment $assessment): AssessmentMatches
    {
        $identity = $this->identityOf($assessment);

        $repeatOf = $identity->canMatchOnEmail()
            ? $this->precedingByEmail($assessment, $identity)
            : null;

        $possible = $identity->canMatchOnMobile()
            ? $this->precedingByMobile($assessment, $identity)
            : collect();

        return new AssessmentMatches(
            repeatOf: $repeatOf,
            possible: $this->withReviews($assessment, $possible),
            ordinal: $identity->canMatchOnEmail()
                ? $this->countUpTo($assessment, $identity)
                : 1,
        );
    }

    /**
     * Resolve matches for many assessments at once, for the leads list.
     *
     * Deliberately a loop over resolve() rather than a cleverer single query:
     * the list is paginated, so this is twenty-five bounded lookups on indexed
     * keys, and one implementation of the rules is worth more than the round
     * trips. If the list ever needs to be unpaginated, the fix is a projection
     * for the list - not a second definition of what a repeat is.
     *
     * @param  iterable<int, VisitorAssessment>  $assessments
     * @return array<int, AssessmentMatches> keyed by assessment id
     */
    public function resolveMany(iterable $assessments): array
    {
        $out = [];

        foreach ($assessments as $assessment) {
            $out[(int) $assessment->getKey()] = $this->resolve($assessment);
        }

        return $out;
    }

    /**
     * The keys stored with the row, or - for a row written before they
     * existed - derived from the contact details it holds.
     */
    private function identityOf(VisitorAssessment $assessment): VisitorIdentity
    {
        if ((string) $assessment->company_key !== '') {
            return VisitorIdentity::of(
                (string) $assessment->company_key,
                (string) $assessment->email_key,
                (string) $assessment->mobile_key,
            );
        }

        return VisitorIdentity::of(
            (string) $assessment->company_name,
            (string) $assessment->email,
            (string) $assessment->mobile,
        );
    }

    private function precedingByEmail(VisitorAssessment $assessment, VisitorIdentity $identity): ?VisitorAssessment
    {
        return $this->earlierThan($assessment)
            ->where('company_key', $identity->companyKey)
            ->where('email_key', $identity->emailKey)
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, VisitorAssessment>
     */
    private function precedingByMobile(VisitorAssessment $assessment, VisitorIdentity $identity): Collection
    {
        return $this->earlierThan($assessment)
            ->where('company_key', $identity->companyKey)
            ->where('mobile_key', $identity->mobileKey)
            // A different address is what makes it a QUESTION rather than a
            // fact; the same address is already covered by the repeat rule.
            ->where(function ($q) use ($identity): void {
                $q->where('email_key', '!=', $identity->emailKey)
                    ->orWhereNull('email_key');
            })
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();
    }

    /**
     * How many assessments this company and address have submitted, up to and
     * including this one.
     */
    private function countUpTo(VisitorAssessment $assessment, VisitorIdentity $identity): int
    {
        return 1 + $this->earlierThan($assessment)
            ->where('company_key', $identity->companyKey)
            ->where('email_key', $identity->emailKey)
            ->count();
    }

    /**
     * Everything submitted strictly before this assessment.
     *
     * submitted_at alone is not a total order - two assessments can share a
     * second - so the id breaks the tie, and the same ordering is used
     * everywhere a "preceding" assessment is chosen.
     *
     * @return Builder<VisitorAssessment>
     */
    private function earlierThan(VisitorAssessment $assessment)
    {
        $submittedAt = $assessment->submitted_at;
        $id = (int) $assessment->getKey();

        return VisitorAssessment::query()
            ->whereKeyNot($id)
            ->where(function ($q) use ($submittedAt, $id): void {
                $q->where('submitted_at', '<', $submittedAt)
                    ->orWhere(function ($q) use ($submittedAt, $id): void {
                        $q->where('submitted_at', '=', $submittedAt)
                            ->where('id', '<', $id);
                    });
            });
    }

    /**
     * Attach each candidate's verdict, if a person has recorded one.
     *
     * @param  Collection<int, VisitorAssessment>  $candidates
     * @return array<int, PossibleMatch>
     */
    private function withReviews(VisitorAssessment $assessment, Collection $candidates): array
    {
        if ($candidates->isEmpty()) {
            return [];
        }

        $reviews = VisitorMatchReview::query()
            ->where('visitor_assessment_id', $assessment->getKey())
            ->whereIn('matched_visitor_assessment_id', $candidates->modelKeys())
            ->get()
            ->keyBy('matched_visitor_assessment_id');

        return $candidates
            ->map(fn (VisitorAssessment $candidate): PossibleMatch => new PossibleMatch(
                assessment: $candidate,
                review: $reviews->get($candidate->getKey()),
            ))
            ->all();
    }
}

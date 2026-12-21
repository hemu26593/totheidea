<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Models\VisitorAssessment;

/**
 * What one assessment turned out to be related to (ADR-020).
 *
 * TWO KINDS OF RELATION, DELIBERATELY NOT MIXED:
 *
 *   repeatOf is a FACT - the immediately preceding assessment from the same
 *   normalised company and email. Derived on every read from the keys, never
 *   stored, never decided by anybody.
 *
 *   possible[] are QUESTIONS - earlier assessments from the same company and
 *   phone but a DIFFERENT email, each carrying whatever verdict a person has
 *   recorded. The verdict lives in its own table; this object only reports it.
 *
 * `previousNumber` exists so a chain reads correctly: the third assessment
 * from a business links to the second, not to the first, because "what changed
 * since last time" is the question a reviewer is actually asking.
 *
 * NONE OF THIS IS EVER RENDERED ON THE PUBLIC FORM. A visitor who discovers
 * that their company is already in the system has been told something about
 * the business that nobody authorised telling them.
 */
final readonly class AssessmentMatches
{
    /**
     * @param  array<int, PossibleMatch>  $possible
     * @param  int  $ordinal  Which assessment this is from this company+email: 1 for the first.
     */
    public function __construct(
        public ?VisitorAssessment $repeatOf,
        public array $possible,
        public int $ordinal,
    ) {}

    public static function none(): self
    {
        return new self(repeatOf: null, possible: [], ordinal: 1);
    }

    /**
     * A repeat by the deterministic rule, or one a person has confirmed.
     */
    public function isRepeat(): bool
    {
        return $this->repeatOf !== null || $this->confirmedMatch() !== null;
    }

    /**
     * A near-match nobody has ruled on yet.
     */
    public function awaitsReview(): bool
    {
        if ($this->repeatOf !== null) {
            return false;
        }

        foreach ($this->possible as $match) {
            if ($match->isUndecided()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The badge a screen shows, or null for a lead with no relations.
     *
     * A confirmed near-match reads as a repeat, because that is what the
     * person who looked at it decided it was.
     */
    public function label(): ?string
    {
        return match (true) {
            $this->isRepeat() => 'Repeat assessment',
            $this->awaitsReview() => 'Possible repeat',
            default => null,
        };
    }

    /**
     * The earlier assessment this one should link to.
     *
     * The deterministic repeat wins over a confirmed near-match: same company
     * AND same email is the stronger claim of the two.
     */
    public function linkedTo(): ?VisitorAssessment
    {
        return $this->repeatOf ?? $this->confirmedMatch();
    }

    /**
     * @return array<int, PossibleMatch>
     */
    public function undecided(): array
    {
        return array_values(array_filter(
            $this->possible,
            fn (PossibleMatch $m): bool => $m->isUndecided(),
        ));
    }

    private function confirmedMatch(): ?VisitorAssessment
    {
        foreach ($this->possible as $match) {
            if ($match->isConfirmed()) {
                return $match->assessment;
            }
        }

        return null;
    }
}

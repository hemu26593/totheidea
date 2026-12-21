<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Models\VisitorAssessment;
use App\Models\VisitorMatchReview;

/**
 * One earlier assessment that MIGHT be the same business, with whatever a
 * person has already concluded about it (ADR-020).
 *
 * The review is nullable because "nobody has looked yet" is the absence of a
 * verdict, not a verdict of its own.
 */
final readonly class PossibleMatch
{
    public function __construct(
        public VisitorAssessment $assessment,
        public ?VisitorMatchReview $review = null,
    ) {}

    public function isUndecided(): bool
    {
        return $this->review === null;
    }

    public function isConfirmed(): bool
    {
        return $this->review?->isConfirmed() === true;
    }

    public function isDismissed(): bool
    {
        return $this->review !== null && ! $this->review->isConfirmed();
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

/**
 * One line of a scorecard: a raw total, its denominator and its verdict.
 *
 * The raw total and the maximum are integers, because every rating is a whole
 * number from 0 to 5 and every total here is a sum of them. The percentage is
 * a METHOD, not a property: it is derived on demand and rounded only when it
 * is about to be shown, so nothing downstream can band, compare or store a
 * rounded figure by accident.
 */
final readonly class ScoreLine
{
    public function __construct(
        /** overall | department | stage */
        public string $scope,
        /** The department or stage name; null for the overall line. */
        public ?string $dimension,
        public int $raw,
        public int $max,
        /** A HealthBand, DepartmentPriority or StageInterpretation value. */
        public string $band,
    ) {}

    /**
     * For DISPLAY only. Never band, compare or store this.
     */
    public function percentage(int $precision = 1): float
    {
        if ($this->max <= 0) {
            return 0.0;
        }

        return round($this->raw / $this->max * 100, $precision);
    }

    public function label(): string
    {
        return $this->dimension ?? 'Overall';
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Charts;

use App\Domain\Visitors\Reporting\Deck\RankedDepartment;

/**
 * One bar: its label, its exact figure, and how far along the track it reaches.
 *
 * `fraction` is the TRUE share - raw over max - and may legitimately be 0.0.
 * `drawFraction` is what a renderer should actually fill, which is the same
 * number except that zero becomes a visible stub. Keeping both means no
 * renderer has to remember the stub rule, and a test can assert the true
 * fraction without the stub confusing it.
 */
final readonly class BarChartRow
{
    public function __construct(
        public string $label,
        public int $raw,
        public int $max,
        public string $band,
        public int $rank,
        public string $tieNote,
        public float $fraction,
    ) {}

    public static function fromRanked(RankedDepartment $ranked, int $max): self
    {
        $line = $ranked->line;
        $denominator = $max > 0 ? $max : $line->max;

        return new self(
            label: $ranked->name(),
            raw: $line->raw,
            max: $line->max,
            band: $line->band,
            rank: $ranked->rank,
            tieNote: $ranked->tieNote(),
            fraction: $denominator > 0 ? $line->raw / $denominator : 0.0,
        );
    }

    /**
     * What to fill, with a zero-score row still visible.
     */
    public function drawFraction(): float
    {
        return max(BarChartModel::MINIMUM_FRACTION, $this->fraction);
    }

    /**
     * "11 / 25" - the exact figure, printed on every bar.
     */
    public function score(): string
    {
        return $this->raw.' / '.$this->max;
    }

    /**
     * For display only, and never banded on. ScoreLine owns the rounding rule;
     * this restates it from the same integers rather than storing a result.
     */
    public function percentage(): float
    {
        return $this->max > 0 ? round($this->raw / $this->max * 100, 1) : 0.0;
    }
}

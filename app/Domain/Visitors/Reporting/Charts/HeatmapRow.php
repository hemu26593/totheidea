<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Charts;

use App\Domain\Visitors\Reporting\Deck\QuestionRow;

/**
 * One department's row of the heatmap, with its own total on the margin.
 *
 * The row total is the department's score out of 25 as the DOMAIN computed it,
 * read from the scorecard - not re-added from the cells. The cells happen to
 * sum to it, and a test asserts they do, but this row does not do that
 * arithmetic: the moment a renderer starts adding up what it is drawing, there
 * are two answers to the same question and only one of them was banded on.
 */
final readonly class HeatmapRow
{
    /**
     * @param  array<int, QuestionRow>  $cells  five, canonical stage order
     */
    public function __construct(
        public string $department,
        public array $cells,
        public int $raw,
        public int $max,
        public string $band,
    ) {}

    public function score(): string
    {
        return $this->raw.' / '.$this->max;
    }

    /**
     * The cell for one stage, or null if the instrument has no such pair.
     */
    public function cell(string $stage): ?QuestionRow
    {
        foreach ($this->cells as $cell) {
            if ($cell->stage === $stage) {
                return $cell;
            }
        }

        return null;
    }
}

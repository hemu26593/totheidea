<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

use App\Domain\Visitors\ScoreLine;

/**
 * One department's place in the ranking, with its ties stated.
 *
 * TIES ARE A FACT, NOT A SORTING NUISANCE. Two departments on 11 out of 25 are
 * equally weak, and a deck that prints one above the other has quietly told a
 * consultant which to raise first. Worse, the order would be whatever the sort
 * happened to do - stable in PHP 8, but nothing a reader can see or rely on.
 *
 * So tied departments SHARE a rank. Rank 1, rank 1, rank 3 - standard
 * competition ranking, the same convention a league table uses, where the
 * absent rank 2 is itself the signal that something was tied. `tiedWith` names
 * the others on the same score so an export can say "tied with Quality
 * Control" rather than leaving a reader to compare two numbers and work it
 * out.
 *
 * Within a tie, canonical department order is used for layout only, so the
 * output is deterministic and two renderings of one report agree. That is
 * presentation, not precedence, and `isTied` is what stops it being read as
 * precedence.
 */
final readonly class RankedDepartment
{
    /**
     * @param  array<int, string>  $tiedWith  other departments on the same raw score
     */
    public function __construct(
        public ScoreLine $line,
        /** 1 is weakest. Tied departments share a rank. */
        public int $rank,
        public array $tiedWith,
    ) {}

    public function name(): string
    {
        return (string) $this->line->dimension;
    }

    public function isTied(): bool
    {
        return $this->tiedWith !== [];
    }

    /**
     * "Tied with Quality Control" / "Tied with Quality Control and Finance &
     * Profitability", or an empty string when nothing is tied.
     */
    public function tieNote(): string
    {
        if ($this->tiedWith === []) {
            return '';
        }

        if (count($this->tiedWith) === 1) {
            return 'Tied with '.$this->tiedWith[0];
        }

        $all = $this->tiedWith;
        $last = array_pop($all);

        return 'Tied with '.implode(', ', $all).' and '.$last;
    }
}

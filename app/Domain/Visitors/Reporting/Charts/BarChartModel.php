<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Charts;

use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;

/**
 * THE RANKED DEPARTMENT BAR CHART, AS GEOMETRY AND LABELS - DRAWN TWICE.
 *
 * The PDF measures in points and the PowerPoint in EMU, so neither coordinate
 * system belongs here. What belongs here is everything the two renderers must
 * AGREE on: which departments, in what order, how long each bar is as a
 * fraction of the track, what number is printed on it, and which ties are
 * called out. Both then multiply those fractions by their own track length.
 *
 * That is the difference between two charts that look similar and two charts
 * that are the same chart. ADR-023 already paid for this lesson once with a
 * date formatted in two places.
 *
 * ONE SCALE, ALWAYS 0 TO 25, NEVER THE DATA'S OWN RANGE.
 *
 * A chart axed to its own minimum and maximum is the classic way to make a
 * small difference look like a landslide: seven departments scoring 18 to 22
 * would fill the full width and read as a catastrophe at the bottom end. The
 * denominator here is the department maximum the domain computed - 25 - so a
 * bar's length is its actual share of what was achievable, and two reports of
 * two different businesses can be laid side by side.
 *
 * A ZERO BAR IS STILL DRAWN.
 *
 * A department that scored 0 out of 25 has a bar of zero length, which renders
 * as nothing at all - indistinguishable from a department that is missing. So
 * every bar is drawn at least MINIMUM_FRACTION of the track: a visible stub
 * that says "this row exists and it scored zero". The printed figure next to
 * it is what carries the value; the stub only stops the row disappearing. It is
 * deliberately tiny, because a stub large enough to misread as a real score
 * would be worse than the problem it fixes.
 */
final readonly class BarChartModel
{
    /**
     * The shortest bar that is still visibly a bar. About one fiftieth of the
     * track - enough to see, too small to mistake for a score.
     */
    public const MINIMUM_FRACTION = 0.02;

    /**
     * @param  array<int, BarChartRow>  $rows  weakest first
     */
    private function __construct(
        public array $rows,
        public int $max,
        public string $title,
        public string $axisNote,
    ) {}

    public static function fromDeck(VisitorReportDeck $deck): self
    {
        $max = 0;

        foreach ($deck->figures->departments as $line) {
            $max = max($max, $line->max);
        }

        $rows = [];

        foreach ($deck->rankedDepartments as $ranked) {
            $rows[] = BarChartRow::fromRanked($ranked, $max);
        }

        return new self(
            rows: $rows,
            max: $max,
            title: 'Department scores, weakest first',
            axisNote: sprintf('Each department is scored out of %d. Bars share one scale.', $max),
        );
    }

    /**
     * Whether any two departments tie, which is what decides whether an export
     * prints the tie column at all.
     */
    public function hasTies(): bool
    {
        foreach ($this->rows as $row) {
            if ($row->tieNote !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The longest department name, for a renderer sizing its label gutter.
     *
     * "Inventory & Purchase Management" is 31 characters and it is the reason
     * this exists: a gutter sized for "Quality Control" clips it.
     */
    public function longestLabel(): int
    {
        $longest = 0;

        foreach ($this->rows as $row) {
            $longest = max($longest, mb_strlen($row->label));
        }

        return $longest;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Charts;

use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;

/**
 * THE 7x5 DEPARTMENT / STAGE HEATMAP.
 *
 * IT AGGREGATES NOTHING, AND THAT IS THE WHOLE POINT.
 *
 * The instrument carries exactly one question per department/stage pair -
 * HealthCheckScorer refuses to score anything else - so this grid is not a
 * summary of the 35 ratings. It IS the 35 ratings, arranged. Every cell prints
 * one business's answer to one question as the integer 0 to 5 that they gave
 * it. Nothing is averaged, nothing is rounded, no cell is interpolated, and
 * there is no cell without an answer: VisitorReportFigures refuses to assemble
 * an incomplete set.
 *
 * That is worth stating because a heatmap is normally where precision goes to
 * die. Here the grid and the raw data are the same thing, which means a reader
 * can check any cell against the reference section and the department
 * sections and find the identical number three times.
 *
 * ROWS ARE DEPARTMENTS, COLUMNS ARE STAGES, BOTH IN CANONICAL ORDER, so a
 * column reads as "how this business plans, across every department" and a row
 * as "how this department performs across the management cycle". A row total
 * is the department score out of 25 and a column total is the stage score out
 * of 35 - the two axes ADR-019 set up - and both are printed on the margins so
 * the grid reconciles with the rest of the report on its face.
 */
final readonly class HeatmapModel
{
    /**
     * @param  array<int, HeatmapRow>  $rows
     * @param  array<int, string>  $columns  stage names, canonical order
     * @param  array<int, array{stage: string, raw: int, max: int, band: string}>  $columnTotals
     */
    private function __construct(
        public array $rows,
        public array $columns,
        public array $columnTotals,
        public string $title,
        public string $shadingNote,
    ) {}

    public static function fromDeck(VisitorReportDeck $deck): self
    {
        $columns = VisitorReportDeck::stageColumns();

        $rows = [];

        foreach ($deck->grid() as $gridRow) {
            $department = (string) $gridRow['department'];
            $line = $deck->figures->departmentLine($department);

            $rows[] = new HeatmapRow(
                department: $department,
                cells: $gridRow['cells'],
                raw: $line?->raw ?? 0,
                max: $line?->max ?? 0,
                band: $line?->band ?? '',
            );
        }

        $columnTotals = [];

        foreach ($columns as $stage) {
            $line = $deck->figures->stageLine($stage);

            $columnTotals[] = [
                'stage' => $stage,
                'raw' => $line?->raw ?? 0,
                'max' => $line?->max ?? 0,
                'band' => $line?->band ?? '',
            ];
        }

        return new self(
            rows: $rows,
            columns: $columns,
            columnTotals: $columnTotals,
            title: 'Every rating, by department and management stage',
            shadingNote: ChartPalette::SHADING_NOTE,
        );
    }

    /**
     * Every cell, flattened - for the parity tests, which assert that the grid
     * and the department sections carry the same 35 integers.
     *
     * @return array<string, int> question reference => rating
     */
    public function ratingsByRef(): array
    {
        $ratings = [];

        foreach ($this->rows as $row) {
            foreach ($row->cells as $cell) {
                $ratings[$cell->ref] = $cell->rating;
            }
        }

        return $ratings;
    }

    public function cellCount(): int
    {
        $count = 0;

        foreach ($this->rows as $row) {
            $count += count($row->cells);
        }

        return $count;
    }
}

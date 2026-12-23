<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

use App\Domain\Reporting\Pdf\SimplePdfDocument;
use App\Domain\Visitors\Reporting\Charts\BarChartModel;
use App\Domain\Visitors\Reporting\Charts\ChartPalette;
use App\Domain\Visitors\Reporting\Charts\HeatmapModel;
use App\Domain\Visitors\Reporting\Deck\DepartmentSection;
use App\Domain\Visitors\Reporting\Deck\PriorityAction;
use App\Domain\Visitors\Reporting\Deck\QuestionRow;
use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Domain\Visitors\ScoreLine;
use App\Enums\ReportElementSource;
use App\Models\VisitorReportVersion;

/**
 * AN APPROVED VISITOR REPORT AS A MANAGEMENT DOCUMENT (ADR-023, ADR-026).
 *
 * THE SAME DECK AS THE POWERPOINT. Both read VisitorReportDeck, so the two
 * files carry the same scores, the same ranking, the same ties, the same
 * strongest-and-weakest picks and the same prose. Neither computes anything.
 * Where both have to FORMAT something the same way - a date, a tie note, a
 * score - that formatting lives on the deck or on the value object, not here:
 * ADR-023 records the release where a date formatted in two places printed two
 * ways.
 *
 * IT READS WITHOUT A PRESENTER, WHICH IS THE DIFFERENCE FROM THE DECK.
 *
 * The PowerPoint is spoken over; this is read alone, possibly months later,
 * possibly by somebody who was not in the meeting. So it carries what a
 * presenter would otherwise say: how to read the heatmap, what the bands mean,
 * why a tie matters, what the three provenance labels mean, and the full
 * wording of every question rather than the short labels the slides use. It is
 * longer than the deck on purpose.
 *
 * CHARTS ARE DRAWN, NOT EMBEDDED. The bar chart and the heatmap are rectangles
 * and text drawn straight into the content stream with the same geometry the
 * deck uses, because this PDF writer has no image support and the target host
 * has neither `ext-gd` nor `ext-zip`. Vector output is also what survives being
 * printed and photocopied, which is what happens to a document like this.
 *
 * PAGE BREAKS ARE DECIDED, NOT HOPED FOR. Every section that must not be split
 * asks keepTogether() for the space it needs first - a department whose score
 * sits at the bottom of one page and whose findings start the next is a
 * document that has to be read twice.
 */
class VisitorReportPdf
{
    private const BANNER_HEIGHT = 86.0;

    /** Row geometry for the drawn charts, in points. */
    private const BAR_ROW = 26.0;

    private const BAR_HEIGHT = 13.0;

    private const CELL_HEIGHT = 20.0;

    public function render(VisitorReportVersion $version): string
    {
        $figures = VisitorReportFigures::fromArray((array) $version->figures);
        $narrative = VisitorReportNarrative::fromArray((array) $version->content);
        $report = VisitorReportDeck::build($figures, $narrative);

        $pdf = new SimplePdfDocument;

        $this->banner($pdf, $report, $version);
        $this->howToRead($pdf, $report);
        $this->snapshot($pdf, $report);
        $this->barChart($pdf, $report);
        $this->heatmap($pdf, $report);

        foreach ($report->departments as $section) {
            $this->departmentSection($pdf, $section);
        }

        $this->stages($pdf, $report);
        $this->priorities($pdf, $report);
        $this->questionReference($pdf, $report);
        $this->provenance($pdf, $report, $version);

        $pdf->footer(
            sprintf(
                '%s  ·  %s  ·  %s  ·  Page #PAGE# of #PAGECOUNT#',
                $figures->businessName,
                $figures->instrumentTitle,
                ReportBrand::INTERNAL_ONLY,
            ),
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        return $pdf->render();
    }

    // --------------------------------------------------------------- cover

    private function banner(SimplePdfDocument $pdf, VisitorReportDeck $report, VisitorReportVersion $version): void
    {
        $figures = $report->figures;
        $top = $pdf->cursor();

        $pdf->rect(0, $top - self::BANNER_HEIGHT + 14, $pdf->pageWidth(), self::BANNER_HEIGHT, ReportBrand::toPdf(ReportBrand::BLACK));
        $pdf->rect(0, $top - self::BANNER_HEIGHT + 14, $pdf->pageWidth(), 3, ReportBrand::toPdf(ReportBrand::GOLD));

        $pdf->textAt($figures->instrumentTitle, $pdf->margin(), $top - 6, 9, false, ReportBrand::toPdf(ReportBrand::GOLD));
        $pdf->textAt($figures->businessName, $pdf->margin(), $top - 30, 19, true, ReportBrand::toPdf(ReportBrand::WHITE));
        $pdf->textAt(
            sprintf(
                'Assessment %s  ·  Report %s  ·  %s',
                $figures->readableAssessmentDate(),
                $version->label(),
                ReportBrand::SELF_REPORTED,
            ),
            $pdf->margin(),
            $top - 50,
            8.5,
            false,
            ReportBrand::toPdf(ReportBrand::GOLD),
        );

        $pdf->moveTo($top - self::BANNER_HEIGHT - 2);
        $pdf->gap(10);

        $pdf->paragraph($report->titleLine(), 12, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
    }

    /**
     * What a presenter would have said in the first thirty seconds.
     *
     * The deck does not need this; a document read alone does. It goes before
     * the figures rather than in an appendix, because a reader who meets the
     * heatmap before the key has already formed an impression of it.
     */
    private function howToRead(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $this->heading($pdf, 'How to read this report');

        $pdf->paragraph(
            sprintf(
                'A business answered %d questions about itself, each rated 0 to 5. The questions are '
                .'grouped two ways: into seven departments of five questions, each scored out of %d, '
                .'and into five management stages, each scored out of %d. Both groupings total the '
                .'same %d ratings, which is why the department scores and the stage scores each add '
                .'up to the overall figure.',
                count($report->questions),
                $report->figures->departments[0]->max ?? 25,
                $report->figures->stages[0]->max ?? 35,
                count($report->questions),
            ),
            9.5,
        );

        $pdf->gap(4);

        foreach (ReportElementSource::legendOrder() as $source) {
            $pdf->paragraph($source->legend(), 9, 10, null, ReportBrand::toPdf(ReportBrand::INK));
        }

        $pdf->gap(4);
        $pdf->paragraph(ChartPalette::SHADING_NOTE, 9, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));

        if ($report->formatNote() !== '') {
            $pdf->gap(4);
            $pdf->paragraph($report->formatNote(), 9, 0, null, ReportBrand::toPdf(ReportBrand::MUTED), true);
        }
    }

    // ------------------------------------------------------------ snapshot

    private function snapshot(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $this->heading($pdf, 'Executive snapshot');

        $overall = $report->overall();

        $pdf->keepTogether(78);

        $height = 54.0;
        $top = $pdf->cursor();

        $pdf->rect($pdf->margin(), $top - $height + 10, $pdf->usableWidth(), $height, ReportBrand::toPdf(ReportBrand::SAND));
        $pdf->rect($pdf->margin(), $top - $height + 10, 4, $height, ReportBrand::toPdf(ReportBrand::GOLD));

        $pdf->textAt('Overall business health', $pdf->margin() + 16, $top - 6, 9, false, ReportBrand::toPdf(ReportBrand::MUTED));
        $pdf->textAt($this->score($overall), $pdf->margin() + 16, $top - 30, 20, true, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->textAt('Band: '.$overall->band, $pdf->margin() + 150, $top - 30, 12, true, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->textAt(
            $this->percentage($overall).'% of the available score',
            $pdf->margin() + 300,
            $top - 30,
            9,
            false,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $weakest = $report->weakest(1)[0] ?? null;
        $strongest = $report->strongestDepartment();

        if ($weakest !== null && $strongest !== null) {
            $pdf->textAt(
                sprintf(
                    'Weakest: %s (%s%s)   ·   Strongest: %s (%s%s)',
                    $weakest->name(),
                    $this->score($weakest->line),
                    $weakest->isTied() ? ', tied' : '',
                    $strongest->name(),
                    $this->score($strongest->line),
                    $strongest->isTied() ? ', tied' : '',
                ),
                $pdf->margin() + 16,
                $top - 46,
                8.5,
                false,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );
        }

        $pdf->moveTo($top - $height - 4);
        $pdf->gap(8);

        if ($report->headline !== null) {
            $pdf->paragraph($report->headline, 11, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            $pdf->gap(3);
        }

        if ($report->overview !== null) {
            $this->sourceTag($pdf, ReportElementSource::Interpretation);
            $pdf->paragraph($report->overview, 9.5);
        }

        $this->bulletBlock($pdf, ReportBrand::HEADING_STRENGTHS, $report->strengths);
        $this->bulletBlock($pdf, ReportBrand::HEADING_RISKS, $report->risks);
    }

    // ----------------------------------------------------------- bar chart

    private function barChart(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $chart = BarChartModel::fromDeck($report);

        $this->heading($pdf, $chart->title);
        $pdf->paragraph($chart->axisNote, 9, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));
        $pdf->gap(6);

        // Each bar plus its tie line, in one block, so the chart is never cut
        // in half by a page break.
        $pdf->keepTogether(count($chart->rows) * self::BAR_ROW + 24);

        $labelWidth = 150.0;
        $valueWidth = 96.0;
        $trackLeft = $pdf->margin() + $labelWidth;
        $trackWidth = $pdf->usableWidth() - $labelWidth - $valueWidth;

        foreach ($chart->rows as $row) {
            $y = $pdf->cursor();
            $barTop = $y - self::BAR_HEIGHT;

            $pdf->textAt($row->label, $pdf->margin(), $barTop + 3.5, 8.5, true, ReportBrand::toPdf(ReportBrand::INK));

            $pdf->rect($trackLeft, $barTop, $trackWidth, self::BAR_HEIGHT, ReportBrand::toPdf(ReportBrand::SAND));
            $pdf->rect(
                $trackLeft,
                $barTop,
                $trackWidth * $row->drawFraction(),
                self::BAR_HEIGHT,
                ReportBrand::toPdf(ChartPalette::fillFor($this->barLevel($row->fraction))),
            );

            $pdf->textAt(
                $row->score().'  ·  '.$row->band,
                $trackLeft + $trackWidth + 8,
                $barTop + 3.5,
                8.5,
                true,
                ReportBrand::toPdf(ReportBrand::INK),
            );

            $pdf->moveTo($barTop - 2);

            if ($row->tieNote !== '') {
                $pdf->textAt(
                    $row->tieNote,
                    $trackLeft,
                    $pdf->cursor() - 6,
                    7,
                    false,
                    ReportBrand::toPdf(ReportBrand::MUTED),
                );
            }

            $pdf->moveTo($y - self::BAR_ROW);
        }

        $pdf->gap(8);
        $pdf->paragraph(
            sprintf(
                'Bars share one scale: the full track is %d, the highest a department can score. '
                .'Departments on the same score share a rank and are named as tied, because an order '
                .'between them would be an accident of sorting rather than a finding.',
                $chart->max,
            ),
            8.5,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );
    }

    // ------------------------------------------------------------- heatmap

    private function heatmap(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $map = HeatmapModel::fromDeck($report);

        $this->heading($pdf, $map->title);
        $pdf->paragraph(
            'Each cell is one question. This grid aggregates nothing: it is all '
            .count($report->questions).' ratings, laid out. A row totals that department out of '
            .($report->figures->departments[0]->max ?? 25).'; a column totals that stage out of '
            .($report->figures->stages[0]->max ?? 35).'.',
            9,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );
        $pdf->gap(6);

        $rowCount = count($map->rows) + 2;
        $pdf->keepTogether($rowCount * self::CELL_HEIGHT + 40);

        $labelWidth = 148.0;
        $totalWidth = 52.0;
        $cellWidth = ($pdf->usableWidth() - $labelWidth - $totalWidth) / max(1, count($map->columns));

        // Header
        $y = $pdf->cursor();
        $pdf->rect($pdf->margin(), $y - self::CELL_HEIGHT, $pdf->usableWidth(), self::CELL_HEIGHT, ReportBrand::toPdf(ReportBrand::BLACK));
        $pdf->textAt('Department', $pdf->margin() + 4, $y - self::CELL_HEIGHT + 6, 7.5, true, ReportBrand::toPdf(ReportBrand::GOLD));

        foreach ($map->columns as $index => $stage) {
            $pdf->textAt(
                $stage,
                $pdf->margin() + $labelWidth + $index * $cellWidth + 4,
                $y - self::CELL_HEIGHT + 6,
                7.5,
                true,
                ReportBrand::toPdf(ReportBrand::GOLD),
            );
        }

        $pdf->textAt(
            'Total',
            $pdf->margin() + $labelWidth + count($map->columns) * $cellWidth + 4,
            $y - self::CELL_HEIGHT + 6,
            7.5,
            true,
            ReportBrand::toPdf(ReportBrand::GOLD),
        );

        $pdf->moveTo($y - self::CELL_HEIGHT);

        foreach ($map->rows as $row) {
            $y = $pdf->cursor();
            $cellTop = $y - self::CELL_HEIGHT;

            $pdf->textAt($row->department, $pdf->margin() + 4, $cellTop + 6, 7.5, true, ReportBrand::toPdf(ReportBrand::INK));

            foreach ($map->columns as $index => $stage) {
                $cell = $row->cell($stage);
                $x = $pdf->margin() + $labelWidth + $index * $cellWidth;

                if ($cell === null) {
                    continue;
                }

                $pdf->rect($x, $cellTop, $cellWidth - 1.5, self::CELL_HEIGHT - 1.5, ReportBrand::toPdf(ChartPalette::fillFor($cell->rating)));
                $pdf->textAt(
                    (string) $cell->rating,
                    $x + $cellWidth / 2 - 3,
                    $cellTop + 6,
                    10,
                    true,
                    ReportBrand::toPdf(ChartPalette::inkFor($cell->rating)),
                );
            }

            $pdf->textAt(
                $row->score(),
                $pdf->margin() + $labelWidth + count($map->columns) * $cellWidth + 4,
                $cellTop + 6,
                7.5,
                true,
                ReportBrand::toPdf(ReportBrand::INK),
            );

            $pdf->moveTo($cellTop);
        }

        // Stage totals on the bottom margin.
        $y = $pdf->cursor();
        $cellTop = $y - self::CELL_HEIGHT;
        $pdf->rect($pdf->margin(), $cellTop, $pdf->usableWidth(), self::CELL_HEIGHT - 1.5, ReportBrand::toPdf(ReportBrand::SAND));
        $pdf->textAt('Stage total', $pdf->margin() + 4, $cellTop + 6, 7.5, true, ReportBrand::toPdf(ReportBrand::INK));

        foreach ($map->columnTotals as $index => $total) {
            $pdf->textAt(
                sprintf('%d / %d', (int) $total['raw'], (int) $total['max']),
                $pdf->margin() + $labelWidth + $index * $cellWidth + 4,
                $cellTop + 6,
                7.5,
                true,
                ReportBrand::toPdf(ReportBrand::INK),
            );
        }

        $pdf->textAt(
            $this->score($report->overall()),
            $pdf->margin() + $labelWidth + count($map->columns) * $cellWidth + 4,
            $cellTop + 6,
            7.5,
            true,
            ReportBrand::toPdf(ReportBrand::INK),
        );

        $pdf->moveTo($cellTop);
        $pdf->gap(10);

        $legend = [];

        foreach (ChartPalette::ratingLegend() as $entry) {
            $legend[] = sprintf('%d = %s', (int) $entry['rating'], (string) $entry['caption']);
        }

        $pdf->paragraph('Rating scale: '.implode(';  ', $legend).'.', 8.5, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));
    }

    // --------------------------------------------------------- departments

    private function departmentSection(SimplePdfDocument $pdf, DepartmentSection $section): void
    {
        // The heading, the score and the five rating rows have to land on one
        // page: splitting a score from the ratings it summarises makes a
        // reader turn back and forth to check one number. The prose below them
        // is allowed to flow, which is what keeps this from pushing a third of
        // a page of white space ahead of every department.
        $pdf->keepTogether(146);

        $this->heading($pdf, $section->name());

        $line = $section->line;

        $pdf->paragraph(
            sprintf(
                '%s  ·  %s%% of the available score  ·  Priority: %s',
                $this->score($line),
                $this->percentage($line),
                $line->band,
            ),
            10,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::INK),
            true,
        );

        $pdf->gap(5);

        foreach ($section->questions as $question) {
            $y = $pdf->cursor();
            $rowTop = $y - 16.0;

            $pdf->rect($pdf->margin(), $rowTop, 26, 14.5, ReportBrand::toPdf(ChartPalette::fillFor($question->rating)));
            $pdf->textAt(
                (string) $question->rating,
                $pdf->margin() + 10,
                $rowTop + 4,
                9,
                true,
                ReportBrand::toPdf(ChartPalette::inkFor($question->rating)),
            );

            $pdf->textAt(
                sprintf('%s  %s', $question->ref, $question->displayLabel()),
                $pdf->margin() + 34,
                $rowTop + 4,
                9,
                true,
                ReportBrand::toPdf(ReportBrand::INK),
            );

            $pdf->textAt(
                $question->stage,
                $pdf->margin() + 300,
                $rowTop + 4,
                8,
                false,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );

            $pdf->textAt(
                $question->score(),
                $pdf->margin() + $pdf->usableWidth() - 34,
                $rowTop + 4,
                8.5,
                false,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );

            $pdf->moveTo($rowTop - 2);
        }

        $pdf->gap(8);

        if ($section->isUniform()) {
            $pdf->paragraph('An even picture', 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            $pdf->paragraph($section->uniformNote(), 9);

            foreach ([$section->strengthNote, $section->gapNote] as $note) {
                if ($note !== null) {
                    $pdf->paragraph($note, 9);
                }
            }
        } else {
            $this->extremeBlock(
                $pdf,
                'Strongest observed practice',
                $section->strongest->ref,
                $section->strongest->displayLabel(),
                $section->strongest->score(),
                $section->strongestTieNote(),
                $section->strengthNote,
            );

            $this->extremeBlock(
                $pdf,
                'Most important gap',
                $section->gap->ref,
                $section->gap->displayLabel(),
                $section->gap->score(),
                $section->gapTieNote(),
                $section->gapNote,
            );
        }

        if ($section->findings !== []) {
            $pdf->gap(4);
            $pdf->paragraph(ReportBrand::HEADING_FINDINGS, 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);

            foreach ($section->findings as $finding) {
                $pdf->paragraph('•  '.$finding->observation, 9, 10);

                if ($finding->questionRefs !== []) {
                    $pdf->paragraph(
                        'Based on '.$finding->citation(),
                        8,
                        20,
                        null,
                        ReportBrand::toPdf(ReportBrand::MUTED),
                    );
                }
            }
        }

        if ($section->discussionQuestion !== null) {
            $pdf->gap(4);
            $pdf->paragraph('Ask in the meeting', 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            $pdf->paragraph('“'.$section->discussionQuestion.'”', 9, 10);
        }

        if ($section->nextAction !== null) {
            $pdf->gap(4);
            $pdf->paragraph(ReportBrand::HEADING_ACTIONS, 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            $pdf->paragraph($section->nextAction, 9, 10);

            if ($section->nextActionWhyNow !== null) {
                $pdf->paragraph('Why now: '.$section->nextActionWhyNow, 8.5, 10, null, ReportBrand::toPdf(ReportBrand::MUTED));
            }
        }

        if (! $section->isComplete()) {
            $pdf->gap(3);
            $pdf->paragraph(
                sprintf(
                    'This report predates the current format, so it carries no %s. The ratings and '
                    .'the score above are complete and unchanged; nothing has been generated to '
                    .'fill the gaps.',
                    implode(', ', $section->missingParts()),
                ),
                8,
                0,
                null,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );
        }
    }

    private function extremeBlock(
        SimplePdfDocument $pdf,
        string $heading,
        string $ref,
        string $label,
        string $score,
        string $tieNote,
        ?string $note,
    ): void {
        $pdf->gap(3);
        $pdf->paragraph($heading, 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
        $pdf->paragraph(sprintf('%s — %s (%s)', $ref, $label, $score), 9, 10);

        if ($tieNote !== '') {
            $pdf->paragraph($tieNote, 8, 10, null, ReportBrand::toPdf(ReportBrand::MUTED));
        }

        if ($note !== null) {
            $pdf->paragraph($note, 9, 10);
        }
    }

    // -------------------------------------------------------------- stages

    private function stages(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $this->heading($pdf, ReportBrand::HEADING_STAGES);

        $pdf->paragraph(
            'A stage takes one question from each of the seven departments, so a stage score says '
            .'how consistently the business does that part of the management cycle wherever it '
            .'appears.',
            9,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $pdf->gap(5);

        foreach ($report->stages as $line) {
            $stage = (string) $line->dimension;

            $pdf->keepTogether(46);
            $pdf->paragraph(
                sprintf('%s — %s  ·  %s', $stage, $this->score($line), $line->band),
                9.5,
                0,
                null,
                ReportBrand::toPdf(ReportBrand::INK),
                true,
            );

            $summary = $report->stageSummaries[$stage] ?? null;

            if ($summary !== null) {
                $pdf->paragraph($summary, 9, 10);
            }

            $pdf->gap(3);
        }
    }

    // ---------------------------------------------------------- priorities

    private function priorities(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $this->heading($pdf, ReportBrand::HEADING_PRIORITIES);

        if ($report->priorityActions === []) {
            $pdf->paragraph($report->formatNote(), 9, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));

            return;
        }

        $pdf->paragraph(
            'Three things to work on first. The evidence is calculated from the answers given; the '
            .'reasoning is AI interpretation; the owner, first step and follow-up are proposals for '
            .'discussion, not commitments, and carry no target figure.',
            9,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $pdf->gap(6);

        foreach ($report->priorityActions as $index => $action) {
            $this->prioritySection($pdf, $report, $action, $index + 1);
        }
    }

    private function prioritySection(
        SimplePdfDocument $pdf,
        VisitorReportDeck $report,
        PriorityAction $action,
        int $number,
    ): void {
        $pdf->keepTogether(150);

        $y = $pdf->cursor();
        $pdf->rect($pdf->margin(), $y - 20, 20, 18, ReportBrand::toPdf(ReportBrand::GOLD));
        $pdf->textAt((string) $number, $pdf->margin() + 7, $y - 15, 11, true, ReportBrand::toPdf(ReportBrand::BLACK));
        $pdf->textAt($action->question, $pdf->margin() + 28, $y - 15, 10.5, true, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->moveTo($y - 24);
        $pdf->gap(4);

        $this->sourceTag($pdf, ReportElementSource::Calculated);

        if ($action->hasEvidence()) {
            $pdf->paragraph('Assessment evidence: '.$action->citation(), 9, 10, null, ReportBrand::toPdf(ReportBrand::INK), true);

            foreach ($action->evidenceRefs as $ref) {
                $question = $this->questionByRef($report, $ref);

                if ($question === null) {
                    continue;
                }

                $pdf->paragraph(
                    sprintf('•  %s %s — rated %s', $ref, $question->displayLabel(), $question->score()),
                    8.5,
                    20,
                );
            }
        } else {
            $pdf->paragraph('No evidence references are recorded for this report.', 9, 10, null, ReportBrand::toPdf(ReportBrand::MUTED));
        }

        $this->sourceTag($pdf, ReportElementSource::Interpretation);
        $pdf->paragraph($action->why, 9, 10);

        $proposals = [
            ['Suggested owner', $action->ownerRole],
            ['First step', $action->firstStep],
            ['How to tell it worked', $action->followUpMeasure],
        ];

        $hasProposal = false;

        foreach ($proposals as [, $value]) {
            $hasProposal = $hasProposal || $value !== null;
        }

        if ($hasProposal) {
            $this->sourceTag($pdf, ReportElementSource::ProposedTarget);

            foreach ($proposals as [$caption, $value]) {
                if ($value === null) {
                    continue;
                }

                $pdf->paragraph($caption.': '.$value, 9, 10);
            }
        } else {
            $pdf->paragraph(
                'This report was approved before the current format, so no owner, first step or '
                .'follow-up measure was drafted for it.',
                8.5,
                10,
                null,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );
        }

        $pdf->gap(8);
    }

    // ----------------------------------------------------------- reference

    /**
     * Every question in full.
     *
     * The slides and the department sections use two-to-four word labels, and a
     * label is a convenience, not a record. A reader who wants to know exactly
     * what the business was asked - and anyone checking a finding against its
     * citation - needs the sentence, so the sentences are all here, in
     * instrument order, each with the rating it received.
     */
    private function questionReference(SimplePdfDocument $pdf, VisitorReportDeck $report): void
    {
        $pdf->breakPage();
        $this->heading($pdf, 'The questions as asked');

        $pdf->paragraph(
            sprintf(
                'All %d questions of %s version %d, in the order they were asked, with the rating '
                .'this business gave each one. The short labels used earlier in this report are '
                .'abbreviations of these sentences.',
                count($report->questions),
                $report->figures->instrumentTitle,
                $report->figures->instrumentVersionNumber,
            ),
            9,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $pdf->gap(6);

        $department = null;

        foreach ($report->questions as $question) {
            if ($question->department !== $department) {
                $department = $question->department;
                $pdf->keepTogether(60);
                $pdf->gap(5);
                $pdf->paragraph($department, 10, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            }

            $pdf->keepTogether(34);

            $y = $pdf->cursor();
            $rowTop = $y - 13.0;

            $pdf->rect($pdf->margin(), $rowTop, 22, 12, ReportBrand::toPdf(ChartPalette::fillFor($question->rating)));
            $pdf->textAt(
                (string) $question->rating,
                $pdf->margin() + 8,
                $rowTop + 3,
                8.5,
                true,
                ReportBrand::toPdf(ChartPalette::inkFor($question->rating)),
            );
            $pdf->textAt($question->ref, $pdf->margin() + 28, $rowTop + 3, 8.5, true, ReportBrand::toPdf(ReportBrand::INK));
            $pdf->textAt($question->stage, $pdf->margin() + 58, $rowTop + 3, 7.5, false, ReportBrand::toPdf(ReportBrand::MUTED));

            $pdf->moveTo($rowTop + 13);
            $pdf->paragraph($question->text, 8.5, 108);
            $pdf->gap(2);
        }
    }

    // ---------------------------------------------------------- provenance

    private function provenance(SimplePdfDocument $pdf, VisitorReportDeck $report, VisitorReportVersion $version): void
    {
        $figures = $report->figures;

        $pdf->keepTogether(170);
        $this->heading($pdf, 'Provenance and limits');

        $facts = [
            'Business: '.$figures->businessName,
            'Assessment date: '.$figures->readableAssessmentDate(),
            'Instrument: '.$figures->instrumentTitle.' version '.$figures->instrumentVersionNumber,
            'Scoring scheme: '.$figures->schemeVersion,
            'Report version: '.$version->label(),
            'Written by: '.($version->provider ?? 'unknown provider').' '.($version->model_identifier ?? ''),
        ];

        foreach ($facts as $fact) {
            $pdf->paragraph('•  '.$fact, 9, 10);
        }

        $pdf->gap(6);

        foreach (ReportElementSource::legendOrder() as $source) {
            $pdf->paragraph($source->label(), 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
            $pdf->paragraph($source->legend(), 9, 10);
        }

        $pdf->gap(6);
        $pdf->paragraph('Limits', 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
        $pdf->paragraph($figures->caveat, 9, 10, null, ReportBrand::toPdf(ReportBrand::MUTED));
        $pdf->paragraph(
            'No figure in this report is a financial estimate, a saving, a return on investment or '
            .'an industry benchmark. None was calculated and none is implied. The assessment is '
            .'self-reported by the business and has not been audited.',
            9,
            10,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        if ($report->formatNote() !== '') {
            $pdf->paragraph($report->formatNote(), 9, 10, null, ReportBrand::toPdf(ReportBrand::MUTED));
        }

        $pdf->gap(6);
        $pdf->paragraph(ReportBrand::INTERNAL_ONLY, 9, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
    }

    // ------------------------------------------------------------- helpers

    /**
     * @param  array<int, string>  $items
     */
    private function bulletBlock(SimplePdfDocument $pdf, string $heading, array $items): void
    {
        if ($items === []) {
            return;
        }

        $pdf->gap(5);
        $pdf->paragraph($heading, 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);

        foreach ($items as $item) {
            $pdf->paragraph('•  '.$item, 9, 10);
        }
    }

    private function heading(SimplePdfDocument $pdf, string $text): void
    {
        $pdf->keepTogether(46);
        $pdf->gap(12);
        $pdf->text($text, 12.5, true, 0, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->rule();
        $pdf->gap(4);
    }

    private function sourceTag(SimplePdfDocument $pdf, ReportElementSource $source): void
    {
        $pdf->gap(3);
        $pdf->text(strtoupper($source->label()), 7, true, 0, ReportBrand::toPdf(ReportBrand::MUTED));
    }

    private function barLevel(float $fraction): int
    {
        return max(0, min(5, (int) round($fraction * 5)));
    }

    private function questionByRef(VisitorReportDeck $report, string $ref): ?QuestionRow
    {
        foreach ($report->questions as $question) {
            if ($question->ref === $ref) {
                return $question;
            }
        }

        return null;
    }

    private function score(ScoreLine $line): string
    {
        return $line->raw.' / '.$line->max;
    }

    private function percentage(ScoreLine $line): string
    {
        return rtrim(rtrim(number_format($line->percentage(), 1), '0'), '.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

use App\Domain\Reporting\Pdf\SimplePdfDocument;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Domain\Visitors\ScoreLine;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorReportVersion;

/**
 * An approved visitor report as a branded, paginated PDF (ADR-023).
 *
 * PRESENTATION ONLY. It performs no arithmetic, reads no model and touches no
 * database. Every figure comes from VisitorReportFigures - the snapshot taken
 * when the draft was requested - and every word from the validated narrative,
 * so this file and the PowerPoint beside it cannot show different numbers or
 * different wording. The single exception is percentage(), which ScoreLine
 * derives for display from the integer it was banded on; it is rounded here
 * and stored nowhere.
 *
 * NOTHING IS TRUNCATED. The brief asks for long names and long
 * recommendations to be handled without clipping, so every long string is
 * WRAPPED - a company name across the banner, a recommendation across a
 * column - and the page breaks where it must. The customer-report renderer
 * truncates cells to keep a monospaced grid; that trade is wrong here, where
 * the clipped half of a recommendation is the half a consultant needed.
 *
 * DEPARTMENTS AND STAGES ARE RENDERED IN THE FIGURES' CANONICAL ORDER and each
 * narrative block is looked up by name. So a model that answered in some other
 * order still produces a report in the instrument's order, and a department
 * whose block is somehow missing prints its scores with a plain note rather
 * than silently shifting every heading by one.
 */
class VisitorReportPdf
{
    private const BANNER_HEIGHT = 86.0;

    public function render(VisitorReportVersion $version): string
    {
        $figures = VisitorReportFigures::fromArray((array) $version->figures);
        $narrative = VisitorReportNarrative::fromArray((array) $version->content);

        $pdf = new SimplePdfDocument;

        $pdf->footer(
            sprintf(
                '%s  |  %s  |  Report %s  |  Page {page} of {pages}',
                ReportBrand::INTERNAL_ONLY,
                ReportBrand::SELF_REPORTED,
                $version->label(),
            ),
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $this->banner($pdf, $figures, $version);
        $this->overallPanel($pdf, $figures);
        $this->executiveSummary($pdf, $narrative);
        $this->departments($pdf, $figures, $narrative);
        $this->stages($pdf, $figures, $narrative);
        $this->priorities($pdf, $narrative);
        $this->provenance($pdf, $figures, $version);

        return $pdf->render();
    }

    /**
     * The black band, the gold rule under it, and who this is about.
     *
     * The business name is added LOCALLY - it never left this application, and
     * the prose below it was written without it.
     */
    private function banner(SimplePdfDocument $pdf, VisitorReportFigures $figures, VisitorReportVersion $version): void
    {
        $top = $pdf->pageHeight();
        $margin = $pdf->margin();

        $pdf->rect(0, $top - self::BANNER_HEIGHT, $pdf->pageWidth(), self::BANNER_HEIGHT, ReportBrand::toPdf(ReportBrand::BLACK));
        $pdf->rect(0, $top - self::BANNER_HEIGHT - 3, $pdf->pageWidth(), 3, ReportBrand::toPdf(ReportBrand::GOLD));

        $pdf->textAt(
            $figures->instrumentTitle,
            $margin,
            $top - 34,
            14,
            true,
            ReportBrand::toPdf(ReportBrand::WHITE),
        );

        $pdf->textAt(
            sprintf(
                'Instrument version %d  |  Scoring scheme %s  |  Report %s',
                $figures->instrumentVersionNumber,
                $figures->schemeVersion,
                $version->label(),
            ),
            $margin,
            $top - 52,
            9,
            false,
            ReportBrand::toPdf(ReportBrand::GOLD),
        );

        $pdf->textAt(
            ReportBrand::INTERNAL_ONLY,
            $margin,
            $top - 68,
            8,
            false,
            ReportBrand::toPdf(ReportBrand::GOLD),
        );

        $pdf->moveTo($top - self::BANNER_HEIGHT - 28);

        // Wrapped, not truncated: a long trading name is common and a report
        // that cuts one in half looks like it was made for somebody else.
        $pdf->paragraph(
            $figures->businessName,
            16,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::INK),
            true,
        );

        $details = array_filter([
            $figures->assessmentDate === '' ? null : 'Assessed '.$figures->readableAssessmentDate(),
            ...array_map(
                static fn (string $key, string $value): string => ucfirst(str_replace('_', ' ', $key)).': '.$value,
                array_keys($figures->profile),
                array_values($figures->profile),
            ),
        ]);

        if ($details !== []) {
            $pdf->paragraph(implode('   |   ', $details), 9, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));
        }

        $pdf->gap(4);
    }

    /**
     * The headline figure, in a panel so it is the first thing read.
     */
    private function overallPanel(SimplePdfDocument $pdf, VisitorReportFigures $figures): void
    {
        $pdf->keepTogether(64);
        $pdf->gap(4);

        $height = 48.0;
        $top = $pdf->cursor();

        $pdf->rect($pdf->margin(), $top - $height + 10, $pdf->usableWidth(), $height, ReportBrand::toPdf(ReportBrand::SAND));
        $pdf->rect($pdf->margin(), $top - $height + 10, 4, $height, ReportBrand::toPdf(ReportBrand::GOLD));

        $pdf->textAt(
            'Overall business health',
            $pdf->margin() + 16,
            $top - 6,
            9,
            false,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $pdf->textAt(
            sprintf('%d / %d', $figures->overall->raw, $figures->overall->max),
            $pdf->margin() + 16,
            $top - 28,
            20,
            true,
            ReportBrand::toPdf(ReportBrand::INK),
        );

        $pdf->textAt(
            sprintf('Band: %s', $figures->overall->band),
            $pdf->margin() + 150,
            $top - 28,
            12,
            true,
            ReportBrand::toPdf(ReportBrand::INK),
        );

        $pdf->textAt(
            // Derived for display, from the integer the band was computed on.
            sprintf('%s%% of the available score', $this->percentage($figures->overall)),
            $pdf->margin() + 300,
            $top - 28,
            9,
            false,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );

        $pdf->moveTo($top - $height - 4);
        $pdf->gap(6);
        $pdf->paragraph($figures->caveat, 8, 0, null, ReportBrand::toPdf(ReportBrand::MUTED));
    }

    private function executiveSummary(SimplePdfDocument $pdf, VisitorReportNarrative $narrative): void
    {
        $this->heading($pdf, ReportBrand::HEADING_OVERVIEW);

        $pdf->paragraph($narrative->headline(), 11, 0, null, ReportBrand::toPdf(ReportBrand::INK), true);
        $pdf->gap(4);
        $pdf->paragraph($narrative->overview(), 9.5, 0, null, ReportBrand::toPdf(ReportBrand::INK));

        $this->bulletBlock($pdf, ReportBrand::HEADING_STRENGTHS, $narrative->strengths());
        $this->bulletBlock($pdf, ReportBrand::HEADING_RISKS, $narrative->risks());
    }

    /**
     * Seven departments, each with its score, its priority, its findings and
     * its actions.
     */
    private function departments(
        SimplePdfDocument $pdf,
        VisitorReportFigures $figures,
        VisitorReportNarrative $narrative,
    ): void {
        $this->heading($pdf, ReportBrand::HEADING_DEPARTMENTS);

        foreach (HealthCheckDepartment::cases() as $department) {
            $line = $figures->departmentLine($department->value);

            if ($line === null) {
                continue;
            }

            // A heading alone at the foot of a page helps nobody.
            $pdf->keepTogether(90);
            $pdf->gap(6);

            $pdf->rect($pdf->margin(), $pdf->cursor() - 2, $pdf->usableWidth(), 18, ReportBrand::toPdf(ReportBrand::SAND));

            $pdf->text($department->value, 11, true, 6, ReportBrand::toPdf(ReportBrand::INK));
            $pdf->gap(2);
            $pdf->text(
                sprintf(
                    '%d / %d   -   Priority: %s   -   %s%%',
                    $line->raw,
                    $line->max,
                    $line->band,
                    $this->percentage($line),
                ),
                9,
                true,
                6,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );

            $block = $narrative->department($department->value);

            if ($block === null) {
                // Rendered rather than hidden: the figures are authoritative
                // and stand on their own, and a silent gap would read as
                // "nothing to say about this department".
                $pdf->gap(2);
                $pdf->paragraph(
                    'No written interpretation was recorded for this department.',
                    9,
                    6,
                    null,
                    ReportBrand::toPdf(ReportBrand::MUTED),
                );

                continue;
            }

            $pdf->gap(4);
            $pdf->text(ReportBrand::HEADING_FINDINGS, 9, true, 6, ReportBrand::toPdf(ReportBrand::INK));

            foreach ((array) ($block['findings'] ?? []) as $finding) {
                $refs = array_map(strval(...), (array) ($finding['question_refs'] ?? []));

                $pdf->paragraph(
                    '- '.(string) ($finding['observation'] ?? ''),
                    9,
                    12,
                    null,
                    ReportBrand::toPdf(ReportBrand::INK),
                );

                if ($refs !== []) {
                    // The citations are printed, because a consultant reading
                    // a finding in a meeting needs to know which answers it
                    // rests on - and because a printed reference is how a
                    // wrong one gets noticed.
                    $pdf->text(
                        'Based on '.implode(', ', $refs),
                        8,
                        false,
                        16,
                        ReportBrand::toPdf(ReportBrand::MUTED),
                    );
                }
            }

            $pdf->gap(3);
            $pdf->text(ReportBrand::HEADING_ACTIONS, 9, true, 6, ReportBrand::toPdf(ReportBrand::INK));

            foreach ((array) ($block['actions'] ?? []) as $action) {
                $pdf->paragraph(
                    '- '.(string) ($action['action'] ?? ''),
                    9,
                    12,
                    null,
                    ReportBrand::toPdf(ReportBrand::INK),
                );
                $pdf->paragraph(
                    'Why now: '.(string) ($action['why_now'] ?? ''),
                    8,
                    16,
                    null,
                    ReportBrand::toPdf(ReportBrand::MUTED),
                );
            }
        }
    }

    private function stages(
        SimplePdfDocument $pdf,
        VisitorReportFigures $figures,
        VisitorReportNarrative $narrative,
    ): void {
        $this->heading($pdf, ReportBrand::HEADING_STAGES);

        foreach (ProductivityStage::cases() as $stage) {
            $line = $figures->stageLine($stage->value);

            if ($line === null) {
                continue;
            }

            $pdf->keepTogether(56);
            $pdf->gap(4);

            $pdf->text(
                sprintf(
                    '%s   -   %d / %d   -   %s',
                    $stage->value,
                    $line->raw,
                    $line->max,
                    $line->band,
                ),
                10,
                true,
                0,
                ReportBrand::toPdf(ReportBrand::INK),
            );

            $block = $narrative->stage($stage->value);

            $pdf->paragraph(
                $block === null
                    ? 'No written interpretation was recorded for this stage.'
                    : (string) ($block['summary'] ?? ''),
                9,
                6,
                null,
                ReportBrand::toPdf($block === null ? ReportBrand::MUTED : ReportBrand::INK),
            );
        }
    }

    private function priorities(SimplePdfDocument $pdf, VisitorReportNarrative $narrative): void
    {
        $this->heading($pdf, ReportBrand::HEADING_PRIORITIES);

        $number = 0;

        foreach ($narrative->consultationPriorities as $priority) {
            $number++;

            $pdf->keepTogether(48);
            $pdf->gap(3);

            $pdf->paragraph(
                $number.'. '.(string) ($priority['question'] ?? ''),
                10,
                0,
                null,
                ReportBrand::toPdf(ReportBrand::INK),
                true,
            );
            $pdf->paragraph(
                (string) ($priority['why'] ?? ''),
                9,
                12,
                null,
                ReportBrand::toPdf(ReportBrand::MUTED),
            );
        }
    }

    /**
     * Who asked for this interpretation, who approved it, and what wrote it.
     *
     * On the file rather than only in the database, because the file is the
     * thing that travels and the question "which version is this and who
     * signed it off" is asked of the file.
     */
    private function provenance(SimplePdfDocument $pdf, VisitorReportFigures $figures, VisitorReportVersion $version): void
    {
        $pdf->keepTogether(90);
        $pdf->gap(10);
        $pdf->rule();
        $pdf->gap(2);

        $pdf->text('How this report was produced', 9, true, 0, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->gap(2);

        $approval = $version->approval;

        foreach (array_filter([
            'Report version: '.$version->label(),
            'Drafting: '.$version->initiation?->label(),
            $version->requestedBy === null ? null : 'Requested by: '.$version->requestedBy->email,
            $approval?->decidedBy === null ? null : 'Approved by: '.$approval->decidedBy->email,
            $approval?->decided_at === null ? null : 'Approved on: '.$approval->decided_at->format('d M Y H:i'),
            'Written by: '.trim(($version->provider ?? 'unknown provider').' '.($version->model_identifier ?? '')),
            'Prompt version: '.$version->prompt_version,
            'Figures: calculated by this application, scoring scheme '.$figures->schemeVersion,
        ]) as $row) {
            $pdf->text($row, 8, false, 6, ReportBrand::toPdf(ReportBrand::MUTED));
        }

        $pdf->gap(4);
        $pdf->paragraph(
            'The written interpretation in this report was drafted by a language model from the '
            .'ratings and the calculated figures above, and approved by the person named. Every '
            .'score, band and priority was calculated by this application and is not the model\'s. '
            .$figures->caveat,
            8,
            0,
            null,
            ReportBrand::toPdf(ReportBrand::MUTED),
        );
    }

    /**
     * @param  array<int, string>  $items
     */
    private function bulletBlock(SimplePdfDocument $pdf, string $heading, array $items): void
    {
        if ($items === []) {
            return;
        }

        $pdf->keepTogether(48);
        $pdf->gap(6);
        $pdf->text($heading, 10, true, 0, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->gap(2);

        foreach ($items as $item) {
            $pdf->paragraph('- '.$item, 9, 8, null, ReportBrand::toPdf(ReportBrand::INK));
        }
    }

    private function heading(SimplePdfDocument $pdf, string $text): void
    {
        $pdf->keepTogether(54);
        $pdf->gap(12);
        $pdf->text($text, 13, true, 0, ReportBrand::toPdf(ReportBrand::INK));
        $pdf->gap(1);
        $pdf->rect($pdf->margin(), $pdf->cursor() + 6, 48, 2.5, ReportBrand::toPdf(ReportBrand::GOLD));
        $pdf->gap(6);
    }

    /**
     * For display only, as ScoreLine insists. Never banded, compared or stored.
     */
    private function percentage(ScoreLine $line): string
    {
        return rtrim(rtrim(number_format($line->percentage(), 1, '.', ''), '0'), '.');
    }
}

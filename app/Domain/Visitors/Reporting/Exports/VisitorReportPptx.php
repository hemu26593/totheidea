<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Domain\Visitors\ScoreLine;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorReportVersion;

/**
 * An approved visitor report as a .pptx a consultant can present from
 * (ADR-023).
 *
 * THE SAME NUMBERS AND THE SAME WORDS AS THE PDF. Both read
 * VisitorReportFigures and the validated narrative off the same approved
 * version; neither computes anything. A figure that appeared in one and not
 * the other would mean somebody in a meeting is reading from a different report
 * than the one that was signed off.
 *
 * EDITABLE, NOT A RENDERING. Every heading and sentence is a real text run and
 * every scorecard is a real table, so staff can retype a recommendation, drop
 * a slide, or add their own before the meeting. That is what the export is
 * for.
 *
 * ONE SLIDE PER DEPARTMENT, because a consultation works through them one at a
 * time, and because seven departments of findings and actions on one slide is
 * not a slide. The findings and actions go in a TABLE: PowerPoint grows a
 * table row to fit its text when the file is opened, so a long recommendation
 * makes the table taller instead of vanishing under the bottom edge.
 *
 * DEPARTMENTS AND STAGES IN THE FIGURES' CANONICAL ORDER, each narrative block
 * looked up by name - so the deck follows the instrument whatever order the
 * model answered in.
 */
class VisitorReportPptx
{
    /** Slide geometry, in inches, so the layout can be read. */
    private const MARGIN = 0.6;

    private const CONTENT_WIDTH = 12.133;

    private const BANNER_HEIGHT = 1.35;

    public function render(VisitorReportVersion $version): string
    {
        $figures = VisitorReportFigures::fromArray((array) $version->figures);
        $narrative = VisitorReportNarrative::fromArray((array) $version->content);

        $deck = new PresentationPackage(sprintf(
            '%s - %s (%s)',
            $figures->businessName,
            $figures->instrumentTitle,
            $version->label(),
        ));

        $this->titleSlide($deck, $figures, $version);
        $this->summarySlide($deck, $figures, $narrative);
        $this->departmentScorecardSlide($deck, $figures);

        foreach (HealthCheckDepartment::cases() as $department) {
            $this->departmentSlide($deck, $figures, $narrative, $department);
        }

        $this->stageSlide($deck, $figures, $narrative);
        $this->prioritiesSlide($deck, $narrative);
        $this->provenanceSlide($deck, $figures, $version);

        return $deck->render();
    }

    private function titleSlide(PresentationPackage $deck, VisitorReportFigures $figures, VisitorReportVersion $version): void
    {
        $shapes = [];

        // A black slide with the gold rule: the brand, and a cover that reads
        // as a document rather than a default template.
        $shapes[] = $deck->rectangle(0, 0, PresentationPackage::SLIDE_WIDTH, PresentationPackage::SLIDE_HEIGHT, ReportBrand::BLACK);
        $shapes[] = $deck->rectangle(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(2.55),
            PresentationPackage::inches(1.6),
            PresentationPackage::inches(0.06),
            ReportBrand::GOLD,
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.0),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(1.4),
            [
                ['text' => $figures->instrumentTitle, 'size' => 2000, 'bold' => true, 'colour' => ReportBrand::GOLD, 'space' => 0],
                ['text' => ReportBrand::INTERNAL_ONLY, 'size' => 1100, 'colour' => ReportBrand::WHITE],
            ],
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(2.9),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(1.8),
            [
                // The business name is added locally. It never left this
                // application, and the prose in this deck was written without it.
                ['text' => $figures->businessName, 'size' => 3600, 'bold' => true, 'colour' => ReportBrand::WHITE, 'space' => 0],
                ['text' => $this->subtitle($figures), 'size' => 1200, 'colour' => ReportBrand::GOLD],
            ],
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(4.9),
            PresentationPackage::inches(6.0),
            PresentationPackage::inches(1.4),
            [
                ['text' => 'Overall business health', 'size' => 1100, 'colour' => ReportBrand::GOLD, 'space' => 0],
                [
                    'text' => sprintf(
                        '%d / %d   -   %s   -   %s%%',
                        $figures->overall->raw,
                        $figures->overall->max,
                        $figures->overall->band,
                        $this->percentage($figures->overall),
                    ),
                    'size' => 2400,
                    'bold' => true,
                    'colour' => ReportBrand::WHITE,
                ],
            ],
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(6.45),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.7),
            [
                ['text' => $figures->caveat, 'size' => 900, 'colour' => ReportBrand::GOLD, 'space' => 0],
                [
                    'text' => sprintf(
                        'Report %s  |  Instrument version %d  |  Scoring scheme %s',
                        $version->label(),
                        $figures->instrumentVersionNumber,
                        $figures->schemeVersion,
                    ),
                    'size' => 900,
                    'colour' => ReportBrand::MUTED,
                ],
            ],
        );

        $deck->addSlide($shapes);
    }

    private function summarySlide(
        PresentationPackage $deck,
        VisitorReportFigures $figures,
        VisitorReportNarrative $narrative,
    ): void {
        $shapes = $this->banner($deck, ReportBrand::HEADING_OVERVIEW, $figures->businessName);

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.7),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(1.7),
            [
                ['text' => $narrative->headline(), 'size' => 1600, 'bold' => true, 'space' => 0],
                ['text' => $narrative->overview(), 'size' => 1100, 'colour' => ReportBrand::INK],
            ],
        );

        $column = (self::CONTENT_WIDTH - 0.4) / 2;

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(3.7),
            PresentationPackage::inches($column),
            PresentationPackage::inches(3.2),
            $this->bulletParagraphs(ReportBrand::HEADING_STRENGTHS, $narrative->strengths()),
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN + $column + 0.4),
            PresentationPackage::inches(3.7),
            PresentationPackage::inches($column),
            PresentationPackage::inches(3.2),
            $this->bulletParagraphs(ReportBrand::HEADING_RISKS, $narrative->risks()),
        );

        $deck->addSlide($shapes);
    }

    private function departmentScorecardSlide(PresentationPackage $deck, VisitorReportFigures $figures): void
    {
        $shapes = $this->banner($deck, ReportBrand::HEADING_DEPARTMENTS, $figures->businessName);

        $rows = [];

        foreach (HealthCheckDepartment::cases() as $department) {
            $line = $figures->departmentLine($department->value);

            if ($line === null) {
                continue;
            }

            $rows[] = [
                $department->value,
                sprintf('%d / %d', $line->raw, $line->max),
                $this->percentage($line).'%',
                $line->band,
            ];
        }

        $shapes[] = $deck->table(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.7),
            [
                PresentationPackage::inches(5.4),
                PresentationPackage::inches(1.6),
                PresentationPackage::inches(1.6),
                PresentationPackage::inches(3.5),
            ],
            ['Department', 'Score', 'Of available', 'Priority'],
            $rows,
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(6.5),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.6),
            [[
                'text' => 'Priority bands: 0-9 High, 10-17 Medium, 18-25 Maintain. '.$figures->caveat,
                'size' => 900,
                'colour' => ReportBrand::MUTED,
                'space' => 0,
            ]],
        );

        $deck->addSlide($shapes);
    }

    private function departmentSlide(
        PresentationPackage $deck,
        VisitorReportFigures $figures,
        VisitorReportNarrative $narrative,
        HealthCheckDepartment $department,
    ): void {
        $line = $figures->departmentLine($department->value);

        if ($line === null) {
            return;
        }

        $shapes = $this->banner(
            $deck,
            $department->value,
            sprintf(
                '%d / %d   -   Priority: %s   -   %s%%',
                $line->raw,
                $line->max,
                $line->band,
                $this->percentage($line),
            ),
        );

        $block = $narrative->department($department->value);

        $rows = [];

        foreach ((array) ($block['findings'] ?? []) as $finding) {
            $refs = array_map(strval(...), (array) ($finding['question_refs'] ?? []));

            $rows[] = [
                ReportBrand::HEADING_FINDINGS,
                (string) ($finding['observation'] ?? ''),
                // The citations go on the slide, because a consultant asking
                // about a finding needs to know which answers it rests on.
                implode(', ', $refs),
            ];
        }

        foreach ((array) ($block['actions'] ?? []) as $action) {
            $rows[] = [
                ReportBrand::HEADING_ACTIONS,
                (string) ($action['action'] ?? ''),
                'Why now: '.(string) ($action['why_now'] ?? ''),
            ];
        }

        if ($rows === []) {
            $rows[] = ['-', 'No written interpretation was recorded for this department.', ''];
        }

        $shapes[] = $deck->table(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.75),
            [
                PresentationPackage::inches(1.9),
                PresentationPackage::inches(6.8),
                PresentationPackage::inches(3.4),
            ],
            ['', 'What the ratings show and what to do', 'Based on'],
            $rows,
            1000,
        );

        // The ratings themselves, so a question in the meeting can be answered
        // from the slide rather than from a second document.
        $ratings = array_map(
            static fn (array $row): string => sprintf('%s rated %d', $row['ref'], $row['rating']),
            $figures->questionsFor($department->value),
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(6.6),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.5),
            [[
                'text' => 'Ratings in this department: '.implode('   |   ', $ratings),
                'size' => 900,
                'colour' => ReportBrand::MUTED,
                'space' => 0,
            ]],
        );

        $deck->addSlide($shapes);
    }

    private function stageSlide(
        PresentationPackage $deck,
        VisitorReportFigures $figures,
        VisitorReportNarrative $narrative,
    ): void {
        $shapes = $this->banner($deck, ReportBrand::HEADING_STAGES, $figures->businessName);

        $rows = [];

        foreach (ProductivityStage::cases() as $stage) {
            $line = $figures->stageLine($stage->value);

            if ($line === null) {
                continue;
            }

            $block = $narrative->stage($stage->value);

            $rows[] = [
                $stage->value,
                sprintf('%d / %d', $line->raw, $line->max),
                $line->band,
                $block === null
                    ? 'No written interpretation was recorded for this stage.'
                    : (string) ($block['summary'] ?? ''),
            ];
        }

        $shapes[] = $deck->table(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.7),
            [
                PresentationPackage::inches(1.8),
                PresentationPackage::inches(1.3),
                PresentationPackage::inches(2.2),
                PresentationPackage::inches(6.8),
            ],
            ['Stage', 'Score', 'Interpretation', 'What the pattern means'],
            $rows,
            1000,
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(6.6),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.5),
            [[
                'text' => 'Stage bands: 0-13 Needs attention, 14-24 Improve consistency, 25-35 Strong. '
                    .'Each stage totals the same thirty-five answers read across the seven departments.',
                'size' => 900,
                'colour' => ReportBrand::MUTED,
                'space' => 0,
            ]],
        );

        $deck->addSlide($shapes);
    }

    private function prioritiesSlide(PresentationPackage $deck, VisitorReportNarrative $narrative): void
    {
        $shapes = $this->banner($deck, ReportBrand::HEADING_PRIORITIES, 'Take these into the meeting');

        $rows = [];
        $number = 0;

        foreach ($narrative->consultationPriorities as $priority) {
            $number++;

            $rows[] = [
                (string) $number,
                (string) ($priority['question'] ?? ''),
                (string) ($priority['why'] ?? ''),
            ];
        }

        $shapes[] = $deck->table(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.7),
            [
                PresentationPackage::inches(0.6),
                PresentationPackage::inches(5.6),
                PresentationPackage::inches(5.9),
            ],
            ['#', 'Ask', 'Why it matters here'],
            $rows,
            1000,
        );

        $deck->addSlide($shapes);
    }

    private function provenanceSlide(
        PresentationPackage $deck,
        VisitorReportFigures $figures,
        VisitorReportVersion $version,
    ): void {
        $shapes = $this->banner($deck, 'How this report was produced', ReportBrand::SELF_REPORTED);

        $approval = $version->approval;

        $rows = array_values(array_filter([
            ['Report version', $version->label()],
            ['Drafting', (string) $version->initiation?->label()],
            $version->requestedBy === null ? null : ['Requested by', (string) $version->requestedBy->email],
            $approval?->decidedBy === null ? null : ['Approved by', (string) $approval->decidedBy->email],
            $approval?->decided_at === null ? null : ['Approved on', $approval->decided_at->format('d M Y H:i')],
            ['Written by', trim(($version->provider ?? 'unknown provider').' '.($version->model_identifier ?? ''))],
            ['Prompt version', (string) $version->prompt_version],
            ['Figures', 'Calculated by this application, scoring scheme '.$figures->schemeVersion],
            ['Instrument', $figures->instrumentTitle.', version '.$figures->instrumentVersionNumber],
        ]));

        $shapes[] = $deck->table(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(1.7),
            [
                PresentationPackage::inches(3.0),
                PresentationPackage::inches(9.13),
            ],
            ['', ''],
            $rows,
            1000,
        );

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(5.9),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(1.2),
            [[
                'text' => 'The written interpretation in this deck was drafted by a language model from '
                    .'the ratings and the calculated figures, and approved by the person named above. '
                    .'Every score, band and priority was calculated by this application and is not the '
                    ."model's. ".$figures->caveat,
                'size' => 900,
                'colour' => ReportBrand::MUTED,
                'space' => 0,
            ]],
        );

        $deck->addSlide($shapes);
    }

    /**
     * The black header band every content slide carries.
     *
     * @return array<int, string>
     */
    private function banner(PresentationPackage $deck, string $heading, string $subheading): array
    {
        return [
            $deck->rectangle(
                0,
                0,
                PresentationPackage::SLIDE_WIDTH,
                PresentationPackage::inches(self::BANNER_HEIGHT),
                ReportBrand::BLACK,
            ),
            $deck->rectangle(
                0,
                PresentationPackage::inches(self::BANNER_HEIGHT),
                PresentationPackage::SLIDE_WIDTH,
                PresentationPackage::inches(0.05),
                ReportBrand::GOLD,
            ),
            $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(0.28),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(0.95),
                [
                    ['text' => $heading, 'size' => 1800, 'bold' => true, 'colour' => ReportBrand::WHITE, 'space' => 0],
                    ['text' => $subheading, 'size' => 1000, 'colour' => ReportBrand::GOLD],
                ],
            ),
        ];
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, array{text: string, size?: int, bold?: bool, colour?: array{0: int, 1: int, 2: int}, bullet?: bool, space?: int}>
     */
    private function bulletParagraphs(string $heading, array $items): array
    {
        $paragraphs = [
            ['text' => $heading, 'size' => 1300, 'bold' => true, 'space' => 0],
        ];

        foreach ($items as $item) {
            $paragraphs[] = ['text' => $item, 'size' => 1100, 'colour' => ReportBrand::INK, 'bullet' => true];
        }

        return $paragraphs;
    }

    private function subtitle(VisitorReportFigures $figures): string
    {
        $parts = array_filter([
            $figures->assessmentDate === '' ? null : 'Assessed '.$figures->readableAssessmentDate(),
            ...array_map(
                static fn (string $key, string $value): string => ucfirst(str_replace('_', ' ', $key)).': '.$value,
                array_keys($figures->profile),
                array_values($figures->profile),
            ),
        ]);

        return implode('   |   ', $parts);
    }

    /**
     * For display only, as ScoreLine insists. Never banded, compared or stored.
     */
    private function percentage(ScoreLine $line): string
    {
        return rtrim(rtrim(number_format($line->percentage(), 1, '.', ''), '0'), '.');
    }
}

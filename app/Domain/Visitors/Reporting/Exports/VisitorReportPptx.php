<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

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
 * AN APPROVED VISITOR REPORT AS A CONSULTING PITCH DECK (ADR-023, ADR-026).
 *
 * IT READS THE DECK, AND THE DECK ALONE. Every figure, label, ranking, tie and
 * sentence comes from VisitorReportDeck, which the PDF and the CRM preview also
 * read. This class contains no arithmetic: it turns a structure into shapes.
 * That is what makes "the PDF and the PowerPoint agree" a property of the
 * design rather than a thing to keep remembering - ADR-023 records what it cost
 * the last time a formatting decision was made twice.
 *
 * TAKEAWAY TITLES, NOT SECTION NAMES. A slide headed "Department scores" tells
 * a room nothing. A slide headed "Quality control is the strongest area;
 * costing discipline is the weakest" has already made its point before anyone
 * reads the chart. So each banner carries the finding and the section name
 * drops to the subheading - except where the takeaway would have to be
 * invented, in which case the banner states a fact instead.
 *
 * EVERYTHING IS A REAL OBJECT.
 *
 *   - Every heading and sentence is a text run, so it can be retyped.
 *   - Every scorecard and the heatmap are TABLES, so a consultant can retype a
 *     cell, recolour a row or delete a column before a meeting.
 *   - Every bar is a rectangle, because a bar genuinely is a shape, and its
 *     value is a text run beside it rather than baked into a picture.
 *
 * There is no image anywhere in this file. Nothing is rasterised, so nothing
 * degrades when the deck is projected, printed or scaled, and a reader who
 * disagrees with a number can change it in place.
 *
 * NOT A NATIVE CHART OBJECT, DELIBERATELY. PowerPoint's own chart part
 * (`c:chart` plus an embedded workbook) would give "Edit Data", and it would
 * also give a repair prompt the first time a byte of hand-written OOXML is
 * wrong - on a host with no `ext-zip`, writing a nested xlsx by hand, with no
 * PowerPoint available to test against. A deck that will not open is worth less
 * than a deck whose chart is shapes. Shapes also survive grayscale and a
 * projector, which a themed chart does not reliably do. This is recorded in
 * ADR-026 so the next person does not have to re-derive it.
 *
 * ONE SLIDE PER DEPARTMENT, because a consultation works through them one at a
 * time. Findings and actions sit in tables: PowerPoint grows a table row to fit
 * its text when the file opens, so a long recommendation makes the table taller
 * rather than disappearing under the bottom edge.
 */
class VisitorReportPptx
{
    /** Slide geometry, in inches, so the layout can be read. */
    private const MARGIN = 0.6;

    private const CONTENT_WIDTH = 12.133;

    private const BANNER_HEIGHT = 1.35;

    /** Below the banner and its gold rule. */
    private const BODY_TOP = 1.72;

    public function render(VisitorReportVersion $version): string
    {
        $figures = VisitorReportFigures::fromArray((array) $version->figures);
        $narrative = VisitorReportNarrative::fromArray((array) $version->content);
        $report = VisitorReportDeck::build($figures, $narrative);

        $deck = new PresentationPackage(sprintf(
            '%s - %s (%s)',
            $figures->businessName,
            $figures->instrumentTitle,
            $version->label(),
        ));

        $this->titleSlide($deck, $report, $version);
        $this->snapshotSlide($deck, $report);
        $this->barChartSlide($deck, $report);
        $this->heatmapSlide($deck, $report);

        foreach ($report->departments as $section) {
            $this->departmentSlide($deck, $report, $section);
        }

        $this->stageSlide($deck, $report);
        $this->prioritiesOverviewSlide($deck, $report);

        foreach ($report->priorityActions as $index => $action) {
            $this->prioritySlide($deck, $report, $action, $index + 1);
        }

        $this->referenceSlides($deck, $report);
        $this->provenanceSlide($deck, $report, $version);

        return $deck->render();
    }

    // ------------------------------------------------------------- the cover

    private function titleSlide(
        PresentationPackage $deck,
        VisitorReportDeck $report,
        VisitorReportVersion $version,
    ): void {
        $figures = $report->figures;

        $shapes = [
            $deck->rectangle(0, 0, PresentationPackage::SLIDE_WIDTH, PresentationPackage::SLIDE_HEIGHT, ReportBrand::BLACK),
            $deck->rectangle(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(2.35),
                PresentationPackage::inches(2.2),
                PresentationPackage::inches(0.08),
                ReportBrand::GOLD,
            ),
            $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(1.25),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.0),
                [[
                    'text' => $figures->instrumentTitle,
                    'size' => 1400,
                    'colour' => ReportBrand::GOLD,
                    'space' => 0,
                ]],
            ),
            // The business name is the largest thing on the cover, and it was
            // joined to the report locally - it never left this application.
            $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(2.65),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.6),
                [[
                    'text' => $figures->businessName,
                    'size' => 4000,
                    'bold' => true,
                    'colour' => ReportBrand::WHITE,
                    'space' => 0,
                ]],
            ),
            $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(4.3),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.4),
                [[
                    'text' => $report->titleLine(),
                    'size' => 1600,
                    'colour' => ReportBrand::GOLD,
                    'space' => 0,
                ]],
            ),
            $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(6.1),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.0),
                [
                    [
                        'text' => $this->subtitle($figures),
                        'size' => 1000,
                        'colour' => ReportBrand::WHITE,
                        'space' => 0,
                    ],
                    [
                        'text' => ReportBrand::SELF_REPORTED.'. '.ReportBrand::INTERNAL_ONLY,
                        'size' => 900,
                        'colour' => ReportBrand::GOLD,
                        'space' => 150,
                    ],
                ],
            ),
        ];

        $deck->addSlide($shapes);
    }

    // -------------------------------------------------------------- snapshot

    /**
     * The executive snapshot: the one slide somebody reads if they read one.
     *
     * Four tiles of calculated fact, then the model's headline and its
     * strengths and risks, each labelled with where it came from. The overall
     * score is set large because it is the number the room will ask for first.
     */
    private function snapshotSlide(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $overall = $report->overall();
        $weakest = $report->weakest(1)[0] ?? null;
        $strongest = $report->strongestDepartment();

        $shapes = $this->banner(
            $deck,
            $report->headline ?? sprintf('Overall %s: %s', $overall->band, $this->score($overall)),
            'Executive snapshot — '.$report->businessName(),
        );

        $tiles = [
            ['Overall score', $this->score($overall), $overall->band],
            ['Of available', $this->percentage($overall).'%', 'Derived for display'],
            [
                'Weakest department',
                $weakest !== null ? $this->score($weakest->line) : '—',
                $weakest !== null
                    ? $weakest->name().($weakest->isTied() ? ' (tied)' : '')
                    : 'Not available',
            ],
            [
                'Strongest department',
                $strongest !== null ? $this->score($strongest->line) : '—',
                $strongest !== null
                    ? $strongest->name().($strongest->isTied() ? ' (tied)' : '')
                    : 'Not available',
            ],
        ];

        $tileWidth = 2.95;
        $x = self::MARGIN;

        foreach ($tiles as [$caption, $value, $note]) {
            $shapes[] = $deck->rectangle(
                PresentationPackage::inches($x),
                PresentationPackage::inches(self::BODY_TOP),
                PresentationPackage::inches($tileWidth),
                PresentationPackage::inches(1.72),
                ReportBrand::SAND,
            );
            $shapes[] = $deck->textBox(
                PresentationPackage::inches($x + 0.18),
                PresentationPackage::inches(self::BODY_TOP + 0.12),
                PresentationPackage::inches($tileWidth - 0.36),
                PresentationPackage::inches(1.5),
                [
                    ['text' => $caption, 'size' => 1000, 'colour' => ReportBrand::MUTED, 'space' => 0],
                    ['text' => $value, 'size' => 2400, 'bold' => true, 'space' => 120],
                    ['text' => $note, 'size' => 900, 'colour' => ReportBrand::MUTED, 'space' => 100],
                ],
            );

            $x += $tileWidth + 0.13;
        }

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(3.62),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.4),
            [[
                'text' => $this->priorityMix($report),
                'size' => 1100,
                'bold' => true,
                'space' => 0,
            ]],
        );

        $overview = $report->overview;

        if ($overview !== null) {
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(4.08),
                PresentationPackage::inches(6.0),
                PresentationPackage::inches(2.6),
                [
                    $this->sourceTag(ReportElementSource::Interpretation),
                    ['text' => $overview, 'size' => 1050, 'space' => 120],
                ],
            );
        }

        $column = [];

        if ($report->strengths !== []) {
            $column = array_merge($column, $this->bulletParagraphs(ReportBrand::HEADING_STRENGTHS, $report->strengths));
        }

        if ($report->risks !== []) {
            $column = array_merge($column, $this->bulletParagraphs(ReportBrand::HEADING_RISKS, $report->risks));
        }

        if ($column !== []) {
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(6.85),
                PresentationPackage::inches(4.08),
                PresentationPackage::inches(5.88),
                PresentationPackage::inches(2.6),
                $column,
            );
        }

        $shapes[] = $this->footnote($deck, $report->formatNote() !== ''
            ? $report->formatNote()
            : ReportBrand::SELF_REPORTED.'. Scores calculated by the system; the written summary is AI interpretation approved by a reviewer.');

        $deck->addSlide($shapes);
    }

    // ------------------------------------------------------------ bar chart

    /**
     * The ranked bar chart, as rectangles.
     *
     * The track is a fixed width and every bar is a fraction of it, so the
     * chart shares one scale - a department on 22 of 25 is visibly near the
     * end of the track rather than merely "longest". The exact figure and the
     * band print beside each bar, so nobody has to measure anything.
     */
    private function barChartSlide(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $chart = BarChartModel::fromDeck($report);
        $weakest = $report->weakest(1)[0] ?? null;

        $takeaway = $weakest !== null
            ? sprintf(
                '%s needs attention first, at %s',
                $weakest->name(),
                $this->score($weakest->line),
            )
            : $chart->title;

        $shapes = $this->banner($deck, $takeaway, $chart->title.' — '.$chart->axisNote);

        // The label gutter is sized from the longest department name, because
        // "Inventory & Purchase Management" is 31 characters and a gutter cut
        // for "Quality Control" clips it.
        $labelWidth = 3.5;
        $trackLeft = self::MARGIN + $labelWidth + 0.1;
        $trackWidth = 6.3;
        $rowHeight = 0.62;
        $barHeight = 0.34;
        $y = self::BODY_TOP + 0.25;

        foreach ($chart->rows as $row) {
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches($y - 0.04),
                PresentationPackage::inches($labelWidth),
                PresentationPackage::inches($rowHeight),
                [[
                    'text' => $row->label,
                    'size' => 1100,
                    'bold' => true,
                    'space' => 0,
                ]],
            );

            // The empty track, so a short bar reads as a short bar rather than
            // as a missing one.
            $shapes[] = $deck->rectangle(
                PresentationPackage::inches($trackLeft),
                PresentationPackage::inches($y),
                PresentationPackage::inches($trackWidth),
                PresentationPackage::inches($barHeight),
                ReportBrand::SAND,
            );

            $shapes[] = $deck->rectangle(
                PresentationPackage::inches($trackLeft),
                PresentationPackage::inches($y),
                PresentationPackage::inches($trackWidth * $row->drawFraction()),
                PresentationPackage::inches($barHeight),
                ChartPalette::fillFor($this->barLevel($row->fraction)),
            );

            $shapes[] = $deck->textBox(
                PresentationPackage::inches($trackLeft + $trackWidth + 0.12),
                PresentationPackage::inches($y - 0.04),
                PresentationPackage::inches(2.0),
                PresentationPackage::inches($rowHeight),
                [[
                    'text' => $row->score().'  ·  '.$row->band,
                    'size' => 1100,
                    'bold' => true,
                    'space' => 0,
                ]],
            );

            if ($row->tieNote !== '') {
                $shapes[] = $deck->textBox(
                    PresentationPackage::inches($trackLeft),
                    PresentationPackage::inches($y + $barHeight + 0.01),
                    PresentationPackage::inches($trackWidth),
                    PresentationPackage::inches(0.22),
                    [[
                        'text' => $row->tieNote,
                        'size' => 800,
                        'colour' => ReportBrand::MUTED,
                        'space' => 0,
                    ]],
                );
            }

            $y += $rowHeight;
        }

        $shapes[] = $this->footnote(
            $deck,
            sprintf(
                'Bars share one scale: the full track is %d, the highest a department can score. '
                .'Ties share a rank and are named. %s',
                $chart->max,
                $report->figures->caveat,
            ),
        );

        $deck->addSlide($shapes);
    }

    // -------------------------------------------------------------- heatmap

    /**
     * The 7x5 grid, as one editable table.
     *
     * Each cell is one question's rating - this grid aggregates nothing - and
     * prints the integer as well as carrying the shading, so it reads in
     * grayscale and from the back of a room.
     */
    private function heatmapSlide(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $map = HeatmapModel::fromDeck($report);

        $shapes = $this->banner(
            $deck,
            'Every answer in one view: 35 ratings by department and stage',
            $map->title,
        );

        $headings = [[
            'text' => 'Department',
            'bold' => true,
            'size' => 1000,
            'fill' => ReportBrand::BLACK,
            'ink' => ReportBrand::GOLD,
            'align' => 'l',
        ]];

        foreach ($map->columns as $stage) {
            $headings[] = [
                'text' => $stage,
                'bold' => true,
                'size' => 1000,
                'fill' => ReportBrand::BLACK,
                'ink' => ReportBrand::GOLD,
            ];
        }

        $headings[] = [
            'text' => 'Total',
            'bold' => true,
            'size' => 1000,
            'fill' => ReportBrand::BLACK,
            'ink' => ReportBrand::GOLD,
        ];

        $rows = [];

        foreach ($map->rows as $row) {
            $cells = [[
                'text' => $row->department,
                'bold' => true,
                'size' => 1000,
                'fill' => ReportBrand::WHITE,
                'align' => 'l',
            ]];

            foreach ($map->columns as $stage) {
                $cell = $row->cell($stage);

                $cells[] = $cell === null
                    ? ['text' => '—', 'size' => 1200, 'fill' => ReportBrand::WHITE]
                    : [
                        'text' => (string) $cell->rating,
                        'size' => 1400,
                        'bold' => true,
                        'fill' => ChartPalette::fillFor($cell->rating),
                        'ink' => ChartPalette::inkFor($cell->rating),
                    ];
            }

            $cells[] = [
                'text' => $row->score(),
                'bold' => true,
                'size' => 1000,
                'fill' => ReportBrand::SAND,
            ];

            $rows[] = $cells;
        }

        // The stage totals, on the bottom margin. A column sums to the stage
        // score out of 35 and a row to the department score out of 25 - the two
        // axes of ADR-019 - so the grid reconciles with the rest of the deck on
        // its face.
        $totals = [[
            'text' => 'Stage total',
            'bold' => true,
            'size' => 1000,
            'fill' => ReportBrand::SAND,
            'align' => 'l',
        ]];

        foreach ($map->columnTotals as $total) {
            $totals[] = [
                'text' => sprintf('%d / %d', (int) $total['raw'], (int) $total['max']),
                'bold' => true,
                'size' => 950,
                'fill' => ReportBrand::SAND,
            ];
        }

        $totals[] = [
            'text' => $this->score($report->overall()),
            'bold' => true,
            'size' => 1000,
            'fill' => ReportBrand::GOLD,
        ];

        $rows[] = $totals;

        $widths = [PresentationPackage::inches(3.5)];

        foreach ($map->columns as $ignored) {
            $widths[] = PresentationPackage::inches(1.42);
        }

        $widths[] = PresentationPackage::inches(1.52);

        $shapes[] = $deck->styledTable(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(self::BODY_TOP),
            $widths,
            $headings,
            $rows,
            0.46,
        );

        $legend = [];

        foreach (ChartPalette::ratingLegend() as $entry) {
            $legend[] = sprintf('%d = %s', (int) $entry['rating'], (string) $entry['caption']);
        }

        $shapes[] = $this->footnote(
            $deck,
            $map->shadingNote.'  Scale: '.implode('; ', $legend).'.',
        );

        $deck->addSlide($shapes);
    }

    // ---------------------------------------------------------- departments

    /**
     * One department, one slide.
     *
     * Left: the five ratings as a table, with the short labels - the full
     * question wording is in the reference slides. Right: what the system
     * picked as the strongest practice and the most important gap, the model's
     * note on each, the discussion question and the next action.
     *
     * A historical report has the table and the findings but none of the
     * notes. Those blocks are simply absent - nothing is generated to fill
     * them, and the slide says why once rather than showing empty boxes.
     */
    private function departmentSlide(
        PresentationPackage $deck,
        VisitorReportDeck $report,
        DepartmentSection $section,
    ): void {
        $line = $section->line;

        $shapes = $this->banner(
            $deck,
            sprintf('%s — %s, %s priority', $section->name(), $this->score($line), $line->band),
            $report->businessName().' · '.ReportBrand::HEADING_FINDINGS,
        );

        $rows = [];

        foreach ($section->questions as $question) {
            $rows[] = [
                ['text' => $question->ref, 'size' => 950, 'bold' => true, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                ['text' => $question->displayLabel(), 'size' => 1000, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                ['text' => $question->stage, 'size' => 900, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                [
                    'text' => (string) $question->rating,
                    'size' => 1300,
                    'bold' => true,
                    'fill' => ChartPalette::fillFor($question->rating),
                    'ink' => ChartPalette::inkFor($question->rating),
                ],
            ];
        }

        $shapes[] = $deck->styledTable(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(self::BODY_TOP),
            [
                PresentationPackage::inches(0.62),
                PresentationPackage::inches(3.05),
                PresentationPackage::inches(1.42),
                PresentationPackage::inches(0.78),
            ],
            [
                ['text' => 'Q', 'bold' => true, 'size' => 900, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                ['text' => 'What it covers', 'bold' => true, 'size' => 900, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                ['text' => 'Stage', 'bold' => true, 'size' => 900, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                ['text' => 'Rating', 'bold' => true, 'size' => 900, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD],
            ],
            $rows,
            0.44,
        );

        $right = PresentationPackage::inches(6.65);
        $rightWidth = PresentationPackage::inches(6.08);

        // A department whose five answers are all the same rating has no
        // strongest and no weakest. Naming one question under both headings
        // would be a contradiction a reader is right to distrust, so the pair
        // collapses into one honest statement.
        if ($section->isUniform()) {
            $paragraphs = [
                ['text' => 'An even picture', 'size' => 1050, 'bold' => true, 'space' => 0],
                ['text' => $section->uniformNote(), 'size' => 1000, 'space' => 60],
            ];

            foreach ([$section->strengthNote, $section->gapNote] as $note) {
                if ($note !== null) {
                    $paragraphs[] = ['text' => $note, 'size' => 1000, 'space' => 60];
                }
            }
        } else {
            $paragraphs = [
                [
                    'text' => 'Strongest observed practice',
                    'size' => 1050,
                    'bold' => true,
                    'colour' => ReportBrand::INK,
                    'space' => 0,
                ],
                [
                    'text' => sprintf(
                        '%s — %s (%s)',
                        $section->strongest->ref,
                        $section->strongest->displayLabel(),
                        $section->strongest->score(),
                    ),
                    'size' => 1000,
                    'space' => 60,
                ],
            ];

            if ($section->strongestTieNote() !== '') {
                $paragraphs[] = [
                    'text' => $section->strongestTieNote(),
                    'size' => 850,
                    'colour' => ReportBrand::MUTED,
                    'space' => 40,
                ];
            }

            if ($section->strengthNote !== null) {
                $paragraphs[] = ['text' => $section->strengthNote, 'size' => 1000, 'space' => 60];
            }

            $paragraphs[] = [
                'text' => 'Most important gap',
                'size' => 1050,
                'bold' => true,
                'space' => 200,
            ];
            $paragraphs[] = [
                'text' => sprintf(
                    '%s — %s (%s)',
                    $section->gap->ref,
                    $section->gap->displayLabel(),
                    $section->gap->score(),
                ),
                'size' => 1000,
                'space' => 60,
            ];

            if ($section->gapTieNote() !== '') {
                $paragraphs[] = [
                    'text' => $section->gapTieNote(),
                    'size' => 850,
                    'colour' => ReportBrand::MUTED,
                    'space' => 40,
                ];
            }

            if ($section->gapNote !== null) {
                $paragraphs[] = ['text' => $section->gapNote, 'size' => 1000, 'space' => 60];
            }
        }

        $shapes[] = $deck->textBox($right, PresentationPackage::inches(self::BODY_TOP), $rightWidth, PresentationPackage::inches(3.0), $paragraphs);

        $lower = [];

        if ($section->discussionQuestion !== null) {
            $lower[] = ['text' => 'Ask in the meeting', 'size' => 1050, 'bold' => true, 'space' => 0];
            $lower[] = ['text' => '“'.$section->discussionQuestion.'”', 'size' => 1050, 'space' => 60];
        }

        if ($section->nextAction !== null) {
            $lower[] = ['text' => ReportBrand::HEADING_ACTIONS, 'size' => 1050, 'bold' => true, 'space' => 180];
            $lower[] = ['text' => $section->nextAction, 'size' => 1000, 'space' => 60];

            if ($section->nextActionWhyNow !== null) {
                $lower[] = [
                    'text' => 'Why now: '.$section->nextActionWhyNow,
                    'size' => 900,
                    'colour' => ReportBrand::MUTED,
                    'space' => 50,
                ];
            }
        }

        if ($lower !== []) {
            $shapes[] = $deck->textBox(
                $right,
                PresentationPackage::inches(4.78),
                $rightWidth,
                PresentationPackage::inches(1.95),
                $lower,
            );
        }

        $cited = $section->citedRefs();

        $note = $section->isComplete()
            ? sprintf(
                'Ratings and the strongest/weakest pick are calculated. The notes, the question and '
                .'the action are AI interpretation, approved by a reviewer.%s',
                $cited === [] ? '' : ' Findings cite '.implode(', ', $cited).'.',
            )
            : sprintf(
                'This report predates the current format, so it carries no %s. The ratings and the '
                .'scores above are complete and unchanged.',
                implode(', ', $section->missingParts()),
            );

        $shapes[] = $this->footnote($deck, $note);

        $deck->addSlide($shapes);
    }

    // --------------------------------------------------------------- stages

    private function stageSlide(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $shapes = $this->banner(
            $deck,
            'The same 35 answers, read across the management cycle',
            ReportBrand::HEADING_STAGES.' — each stage is one question from every department, out of 35',
        );

        $y = self::BODY_TOP;

        foreach ($report->stages as $line) {
            $stage = (string) $line->dimension;
            $summary = $report->stageSummaries[$stage] ?? null;

            $shapes[] = $deck->rectangle(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches($y),
                PresentationPackage::inches(2.55),
                PresentationPackage::inches(0.92),
                ReportBrand::SAND,
            );
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN + 0.14),
                PresentationPackage::inches($y + 0.1),
                PresentationPackage::inches(2.3),
                PresentationPackage::inches(0.8),
                [
                    ['text' => $stage, 'size' => 1100, 'bold' => true, 'space' => 0],
                    [
                        'text' => $this->score($line).' · '.$line->band,
                        'size' => 950,
                        'colour' => ReportBrand::MUTED,
                        'space' => 60,
                    ],
                ],
            );

            if ($summary !== null) {
                $shapes[] = $deck->textBox(
                    PresentationPackage::inches(3.35),
                    PresentationPackage::inches($y + 0.06),
                    PresentationPackage::inches(9.38),
                    PresentationPackage::inches(0.86),
                    [['text' => $summary, 'size' => 1000, 'space' => 0]],
                );
            }

            $y += 1.0;
        }

        $shapes[] = $this->footnote(
            $deck,
            'Stage scores are calculated. The commentary is AI interpretation, approved by a reviewer.',
        );

        $deck->addSlide($shapes);
    }

    // ----------------------------------------------------------- priorities

    private function prioritiesOverviewSlide(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $shapes = $this->banner(
            $deck,
            'Three things to work on first',
            ReportBrand::HEADING_PRIORITIES.' — '.$report->businessName(),
        );

        if ($report->priorityActions === []) {
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(self::BODY_TOP),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.2),
                [['text' => $report->formatNote(), 'size' => 1100, 'space' => 0]],
            );

            $deck->addSlide($shapes);

            return;
        }

        $y = self::BODY_TOP;

        foreach ($report->priorityActions as $index => $action) {
            $shapes[] = $deck->rectangle(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches($y),
                PresentationPackage::inches(0.62),
                PresentationPackage::inches(1.3),
                ReportBrand::GOLD,
            );
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches($y + 0.32),
                PresentationPackage::inches(0.62),
                PresentationPackage::inches(0.7),
                [[
                    'text' => (string) ($index + 1),
                    'size' => 2000,
                    'bold' => true,
                    'colour' => ReportBrand::BLACK,
                    'space' => 0,
                    'align' => 'ctr',
                ]],
            );
            $shapes[] = $deck->textBox(
                PresentationPackage::inches(self::MARGIN + 0.82),
                PresentationPackage::inches($y + 0.06),
                PresentationPackage::inches(11.3),
                PresentationPackage::inches(1.25),
                [
                    ['text' => $action->question, 'size' => 1250, 'bold' => true, 'space' => 0],
                    [
                        'text' => $action->hasEvidence()
                            ? 'Evidence: '.$action->citation()
                            : 'Evidence references are not recorded for this report.',
                        'size' => 900,
                        'colour' => ReportBrand::MUTED,
                        'space' => 80,
                    ],
                ],
            );

            $y += 1.5;
        }

        $shapes[] = $this->footnote(
            $deck,
            'Each priority is detailed on the slide that follows it. '.ReportBrand::SELF_REPORTED.'.',
        );

        $deck->addSlide($shapes);
    }

    /**
     * One priority, one slide, with its four parts labelled by where each came
     * from - evidence is calculated, the reasoning is interpretation, and the
     * owner, first step and measure are proposals nobody has agreed to yet.
     */
    private function prioritySlide(
        PresentationPackage $deck,
        VisitorReportDeck $report,
        PriorityAction $action,
        int $number,
    ): void {
        $shapes = $this->banner(
            $deck,
            sprintf('Priority %d: %s', $number, $action->question),
            ReportBrand::HEADING_PRIORITIES.' · '.$report->businessName(),
        );

        $left = [
            $this->sourceTag(ReportElementSource::Calculated),
            [
                'text' => $action->hasEvidence()
                    ? 'Assessment evidence: '.$action->citation()
                    : 'No evidence references are recorded for this report.',
                'size' => 1050,
                'bold' => true,
                'space' => 60,
            ],
        ];

        foreach ($action->evidenceRefs as $ref) {
            $question = $this->questionByRef($report, $ref);

            if ($question === null) {
                continue;
            }

            $left[] = [
                'text' => sprintf(
                    '%s %s — rated %s',
                    $ref,
                    $question->displayLabel(),
                    $question->score(),
                ),
                'size' => 950,
                'space' => 50,
                'bullet' => true,
            ];
        }

        $left[] = $this->sourceTag(ReportElementSource::Interpretation, 260);
        $left[] = ['text' => $action->why, 'size' => 1000, 'space' => 60];

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(self::BODY_TOP),
            PresentationPackage::inches(5.9),
            PresentationPackage::inches(4.6),
            $left,
        );

        $right = [$this->sourceTag(ReportElementSource::ProposedTarget)];

        $proposals = [
            ['Suggested owner', $action->ownerRole],
            ['First step', $action->firstStep],
            ['How to tell it worked', $action->followUpMeasure],
        ];

        foreach ($proposals as [$caption, $value]) {
            if ($value === null) {
                continue;
            }

            $right[] = ['text' => $caption, 'size' => 1000, 'bold' => true, 'space' => 160];
            $right[] = ['text' => $value, 'size' => 1050, 'space' => 60];
        }

        if (! $action->isComplete()) {
            $right[] = [
                'text' => 'This report was approved before the current format, so the owner, first '
                    .'step and follow-up measure were never drafted for it. Nothing has been '
                    .'generated to fill them in.',
                'size' => 900,
                'colour' => ReportBrand::MUTED,
                'space' => 200,
            ];
        }

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(6.75),
            PresentationPackage::inches(self::BODY_TOP),
            PresentationPackage::inches(5.98),
            PresentationPackage::inches(4.6),
            $right,
        );

        $shapes[] = $this->footnote(
            $deck,
            'The owner, first step and measure are proposals for discussion, not commitments, and '
            .'carry no target figure. '.ReportBrand::SELF_REPORTED.'.',
        );

        $deck->addSlide($shapes);
    }

    // ------------------------------------------------------------ reference

    /**
     * The full question wording, so the short labels on the department slides
     * are never the only record of what was actually asked.
     *
     * Split across slides at a fixed number of rows rather than measured,
     * because a table that runs off the bottom of a slide is invisible and
     * PowerPoint will not reflow it onto another one.
     */
    private function referenceSlides(PresentationPackage $deck, VisitorReportDeck $report): void
    {
        $perSlide = 12;
        $chunks = array_chunk($report->questions, $perSlide);
        $total = count($chunks);

        foreach ($chunks as $index => $chunk) {
            $shapes = $this->banner(
                $deck,
                $total > 1
                    ? sprintf('The questions as asked (%d of %d)', $index + 1, $total)
                    : 'The questions as asked',
                'Reference — '.$report->figures->instrumentTitle
                    .' v'.$report->figures->instrumentVersionNumber,
            );

            $rows = [];

            foreach ($chunk as $question) {
                $rows[] = [
                    ['text' => $question->ref, 'size' => 850, 'bold' => true, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                    ['text' => $question->department, 'size' => 800, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                    ['text' => $question->stage, 'size' => 800, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                    ['text' => $question->text, 'size' => 850, 'fill' => ReportBrand::WHITE, 'align' => 'l'],
                    [
                        'text' => (string) $question->rating,
                        'size' => 1000,
                        'bold' => true,
                        'fill' => ChartPalette::fillFor($question->rating),
                        'ink' => ChartPalette::inkFor($question->rating),
                    ],
                ];
            }

            $shapes[] = $deck->styledTable(
                PresentationPackage::inches(self::MARGIN),
                PresentationPackage::inches(self::BODY_TOP),
                [
                    PresentationPackage::inches(0.52),
                    PresentationPackage::inches(2.25),
                    PresentationPackage::inches(1.05),
                    PresentationPackage::inches(7.63),
                    PresentationPackage::inches(0.68),
                ],
                [
                    ['text' => 'Q', 'bold' => true, 'size' => 850, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                    ['text' => 'Department', 'bold' => true, 'size' => 850, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                    ['text' => 'Stage', 'bold' => true, 'size' => 850, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                    ['text' => 'Question as asked', 'bold' => true, 'size' => 850, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD, 'align' => 'l'],
                    ['text' => 'Rating', 'bold' => true, 'size' => 850, 'fill' => ReportBrand::BLACK, 'ink' => ReportBrand::GOLD],
                ],
                $rows,
                0.4,
            );

            $deck->addSlide($shapes);
        }
    }

    // ----------------------------------------------------------- provenance

    private function provenanceSlide(
        PresentationPackage $deck,
        VisitorReportDeck $report,
        VisitorReportVersion $version,
    ): void {
        $figures = $report->figures;

        $shapes = $this->banner($deck, 'How to read this deck', 'Provenance and limits');

        $paragraphs = [];

        foreach (ReportElementSource::legendOrder() as $source) {
            $paragraphs[] = ['text' => $source->label(), 'size' => 1100, 'bold' => true, 'space' => 160];
            $paragraphs[] = ['text' => $source->legend(), 'size' => 1000, 'space' => 50];
        }

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(self::BODY_TOP),
            PresentationPackage::inches(6.1),
            PresentationPackage::inches(4.2),
            $paragraphs,
        );

        $facts = [
            ['text' => 'This report', 'size' => 1100, 'bold' => true, 'space' => 0],
            ['text' => 'Assessment date: '.$figures->readableAssessmentDate(), 'size' => 1000, 'space' => 90, 'bullet' => true],
            ['text' => 'Instrument: '.$figures->instrumentTitle.' v'.$figures->instrumentVersionNumber, 'size' => 1000, 'space' => 50, 'bullet' => true],
            ['text' => 'Scoring scheme: '.$figures->schemeVersion, 'size' => 1000, 'space' => 50, 'bullet' => true],
            [
                'text' => 'Written by: '.($version->provider ?? 'unknown provider')
                    .' '.($version->model_identifier ?? ''),
                'size' => 1000,
                'space' => 50,
                'bullet' => true,
            ],
            ['text' => 'Report version: '.$version->label(), 'size' => 1000, 'space' => 50, 'bullet' => true],
        ];

        if ($report->formatNote() !== '') {
            $facts[] = ['text' => $report->formatNote(), 'size' => 900, 'colour' => ReportBrand::MUTED, 'space' => 180];
        }

        $facts[] = ['text' => 'Limits', 'size' => 1100, 'bold' => true, 'space' => 200];
        $facts[] = ['text' => $figures->caveat, 'size' => 950, 'space' => 90];
        $facts[] = [
            'text' => 'No figure in this deck is a financial estimate, a saving, a return on '
                .'investment or an industry benchmark. None was calculated and none is implied.',
            'size' => 950,
            'space' => 60,
        ];

        $shapes[] = $deck->textBox(
            PresentationPackage::inches(6.75),
            PresentationPackage::inches(self::BODY_TOP),
            PresentationPackage::inches(5.98),
            PresentationPackage::inches(4.2),
            $facts,
        );

        $shapes[] = $this->footnote($deck, ReportBrand::INTERNAL_ONLY.' '.ReportBrand::SELF_REPORTED.'.');

        $deck->addSlide($shapes);
    }

    // -------------------------------------------------------------- helpers

    /**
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
                PresentationPackage::inches(0.2),
                PresentationPackage::inches(self::CONTENT_WIDTH),
                PresentationPackage::inches(1.1),
                [
                    ['text' => $heading, 'size' => 1900, 'bold' => true, 'colour' => ReportBrand::WHITE, 'space' => 0],
                    ['text' => $subheading, 'size' => 950, 'colour' => ReportBrand::GOLD, 'space' => 90],
                ],
            ),
        ];
    }

    /**
     * The grey line at the foot of a slide. One per slide, always in the same
     * place, so a reader learns where to look for the caveat.
     */
    private function footnote(PresentationPackage $deck, string $text): string
    {
        return $deck->textBox(
            PresentationPackage::inches(self::MARGIN),
            PresentationPackage::inches(6.82),
            PresentationPackage::inches(self::CONTENT_WIDTH),
            PresentationPackage::inches(0.5),
            [[
                'text' => $text,
                'size' => 800,
                'colour' => ReportBrand::MUTED,
                'space' => 0,
            ]],
        );
    }

    /**
     * @return array{text: string, size: int, bold: bool, colour: array{0: int, 1: int, 2: int}, space: int}
     */
    private function sourceTag(ReportElementSource $source, int $space = 0): array
    {
        return [
            'text' => strtoupper($source->label()),
            'size' => 800,
            'bold' => true,
            'colour' => ReportBrand::MUTED,
            'space' => $space,
        ];
    }

    /**
     * @param  array<int, string>  $items
     * @return array<int, array{text: string, size?: int, bold?: bool, colour?: array{0: int, 1: int, 2: int}, bullet?: bool, space?: int, align?: string}>
     */
    private function bulletParagraphs(string $heading, array $items): array
    {
        $paragraphs = [
            ['text' => $heading, 'size' => 1050, 'bold' => true, 'space' => 160],
        ];

        foreach ($items as $item) {
            $paragraphs[] = ['text' => $item, 'size' => 950, 'bullet' => true, 'space' => 70];
        }

        return $paragraphs;
    }

    /**
     * "3 departments High priority · 3 Medium · 1 Maintain" - the shape of the
     * scorecard in one line.
     *
     * Counting only. Each band was computed by the domain from an integer
     * total; this groups them and nothing more.
     */
    private function priorityMix(VisitorReportDeck $report): string
    {
        $parts = [];

        foreach ($report->departmentsByPriority() as $band => $count) {
            $parts[] = sprintf('%d %s', $count, $band);
        }

        if ($parts === []) {
            return '';
        }

        return 'Department priorities: '.implode('  ·  ', $parts)
            .'  ·  of '.count($report->figures->departments).' departments';
    }

    /**
     * How full a bar is, mapped onto the shared rating ramp so a bar and a
     * heatmap cell of the same strength carry the same fill.
     */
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

    private function subtitle(VisitorReportFigures $figures): string
    {
        $parts = ['Assessment date '.$figures->readableAssessmentDate()];

        if (isset($figures->profile['industry'])) {
            $parts[] = $figures->profile['industry'];
        }

        if (isset($figures->profile['employee_count'])) {
            $parts[] = $figures->profile['employee_count'].' employees';
        }

        return implode('  ·  ', $parts);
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

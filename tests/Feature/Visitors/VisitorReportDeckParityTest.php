<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\HealthCheckQuestionLabels;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\Charts\BarChartModel;
use App\Domain\Visitors\Reporting\Charts\HeatmapModel;
use App\Domain\Visitors\Reporting\Deck\VisitorReportDeck;
use App\Domain\Visitors\Reporting\Exports\VisitorReportPdf;
use App\Domain\Visitors\Reporting\Exports\VisitorReportPptx;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Enums\HealthCheckDepartment;
use App\Enums\VisitorReportStatus;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsPresentationPackages;
use Tests\TestCase;

/**
 * THE THREE SURFACES MUST NOT DISAGREE.
 *
 * A consultant reads the scorecard on screen, mails the PDF to a colleague and
 * presents the deck in the room. If any one of those shows a different figure
 * from the others, the report is worse than useless - somebody will quote the
 * wrong one in a meeting and the mistake will outlive the document.
 *
 * ADR-023 records the release where that happened: the PowerPoint printed
 * `2026-12-21` where the PDF printed `21 Dec 2026`, because formatting a date
 * was done twice. The fix was to format it once. These tests are what stops it
 * being done twice again.
 *
 * The approach is deliberately crude and therefore hard to fool: render both
 * real files, pull the text out of each, and assert that every figure the deck
 * holds appears in both. A renderer that computed its own total would fail
 * here even if its arithmetic were right, because the deck's number is the one
 * being looked for.
 *
 * The fixtures are the awkward cases rather than the comfortable one: a tie, a
 * zero, a department of all fives, a department of all zeros, and the longest
 * department name in the instrument.
 */
class VisitorReportDeckParityTest extends TestCase
{
    use ReadsPresentationPackages;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin(['email' => 'seed@totheidea.test']);
        $this->seed(ManufacturingHealthCheckSeeder::class);
    }

    // ------------------------------------------------------------- the map

    #[Test]
    public function every_question_of_the_instrument_has_a_short_label(): void
    {
        // Throws, naming the pair, if the label map and the instrument drift
        // apart. A department slide shows labels, not sentences.
        HealthCheckQuestionLabels::assertCoversTheInstrument();

        $this->assertCount(
            count(HealthCheckDepartment::cases()),
            HealthCheckQuestionLabels::all(),
        );
    }

    #[Test]
    public function a_label_is_never_the_whole_question(): void
    {
        $scenario = new VisitorReportScenario(3);
        $deck = VisitorReportDeck::build($scenario->figures());

        foreach ($deck->questions as $question) {
            $this->assertNotSame(
                $question->text,
                $question->displayLabel(),
                'A short label that is the full sentence defeats its purpose.',
            );

            $this->assertLessThan(
                45,
                mb_strlen($question->displayLabel()),
                "The label for {$question->ref} will not fit a slide column.",
            );
        }
    }

    // --------------------------------------------------------------- ties

    #[Test]
    public function tied_departments_share_a_rank_and_are_named(): void
    {
        $deck = $this->deckFor($this->ratings([
            // Finance and Marketing both total 11.
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $byName = [];

        foreach ($deck->rankedDepartments as $ranked) {
            $byName[$ranked->name()] = $ranked;
        }

        $finance = $byName[HealthCheckDepartment::Finance->value];
        $marketing = $byName[HealthCheckDepartment::MarketingAndSales->value];

        $this->assertSame(11, $finance->line->raw);
        $this->assertSame(11, $marketing->line->raw);
        $this->assertSame(
            $finance->rank,
            $marketing->rank,
            'Two departments on the same score must share a rank, not be ordered by the sort.',
        );

        $this->assertTrue($finance->isTied());
        $this->assertContains(HealthCheckDepartment::MarketingAndSales->value, $finance->tiedWith);
        $this->assertContains(HealthCheckDepartment::Finance->value, $marketing->tiedWith);
        $this->assertStringContainsString('Tied with', $finance->tieNote());
    }

    #[Test]
    public function a_shared_rank_skips_the_next_one(): void
    {
        // Standard competition ranking: 1, 2, 2, 4 - the absent 3 is the
        // signal that something was tied.
        $deck = $this->deckFor($this->ratings([
            HealthCheckDepartment::Finance->value => [0, 0, 0, 0, 0],
            HealthCheckDepartment::MarketingAndSales->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::HumanResources->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Production->value => [2, 2, 2, 2, 2],
            HealthCheckDepartment::Inventory->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Quality->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Autopilot->value => [5, 5, 5, 5, 5],
        ]));

        $ranks = array_map(
            static fn ($ranked): int => $ranked->rank,
            $deck->rankedDepartments,
        );

        $this->assertSame([1, 2, 2, 4, 5, 6, 7], $ranks);
    }

    #[Test]
    public function the_tie_is_printed_in_both_exports(): void
    {
        $version = $this->approvedVersion($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $pdf = app(VisitorReportPdf::class)->render($version);
        $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

        $this->assertStringContainsString('Tied with', $pdf);
        $this->assertStringContainsString('Tied with', $pptx);
    }

    // --------------------------------------------------------------- zeros

    #[Test]
    public function a_zero_is_an_answer_and_is_printed_as_one(): void
    {
        $version = $this->approvedVersion($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [0, 0, 0, 0, 0],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $deck = VisitorReportDeck::build(VisitorReportFigures::fromArray((array) $version->figures));

        $marketing = $deck->section(HealthCheckDepartment::MarketingAndSales->value);
        $this->assertNotNull($marketing);
        $this->assertSame(0, $marketing->line->raw);

        foreach ($marketing->questions as $question) {
            $this->assertSame(0, $question->rating);
            $this->assertSame('0 / 5', $question->score());
        }

        // A zero department is uniform - but it is NOT missing, and the deck
        // must not confuse the two.
        $this->assertTrue($marketing->isUniform());
        $this->assertStringContainsString('rated 0', $marketing->uniformNote());

        // And a zero bar is still drawn, or the row would vanish.
        $chart = BarChartModel::fromDeck($deck);

        foreach ($chart->rows as $row) {
            if ($row->label !== HealthCheckDepartment::MarketingAndSales->value) {
                continue;
            }

            $this->assertSame(0.0, $row->fraction);
            $this->assertGreaterThan(
                0.0,
                $row->drawFraction(),
                'A department that scored zero still needs a visible row.',
            );
        }

        $pdf = app(VisitorReportPdf::class)->render($version);
        $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

        foreach ([$pdf, $pptx] as $output) {
            $this->assertStringContainsString('0 / 25', $output);
        }
    }

    #[Test]
    public function a_missing_narrative_field_is_not_a_zero(): void
    {
        $scenario = new VisitorReportScenario($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $deck = VisitorReportDeck::build(
            $scenario->figures(),
            VisitorReportNarrative::fromArray($scenario->legacyNarrative()),
        );

        $finance = $deck->section(HealthCheckDepartment::Finance->value);
        $this->assertNotNull($finance);

        // The three fields the redesign added are absent, and explicitly null
        // rather than '' or 0.
        $this->assertNull($finance->discussionQuestion);
        $this->assertNull($finance->strengthNote);
        $this->assertNull($finance->gapNote);

        // While a field the old format DID carry is still here. A historical
        // report is not an empty one, and the deck must not flatten the two
        // into the same blank.
        $this->assertNotNull($finance->nextAction);

        // While the rating of zero on Q5 is still a real, printed zero.
        $zero = null;

        foreach ($finance->questions as $question) {
            if ($question->rating === 0) {
                $zero = $question;
            }
        }

        $this->assertNotNull($zero, 'The zero rating must survive a legacy narrative.');
        $this->assertSame(0, $zero->rating);
        $this->assertSame(11, $finance->line->raw);
    }

    // ------------------------------------------------------- the extremes

    #[Test]
    public function all_high_and_all_low_assessments_render(): void
    {
        foreach ([0, 5] as $uniform) {
            $version = $this->approvedVersion($this->uniformRatings($uniform));

            $deck = VisitorReportDeck::build(VisitorReportFigures::fromArray((array) $version->figures));

            $this->assertSame($uniform * 35, $deck->overall()->raw);

            foreach ($deck->departments as $section) {
                $this->assertTrue(
                    $section->isUniform(),
                    'Every department is one rating, so none has a strongest or a weakest question.',
                );
                $this->assertSame($uniform * 5, $section->line->raw);
            }

            $pdf = app(VisitorReportPdf::class)->render($version);
            $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

            foreach ([$pdf, $pptx] as $output) {
                $this->assertStringContainsString(
                    sprintf('%d / 175', $uniform * 35),
                    $output,
                );
                $this->assertStringNotContainsString(
                    'Strongest observed practice',
                    $output,
                    'With every rating equal there is no strongest question to name.',
                );
            }
        }
    }

    #[Test]
    public function the_longest_department_name_is_carried_whole(): void
    {
        $longest = '';

        foreach (HealthCheckDepartment::cases() as $department) {
            if (mb_strlen($department->value) > mb_strlen($longest)) {
                $longest = $department->value;
            }
        }

        $this->assertSame('Inventory & Purchase Management', $longest);

        $version = $this->approvedVersion($this->uniformRatings(3));

        $pdf = app(VisitorReportPdf::class)->render($version);
        $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

        // An ampersand that survived XML escaping, and a name that was not cut
        // short to fit a column.
        $this->assertStringContainsString($longest, $pptx);
        $this->assertStringContainsString($longest, $pdf);
    }

    // -------------------------------------------------------- the parity

    #[Test]
    public function every_figure_the_deck_holds_appears_in_both_exports(): void
    {
        $version = $this->approvedVersion($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $deck = VisitorReportDeck::build(
            VisitorReportFigures::fromArray((array) $version->figures),
            VisitorReportNarrative::fromArray((array) $version->content),
        );

        $pdf = app(VisitorReportPdf::class)->render($version);
        $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

        $expected = [sprintf('%d / %d', $deck->overall()->raw, $deck->overall()->max)];

        foreach ($deck->figures->departments as $line) {
            $expected[] = (string) $line->dimension;
            $expected[] = sprintf('%d / %d', $line->raw, $line->max);
        }

        foreach ($deck->figures->stages as $line) {
            $expected[] = (string) $line->dimension;
            $expected[] = sprintf('%d / %d', $line->raw, $line->max);
        }

        $expected[] = $deck->figures->readableAssessmentDate();
        $expected[] = $deck->figures->businessName;

        foreach (array_unique($expected) as $needle) {
            $this->assertStringContainsString($needle, $pdf, "The PDF should carry [{$needle}].");
            $this->assertStringContainsString($needle, $pptx, "The PPTX should carry [{$needle}].");
        }
    }

    #[Test]
    public function the_heatmap_carries_the_same_thirty_five_ratings_as_the_departments(): void
    {
        $deck = $this->deckFor($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $map = HeatmapModel::fromDeck($deck);

        $this->assertSame(ManufacturingHealthCheck::QUESTION_COUNT, $map->cellCount());

        $fromGrid = $map->ratingsByRef();
        $fromSections = [];

        foreach ($deck->departments as $section) {
            foreach ($section->questions as $question) {
                $fromSections[$question->ref] = $question->rating;
            }
        }

        ksort($fromGrid);
        ksort($fromSections);

        $this->assertSame(
            $fromSections,
            $fromGrid,
            'The heatmap and the department sections are two views of one set of ratings.',
        );
    }

    #[Test]
    public function a_row_of_the_heatmap_totals_its_department_and_a_column_its_stage(): void
    {
        $deck = $this->deckFor($this->ratings([
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ]));

        $map = HeatmapModel::fromDeck($deck);

        // The row total is READ from the scorecard, not added up by the
        // renderer. This asserts the two agree - which is the cheapest proof
        // that no rating was dropped or counted twice.
        foreach ($map->rows as $row) {
            $sum = 0;

            foreach ($row->cells as $cell) {
                $sum += $cell->rating;
            }

            $this->assertSame($row->raw, $sum, "The {$row->department} row does not total its score.");
        }

        foreach ($map->columnTotals as $index => $total) {
            $sum = 0;

            foreach ($map->rows as $row) {
                $cell = $row->cell($map->columns[$index]);
                $sum += $cell?->rating ?? 0;
            }

            $this->assertSame((int) $total['raw'], $sum);
        }
    }

    // ---------------------------------------------------- historical reports

    #[Test]
    public function a_report_approved_before_the_redesign_still_renders(): void
    {
        $version = $this->approvedVersion(
            $this->uniformRatings(3),
            legacy: true,
        );

        $pdf = app(VisitorReportPdf::class)->render($version);
        $pptx = $this->pptxText(app(VisitorReportPptx::class)->render($version));

        foreach ([$pdf, $pptx] as $output) {
            // Its scores are complete and unchanged.
            $this->assertStringContainsString('105 / 175', $output);
            $this->assertStringContainsString('15 / 25', $output);

            // And it says plainly why the written sections are shorter, rather
            // than showing blanks that read like a defect.
            $this->assertStringContainsString('approved before the current', $output);
        }
    }

    #[Test]
    public function nothing_is_invented_to_fill_a_historical_gap(): void
    {
        $scenario = new VisitorReportScenario($this->uniformRatings(3));

        $deck = VisitorReportDeck::build(
            $scenario->figures(),
            VisitorReportNarrative::fromArray($scenario->legacyNarrative()),
        );

        $this->assertFalse($deck->isCurrentFormat());
        $this->assertNotSame('', $deck->formatNote());

        foreach ($deck->departments as $section) {
            $this->assertFalse($section->isComplete());
            $this->assertNull($section->discussionQuestion);
            $this->assertNotEmpty($section->missingParts());
        }

        foreach ($deck->priorityActions as $action) {
            $this->assertFalse($action->isComplete());
            $this->assertNull($action->ownerRole);
            $this->assertNull($action->firstStep);
            $this->assertNull($action->followUpMeasure);
            $this->assertFalse($action->hasEvidence());
        }
    }

    #[Test]
    public function a_version_with_no_narrative_still_shows_its_scores(): void
    {
        // A failed or pending draft. The reviewer sees the scorecard rather
        // than an empty panel, and the deck says why the prose is absent.
        $scenario = new VisitorReportScenario($this->uniformRatings(4));

        $deck = VisitorReportDeck::build($scenario->figures());

        $this->assertFalse($deck->hasNarrative);
        $this->assertSame(140, $deck->overall()->raw);
        $this->assertNull($deck->headline);
        $this->assertStringContainsString('No interpretation', $deck->formatNote());
        $this->assertCount(7, $deck->departments);
        $this->assertCount(35, $deck->questions);
    }

    // -------------------------------------------------------------- helpers

    /**
     * @param  array<int, int>  $ratings
     */
    private function deckFor(array $ratings): VisitorReportDeck
    {
        return VisitorReportDeck::build((new VisitorReportScenario($ratings))->figures());
    }

    /**
     * @param  array<int, int>  $ratings
     */
    private function approvedVersion(array $ratings, bool $legacy = false): VisitorReportVersion
    {
        $scenario = new VisitorReportScenario($ratings);

        $version = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $scenario->assessment->getKey())
            ->orderBy('id')
            ->firstOrFail();

        // Content first, approval second: the model refuses any change to a
        // decided version, which is the rule that makes an approved report
        // worth trusting.
        $version->forceFill([
            'content' => $legacy ? $scenario->legacyNarrative() : $scenario->narrative(),
            'provider' => 'cloudflare',
            'model_identifier' => '@cf/google/gemma-4-26b-a4b-it',
        ])->save();

        $version->forceFill(['status' => VisitorReportStatus::Approved])->save();

        return $version->fresh();
    }

    /**
     * Five ratings per department, in canonical stage order.
     *
     * @param  array<string, array<int, int>>  $byDepartment
     * @return array<int, int>
     */
    private function ratings(array $byDepartment): array
    {
        $version = app(ManufacturingHealthCheck::class)->publishedVersion();

        $seen = [];
        $ratings = [];

        foreach ($version->questions()->orderBy('position')->get() as $question) {
            $department = $question->department->value;
            $index = $seen[$department] ?? 0;
            $seen[$department] = $index + 1;
            $ratings[(int) $question->getKey()] = $byDepartment[$department][$index];
        }

        return $ratings;
    }

    /**
     * @return array<int, int>
     */
    private function uniformRatings(int $rating): array
    {
        $byDepartment = [];

        foreach (HealthCheckDepartment::cases() as $department) {
            $byDepartment[$department->value] = array_fill(0, 5, $rating);
        }

        return $this->ratings($byDepartment);
    }
}

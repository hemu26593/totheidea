<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\HealthCheckScorer;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\RatingSheet;
use App\Domain\Visitors\Scorecard;
use App\Enums\DepartmentPriority;
use App\Enums\HealthBand;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Enums\StageInterpretation;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Deterministic scoring, against the workbook's own Dashboard formulas.
 *
 * WHY ALL-ZERO AND ALL-FIVE ARE NOT ENOUGH, and what is used instead. With
 * every rating identical, every department total and every stage total is
 * identical too, so a question filed under the wrong department — or scored
 * against the wrong denominator — produces exactly the right answer. Three
 * fixtures close that gap:
 *
 *   1. A MIXED fixture whose seven department totals are all different AND
 *      whose five stage totals are all different, with every expected figure
 *      calculated by hand from the grid in mixedGrid() rather than by running
 *      the code. Moving a question between departments or between stages
 *      changes at least one total.
 *   2. ONE DEPARTMENT PERFECT, everything else nought. The department reads
 *      25 and every stage reads 5.
 *   3. ONE STAGE PERFECT, everything else nought. The stage reads 35 and every
 *      department reads 5.
 *
 * Fixtures 2 and 3 are the transposition detector: if the two axes were ever
 * swapped, each would produce the other's answer.
 */
class HealthCheckScoringTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The mixed fixture, as a grid of departments (rows) by stages (columns).
     *
     * Hand-totalled, and deliberately irregular:
     *
     *                    Plan  En  Exe  Mon  Ctl  | dept /25
     *   Finance             5   5    4    4    3  |   21
     *   Marketing & Sales   4   3    3    2    2  |   14
     *   HR                  3   2    2    1    1  |    9
     *   Production          5   4    3    2    1  |   15
     *   Inventory           2   2    1    1    0  |    6
     *   Quality             5   5    5    4    4  |   23
     *   Autopilot           1   1    0    0    0  |    2
     *   --------------------------------------------------
     *   stage /35          25  22   18   14   11  |   90
     *
     * Both axes sum to 90, which is the arithmetic proving no rating was
     * dropped or counted twice.
     *
     * @return array<string, array<int, int>>
     */
    private static function mixedGrid(): array
    {
        return [
            'Finance & Profitability' => [5, 5, 4, 4, 3],
            'Marketing & Sales' => [4, 3, 3, 2, 2],
            'HR & Team Productivity' => [3, 2, 2, 1, 1],
            'Production & Operations' => [5, 4, 3, 2, 1],
            'Inventory & Purchase Management' => [2, 2, 1, 1, 0],
            'Quality Control' => [5, 5, 5, 4, 4],
            'Business Autopilot Systems' => [1, 1, 0, 0, 0],
        ];
    }

    private function version(): VisitorAssessmentVersion
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedVersion();
    }

    /**
     * @return Collection<int, VisitorAssessmentQuestion>
     */
    private function questions(): Collection
    {
        return $this->version()->questions()->get();
    }

    /**
     * Ratings keyed by question id, from a grid keyed by department name.
     *
     * Resolved through each question's OWN department and stage, not through
     * arithmetic on its position — so if a question were filed under the wrong
     * heading, this helper would place its rating where the instrument says it
     * belongs and the resulting totals would move.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @param  array<string, array<int, int>>  $grid
     * @return array<int, int>
     */
    private function ratingsFromGrid(Collection $questions, array $grid): array
    {
        $stageIndex = array_flip(ProductivityStage::values());
        $ratings = [];

        foreach ($questions as $question) {
            $row = $grid[$question->department->value];
            $ratings[(int) $question->getKey()] = $row[$stageIndex[$question->stage->value]];
        }

        return $ratings;
    }

    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return array<int, int>
     */
    private function flatRatings(Collection $questions, int $rating): array
    {
        return $questions
            ->mapWithKeys(fn (VisitorAssessmentQuestion $q): array => [(int) $q->getKey() => $rating])
            ->all();
    }

    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @param  array<int, int>  $ratings
     */
    private function scoreOf(Collection $questions, array $ratings): Scorecard
    {
        return app(HealthCheckScorer::class)->score($questions, RatingSheet::for($questions, $ratings));
    }

    /*
    |--------------------------------------------------------------------------
    | The mixed fixture — independently calculated
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_mixed_fixture_produces_the_hand_calculated_department_totals(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        $expected = [
            'Finance & Profitability' => [21, 'Maintain'],
            'Marketing & Sales' => [14, 'Medium'],
            'HR & Team Productivity' => [9, 'High'],
            'Production & Operations' => [15, 'Medium'],
            'Inventory & Purchase Management' => [6, 'High'],
            'Quality Control' => [23, 'Maintain'],
            'Business Autopilot Systems' => [2, 'High'],
        ];

        foreach ($expected as $department => [$raw, $priority]) {
            $line = $card->departments[$department];

            $this->assertSame($raw, $line->raw, "{$department} should total {$raw} out of 25.");
            $this->assertSame(25, $line->max, 'A department is scored out of 25.');
            $this->assertSame($priority, $line->band, "{$department} should be priority {$priority}.");
        }

        // Every department total is different, so a question moved between
        // departments cannot leave this assertion intact.
        $totals = array_map(fn (array $e): int => $e[0], array_values($expected));
        $this->assertSame($totals, array_unique($totals), 'The fixture must give every department a distinct total.');
    }

    #[Test]
    public function the_mixed_fixture_produces_the_hand_calculated_stage_totals(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        $expected = [
            'Planning' => [25, 'Strong'],
            'Enabling' => [22, 'Improve consistency'],
            'Execution' => [18, 'Improve consistency'],
            'Monitoring' => [14, 'Improve consistency'],
            'Controlling' => [11, 'Needs attention'],
        ];

        foreach ($expected as $stage => [$raw, $interpretation]) {
            $line = $card->stages[$stage];

            $this->assertSame($raw, $line->raw, "{$stage} should total {$raw} out of 35.");
            $this->assertSame(35, $line->max, 'A stage spans all seven departments and is scored out of 35.');
            $this->assertSame($interpretation, $line->band, "{$stage} should read [{$interpretation}].");
        }

        $totals = array_map(fn (array $e): int => $e[0], array_values($expected));
        $this->assertSame($totals, array_unique($totals), 'The fixture must give every stage a distinct total.');
    }

    #[Test]
    public function the_mixed_fixture_produces_the_hand_calculated_overall_total(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        $this->assertSame(90, $card->overall->raw);
        $this->assertSame(175, $card->overall->max);
        $this->assertSame('Developing', $card->overall->band);
    }

    #[Test]
    public function both_axes_of_the_mixed_fixture_sum_to_the_overall_total(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        $departments = array_sum(array_map(fn ($l): int => $l->raw, array_values($card->departments)));
        $stages = array_sum(array_map(fn ($l): int => $l->raw, array_values($card->stages)));

        // The cheapest available proof that nothing was dropped or counted
        // twice: the same thirty-five ratings, totalled two different ways.
        $this->assertSame(90, $departments);
        $this->assertSame(90, $stages);
        $this->assertSame($card->overall->raw, $departments);
        $this->assertSame($card->overall->raw, $stages);
    }

    /*
    |--------------------------------------------------------------------------
    | The transposition detector
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function one_perfect_department_scores_that_department_and_not_a_stage(): void
    {
        $questions = $this->questions();

        $ratings = $this->flatRatings($questions, 0);
        foreach ($questions as $question) {
            if ($question->department === HealthCheckDepartment::Quality) {
                $ratings[(int) $question->getKey()] = 5;
            }
        }

        $card = $this->scoreOf($questions, $ratings);

        $this->assertSame(25, $card->department(HealthCheckDepartment::Quality)->raw);
        $this->assertSame('Maintain', $card->department(HealthCheckDepartment::Quality)->band);

        foreach (HealthCheckDepartment::cases() as $department) {
            if ($department === HealthCheckDepartment::Quality) {
                continue;
            }

            $this->assertSame(0, $card->department($department)->raw, "{$department->value} should be nought.");
            $this->assertSame('High', $card->department($department)->band);
        }

        // Five marks reach each stage — one question each — and no stage is
        // perfect. If the axes were transposed this would read 35 and 0s.
        foreach (ProductivityStage::cases() as $stage) {
            $this->assertSame(5, $card->stage($stage)->raw, "{$stage->value} should be five.");
            $this->assertSame('Needs attention', $card->stage($stage)->band);
        }

        $this->assertSame(25, $card->overall->raw);
        $this->assertSame('Critical', $card->overall->band);
    }

    #[Test]
    public function one_perfect_stage_scores_that_stage_and_not_a_department(): void
    {
        $questions = $this->questions();

        $ratings = $this->flatRatings($questions, 0);
        foreach ($questions as $question) {
            if ($question->stage === ProductivityStage::Monitoring) {
                $ratings[(int) $question->getKey()] = 5;
            }
        }

        $card = $this->scoreOf($questions, $ratings);

        $this->assertSame(35, $card->stage(ProductivityStage::Monitoring)->raw);
        $this->assertSame('Strong', $card->stage(ProductivityStage::Monitoring)->band);

        foreach (ProductivityStage::cases() as $stage) {
            if ($stage === ProductivityStage::Monitoring) {
                continue;
            }

            $this->assertSame(0, $card->stage($stage)->raw, "{$stage->value} should be nought.");
            $this->assertSame('Needs attention', $card->stage($stage)->band);
        }

        foreach (HealthCheckDepartment::cases() as $department) {
            $this->assertSame(5, $card->department($department)->raw, "{$department->value} should be five.");
            $this->assertSame('High', $card->department($department)->band);
        }

        $this->assertSame(35, $card->overall->raw);
        // 35 is the top of the Critical band, not the bottom of Weak.
        $this->assertSame('Critical', $card->overall->band);
    }

    /*
    |--------------------------------------------------------------------------
    | The flat fixtures, for completeness
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_all_nought_assessment_scores_nought_and_is_critical(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->flatRatings($questions, 0));

        $this->assertSame(0, $card->overall->raw);
        $this->assertSame('Critical', $card->overall->band);
        $this->assertSame(0.0, $card->overall->percentage());

        foreach ($card->departments as $line) {
            $this->assertSame(0, $line->raw);
            $this->assertSame('High', $line->band);
        }

        foreach ($card->stages as $line) {
            $this->assertSame(0, $line->raw);
            $this->assertSame('Needs attention', $line->band);
        }
    }

    #[Test]
    public function an_all_five_assessment_scores_the_maximum_and_is_excellent(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->flatRatings($questions, 5));

        $this->assertSame(175, $card->overall->raw);
        $this->assertSame('Excellent', $card->overall->band);
        $this->assertSame(100.0, $card->overall->percentage());

        foreach ($card->departments as $line) {
            $this->assertSame(25, $line->raw);
            $this->assertSame('Maintain', $line->band);
        }

        foreach ($card->stages as $line) {
            $this->assertSame(35, $line->raw);
            $this->assertSame('Strong', $line->band);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Band boundaries
    |--------------------------------------------------------------------------
    */

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function overallBoundaries(): array
    {
        return [
            'nought is Critical' => [0, 'Critical'],
            '35 is the top of Critical' => [35, 'Critical'],
            '36 is the bottom of Weak' => [36, 'Weak'],
            '70 is the top of Weak' => [70, 'Weak'],
            '71 is the bottom of Developing' => [71, 'Developing'],
            '105 is the top of Developing' => [105, 'Developing'],
            '106 is the bottom of Good' => [106, 'Good'],
            '140 is the top of Good' => [140, 'Good'],
            '141 is the bottom of Excellent' => [141, 'Excellent'],
            '175 is the top of Excellent' => [175, 'Excellent'],
        ];
    }

    #[Test]
    #[DataProvider('overallBoundaries')]
    public function the_overall_bands_break_where_the_workbook_breaks_them(int $total, string $expected): void
    {
        $this->assertSame($expected, HealthBand::fromScore($total)->value);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function departmentBoundaries(): array
    {
        return [
            'nought is High' => [0, 'High'],
            '9 is the top of High' => [9, 'High'],
            '10 is the bottom of Medium' => [10, 'Medium'],
            '17 is the top of Medium' => [17, 'Medium'],
            '18 is the bottom of Maintain' => [18, 'Maintain'],
            '25 is the top of Maintain' => [25, 'Maintain'],
        ];
    }

    #[Test]
    #[DataProvider('departmentBoundaries')]
    public function the_department_priorities_break_where_the_workbook_breaks_them(int $total, string $expected): void
    {
        $this->assertSame($expected, DepartmentPriority::fromScore($total)->value);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function stageBoundaries(): array
    {
        return [
            'nought needs attention' => [0, 'Needs attention'],
            '13 is the top of Needs attention' => [13, 'Needs attention'],
            '14 is the bottom of Improve consistency' => [14, 'Improve consistency'],
            '24 is the top of Improve consistency' => [24, 'Improve consistency'],
            '25 is the bottom of Strong' => [25, 'Strong'],
            '35 is the top of Strong' => [35, 'Strong'],
        ];
    }

    #[Test]
    #[DataProvider('stageBoundaries')]
    public function the_stage_interpretations_break_where_the_workbook_breaks_them(int $total, string $expected): void
    {
        $this->assertSame($expected, StageInterpretation::fromScore($total)->value);
    }

    #[Test]
    public function every_overall_total_from_nought_to_the_maximum_lands_in_exactly_one_band(): void
    {
        // Exhaustive rather than sampled: 176 values is cheap, and it proves
        // there is no gap and no overlap between the five bands.
        foreach (range(0, 175) as $total) {
            $band = HealthBand::fromScore($total);

            $expected = match (true) {
                $total <= 35 => 'Critical',
                $total <= 70 => 'Weak',
                $total <= 105 => 'Developing',
                $total <= 140 => 'Good',
                default => 'Excellent',
            };

            $this->assertSame($expected, $band->value, "Total {$total} banded wrongly.");
        }
    }

    #[Test]
    public function a_total_outside_its_denominator_is_refused_rather_than_clamped(): void
    {
        foreach ([[-1, HealthBand::class], [176, HealthBand::class]] as [$bad, $enum]) {
            try {
                $enum::fromScore($bad);
                $this->fail("A total of {$bad} out of 175 should be refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('between 0 and 175', $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        DepartmentPriority::fromScore(26);
    }

    #[Test]
    public function a_stage_total_above_thirty_five_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('between 0 and 35');

        StageInterpretation::fromScore(36);
    }

    /*
    |--------------------------------------------------------------------------
    | Denominators and percentages
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function each_percentage_comes_from_its_own_denominator(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        // 90/175, 21/25 and 25/35 — three different denominators, so a
        // percentage computed against the wrong one is visible here.
        $this->assertSame(51.4, $card->overall->percentage());
        $this->assertSame(84.0, $card->department(HealthCheckDepartment::Finance)->percentage());
        $this->assertSame(71.4, $card->stage(ProductivityStage::Planning)->percentage());
    }

    #[Test]
    public function rounding_happens_only_at_display_and_never_feeds_a_band(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        // The stored figure is the exact integer; the percentage is derived.
        $this->assertIsInt($card->overall->raw);
        $this->assertSame(90, $card->overall->raw);

        // Asking for more precision changes the percentage and nothing else.
        $this->assertSame(51.43, $card->overall->percentage(2));
        $this->assertSame(51.4, $card->overall->percentage(1));
        $this->assertSame('Developing', $card->overall->band);

        // Banding the ROUNDED PERCENTAGE instead of the total would be wrong:
        // 51.4% of 175 is 89.95, which rounds to 90 here but would sit on the
        // other side of a boundary for a total of 35 or 36.
        $this->assertSame('Critical', HealthBand::fromScore(35)->value);
        $this->assertSame('Weak', HealthBand::fromScore(36)->value);
    }

    /*
    |--------------------------------------------------------------------------
    | Refusals
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function scoring_a_short_instrument_is_refused(): void
    {
        $questions = $this->questions();
        $full = $this->flatRatings($questions, 3);

        $short = $questions->take(30);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('scored over 35 questions');

        app(HealthCheckScorer::class)->score($short, RatingSheet::for($questions, $full));
    }

    #[Test]
    public function the_scorer_names_a_department_stage_pair_it_cannot_find(): void
    {
        $questions = $this->questions();
        $ratings = $this->flatRatings($questions, 3);

        // Duplicate one pair by re-filing a question, which simultaneously
        // leaves another pair uncovered.
        $victim = $questions->firstWhere('position', 35);
        $victim->department = HealthCheckDepartment::Finance;
        $victim->stage = ProductivityStage::Planning;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('appears more than once');

        app(HealthCheckScorer::class)->score($questions, RatingSheet::for($questions, $ratings));
    }

    #[Test]
    public function the_scheme_version_travels_with_the_scorecard(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->flatRatings($questions, 3));

        $this->assertSame(ManufacturingHealthCheck::SCORING_SCHEME_VERSION, $card->schemeVersion);
        $this->assertSame('mhc360-v1', $card->schemeVersion);
    }

    #[Test]
    public function the_weakest_departments_are_ordered_without_a_recommendation(): void
    {
        $questions = $this->questions();
        $card = $this->scoreOf($questions, $this->ratingsFromGrid($questions, self::mixedGrid()));

        $order = array_map(fn ($l): string => $l->dimension, $card->departmentsWeakestFirst());

        $this->assertSame([
            'Business Autopilot Systems',    // 2
            'Inventory & Purchase Management', // 6
            'HR & Team Productivity',        // 9
            'Marketing & Sales',             // 14
            'Production & Operations',       // 15
            'Finance & Profitability',       // 21
            'Quality Control',               // 23
        ], $order);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\DepartmentPriority;
use App\Enums\HealthBand;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Enums\StageInterpretation;
use App\Models\VisitorAssessmentQuestion;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Deterministic scoring for the health check. The ONLY place the arithmetic
 * lives.
 *
 * PURE: it touches no database, no clock and no request. Given the same
 * questions and the same ratings it returns the same scorecard, every time,
 * which is what makes it exhaustively testable and what makes "Laravel is
 * authoritative for every number" true in practice. AI narrates these figures
 * in a later phase; it never produces one.
 *
 * THE TWO AXES. The same thirty-five ratings are totalled twice:
 *
 *   - by DEPARTMENT: the five questions of one department, out of 25.
 *   - by STAGE: the one question each of the seven departments carries for
 *     that stage, out of 35.
 *
 * Those denominators are different and getting them the wrong way round is the
 * single easiest mistake here, so each total is built from the questions'
 * own department and stage rather than from arithmetic on their position, and
 * each denominator comes from the count of questions actually grouped — never
 * from a literal written beside it.
 *
 * BANDING IS ON INTEGERS. Each band comes from the integer total through its
 * own enum, which carries the thresholds transcribed from the workbook's
 * Dashboard formulas. Percentages are derived for display only and are never
 * fed back into a band.
 *
 * It refuses to score a set of questions that is not a well-formed instrument
 * — a missing department, a department short of a stage, a duplicated pair —
 * rather than quietly producing a total against the wrong denominator.
 */
final class HealthCheckScorer
{
    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     */
    public function score(Collection $questions, RatingSheet $ratings): Scorecard
    {
        $this->assertCompleteInstrument($questions);

        $byDepartment = [];
        $byStage = [];
        $total = 0;

        foreach ($questions as $question) {
            $rating = $ratings->forQuestion($question);
            $total += $rating;

            $department = $question->department;
            $stage = $question->stage;

            $byDepartment[$department->value][] = $rating;
            $byStage[$stage->value][] = $rating;
        }

        return new Scorecard(
            overall: new ScoreLine(
                scope: 'overall',
                dimension: null,
                raw: $total,
                max: HealthBand::MAXIMUM,
                band: HealthBand::fromScore($total)->value,
            ),
            departments: $this->departmentLines($byDepartment),
            stages: $this->stageLines($byStage),
            schemeVersion: ManufacturingHealthCheck::SCORING_SCHEME_VERSION,
        );
    }

    /**
     * @param  array<string, array<int, int>>  $byDepartment
     * @return array<string, ScoreLine>
     */
    private function departmentLines(array $byDepartment): array
    {
        $lines = [];

        // Canonical order, taken from the enum rather than from the order the
        // rows happened to arrive in.
        foreach (HealthCheckDepartment::cases() as $department) {
            $ratings = $byDepartment[$department->value];
            $raw = array_sum($ratings);
            // The denominator is derived from the questions actually grouped
            // here, so a department that ever carried a different number of
            // questions could not be scored against a stale literal.
            $max = count($ratings) * ManufacturingHealthCheck::MAXIMUM_RATING;

            $this->assertDenominator($max, DepartmentPriority::MAXIMUM, 'department', $department->value);

            $lines[$department->value] = new ScoreLine(
                scope: 'department',
                dimension: $department->value,
                raw: $raw,
                max: $max,
                band: DepartmentPriority::fromScore($raw)->value,
            );
        }

        return $lines;
    }

    /**
     * @param  array<string, array<int, int>>  $byStage
     * @return array<string, ScoreLine>
     */
    private function stageLines(array $byStage): array
    {
        $lines = [];

        foreach (ProductivityStage::cases() as $stage) {
            $ratings = $byStage[$stage->value];
            $raw = array_sum($ratings);
            $max = count($ratings) * ManufacturingHealthCheck::MAXIMUM_RATING;

            $this->assertDenominator($max, StageInterpretation::MAXIMUM, 'stage', $stage->value);

            $lines[$stage->value] = new ScoreLine(
                scope: 'stage',
                dimension: $stage->value,
                raw: $raw,
                max: $max,
                band: StageInterpretation::fromScore($raw)->value,
            );
        }

        return $lines;
    }

    /**
     * The grouped questions must form the whole instrument: every department,
     * every stage, each pair exactly once.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     */
    private function assertCompleteInstrument(Collection $questions): void
    {
        if ($questions->count() !== ManufacturingHealthCheck::QUESTION_COUNT) {
            throw new RuntimeException(sprintf(
                'The health check is scored over %d questions; %d were given.',
                ManufacturingHealthCheck::QUESTION_COUNT,
                $questions->count(),
            ));
        }

        $seen = [];

        foreach ($questions as $question) {
            $pair = $question->department->value.'|'.$question->stage->value;

            if (isset($seen[$pair])) {
                throw new RuntimeException(sprintf(
                    'Cannot score: %s / %s appears more than once, so its department and stage '
                    .'totals would count it twice.',
                    $question->department->value,
                    $question->stage->value,
                ));
            }

            $seen[$pair] = true;
        }

        foreach (HealthCheckDepartment::cases() as $department) {
            foreach (ProductivityStage::cases() as $stage) {
                if (! isset($seen[$department->value.'|'.$stage->value])) {
                    throw new RuntimeException(sprintf(
                        'Cannot score: no question for %s / %s. A missing question would be '
                        .'scored as a shortfall rather than as a gap in the instrument.',
                        $department->value,
                        $stage->value,
                    ));
                }
            }
        }
    }

    private function assertDenominator(int $actual, int $expected, string $scope, string $dimension): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException(sprintf(
                'The %s [%s] would be scored out of %d, but a %s is out of %d. '
                .'A total against the wrong denominator produces the wrong band.',
                $scope,
                $dimension,
                $actual,
                $scope,
                $expected,
            ));
        }
    }
}

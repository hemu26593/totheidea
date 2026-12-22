<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use InvalidArgumentException;

/**
 * The complete result of scoring one health check: thirteen lines.
 *
 * One overall out of 175, seven departments out of 25 each, and five stages
 * out of 35 each. The department lines and the stage lines are two different
 * views of the SAME thirty-five ratings, which is why both sets sum to the
 * overall total — a property the test suite asserts, because it is the
 * cheapest available proof that no rating was counted twice or dropped.
 */
final readonly class Scorecard
{
    /**
     * @param  array<string, ScoreLine>  $departments  keyed by department value
     * @param  array<string, ScoreLine>  $stages  keyed by stage value
     */
    public function __construct(
        public ScoreLine $overall,
        public array $departments,
        public array $stages,
        public string $schemeVersion,
    ) {}

    public function department(HealthCheckDepartment $department): ScoreLine
    {
        return $this->departments[$department->value]
            ?? throw new InvalidArgumentException("No score line for department [{$department->value}].");
    }

    public function stage(ProductivityStage $stage): ScoreLine
    {
        return $this->stages[$stage->value]
            ?? throw new InvalidArgumentException("No score line for stage [{$stage->value}].");
    }

    /**
     * Every line, overall first, then departments and stages in canonical
     * order. This is the order a report reads them in.
     *
     * @return array<int, ScoreLine>
     */
    public function lines(): array
    {
        return array_merge([$this->overall], array_values($this->departments), array_values($this->stages));
    }

    /**
     * The departments most in need of attention, weakest first.
     *
     * Ordering only — it names no priority and invents no recommendation. Ties
     * keep canonical department order so the result is deterministic.
     *
     * @return array<int, ScoreLine>
     */
    public function departmentsWeakestFirst(): array
    {
        $lines = array_values($this->departments);

        usort($lines, static fn (ScoreLine $a, ScoreLine $b): int => $a->raw <=> $b->raw);

        return $lines;
    }
}

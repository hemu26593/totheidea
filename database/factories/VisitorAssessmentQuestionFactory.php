<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorAssessmentQuestion>
 *
 * For tests that need a question row in isolation. The real instrument's
 * thirty-five questions are written by ManufacturingHealthCheck::publish(),
 * never assembled from this factory — a scorer test built out of factory rows
 * would be testing the test's idea of the instrument.
 */
class VisitorAssessmentQuestionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_assessment_version_id' => VisitorAssessmentVersion::factory(),
            'position' => 1,
            'department' => HealthCheckDepartment::Finance->value,
            'stage' => ProductivityStage::Planning->value,
            'text' => $this->faker->sentence().'?',
        ];
    }
}

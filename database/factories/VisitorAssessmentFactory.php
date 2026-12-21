<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorAssessment>
 *
 * A lead, with no ratings and no scores. A complete assessment is recorded by
 * VisitorAssessmentService, which is the only thing that validates the ratings
 * and the only writer of the scores — so this factory deliberately cannot
 * produce a scored assessment.
 *
 * It sets no customer and no enrolment because the table has neither.
 */
class VisitorAssessmentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_assessment_version_id' => VisitorAssessmentVersion::factory(),
            'visitor_name' => $this->faker->name(),
            'company_name' => $this->faker->company(),
            'mobile' => $this->faker->numerify('9#########'),
            'email' => $this->faker->unique()->safeEmail(),
            'city' => $this->faker->city(),
            'industry' => 'Engineering components',
            'annual_turnover_range' => 'INR 5-10 crore',
            'employee_count' => $this->faker->numberBetween(5, 500),
            'years_in_operation' => $this->faker->numberBetween(1, 40),
            'assessment_date' => now()->toDateString(),
            'submitted_at' => now(),
        ];
    }
}

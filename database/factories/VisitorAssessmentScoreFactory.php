<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Enums\HealthBand;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentScore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorAssessmentScore>
 *
 * Exists for the test that proves the model refuses writes from anywhere but
 * VisitorAssessmentService. Creating through it WILL throw, which is the
 * point: scores are computed, never fabricated.
 */
class VisitorAssessmentScoreFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_assessment_id' => VisitorAssessment::factory(),
            'scope' => 'overall',
            'dimension' => null,
            'raw_score' => 0,
            'max_score' => HealthBand::MAXIMUM,
            'band' => HealthBand::Critical->value,
            'scheme_version' => ManufacturingHealthCheck::SCORING_SCHEME_VERSION,
            'computed_at' => now(),
        ];
    }
}

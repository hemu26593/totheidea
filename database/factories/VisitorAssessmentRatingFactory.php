<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentRating;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorAssessmentRating>
 */
class VisitorAssessmentRatingFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_assessment_id' => VisitorAssessment::factory(),
            'visitor_assessment_question_id' => VisitorAssessmentQuestion::factory(),
            'rating' => $this->faker->numberBetween(0, 5),
        ];
    }
}

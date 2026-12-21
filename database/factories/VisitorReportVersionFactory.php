<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Visitors\Reporting\VisitorReportPrompt;
use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorReportVersion>
 *
 * A PENDING draft with EMPTY FIGURES, deliberately.
 *
 * A usable draft's figures are the stored scorecard of a real assessment, and
 * only VisitorReportService assembles them - so a factory that invented a
 * plausible-looking `figures` payload would let a test render a report from
 * numbers nothing computed, which is the one thing this module exists to make
 * impossible. A test that needs a real draft records a real assessment and
 * asks the service.
 *
 * It sets no customer and no enrolment because the table has neither.
 */
class VisitorReportVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_assessment_id' => VisitorAssessment::factory(),
            'version_number' => 1,
            'visitor_assessment_version_id' => fn (array $attributes): int => (int) VisitorAssessment::query()
                ->findOrFail($attributes['visitor_assessment_id'])
                ->visitor_assessment_version_id,
            'scheme_version' => 'mhc360-v1',
            'status' => VisitorReportStatus::Pending,
            'initiation' => VisitorReportInitiation::System,
            'requested_by' => null,
            'requested_at' => now(),
            'prompt_version' => VisitorReportPrompt::VERSION,
            'figures' => [],
            'idempotency_key' => 'visitor-report:factory:'.$this->faker->unique()->uuid(),
        ];
    }
}

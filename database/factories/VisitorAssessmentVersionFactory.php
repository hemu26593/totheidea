<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Models\VisitorAssessmentVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorAssessmentVersion>
 *
 * Draft by default, and with no questions. Publishing the real instrument goes
 * through ManufacturingHealthCheck::publish(), which holds the
 * one-published-version invariant and writes the canonical thirty-five
 * questions, so no factory state fabricates a published version around it.
 */
class VisitorAssessmentVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => ManufacturingHealthCheck::KEY,
            // Continues the sequence rather than claiming version 1, so a
            // factory-made draft can coexist with the published instrument —
            // which is exactly the case a "next version" test needs.
            'version_number' => (int) VisitorAssessmentVersion::query()
                ->where('key', ManufacturingHealthCheck::KEY)
                ->max('version_number') + 1,
            'title' => ManufacturingHealthCheck::TITLE,
            'description' => ManufacturingHealthCheck::CAVEAT,
            'status' => 'draft',
            'scoring_scheme_version' => ManufacturingHealthCheck::SCORING_SCHEME_VERSION,
        ];
    }
}

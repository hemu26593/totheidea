<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorReportArtifact>
 *
 * It records a file; it does not write one. A test that needs the bytes on
 * disk goes through VisitorReportExportService, which is the only thing that
 * stores them and the only thing that checksums them.
 */
class VisitorReportArtifactFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_report_version_id' => VisitorReportVersion::factory(),
            'format' => VisitorReportArtifact::FORMAT_PDF,
            'disk' => 'local',
            'path' => 'visitor-reports/0/1-'.$this->faker->unique()->lexify('??????').'.pdf',
            'checksum_sha256' => hash('sha256', $this->faker->unique()->uuid()),
            'byte_size' => 1024,
            'generated_by' => User::factory(),
            'generated_at' => now(),
        ];
    }
}

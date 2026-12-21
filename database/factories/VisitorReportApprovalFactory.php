<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiApprovalDecision;
use App\Models\User;
use App\Models\VisitorReportApproval;
use App\Models\VisitorReportVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisitorReportApproval>
 *
 * The model's creating guard still applies: a factory cannot record a decision
 * by whoever requested the draft, which is exactly what it should not be able
 * to do.
 */
class VisitorReportApprovalFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'visitor_report_version_id' => VisitorReportVersion::factory(),
            'decision' => AiApprovalDecision::Approved,
            'decided_by' => User::factory(),
            'decided_at' => now(),
            'remark' => null,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\Exports\VisitorReportPdf;
use App\Domain\Visitors\Reporting\Exports\VisitorReportPptx;
use App\Enums\HealthCheckDepartment;
use App\Enums\VisitorReportStatus;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Writes the two sample exports to disk for a human to look at.
 *
 * NOT A TEST OF ANYTHING, and grouped `samples` so the normal suite skips it.
 * The brief asks for both real files from a clearly labelled sample
 * assessment, reviewed before merge; a renderer can satisfy every assertion in
 * the parity suite and still clip a label or break a page in the wrong place,
 * and the only way to find that is to open them.
 *
 * The data is deliberately awkward: a tie, a zero, a maximum, and the longest
 * department name in the instrument.
 */
#[Group('samples')]
class SampleExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin(['email' => 'seed@totheidea.test']);
        $this->seed(ManufacturingHealthCheckSeeder::class);
    }

    #[Test]
    public function write_sample_exports(): void
    {
        $scenario = new VisitorReportScenario($this->awkwardRatings());

        $version = $this->approvedVersionWith(
            $scenario,
            fn (VisitorReportScenario $s): array => $s->narrative(),
        );

        $out = getenv('SAMPLE_OUT') ?: sys_get_temp_dir();

        file_put_contents($out.'/sample-report.pptx', app(VisitorReportPptx::class)->render($version->fresh()));
        file_put_contents($out.'/sample-report.pdf', app(VisitorReportPdf::class)->render($version->fresh()));

        // The historical path, on its OWN assessment. An approved version
        // cannot be rewritten - the model refuses, which is the rule that
        // makes an approved report trustworthy - so a legacy sample needs a
        // legacy report, not an edited one.
        $legacy = $this->approvedVersionWith(
            new VisitorReportScenario($this->awkwardRatings()),
            fn (VisitorReportScenario $s): array => $s->legacyNarrative(),
        );

        file_put_contents($out.'/legacy-report.pptx', app(VisitorReportPptx::class)->render($legacy));
        file_put_contents($out.'/legacy-report.pdf', app(VisitorReportPdf::class)->render($legacy));

        $this->assertFileExists($out.'/sample-report.pptx');
        $this->assertFileExists($out.'/legacy-report.pdf');
    }

    /**
     * Fill a pending version with a narrative and approve it, in that order.
     *
     * The order is the point: VisitorReportVersion refuses any change once a
     * version is decided, so content has to be written while it is still
     * pending. The guard is correct and this works with it rather than around
     * it.
     *
     * @param  callable(VisitorReportScenario): array<string, mixed>  $content
     */
    private function approvedVersionWith(VisitorReportScenario $scenario, callable $content): VisitorReportVersion
    {
        $version = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $scenario->assessment->getKey())
            ->orderBy('id')
            ->firstOrFail();

        $version->forceFill([
            'content' => $content($scenario),
            'provider' => 'cloudflare',
            'model_identifier' => '@cf/google/gemma-4-26b-a4b-it',
        ])->save();

        $version->forceFill(['status' => VisitorReportStatus::Approved])->save();

        return $version->fresh();
    }

    /**
     * A tie on 11, a zero, a perfect 25 and a long department name.
     *
     * @return array<int, int>
     */
    private function awkwardRatings(): array
    {
        $byDepartment = [
            HealthCheckDepartment::Finance->value => [5, 3, 1, 2, 0],
            HealthCheckDepartment::MarketingAndSales->value => [2, 2, 3, 2, 2],
            HealthCheckDepartment::HumanResources->value => [4, 4, 4, 4, 4],
            HealthCheckDepartment::Production->value => [3, 3, 3, 3, 3],
            HealthCheckDepartment::Inventory->value => [1, 1, 1, 1, 1],
            HealthCheckDepartment::Quality->value => [5, 5, 5, 5, 5],
            HealthCheckDepartment::Autopilot->value => [2, 2, 2, 2, 2],
        ];

        $seen = [];
        $ratings = [];

        $version = app(ManufacturingHealthCheck::class)->publishedVersion();

        foreach ($version->questions()->orderBy('position')->get() as $question) {
            $department = $question->department->value;
            $index = $seen[$department] ?? 0;
            $seen[$department] = $index + 1;
            $ratings[(int) $question->getKey()] = $byDepartment[$department][$index];
        }

        return $ratings;
    }
}

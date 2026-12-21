<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Domain\Visitors\VisitorDetails;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentRating;
use App\Models\VisitorAssessmentScore;
use App\Models\VisitorAssessmentVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Recording a completed assessment: what is written, what is refused, and that
 * a half-written one is impossible.
 */
class VisitorAssessmentRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function published(): VisitorAssessmentVersion
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedVersion();
    }

    private function details(): VisitorDetails
    {
        return new VisitorDetails(
            visitorName: 'Rakesh Patel',
            companyName: 'Patel Precision Components',
            mobile: '9876543210',
            email: 'rakesh@patelprecision.test',
            city: 'Rajkot',
            industry: 'CNC machined components',
            annualTurnoverRange: 'INR 5-10 crore',
            employeeCount: 48,
            yearsInOperation: 12,
            assessmentDate: Carbon::parse('2026-12-21'),
        );
    }

    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return array<int, int>
     */
    private function ratings(Collection $questions, int $rating = 3): array
    {
        return $questions
            ->mapWithKeys(fn (VisitorAssessmentQuestion $q): array => [(int) $q->getKey() => $rating])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | The happy path
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function it_records_the_visitor_their_ratings_and_their_scores(): void
    {
        $version = $this->published();
        $questions = $version->questions()->get();

        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($questions, 3), '203.0.113.9');

        $this->assertSame('Rakesh Patel', $assessment->visitor_name);
        $this->assertSame('Patel Precision Components', $assessment->company_name);
        $this->assertSame('Rajkot', $assessment->city);
        $this->assertSame(48, $assessment->employee_count);
        $this->assertSame(12, $assessment->years_in_operation);
        $this->assertSame('2026-12-21', $assessment->assessment_date->toDateString());
        $this->assertSame('203.0.113.9', $assessment->submitted_ip);
        $this->assertNotNull($assessment->submitted_at);

        $this->assertSame((int) $version->getKey(), (int) $assessment->visitor_assessment_version_id);
        $this->assertSame(35, $assessment->ratings()->count());
        // One overall, seven departments, five stages.
        $this->assertSame(13, $assessment->scores()->count());
    }

    #[Test]
    public function the_stored_scores_are_the_computed_ones(): void
    {
        $version = $this->published();
        $questions = $version->questions()->get();

        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($questions, 4));

        $overall = $assessment->scores()->where('scope', 'overall')->sole();

        // 35 questions at 4 = 140, the top of Good.
        $this->assertSame(140, $overall->raw_score);
        $this->assertSame(175, $overall->max_score);
        $this->assertSame('Good', $overall->band);
        $this->assertSame('mhc360-v1', $overall->scheme_version);
        $this->assertNull($overall->dimension);

        $this->assertSame(7, $assessment->scores()->where('scope', 'department')->count());
        $this->assertSame(5, $assessment->scores()->where('scope', 'stage')->count());

        $finance = $assessment->scores()
            ->where('scope', 'department')
            ->where('dimension', HealthCheckDepartment::Finance->value)
            ->sole();

        $this->assertSame(20, $finance->raw_score);
        $this->assertSame(25, $finance->max_score);
        $this->assertSame('Maintain', $finance->band);

        $planning = $assessment->scores()
            ->where('scope', 'stage')
            ->where('dimension', ProductivityStage::Planning->value)
            ->sole();

        $this->assertSame(28, $planning->raw_score);
        $this->assertSame(35, $planning->max_score);
        $this->assertSame('Strong', $planning->band);
    }

    #[Test]
    public function the_thirteen_scores_of_one_computation_share_a_timestamp(): void
    {
        $version = $this->published();
        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($version->questions()->get()));

        $stamps = $assessment->scores()->get()
            ->map(fn (VisitorAssessmentScore $s): string => $s->computed_at->toDateTimeString())
            ->unique();

        $this->assertCount(1, $stamps, 'One scorecard is one computation, not thirteen.');
    }

    #[Test]
    public function the_assessment_date_defaults_to_today_when_the_visitor_gives_none(): void
    {
        $version = $this->published();

        $assessment = app(VisitorAssessmentService::class)->record(
            new VisitorDetails(
                visitorName: 'Anita Shah',
                companyName: 'Shah Fabricators',
                mobile: '9123456780',
                email: 'anita@shahfab.test',
                city: 'Ahmedabad',
                industry: 'Sheet metal',
            ),
            $this->ratings($version->questions()->get()),
        );

        $this->assertSame(now()->toDateString(), $assessment->assessment_date->toDateString());
        $this->assertNull($assessment->annual_turnover_range);
        $this->assertNull($assessment->employee_count);
        $this->assertNull($assessment->years_in_operation);
    }

    /*
    |--------------------------------------------------------------------------
    | Nothing half-written
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_incomplete_set_of_ratings_writes_nothing_at_all(): void
    {
        $version = $this->published();
        $questions = $version->questions()->get();
        $ratings = $this->ratings($questions);
        unset($ratings[(int) $questions->first()->getKey()]);

        try {
            app(VisitorAssessmentService::class)->record($this->details(), $ratings);
            $this->fail('An incomplete assessment should be refused.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $this->assertSame(0, VisitorAssessment::query()->count());
        $this->assertSame(0, VisitorAssessmentRating::query()->count());
        $this->assertSame(0, VisitorAssessmentScore::query()->count());
    }

    #[Test]
    public function recording_is_refused_when_no_version_is_published(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No version of the Manufacturing Business Health Check 360° is published');

        app(VisitorAssessmentService::class)->record($this->details(), [1 => 3]);
    }

    /*
    |--------------------------------------------------------------------------
    | Scores are computed, never supplied
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_score_cannot_be_written_outside_the_service(): void
    {
        $this->published();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('may only be written by VisitorAssessmentService');

        VisitorAssessmentScore::factory()->create();
    }

    #[Test]
    public function a_stored_score_cannot_be_edited(): void
    {
        $version = $this->published();
        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($version->questions()->get()));

        $score = $assessment->scores()->where('scope', 'overall')->sole();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('append-only');

        $score->forceFill(['raw_score' => 175])->save();
    }

    #[Test]
    public function a_stored_score_cannot_be_deleted(): void
    {
        $version = $this->published();
        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($version->questions()->get()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('never deleted');

        $assessment->scores()->where('scope', 'overall')->sole()->delete();
    }

    #[Test]
    public function the_caller_cannot_supply_a_total_a_band_or_a_percentage(): void
    {
        $version = $this->published();
        $questions = $version->questions()->get();

        // record() takes details, ratings, an IP and the sitting the
        // submission came from. There is no parameter through which a FIGURE
        // could arrive, which is what keeps Laravel authoritative for every
        // number a report rests on. A closed list, so a fifth parameter has to
        // be justified here before it can exist.
        $signature = new \ReflectionMethod(VisitorAssessmentService::class, 'record');
        $parameters = array_map(
            fn (\ReflectionParameter $p): string => $p->getName(),
            $signature->getParameters(),
        );

        $this->assertSame(['details', 'ratings', 'ip', 'submissionToken'], $parameters);

        $assessment = app(VisitorAssessmentService::class)->record($this->details(), $this->ratings($questions, 5));
        $this->assertSame(175, $assessment->scores()->where('scope', 'overall')->sole()->raw_score);
    }

    /*
    |--------------------------------------------------------------------------
    | Rescoring appends
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function rescoring_appends_and_leaves_the_delivered_figures_intact(): void
    {
        $version = $this->published();
        $service = app(VisitorAssessmentService::class);
        $assessment = $service->record($this->details(), $this->ratings($version->questions()->get(), 2));

        $before = $assessment->scores()->get();
        $this->assertCount(13, $before);

        Carbon::setTestNow(now()->addMinute());
        $service->rescore($assessment->fresh());
        Carbon::setTestNow();

        $this->assertSame(26, $assessment->fresh()->scores()->count(), 'Rescoring appends a second set.');

        // Every original row is still there, unchanged.
        foreach ($before as $row) {
            $this->assertDatabaseHas('visitor_assessment_scores', [
                'id' => $row->getKey(),
                'raw_score' => $row->raw_score,
                'band' => $row->band,
            ]);
        }
    }

    #[Test]
    public function the_stored_scorecard_reads_back_the_newest_computation(): void
    {
        $version = $this->published();
        $service = app(VisitorAssessmentService::class);
        $assessment = $service->record($this->details(), $this->ratings($version->questions()->get(), 1));

        $card = $service->storedScorecard($assessment->fresh());

        $this->assertNotNull($card);
        $this->assertSame(35, $card->overall->raw);
        $this->assertSame('Critical', $card->overall->band);
        $this->assertCount(7, $card->departments);
        $this->assertCount(5, $card->stages);
        $this->assertSame('mhc360-v1', $card->schemeVersion);
        $this->assertSame(5, $card->department(HealthCheckDepartment::Quality)->raw);
        $this->assertSame(7, $card->stage(ProductivityStage::Controlling)->raw);
    }

    #[Test]
    public function an_assessment_with_no_scores_has_no_stored_scorecard(): void
    {
        $this->published();
        $assessment = VisitorAssessment::factory()->create();

        $this->assertNull(app(VisitorAssessmentService::class)->storedScorecard($assessment));
    }

    /*
    |--------------------------------------------------------------------------
    | Visitor details
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_four_identifying_details_are_required(): void
    {
        // Name, company, number and email. Those are what make a lead
        // reachable and attributable - without them there is nobody to send a
        // report to and nothing to file it under (ADR-020).
        foreach ([
            'visitor name' => ['', 'Co', '9', 'a@b.test'],
            'company name' => ['Name', '', '9', 'a@b.test'],
            'mobile number' => ['Name', 'Co', '', 'a@b.test'],
            'email address' => ['Name', 'Co', '9', ''],
        ] as $field => $args) {
            try {
                new VisitorDetails(...$args);
                $this->fail("A blank {$field} should be refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
    }

    #[Test]
    public function every_other_business_field_is_optional(): void
    {
        // A lead refused over a blank "Industry" is a lead lost for no reason,
        // and the workbook marks nothing in that block as mandatory (ADR-020).
        $version = $this->published();

        $assessment = app(VisitorAssessmentService::class)->record(
            new VisitorDetails(
                visitorName: 'Name',
                companyName: 'Co',
                mobile: '9876543210',
                email: 'a@b.test',
            ),
            $this->ratings($version->questions()->get(), 3),
        );

        // Blank is stored as NULL, never as an empty string: two
        // representations of "not given" in one column means every later query
        // has to remember both.
        $this->assertNull($assessment->city);
        $this->assertNull($assessment->industry);
        $this->assertNull($assessment->annual_turnover_range);
        $this->assertNull($assessment->employee_count);
        $this->assertNull($assessment->years_in_operation);

        // And it is a complete assessment regardless.
        $this->assertSame(35, $assessment->ratings()->count());
        $this->assertSame(105, $assessment->scores()->where('scope', 'overall')->sole()->raw_score);
    }

    #[Test]
    public function a_blank_optional_field_is_stored_as_null(): void
    {
        $version = $this->published();

        $assessment = app(VisitorAssessmentService::class)->record(
            new VisitorDetails(
                visitorName: 'Name',
                companyName: 'Co',
                mobile: '9876543210',
                email: 'a@b.test',
                city: '   ',
                industry: '',
                annualTurnoverRange: ' ',
            ),
            $this->ratings($version->questions()->get(), 1),
        );

        $this->assertNull($assessment->city);
        $this->assertNull($assessment->industry);
        $this->assertNull($assessment->annual_turnover_range);
    }

    #[Test]
    public function a_negative_count_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Employee count cannot be negative');

        new VisitorDetails(
            visitorName: 'Name',
            companyName: 'Co',
            mobile: '9',
            email: 'a@b.test',
            city: 'City',
            industry: 'Industry',
            employeeCount: -1,
        );
    }

    #[Test]
    public function the_workbooks_visitor_fields_are_all_present(): void
    {
        $version = $this->published();
        $assessment = app(VisitorAssessmentService::class)
            ->record($this->details(), $this->ratings($version->questions()->get()));

        // The workbook's VISITOR DETAILS block, field for field.
        foreach ([
            'visitor_name',
            'company_name',
            'mobile',
            'email',
            'city',
            'industry',
            'annual_turnover_range',
            'employee_count',
            'years_in_operation',
            'assessment_date',
        ] as $column) {
            $this->assertArrayHasKey($column, $assessment->getAttributes(), "The workbook asks for {$column}.");
        }
    }
}

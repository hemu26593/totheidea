<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportPrompt;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Jobs\DraftVisitorReportJob;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingAiProvider;
use Tests\TestCase;

/**
 * What leaves the building, and what the visitor is told.
 *
 * These assert on the bytes of the request that would actually have gone to the
 * provider — the recording double keeps them — rather than on the intent of the
 * prompt builder. A field added to the context later fails these tests, which
 * is the point.
 */
class VisitorReportPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin(['email' => 'seed@totheidea.test']);
        $this->seed(ManufacturingHealthCheckSeeder::class);

        config(['ai.visitor_reports.provider' => 'null', 'ai.provider' => 'null']);
        Queue::fake();
    }

    private function draft(VisitorReportScenario $scenario): RecordingAiProvider
    {
        $narrative = $scenario->narrativeJson();
        $double = new RecordingAiProvider($narrative);

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => $double);

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        return $double;
    }

    /*
    |--------------------------------------------------------------------------
    | What is not sent
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function no_identifying_detail_reaches_the_provider(): void
    {
        $scenario = new VisitorReportScenario(3, VisitorReportScenario::details(
            visitorName: 'Rakesh Patel',
            companyName: 'Patel Precision Components',
            email: 'rakesh@patelprecision.test',
            mobile: '9876543210',
        ));

        $payload = $this->draft($scenario)->lastPayload();

        foreach ([
            'Rakesh Patel',
            'Rakesh',
            'Patel Precision Components',
            'Patel Precision',
            'rakesh@patelprecision.test',
            'patelprecision',
            '9876543210',
            '6543210',
            'Rajkot',
        ] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase(
                $secret,
                $payload,
                "The provider request must not carry [{$secret}].",
            );
        }
    }

    #[Test]
    public function no_database_identifier_reaches_the_provider(): void
    {
        $scenario = new VisitorReportScenario(3);
        $payload = $this->draft($scenario)->lastPayload();

        $assessment = $scenario->assessment;

        // Question references are positions in the published version, never row
        // ids, so no primary key appears anywhere in the request.
        foreach ($scenario->questions as $question) {
            $this->assertStringNotContainsString(
                'id '.$question->getKey(),
                $payload,
            );
        }

        $this->assertStringNotContainsString('visitor_assessment_id', $payload);
        $this->assertStringNotContainsString('submission_token', $payload);
        if (($assessment->submission_token ?? '') !== '') {
            $this->assertStringNotContainsString((string) $assessment->submission_token, $payload);
        }
        $this->assertStringNotContainsString('access_grant', $payload);
        $this->assertStringNotContainsString('203.0.113.9', $payload);
    }

    #[Test]
    public function the_request_carries_the_wording_ratings_and_authoritative_figures(): void
    {
        $scenario = new VisitorReportScenario(4);
        $payload = $this->draft($scenario)->lastPayload();

        // Every question, by reference and by wording.
        foreach ($scenario->questions as $question) {
            $this->assertStringContainsString('Q'.$question->position.' ', $payload);
            $this->assertStringContainsString($question->text, $payload);
        }

        // The deterministic figures, so the prose is written against them.
        $this->assertStringContainsString('140', $payload);
        $this->assertStringContainsString('175', $payload);
        $this->assertStringContainsString('Good', $payload);

        // The non-identifying profile the client asked for.
        $this->assertStringContainsString('CNC machined components', $payload);
        $this->assertStringContainsString('INR 5-10 crore', $payload);
    }

    #[Test]
    public function the_provider_is_asked_for_no_number_at_all(): void
    {
        $schema = app(VisitorReportPrompt::class)->schema();

        $flat = json_encode($schema, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('"integer"', (string) $flat);
        $this->assertStringNotContainsString('"number"', (string) $flat);
    }

    #[Test]
    public function the_business_name_is_added_locally_not_by_the_model(): void
    {
        $scenario = new VisitorReportScenario(3);
        $this->draft($scenario);

        $version = VisitorReportVersion::query()->sole();

        $this->assertSame('Patel Precision Components', $version->figures['business_name']);
        $this->assertStringNotContainsString(
            'Patel',
            json_encode($version->content, JSON_THROW_ON_ERROR),
            'The narrative is written without the name and the name is joined to it here.',
        );
    }

    #[Test]
    public function the_assessment_is_labelled_self_reported(): void
    {
        $scenario = new VisitorReportScenario(3);
        $this->draft($scenario);

        $version = VisitorReportVersion::query()->sole();

        $this->assertSame(ManufacturingHealthCheck::CAVEAT, $version->figures['caveat']);
        $this->assertStringContainsString('self-reported', $version->figures['caveat']);
    }

    /*
    |--------------------------------------------------------------------------
    | The visitor is told nothing
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_public_confirmation_still_says_only_that_it_was_submitted(): void
    {
        $version = app(ManufacturingHealthCheck::class)->publishedVersion();
        $questions = $version->questions()->orderBy('position')->get();

        $form = $this->get(route('visitors.health-check'))->assertOk();
        $token = $form->viewData('submissionToken');

        $payload = [
            'submission_token' => $token,
            'visitor_name' => 'Rakesh Patel',
            'company_name' => 'Patel Precision Components',
            'mobile' => '9876543210',
            'email' => 'rakesh@patelprecision.test',
            'city' => 'Rajkot',
            'industry' => 'CNC machined components',
            'annual_turnover_range' => 'INR 5-10 crore',
            'employee_count' => 48,
            'years_in_operation' => 12,
            'ratings' => $questions->mapWithKeys(fn ($q): array => [(int) $q->getKey() => 3])->all(),
        ];

        $response = $this->post(route('visitors.health-check.submit'), $payload)->assertOk();

        $body = (string) $response->getContent();

        $response->assertSee('Thank you', escape: false);

        foreach (['105', '/175', 'Developing', 'Download', 'report', 'score'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase(
                $forbidden,
                $body,
                "The confirmation must not mention [{$forbidden}].",
            );
        }

        // A draft was requested all the same, behind the confirmation.
        $this->assertSame(1, VisitorAssessment::query()->count());
        $this->assertSame(1, VisitorReportVersion::query()->count());
        Queue::assertPushed(DraftVisitorReportJob::class, 1);
    }

    #[Test]
    public function there_is_no_public_route_to_a_report(): void
    {
        $scenario = new VisitorReportScenario(3);
        $this->draft($scenario);

        $version = VisitorReportVersion::query()->sole();

        foreach (['pdf', 'pptx'] as $format) {
            $this->get('/visitors/reports/'.$version->getKey().'/'.$format)
                ->assertRedirect(route('login'));
        }
    }
}

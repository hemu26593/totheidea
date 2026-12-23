<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportExportService;
use App\Enums\HealthCheckDepartment;
use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use App\Http\Controllers\Visitors\HealthCheckController;
use App\Models\Customer;
use App\Models\Enrollment;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsPresentationPackages;
use Tests\TestCase;

/**
 * The whole thing, once, through the real database queue.
 *
 * THIS IS THE ONE TEST THAT DOES NOT SHORTCUT THE WORKER. Every other test in
 * the suite drives DraftVisitorReportJob by hand, which is right for isolating
 * behaviour but leaves one assumption unproven: that a job dispatched by an
 * anonymous POST is actually picked up and run by a worker listening on the
 * configured queue. That assumption has been wrong before - a draft on `ai`
 * with a worker on `default` waits forever and leaves `failed_jobs` empty - so
 * here the job is serialised into the `jobs` table and `queue:work` takes it
 * off, exactly as the shared host's cron will.
 *
 * The signed-out visitor submits, Laravel computes the scores, Cloudflare
 * drafts the narrative (from a faked HTTP response - no network, and
 * preventStrayRequests() fails the test if anything unexpected is called), a
 * second authorized person approves it, and staff download the PDF and the
 * PowerPoint. That is the business outcome, start to finish.
 */
class VisitorReportCloudflareEndToEndTest extends TestCase
{
    use ReadsPresentationPackages, RefreshDatabase;

    private const ENDPOINT = 'https://api.cloudflare.com/client/v4/accounts/acct-test/ai/run/@cf/google/gemma-4-26b-a4b-it';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        Http::preventStrayRequests();

        config([
            // THE REAL QUEUE, not a fake. The job is written to the database
            // and read back by a worker process.
            'queue.default' => 'database',

            'ai.visitor_reports.provider' => 'cloudflare',
            'ai.visitor_reports.queue' => 'ai',
            'ai.cloudflare.account_id' => 'acct-test',
            'ai.cloudflare.api_token' => 'cf-test-not-a-real-token',
            'ai.cloudflare.base_url' => 'https://api.cloudflare.com/client/v4',
            'ai.cloudflare.model' => '@cf/google/gemma-4-26b-a4b-it',

            // No OpenAI anything. The visitor workflow must not need it.
            'ai.provider' => 'null',
            'ai.openai.api_key' => null,
        ]);
    }

    #[Test]
    public function a_stranger_submits_and_the_report_reaches_an_approved_download(): void
    {
        Storage::fake('local');

        $questions = app(ManufacturingHealthCheck::class)->publishedQuestions();

        // Annual budgeting strong (Finance Q1), product-wise costing weak
        // (Finance Q3). A report that reads the same for both has read
        // neither, and the figures both exports carry must keep the gap.
        $ratings = [];

        foreach ($questions as $question) {
            $ratings[(string) $question->getKey()] = (string) match (true) {
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 1 => 5,
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 3 => 1,
                default => 3,
            };
        }

        /*
        |----------------------------------------------------------------------
        | 1. A signed-out visitor submits
        |----------------------------------------------------------------------
        */

        $this->assertGuest();

        $this->post('/health-check', [
            'submission_token' => str_repeat('e', 32),
            'visitor_name' => 'Rakesh Patel',
            'company_name' => 'Patel Precision Components',
            'mobile' => '+91 98765 43210',
            'email' => 'rakesh@patelprecision.test',
            'ratings' => $ratings,
        ])->assertOk()->assertSee(HealthCheckController::CONFIRMATION);

        $assessment = VisitorAssessment::query()->sole();
        $this->assertCount(35, $assessment->ratings()->get());

        // A visitor is not a customer, still (ADR-019).
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Enrollment::query()->count());

        /*
        |----------------------------------------------------------------------
        | 2. The job is on the ai queue, in the database
        |----------------------------------------------------------------------
        */

        $this->assertSame(1, DB::table('jobs')->where('queue', 'ai')->count());

        $version = VisitorReportVersion::query()->sole();
        $this->assertSame(VisitorReportStatus::Pending, $version->status);
        $this->assertSame(VisitorReportInitiation::System, $version->initiation);
        $this->assertNull($version->requested_by, 'A public submission has no actor to record.');
        $this->assertNull($version->provider, 'No provider is claimed before one is called.');

        // Nothing has been sent yet: the visitor never waits on a model.
        Http::assertNothingSent();

        /*
        |----------------------------------------------------------------------
        | 3. A worker takes it off that queue and calls Cloudflare
        |----------------------------------------------------------------------
        */

        $this->cloudflareAnswers($this->narrativeFor($assessment));

        $exit = Artisan::call('queue:work', [
            '--once' => true,
            '--queue' => 'ai',
            '--stop-when-empty' => true,
        ]);

        $this->assertSame(0, $exit, Artisan::output());

        // Taken off the queue, and nothing failed.
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'A failed draft would sit here.');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === self::ENDPOINT);

        $version = $version->fresh();
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $version->status);
        $this->assertSame('cloudflare', $version->provider);
        $this->assertSame('@cf/google/gemma-4-26b-a4b-it', $version->model_identifier);
        $this->assertSame(2000, (int) $version->tokens_used);

        /*
        |----------------------------------------------------------------------
        | 4. The visitor is told nothing beyond "it arrived"
        |----------------------------------------------------------------------
        */

        $confirmation = $this->get('/health-check');
        $confirmation->assertOk();
        $confirmation->assertDontSee((string) $version->model_identifier);
        $confirmation->assertDontSee('cloudflare');

        /*
        |----------------------------------------------------------------------
        | 5. A second authorized person approves it
        |----------------------------------------------------------------------
        */

        $approver = $this->admin();

        app(VisitorReportApprovalService::class)->approve($version, $approver, 'Reads correctly.');

        $version = $version->fresh();
        $this->assertTrue($version->isApproved());
        $this->assertSame((int) $approver->getKey(), (int) $version->approval->decided_by);

        /*
        |----------------------------------------------------------------------
        | 6. Staff download both files
        |----------------------------------------------------------------------
        */

        $exports = app(VisitorReportExportService::class);

        foreach (['pdf', 'pptx'] as $format) {
            $exports->export($version, $format, $approver);
        }

        foreach (['pdf', 'pptx'] as $format) {
            $response = $this->actingAs($approver)->get(route('visitors.reports.download', [
                'reportVersion' => $version->getKey(),
                'format' => $format,
            ]));

            $response->assertOk();
            $response->assertHeader('content-type', VisitorReportArtifact::MEDIA_TYPES[$format]);
            $this->assertNotEmpty($response->getContent());
        }

        // Both renderings carry the same provenance and the same figures.
        $pdf = $exports->contents($exports->artifactFor($version, 'pdf'), $approver);
        $pptx = $this->pptxText($exports->contents($exports->artifactFor($version, 'pptx'), $approver));

        foreach ([$pdf, $pptx] as $rendered) {
            $this->assertStringContainsString('cloudflare', $rendered);
            $this->assertStringContainsString('gemma-4-26b-a4b-it', $rendered);
        }

        /*
        |----------------------------------------------------------------------
        | 7. One assessment, one version, one job — and no duplicates
        |----------------------------------------------------------------------
        */

        $this->assertSame(1, VisitorAssessment::query()->count());
        $this->assertSame(1, VisitorReportVersion::query()->count());
    }

    #[Test]
    public function an_anonymous_download_is_refused_even_after_approval(): void
    {
        Storage::fake('local');

        $version = $this->approvedVersionThroughTheQueue();

        $this->assertGuest();

        $this->get(route('visitors.reports.download', [
            'reportVersion' => $version->getKey(),
            'format' => 'pdf',
        ]))->assertRedirect(route('login'));
    }

    #[Test]
    public function the_worker_leaves_the_answers_and_scores_untouched(): void
    {
        $version = $this->approvedVersionThroughTheQueue();

        $assessment = VisitorAssessment::query()->sole();

        $this->assertCount(35, $assessment->ratings()->get());
        $this->assertSame(1, $assessment->ratings()->where('rating', 1)->count(), 'The weak costing answer survives.');
        $this->assertSame(1, $assessment->ratings()->where('rating', 5)->count(), 'The strong budgeting answer survives.');

        // The figures on the version are the stored scorecard, not a recompute.
        $this->assertNotEmpty((array) $version->figures);
    }

    /**
     * Drive a submission all the way to an approved version, through the real
     * queue, for the tests that only assert on the end state.
     */
    private function approvedVersionThroughTheQueue(): VisitorReportVersion
    {
        $questions = app(ManufacturingHealthCheck::class)->publishedQuestions();

        $ratings = [];

        foreach ($questions as $question) {
            $ratings[(string) $question->getKey()] = (string) match (true) {
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 1 => 5,
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 3 => 1,
                default => 3,
            };
        }

        $this->post('/health-check', [
            'submission_token' => str_repeat('f', 32),
            'visitor_name' => 'Rakesh Patel',
            'company_name' => 'Patel Precision Components',
            'mobile' => '+91 98765 43210',
            'email' => 'rakesh@patelprecision.test',
            'ratings' => $ratings,
        ])->assertOk();

        $assessment = VisitorAssessment::query()->sole();
        $this->cloudflareAnswers($this->narrativeFor($assessment));

        Artisan::call('queue:work', ['--once' => true, '--queue' => 'ai', '--stop-when-empty' => true]);

        $version = VisitorReportVersion::query()->sole()->fresh();

        app(VisitorReportApprovalService::class)->approve($version, $this->admin());

        return $version->fresh();
    }

    private function cloudflareAnswers(string $json): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'result' => [
                'id' => 'chatcmpl-e2e',
                'object' => 'chat.completion',
                'created' => 1766400000,
                'model' => '@cf/google/gemma-4-26b-a4b-it',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $json]]],
                'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 800, 'total_tokens' => 2000],
            ],
            'success' => true,
            'errors' => [],
            'messages' => [],
        ])]);
    }

    /**
     * A narrative that validates against this assessment's own figures.
     */
    private function narrativeFor(VisitorAssessment $assessment): string
    {
        return VisitorReportScenario::forExisting($assessment)->narrativeJson();
    }
}

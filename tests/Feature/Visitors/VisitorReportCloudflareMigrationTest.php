<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportExportService;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Enums\HealthCheckDepartment;
use App\Enums\VisitorReportStatus;
use App\Exceptions\AiGenerationFailedException;
use App\Jobs\DraftVisitorReportJob;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsPresentationPackages;
use Tests\TestCase;

/**
 * The cutover from OpenAI to Cloudflare Workers AI (ADR-025), exercised the way
 * it will actually happen on the live system.
 *
 * THE SCENARIO THAT MATTERS IS NOT A FRESH INSTALL. It is a production
 * deployment that already holds a visitor assessment whose OpenAI draft failed
 * on an exhausted quota. Nothing may ask that visitor to submit again, the
 * failure must stay in the history, and one press of Retry must produce exactly
 * one Cloudflare-backed version carrying honest attribution. Those are the first
 * tests below.
 *
 * Unlike the rest of the visitor report suite, these do NOT bind a provider
 * double. They fake the HTTP client instead, so the real
 * CloudflareWorkersAiProvider runs - its URL, its headers, its payload and its
 * parser are all in the path under test. preventStrayRequests() means a request
 * this file did not arrange for fails the test rather than leaving the sandbox.
 */
class VisitorReportCloudflareMigrationTest extends TestCase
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

        // Every scenario below drives the job by hand, one call at a time, so
        // that each test controls exactly what the provider answers and how
        // many times it is asked. Without this the test queue runs the draft
        // inline from the scenario's constructor, before the HTTP fake for
        // that test has been arranged.
        Queue::fake();

        config([
            'ai.visitor_reports.provider' => 'cloudflare',
            'ai.cloudflare.account_id' => 'acct-test',
            'ai.cloudflare.api_token' => 'cf-test-not-a-real-token',
            'ai.cloudflare.base_url' => 'https://api.cloudflare.com/client/v4',
            'ai.cloudflare.model' => '@cf/google/gemma-4-26b-a4b-it',
            'ai.cloudflare.strict_schema' => true,

            // The customer pipeline stays off, and no OpenAI key exists
            // anywhere in these tests: the visitor workflow must not need one.
            'ai.provider' => 'null',
            'ai.openai.api_key' => null,
        ]);
    }

    /**
     * A Cloudflare answer carrying the given narrative.
     */
    private function cloudflareAnswers(string $json, int $tokens = 2000): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'result' => [
                'id' => 'chatcmpl-test',
                'object' => 'chat.completion',
                'created' => 1766400000,
                'model' => '@cf/google/gemma-4-26b-a4b-it',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $json]]],
                'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 800, 'total_tokens' => $tokens],
            ],
            'success' => true,
            'errors' => [],
            'messages' => [],
        ])]);
    }

    private function cloudflareFails(int $code, string $message, int $status): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'result' => null,
            'success' => false,
            'errors' => [['code' => $code, 'message' => $message]],
            'messages' => [],
        ], $status)]);
    }

    /*
    |--------------------------------------------------------------------------
    | The live rollout: a failed OpenAI draft, retried through Cloudflare
    |--------------------------------------------------------------------------
    */

    /**
     * The production state this change exists to resolve: a real assessment,
     * with real answers and real scores, whose OpenAI draft failed because the
     * quota was gone.
     */
    private function assessmentWithAFailedOpenAiDraft(): VisitorReportScenario
    {
        $scenario = new VisitorReportScenario($this->mixedRatings());

        $failed = VisitorReportVersion::query()->sole();
        $failed->forceFill([
            'provider' => 'openai',
            'model_identifier' => 'gpt-6.3-astra',
            'status' => VisitorReportStatus::Failed,
            'failure_reason' => 'The AI provider did not return a usable response: HTTP 429 (insufficient_quota)',
            'settled_at' => now()->subDay(),
            'tokens_used' => null,
        ])->save();

        return $scenario;
    }

    #[Test]
    public function retrying_a_failed_openai_draft_creates_one_cloudflare_version(): void
    {
        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $staff = $this->admin();
        $second = app(VisitorReportService::class)->request($scenario->assessment, $staff);

        (new DraftVisitorReportJob((int) $second->getKey()))->handle(app(VisitorReportService::class));

        $versions = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $scenario->assessment->getKey())
            ->orderBy('version_number')
            ->get();

        // EXACTLY TWO. One press of Retry is one new version, not a second
        // automatic draft and not a duplicate.
        $this->assertCount(2, $versions);
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $versions[1]->fresh()->status);
        $this->assertSame('cloudflare', $versions[1]->fresh()->provider);
        $this->assertSame('@cf/google/gemma-4-26b-a4b-it', $versions[1]->fresh()->model_identifier);

        Http::assertSentCount(1);
    }

    #[Test]
    public function the_earlier_openai_failure_stays_in_the_history_unchanged(): void
    {
        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $first = VisitorReportVersion::query()->sole();
        $before = $first->only(['provider', 'model_identifier', 'status', 'failure_reason']);

        $second = app(VisitorReportService::class)->request($scenario->assessment, $this->admin());
        (new DraftVisitorReportJob((int) $second->getKey()))->handle(app(VisitorReportService::class));

        // HISTORICALLY ACCURATE. That attempt really was made against OpenAI
        // and really did fail on quota; rewriting it to say Cloudflare would
        // be a lie in the audit trail.
        $this->assertSame($before, $first->fresh()->only(['provider', 'model_identifier', 'status', 'failure_reason']));
        $this->assertSame('openai', $first->fresh()->provider);
    }

    #[Test]
    public function retrying_preserves_every_answer_and_every_score(): void
    {
        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $ratingsBefore = $scenario->assessment->ratings()->orderBy('id')->pluck('rating')->all();
        $scoresBefore = (array) VisitorReportVersion::query()->sole()->figures;

        $second = app(VisitorReportService::class)->request($scenario->assessment, $this->admin());
        (new DraftVisitorReportJob((int) $second->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame($ratingsBefore, $scenario->assessment->fresh()->ratings()->orderBy('id')->pluck('rating')->all());
        $this->assertCount(35, $ratingsBefore);

        // The new version snapshots the SAME authoritative figures. The
        // provider changed; the arithmetic did not.
        $this->assertSame(
            $scoresBefore['overall'] ?? null,
            ((array) $second->fresh()->figures)['overall'] ?? null,
        );
    }

    #[Test]
    public function the_visitor_is_never_asked_to_submit_again(): void
    {
        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $assessmentsBefore = VisitorAssessment::query()->count();

        $second = app(VisitorReportService::class)->request($scenario->assessment, $this->admin());
        (new DraftVisitorReportJob((int) $second->getKey()))->handle(app(VisitorReportService::class));

        // Retrying a report creates no assessment, touches no submission
        // token, and needs nothing from the visitor.
        $this->assertSame($assessmentsBefore, VisitorAssessment::query()->count());
        $this->assertSame(
            $scenario->assessment->submission_token,
            $scenario->assessment->fresh()->submission_token,
        );
    }

    #[Test]
    public function no_migration_regenerates_old_reports(): void
    {
        // A migration that re-drafted every historical report on deploy would
        // spend the whole daily allowance before an operator had logged in.
        $migrations = glob(database_path('migrations/*.php')) ?: [];

        foreach ($migrations as $file) {
            $source = (string) file_get_contents($file);

            $this->assertStringNotContainsString('DraftVisitorReportJob', $source, basename($file));
            $this->assertStringNotContainsString('VisitorReportService', $source, basename($file));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | In-flight work: the recorded provider is the provider that was called
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_version_queued_before_the_cutover_records_cloudflare_when_cloudflare_answers(): void
    {
        // The row is written `pending` with NO provider on it, and the job
        // carries only an id. So a job queued while .env said openai is
        // fulfilled by whatever the worker resolves when it runs - and the
        // provider column is written from the provider that actually answered,
        // after it answered. The two cannot disagree.
        $scenario = new VisitorReportScenario(3);
        $pending = VisitorReportVersion::query()->sole();

        $this->assertNull($pending->provider, 'A pending draft must not claim a provider before one is called.');

        $this->cloudflareAnswers($scenario->narrativeJson());

        (new DraftVisitorReportJob((int) $pending->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame('cloudflare', $pending->fresh()->provider);
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $pending->fresh()->status);
    }

    #[Test]
    public function an_obsolete_openai_setting_fails_the_draft_with_the_line_to_change(): void
    {
        config(['ai.visitor_reports.provider' => 'openai']);

        $scenario = new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        // No Http::fake. A silent fall back onto Cloudflare would make a
        // request and fail this test.
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $fresh = $version->fresh();

        $this->assertSame(VisitorReportStatus::Failed, $fresh->status);
        $this->assertStringContainsString('AI_VISITOR_REPORT_PROVIDER=cloudflare', (string) $fresh->failure_reason);
        Http::assertNothingSent();

        // The answers survive a misconfigured deployment untouched.
        $this->assertCount(35, $scenario->assessment->fresh()->ratings()->get());
    }

    #[Test]
    public function missing_cloudflare_credentials_fail_the_draft_without_retrying(): void
    {
        config(['ai.cloudflare.api_token' => '']);

        new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame(VisitorReportStatus::Failed, $version->fresh()->status);
        $this->assertStringContainsString('CLOUDFLARE_AI_API_TOKEN', (string) $version->fresh()->failure_reason);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_exhausted_daily_allowance_settles_rather_than_burning_attempts(): void
    {
        new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        $this->cloudflareFails(3036, 'You have used up your daily free allocation of 10,000 neurons.', 429);

        // It does NOT throw: the queue would otherwise spend two more attempts
        // over two and a half minutes to be told the same thing, and would keep
        // calling an endpoint that has already refused until 00:00 UTC.
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame(VisitorReportStatus::Failed, $version->fresh()->status);
        $this->assertStringContainsString('daily free Workers AI allocation', (string) $version->fresh()->failure_reason);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_temporary_capacity_failure_leaves_the_row_pending_so_the_queue_retries(): void
    {
        new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        $this->cloudflareFails(3040, 'Capacity temporarily exceeded, please try again.', 429);

        try {
            (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));
            $this->fail('A transient failure must throw so the queue retries it.');
        } catch (AiGenerationFailedException $e) {
            $this->assertTrue($e->isRetryable());
        }

        // Still pending: the operator sees "Drafting", because that is what is
        // happening.
        $this->assertSame(VisitorReportStatus::Pending, $version->fresh()->status);
    }

    #[Test]
    public function the_worker_timeout_follows_the_cloudflare_timeout(): void
    {
        // This read was ai.openai.timeout before the cutover. Left alone, the
        // worker's ceiling would have stayed pinned to a transport that is no
        // longer called - and a raised CLOUDFLARE_AI_TIMEOUT would be killed by
        // the worker mid-request, which is the double-call the margin exists to
        // prevent.
        config(['ai.cloudflare.timeout' => 300]);

        $this->assertSame(360, (new DraftVisitorReportJob(1))->timeout());

        config(['ai.cloudflare.timeout' => 120]);

        $this->assertSame(180, (new DraftVisitorReportJob(1))->timeout());
    }

    #[Test]
    public function two_competing_workers_cannot_produce_two_active_versions(): void
    {
        $scenario = new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        $this->cloudflareAnswers($scenario->narrativeJson());

        $service = app(VisitorReportService::class);

        (new DraftVisitorReportJob((int) $version->getKey()))->handle($service);
        (new DraftVisitorReportJob((int) $version->getKey()))->handle($service);

        // fulfil() refuses anything but a pending row, so the second worker
        // calls nothing at all.
        Http::assertSentCount(1);
        $this->assertSame(1, VisitorReportVersion::query()->count());
    }

    #[Test]
    public function a_double_click_on_generate_does_not_create_two_versions(): void
    {
        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $service = app(VisitorReportService::class);
        $staff = $this->admin();

        $first = $service->request($scenario->assessment, $staff);

        // The second press, before the first draft has settled, is refused:
        // two drafts of the same answers would differ only by chance.
        try {
            $service->request($scenario->assessment->fresh(), $staff);
            $this->fail('A second request while one is in flight must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already being written', $e->getMessage());
        }

        $this->assertSame(2, VisitorReportVersion::query()->count());
        $this->assertSame(2, (int) $first->version_number);
    }

    /*
    |--------------------------------------------------------------------------
    | Report quality: the mixed fixture must survive the new provider
    |--------------------------------------------------------------------------
    */

    /**
     * Annual budgeting strong, product-wise costing weak.
     *
     * Q1 is "Do you prepare an annual budget..." (Planning) and Q3 is "Are you
     * regularly reviewing product-wise costing..." (Execution), both in Finance
     * & Profitability. A report that reads the same for both has not read
     * either.
     *
     * @return array<int, int>
     */
    private function mixedRatings(): array
    {
        $questions = ManufacturingHealthCheck::class;
        $published = app($questions)->publishedQuestions();

        $ratings = [];

        foreach ($published as $question) {
            $ratings[(int) $question->getKey()] = match (true) {
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 1 => 5,
                $question->department === HealthCheckDepartment::Finance && (int) $question->position === 3 => 1,
                default => 3,
            };
        }

        return $ratings;
    }

    #[Test]
    public function the_mixed_fixture_keeps_its_two_distinct_answers_end_to_end(): void
    {
        $scenario = new VisitorReportScenario($this->mixedRatings());
        $this->cloudflareAnswers($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $fresh = $version->fresh();
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $fresh->status);

        // The figures the model was given, and the figures both exports will
        // read, still carry the gap between the two answers.
        $ratings = $scenario->assessment->ratings()->with('question')->get();

        $budget = $ratings->first(fn ($r): bool => $r->question->department === HealthCheckDepartment::Finance
            && (int) $r->question->position === 1);
        $costing = $ratings->first(fn ($r): bool => $r->question->department === HealthCheckDepartment::Finance
            && (int) $r->question->position === 3);

        $this->assertSame(5, (int) $budget->rating, 'Annual budgeting was answered strong.');
        $this->assertSame(1, (int) $costing->rating, 'Product-wise costing was answered weak.');
    }

    #[Test]
    public function the_request_carries_the_weak_costing_answer_to_the_provider(): void
    {
        $scenario = new VisitorReportScenario($this->mixedRatings());
        $this->cloudflareAnswers($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        Http::assertSent(function (Request $r): bool {
            $context = $r->data()['messages'][1]['content'] ?? '';

            // The instrument's own wording, and the per-question ratings, are
            // what let a model say something specific about costing rather
            // than something generic about finance.
            return str_contains($context, 'product-wise costing')
                && str_contains($context, 'annual budget');
        });
    }

    #[Test]
    public function nothing_identifying_reaches_cloudflare(): void
    {
        $scenario = new VisitorReportScenario($this->mixedRatings());
        $assessment = $scenario->assessment;

        $this->cloudflareAnswers($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        Http::assertSent(function (Request $r) use ($assessment): bool {
            $body = json_encode($r->data());

            foreach ([
                $assessment->visitor_name,
                $assessment->company_name,
                $assessment->email,
                $assessment->mobile,
                $assessment->submission_token,
            ] as $identifier) {
                if (is_string($identifier) && $identifier !== '' && str_contains((string) $body, $identifier)) {
                    return false;
                }
            }

            return true;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Approval and both downloads, after a Cloudflare draft
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_cloudflare_draft_is_approved_by_a_second_person_and_exports_both_files(): void
    {
        Storage::fake('local');

        $scenario = $this->assessmentWithAFailedOpenAiDraft();
        $this->cloudflareAnswers($scenario->narrativeJson());

        $requester = $this->admin();
        $version = app(VisitorReportService::class)->request($scenario->assessment, $requester);
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version = $version->fresh();
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $version->status);

        // NO SELF-APPROVAL, still. The person who asked may not be the person
        // who signs it off.
        $approver = $this->admin();
        app(VisitorReportApprovalService::class)->approve($version, $approver, 'Reads correctly.');

        $version = $version->fresh();
        $this->assertTrue($version->isApproved());

        $exports = app(VisitorReportExportService::class);
        $pdf = $exports->export($version, VisitorReportArtifact::FORMAT_PDF, $approver);
        $pptx = $exports->export($version, VisitorReportArtifact::FORMAT_PPTX, $approver);

        $disk = Storage::disk('local');

        foreach ([$pdf, $pptx] as $artifact) {
            $this->assertTrue($disk->exists($artifact->path));
            $this->assertGreaterThan(0, $artifact->byte_size);
            $this->assertSame(
                hash('sha256', (string) $disk->get($artifact->path)),
                $artifact->checksum_sha256,
            );
        }

        // Both exports read the SAME approved version.
        $this->assertSame((int) $version->getKey(), (int) $pdf->visitor_report_version_id);
        $this->assertSame((int) $version->getKey(), (int) $pptx->visitor_report_version_id);
    }

    #[Test]
    public function both_exports_show_cloudflare_and_the_model_as_provenance(): void
    {
        Storage::fake('local');

        $scenario = new VisitorReportScenario($this->mixedRatings());
        $this->cloudflareAnswers($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version = $version->fresh();
        $approver = $this->admin();
        app(VisitorReportApprovalService::class)->approve($version, $approver);
        $version = $version->fresh();

        $exports = app(VisitorReportExportService::class);
        $pdf = $exports->contents($exports->export($version, VisitorReportArtifact::FORMAT_PDF, $approver), $approver);
        $pptx = $exports->export($version, VisitorReportArtifact::FORMAT_PPTX, $approver);

        // Wherever the old implementation displayed provenance, the new one
        // displays the new provider.
        $this->assertStringContainsString('cloudflare', $pdf);
        $this->assertStringContainsString('gemma-4-26b-a4b-it', $pdf);

        // The .pptx is a zip; its slide XML carries the same line.
        $xml = $this->pptxText($exports->contents($pptx, $approver));
        $this->assertStringContainsString('cloudflare', $xml);
        $this->assertStringContainsString('gemma-4-26b-a4b-it', $xml);
    }

    #[Test]
    public function an_already_approved_openai_report_keeps_its_original_attribution(): void
    {
        Storage::fake('local');

        $scenario = new VisitorReportScenario(3);
        $this->cloudflareAnswers($scenario->narrativeJson());

        // An approved report written by OpenAI before the cutover.
        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));
        $version = $version->fresh();
        $version->forceFill(['provider' => 'openai', 'model_identifier' => 'gpt-6.3-astra'])->save();

        $approver = $this->admin();
        app(VisitorReportApprovalService::class)->approve($version->fresh(), $approver);
        $version = $version->fresh();

        $exports = app(VisitorReportExportService::class);
        $pdf = $exports->contents($exports->export($version, VisitorReportArtifact::FORMAT_PDF, $approver), $approver);

        // Its text and its attribution are what they were. A report in a
        // consultant's hand does not change because configuration did.
        $this->assertStringContainsString('openai', $pdf);
        $this->assertStringContainsString('gpt-6.3-astra', $pdf);
        $this->assertStringNotContainsString('cloudflare', $pdf);
    }
}

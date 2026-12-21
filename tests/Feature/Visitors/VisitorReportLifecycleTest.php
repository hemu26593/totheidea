<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Enums\ActorSource;
use App\Enums\AuditAction;
use App\Enums\HealthCheckDepartment;
use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use App\Exceptions\AiGenerationFailedException;
use App\Exceptions\AiProviderNotConfiguredException;
use App\Jobs\DraftVisitorReportJob;
use App\Models\AuditLog;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\RecordingAiProvider;
use Tests\TestCase;

/**
 * The drafting half of the visitor report: who may ask for one, when one is
 * queued, what happens when the provider cannot answer, and that no path
 * produces two versions for the same request.
 *
 * Every test here binds a provider double. The real provider is never reached,
 * and the unconfigured one refuses, so there is no arrangement in which a test
 * run makes a network call.
 */
class VisitorReportLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        // Nothing in a test run may reach a real provider. An arrangement that
        // forgets to bind the double gets the refusing provider, not OpenAI.
        config(['ai.visitor_reports.provider' => 'null', 'ai.provider' => 'null']);
    }

    /**
     * Bind the double for the visitor-report service only, through the same
     * contextual binding production uses, so the customer-facing AI provider
     * stays whatever configuration says it is.
     */
    private function fakeProvider(array|string|\Throwable $script): RecordingAiProvider
    {
        $double = new RecordingAiProvider($script);

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => $double);

        return $double;
    }

    /*
    |--------------------------------------------------------------------------
    | A submission queues a draft
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function recording_an_assessment_queues_exactly_one_draft(): void
    {
        Queue::fake();

        $scenario = new VisitorReportScenario(3);

        Queue::assertPushed(DraftVisitorReportJob::class, 1);

        $version = VisitorReportVersion::query()->sole();

        $this->assertSame((int) $scenario->assessment->getKey(), (int) $version->visitor_assessment_id);
        $this->assertSame(1, $version->version_number);
        $this->assertSame(VisitorReportStatus::Pending, $version->status);
        $this->assertSame(VisitorReportInitiation::System, $version->initiation);
        $this->assertNull($version->requested_by, 'An automatic draft must not name a staff member.');
    }

    #[Test]
    public function the_version_snapshots_the_figures_before_the_provider_is_called(): void
    {
        Queue::fake();

        $scenario = new VisitorReportScenario(4);
        $version = VisitorReportVersion::query()->sole();

        $figures = $version->figures;

        $this->assertSame(140, $figures['overall']['raw']);
        $this->assertSame(175, $figures['overall']['max']);
        $this->assertSame('Good', $figures['overall']['band']);
        $this->assertCount(7, $figures['departments']);
        $this->assertCount(5, $figures['stages']);
        $this->assertCount(35, $figures['questions']);
        $this->assertSame('Patel Precision Components', $figures['business_name']);
        $this->assertSame(
            (int) $scenario->assessment->visitor_assessment_version_id,
            (int) $version->visitor_assessment_version_id,
        );
    }

    #[Test]
    public function a_rolled_back_submission_queues_nothing(): void
    {
        Queue::fake();

        $scenario = new VisitorReportScenario(3);
        $before = DraftVisitorReportJob::class;

        // A second recording that fails mid-transaction must leave no job and no
        // version behind. An unknown question id is refused by the service after
        // it has opened its transaction.
        try {
            app(VisitorAssessmentService::class)->record(
                VisitorReportScenario::details(companyName: 'Second Shop'),
                [999999 => 3],
            );
            $this->fail('A rating for an unknown question should have been refused.');
        } catch (\Throwable) {
            // expected
        }

        Queue::assertPushed($before, 1);
        $this->assertSame(1, VisitorReportVersion::query()->count());
        $this->assertSame(1, VisitorAssessment::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The job drafts
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_queued_job_produces_a_draft_awaiting_approval(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $double = $this->fakeProvider($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version->refresh();

        $this->assertSame(VisitorReportStatus::AwaitingApproval, $version->status);
        $this->assertSame('recording-double', $version->provider);
        $this->assertSame('test-model', $version->model_identifier);
        $this->assertSame(42, $version->tokens_used);
        $this->assertNotNull($version->generated_at);
        $this->assertNull($version->failure_reason);
        $this->assertNotEmpty($version->content['executive_summary']['headline']);
        $this->assertCount(1, $double->requests);
    }

    #[Test]
    public function a_second_run_of_the_same_job_changes_nothing(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $double = $this->fakeProvider([$scenario->narrativeJson()]);

        $version = VisitorReportVersion::query()->sole();
        $job = new DraftVisitorReportJob((int) $version->getKey());

        $job->handle(app(VisitorReportService::class));
        $first = $version->fresh()->generated_at;

        // The double is scripted once: a second provider call would throw.
        $job->handle(app(VisitorReportService::class));

        $this->assertCount(1, $double->requests, 'A retried job must not call the provider again.');
        $this->assertEquals($first, $version->fresh()->generated_at);
        $this->assertSame(1, VisitorReportVersion::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_transport_failure_leaves_the_row_pending_so_the_queue_retries(): void
    {
        Queue::fake();
        new VisitorReportScenario(3);
        $this->fakeProvider(new AiGenerationFailedException('The provider could not be reached.'));

        $version = VisitorReportVersion::query()->sole();

        try {
            (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));
            $this->fail('A transport failure must escape so the queue can retry it.');
        } catch (AiGenerationFailedException) {
            // expected
        }

        $this->assertSame(VisitorReportStatus::Pending, $version->fresh()->status);
    }

    #[Test]
    public function the_jobs_failed_hook_records_the_failure_for_staff(): void
    {
        Queue::fake();
        new VisitorReportScenario(3);
        $this->fakeProvider('{}');

        $version = VisitorReportVersion::query()->sole();

        (new DraftVisitorReportJob((int) $version->getKey()))
            ->failed(new AiGenerationFailedException('The provider could not be reached.'));

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Failed, $version->status);
        $this->assertNotNull($version->failure_reason);
        $this->assertNotNull($version->settled_at);
        $this->assertTrue($version->status->invitesRetry());
    }

    #[Test]
    public function an_unconfigured_provider_fails_the_draft_without_retrying(): void
    {
        Queue::fake();
        new VisitorReportScenario(3);
        $this->fakeProvider(AiProviderNotConfiguredException::missingCredential('openai', 'OPENAI_API_KEY'));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Failed, $version->status);
        $this->assertNotNull($version->failure_reason);
    }

    #[Test]
    public function malformed_model_output_fails_the_draft_and_keeps_the_answers(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $this->fakeProvider('{"executive_summary": {"headline": "too short"}}');

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Failed, $version->status);
        $this->assertNull($version->content);
        $this->assertNotNull($version->raw_output, 'The rejected output is kept so staff can see what came back.');

        // The assessment itself is untouched.
        $this->assertSame(35, $scenario->assessment->ratings()->count());
        $this->assertSame(13, $scenario->assessment->scores()->count());
    }

    #[Test]
    public function output_that_cites_a_question_from_another_department_is_refused(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);

        $narrative = $scenario->narrative();
        // Point the first department's first finding at a question that exists
        // but belongs somewhere else.
        $other = app(VisitorReportService::class)
            ->figuresFor($scenario->assessment)
            ->referencesFor(HealthCheckDepartment::Quality->value);
        $narrative['departments'][0]['findings'][0]['question_refs'] = [$other[0]];

        $this->fakeProvider(json_encode($narrative, JSON_THROW_ON_ERROR));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame(VisitorReportStatus::Failed, $version->fresh()->status);
    }

    #[Test]
    public function output_that_invents_a_financial_figure_is_refused(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);

        $this->fakeProvider($scenario->narrativeJson([
            'executive_summary' => [
                'headline' => 'Weak costing is losing this business INR 400000 every quarter',
            ],
        ]));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Failed, $version->status);
        $this->assertStringContainsString('currency', (string) $version->failure_reason);
    }

    #[Test]
    public function output_that_invents_an_industry_benchmark_is_refused(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);

        $this->fakeProvider($scenario->narrativeJson([
            'executive_summary' => [
                'headline' => 'Performance sits below the industry average for this sector',
            ],
        ]));

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame(VisitorReportStatus::Failed, $version->fresh()->status);
    }

    /*
    |--------------------------------------------------------------------------
    | Historical assessments and manual requests
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_assessment_recorded_before_phase_three_has_no_version_until_staff_ask(): void
    {
        Queue::fake();

        // An assessment from before the feature existed: recorded, then its
        // auto-requested version removed, which is the state a migration leaves.
        $scenario = new VisitorReportScenario(3);
        VisitorReportVersion::query()->getQuery()->delete();

        $this->assertSame(0, VisitorReportVersion::query()->count());
        Queue::assertPushed(DraftVisitorReportJob::class, 1);

        $admin = $this->admin();
        $version = app(VisitorReportService::class)->request($scenario->assessment, $admin);

        $this->assertSame(1, $version->version_number);
        $this->assertSame(VisitorReportInitiation::Staff, $version->initiation);
        $this->assertSame((int) $admin->getKey(), (int) $version->requested_by);
        Queue::assertPushed(DraftVisitorReportJob::class, 2);
    }

    #[Test]
    public function the_report_migrations_only_create_tables(): void
    {
        // "Do not automatically send historical assessments to OpenAI when
        // migrations run" is a property of the migration files themselves: a
        // backfill added later would have to reach for the job, the service or
        // a write, and this fails the moment one of them appears.
        $files = glob(database_path('migrations/*_visitor_report_*.php'));

        $this->assertCount(3, $files);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);

            foreach (['DraftVisitorReportJob', 'VisitorReportService', 'dispatch', '::insert', 'VisitorAssessment'] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $source,
                    basename($file).' must create its table and nothing else.',
                );
            }
        }
    }

    #[Test]
    public function staff_without_generate_permission_cannot_request_a_draft(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        VisitorReportVersion::query()->getQuery()->delete();

        $this->expectException(RuntimeException::class);

        app(VisitorReportService::class)->request($scenario->assessment, $this->staff());
    }

    #[Test]
    public function a_draft_cannot_be_requested_while_one_is_in_flight(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);

        $this->expectException(RuntimeException::class);

        app(VisitorReportService::class)->request($scenario->assessment, $this->admin());
    }

    #[Test]
    public function a_failed_draft_can_be_retried_and_becomes_a_new_version(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $this->fakeProvider(['{"nope": true}', $scenario->narrativeJson()]);

        $first = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $first->getKey()))->handle(app(VisitorReportService::class));
        $this->assertSame(VisitorReportStatus::Failed, $first->fresh()->status);

        $admin = $this->admin();
        $second = app(VisitorReportService::class)->request($scenario->assessment, $admin);

        $this->assertSame(2, $second->version_number);
        $this->assertSame((int) $admin->getKey(), (int) $second->requested_by);

        (new DraftVisitorReportJob((int) $second->getKey()))->handle(app(VisitorReportService::class));

        $this->assertSame(VisitorReportStatus::AwaitingApproval, $second->fresh()->status);
        $this->assertSame(VisitorReportStatus::Failed, $first->fresh()->status);
    }

    #[Test]
    public function the_automatic_request_is_audited_as_system_initiated(): void
    {
        Queue::fake();
        new VisitorReportScenario(3);

        $entry = AuditLog::query()
            ->where('action', AuditAction::VisitorReportRequested->value)
            ->sole();

        $this->assertNull($entry->actor_id, 'An automatic draft has no staff member to credit.');
        $this->assertSame(ActorSource::System, $entry->source);
    }

    #[Test]
    public function a_manual_request_is_audited_against_the_staff_member_who_asked(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        VisitorReportVersion::query()->getQuery()->delete();
        AuditLog::query()->getQuery()->delete();

        $admin = $this->admin();
        app(VisitorReportService::class)->request($scenario->assessment, $admin);

        $entry = AuditLog::query()
            ->where('action', AuditAction::VisitorReportRequested->value)
            ->sole();

        $this->assertSame((int) $admin->getKey(), (int) $entry->actor_id);
        $this->assertSame(ActorSource::InternalUser, $entry->source);
    }

    /*
    |--------------------------------------------------------------------------
    | Immutability
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_stored_figures_cannot_be_rewritten(): void
    {
        Queue::fake();
        new VisitorReportScenario(3);

        $version = VisitorReportVersion::query()->sole();
        $figures = $version->figures;
        $figures['overall']['raw'] = 175;

        $this->expectException(RuntimeException::class);

        $version->forceFill(['figures' => $figures])->save();
    }

    #[Test]
    public function a_decided_version_cannot_be_changed_or_deleted(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $this->fakeProvider($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        app(VisitorReportApprovalService::class)->approve($version->fresh(), $this->admin());
        $version->refresh();

        try {
            $version->forceFill(['status' => VisitorReportStatus::Rejected])->save();
            $this->fail('An approved version must not be reopened.');
        } catch (RuntimeException) {
            // expected
        }

        $this->expectException(RuntimeException::class);
        $version->delete();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Enums\VisitorReportStatus;
use App\Jobs\DraftVisitorReportJob;
use App\Livewire\Visitors\Show;
use App\Models\User;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingAiProvider;
use Tests\TestCase;

/**
 * The screen staff actually work from, and one journey that goes through the
 * real queue rather than a fake of it.
 *
 * The component is an HTTP endpoint, so every action is called directly here —
 * which is how an unauthorized caller would reach it — rather than through the
 * buttons the template happens to render.
 */
class VisitorReportScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAuthorization();
        $this->superAdmin(['email' => 'seed@totheidea.test']);
        $this->seed(ManufacturingHealthCheckSeeder::class);

        config(['ai.visitor_reports.provider' => 'null', 'ai.provider' => 'null']);
    }

    private function bindProvider(string $narrative): RecordingAiProvider
    {
        $double = new RecordingAiProvider([$narrative, $narrative]);

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => $double);

        return $double;
    }

    /*
    |--------------------------------------------------------------------------
    | The journey, through the real queue
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_public_submission_drafts_through_the_queue_and_ends_in_two_downloads(): void
    {
        config(['queue.default' => 'database']);

        $instrument = app(ManufacturingHealthCheck::class)->publishedVersion();
        $questions = $instrument->questions()->orderBy('position')->get();

        // 1. The visitor submits, and is told only that it was submitted.
        $token = $this->get(route('visitors.health-check'))->assertOk()->viewData('submissionToken');

        $this->post(route('visitors.health-check.submit'), [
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
        ])->assertOk()->assertSee('Thank you', escape: false);

        $assessment = VisitorAssessment::query()->sole();

        // 2. A real job is sitting on a real queue.
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(
            VisitorReportStatus::Pending,
            VisitorReportVersion::query()->sole()->status,
        );

        // 3. A worker picks it up.
        $scenario = VisitorReportScenario::forExisting($assessment);

        $this->bindProvider($scenario->narrativeJson());
        $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();

        $version = VisitorReportVersion::query()->sole();
        $this->assertSame(VisitorReportStatus::AwaitingApproval, $version->status);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);

        // 4. A different person approves it.
        $approver = $this->admin();
        app(VisitorReportApprovalService::class)->approve($version, $approver);

        // 5. Both files download.
        foreach (['pdf', 'pptx'] as $format) {
            $this->actingAs($approver)
                ->get(route('visitors.reports.download', [
                    'reportVersion' => $version->getKey(),
                    'format' => $format,
                ]))
                ->assertOk();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The screen
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_screen_shows_the_status_and_the_approved_narrative(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $this->bindProvider($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));
        app(VisitorReportApprovalService::class)->approve($version->fresh(), $this->admin());

        Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $scenario->assessment])
            ->assertOk()
            ->assertSee(VisitorReportStatus::Approved->label())
            ->assertSee($version->fresh()->content['executive_summary']['headline'])
            ->assertSee('Download PDF')
            ->assertSee('Download PowerPoint');
    }

    #[Test]
    public function staff_see_the_report_but_are_offered_no_action_they_may_not_take(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        $this->bindProvider($scenario->narrativeJson());

        $version = VisitorReportVersion::query()->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        Livewire::actingAs($this->staff())
            ->test(Show::class, ['assessment' => $scenario->assessment])
            ->assertOk()
            ->assertSee(VisitorReportStatus::AwaitingApproval->label())
            ->assertDontSee('Approve report');
    }

    #[Test]
    public function the_generate_action_is_refused_for_staff_who_cannot_generate(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        VisitorReportVersion::query()->getQuery()->delete();

        Livewire::actingAs($this->staff())
            ->test(Show::class, ['assessment' => $scenario->assessment])
            ->call('generateReport')
            ->assertForbidden();

        $this->assertSame(0, VisitorReportVersion::query()->count());
    }

    #[Test]
    public function the_approve_action_is_refused_for_the_requester(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);
        VisitorReportVersion::query()->getQuery()->delete();

        $requester = $this->admin();
        $version = app(VisitorReportService::class)->request($scenario->assessment, $requester);

        $this->bindProvider($scenario->narrativeJson());
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        Livewire::actingAs($requester)
            ->test(Show::class, ['assessment' => $scenario->assessment])
            ->call('approveReport', $version->getKey())
            ->assertForbidden();

        $this->assertSame(VisitorReportStatus::AwaitingApproval, $version->fresh()->status);
    }

    #[Test]
    public function an_action_cannot_be_pointed_at_another_assessments_report(): void
    {
        Queue::fake();

        $mine = new VisitorReportScenario(3);
        $theirs = new VisitorReportScenario(3, VisitorReportScenario::details(
            visitorName: 'Asha Mehta',
            companyName: 'Mehta Tooling',
            email: 'asha@mehtatooling.test',
            mobile: '9811122233',
        ));

        $theirVersion = VisitorReportVersion::query()
            ->where('visitor_assessment_id', $theirs->assessment->getKey())
            ->sole();

        $this->bindProvider($theirs->narrativeJson());
        (new DraftVisitorReportJob((int) $theirVersion->getKey()))->handle(app(VisitorReportService::class));

        Livewire::actingAs($this->admin())
            ->test(Show::class, ['assessment' => $mine->assessment])
            ->call('approveReport', $theirVersion->getKey())
            ->assertHasErrors();

        $this->assertSame(VisitorReportStatus::AwaitingApproval, $theirVersion->fresh()->status);
    }

    #[Test]
    public function a_user_without_visitor_access_cannot_mount_the_screen_at_all(): void
    {
        Queue::fake();
        $scenario = new VisitorReportScenario(3);

        Livewire::actingAs(User::factory()->create())
            ->test(Show::class, ['assessment' => $scenario->assessment])
            ->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->get('/visitors/'.$scenario->assessment->getKey())
            ->assertForbidden();
    }
}

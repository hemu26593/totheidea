<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\Reporting\VisitorReportApprovalService;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Enums\AiApprovalDecision;
use App\Enums\AuditAction;
use App\Enums\VisitorReportStatus;
use App\Jobs\DraftVisitorReportJob;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\VisitorReportApproval;
use App\Models\VisitorReportVersion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\RecordingAiProvider;
use Tests\TestCase;

/**
 * Who may approve a visitor report, and who may not — including the one rule
 * that is easiest to lose: a Super Admin cannot approve a draft they asked for
 * themselves, because `approve` is a guarded ability and Gate::before does not
 * reach it.
 */
class VisitorReportApprovalTest extends TestCase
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

    /**
     * A drafted version awaiting approval, requested by $requester (or by the
     * system when none is given).
     */
    private function awaitingApproval(?User $requester = null): VisitorReportVersion
    {
        $scenario = new VisitorReportScenario(3);

        // Built BEFORE the binding: the scenario reads figures through the
        // container, and a closure that built it lazily would resolve the
        // service that is resolving the provider.
        $narrative = $scenario->narrativeJson();

        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => new RecordingAiProvider($narrative));

        if ($requester !== null) {
            VisitorReportVersion::query()->getQuery()->delete();
            app(VisitorReportService::class)->request($scenario->assessment, $requester);
        }

        $version = VisitorReportVersion::query()->latest('id')->sole();
        (new DraftVisitorReportJob((int) $version->getKey()))->handle(app(VisitorReportService::class));

        return $version->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Approving and rejecting
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_authorized_user_can_approve_a_system_requested_draft(): void
    {
        $version = $this->awaitingApproval();
        $approver = $this->admin();

        app(VisitorReportApprovalService::class)->approve($version, $approver, 'Reads correctly.');

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Approved, $version->status);
        $this->assertTrue($version->isApproved());
        $this->assertNotNull($version->settled_at);

        $approval = $version->approval()->sole();
        $this->assertSame((int) $approver->getKey(), (int) $approval->decided_by);
        $this->assertSame('Reads correctly.', $approval->remark);
        $this->assertTrue($approval->isApproved());

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::VisitorReportApproved->value,
            'actor_id' => $approver->getKey(),
        ]);
    }

    #[Test]
    public function an_authorized_user_can_reject_a_draft(): void
    {
        $version = $this->awaitingApproval();

        app(VisitorReportApprovalService::class)->reject($version, $this->admin(), 'Overstates the finance findings.');

        $version->refresh();

        $this->assertSame(VisitorReportStatus::Rejected, $version->status);
        $this->assertTrue($version->approval()->sole()->isRejected());
        $this->assertTrue($version->status->invitesRetry());
    }

    #[Test]
    public function a_version_can_only_be_decided_once(): void
    {
        $version = $this->awaitingApproval();

        app(VisitorReportApprovalService::class)->approve($version, $this->admin());

        $this->expectException(RuntimeException::class);

        app(VisitorReportApprovalService::class)->approve($version->fresh(), $this->admin());
    }

    #[Test]
    public function a_pending_draft_cannot_be_approved(): void
    {
        new VisitorReportScenario(3);
        $version = VisitorReportVersion::query()->sole();

        $this->assertSame(VisitorReportStatus::Pending, $version->status);

        $this->expectException(RuntimeException::class);

        app(VisitorReportApprovalService::class)->approve($version, $this->admin());
    }

    /*
    |--------------------------------------------------------------------------
    | No self-approval
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_staff_member_who_requested_a_draft_cannot_approve_it(): void
    {
        $requester = $this->admin();
        $version = $this->awaitingApproval($requester);

        $this->assertSame((int) $requester->getKey(), (int) $version->requested_by);

        $this->expectException(RuntimeException::class);

        app(VisitorReportApprovalService::class)->approve($version, $requester);
    }

    #[Test]
    public function a_super_admin_cannot_approve_their_own_request_either(): void
    {
        $requester = $this->superAdmin();
        $version = $this->awaitingApproval($requester);

        $this->assertFalse(
            Gate::forUser($requester)->allows('approve', $version),
            'approve is a guarded ability; Gate::before must not reach it.',
        );

        $this->expectException(RuntimeException::class);

        app(VisitorReportApprovalService::class)->approve($version, $requester);
    }

    #[Test]
    public function a_different_authorized_user_can_approve_what_someone_else_requested(): void
    {
        $requester = $this->admin();
        $version = $this->awaitingApproval($requester);

        $approver = $this->admin();
        app(VisitorReportApprovalService::class)->approve($version, $approver);

        $this->assertSame(VisitorReportStatus::Approved, $version->fresh()->status);
    }

    #[Test]
    public function the_approval_row_itself_refuses_a_self_decision(): void
    {
        // The service checks it, and so does the model, because an approval
        // written by any other path is still an approval.
        $requester = $this->admin();
        $version = $this->awaitingApproval($requester);

        $this->expectException(RuntimeException::class);

        (new VisitorReportApproval)->forceFill([
            'visitor_report_version_id' => $version->getKey(),
            'decision' => AiApprovalDecision::Approved,
            'decided_by' => $requester->getKey(),
            'decided_at' => now(),
        ])->save();
    }

    /*
    |--------------------------------------------------------------------------
    | Permissions
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function staff_without_the_approval_permission_cannot_approve(): void
    {
        $version = $this->awaitingApproval();
        $staff = $this->staff();

        $this->assertTrue($staff->can('visitors.view'));
        $this->assertFalse($staff->can('ai.forms.approve'));
        $this->assertFalse(Gate::forUser($staff)->allows('approve', $version));

        $this->expectException(RuntimeException::class);

        app(VisitorReportApprovalService::class)->approve($version, $staff);
    }

    #[Test]
    public function a_user_without_visitor_access_cannot_even_view_a_report_version(): void
    {
        $version = $this->awaitingApproval();

        $nobody = User::factory()->create();

        $this->assertFalse(Gate::forUser($nobody)->allows('view', $version));
        $this->assertFalse(Gate::forUser($nobody)->allows('export', $version));
        $this->assertFalse(Gate::forUser($nobody)->allows('download', $version));
    }

    #[Test]
    public function the_policy_refuses_update_and_delete_and_the_model_refuses_the_write(): void
    {
        $version = $this->awaitingApproval();

        foreach ([$this->admin(), $this->staff()] as $user) {
            $this->assertFalse(Gate::forUser($user)->allows('update', $version));
            $this->assertFalse(Gate::forUser($user)->allows('delete', $version));
        }

        // `update` is not a guarded ability, so Gate::before grants it to a
        // Super Admin whatever the policy says. That is precisely why the
        // immutability lives on the model: the write itself is refused, for
        // everybody, with no ability to consult.
        $this->assertTrue(Gate::forUser($this->superAdmin())->allows('update', $version));
        $this->assertFalse(
            Gate::forUser($this->superAdmin())->allows('delete', $version),
            'delete is guarded, so it falls through to the policy.',
        );

        try {
            $version->forceFill(['figures' => []])->save();
            $this->fail('The stored figures must not be rewritable.');
        } catch (RuntimeException) {
            // expected
        }

        $this->expectException(RuntimeException::class);
        $version->fresh()->delete();
    }

    /*
    |--------------------------------------------------------------------------
    | Version history
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function regenerating_leaves_the_previously_approved_report_in_place(): void
    {
        $first = $this->awaitingApproval();
        app(VisitorReportApprovalService::class)->approve($first, $this->admin());
        $first->refresh();

        $assessment = $first->assessment;
        $requester = $this->admin();
        $second = app(VisitorReportService::class)->request($assessment, $requester);

        $this->assertSame(2, $second->version_number);
        $this->assertSame(VisitorReportStatus::Approved, $first->fresh()->status);
        $this->assertSame(
            (int) $first->getKey(),
            (int) app(VisitorReportService::class)->approvedVersion($assessment)?->getKey(),
            'The approved report stays the approved report until a newer one is approved.',
        );

        $this->assertSame(
            [1, 2],
            app(VisitorReportService::class)->versionsFor($assessment)
                ->pluck('version_number')->sort()->values()->all(),
        );
    }

    #[Test]
    public function the_audit_trail_names_the_decider_not_the_requester(): void
    {
        $requester = $this->admin();
        $version = $this->awaitingApproval($requester);
        $approver = $this->admin();

        app(VisitorReportApprovalService::class)->approve($version, $approver);

        $entry = AuditLog::query()
            ->where('action', AuditAction::VisitorReportApproved->value)
            ->sole();

        $this->assertSame((int) $approver->getKey(), (int) $entry->actor_id);
        $this->assertNotSame((int) $requester->getKey(), (int) $entry->actor_id);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

use App\Enums\AiApprovalDecision;
use App\Enums\AuditAction;
use App\Enums\VisitorReportStatus;
use App\Models\User;
use App\Models\VisitorReportApproval;
use App\Models\VisitorReportVersion;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * APPROVE or REJECT. The stage that decides whether a drafted visitor report
 * may be exported at all (ADR-023).
 *
 * NOTHING IS EXPORTABLE BEFORE THIS. VisitorReportExportService refuses any
 * version that is not approved, so a PDF cannot exist for a draft nobody has
 * read. That is the sequence the whole module exists to protect: a model wrote
 * an interpretation of a stranger's business, and a person decides whether it
 * is fit to take into a meeting.
 *
 * THE SELF-APPROVAL INVARIANT (I9, ADR-014) IS ENFORCED IN THREE PLACES, and
 * each covers a path the others do not:
 *
 *   1. VisitorReportPolicy, so the UI and any Gate::authorize call refuse. The
 *      ability is `approve`, which is listed in
 *      authorization.guarded_abilities, so Gate::before does NOT short-circuit
 *      it for a Super Admin. Without that entry a Super Admin would be granted
 *      the ability before the policy was ever consulted.
 *   2. This service, so every programmatic caller hits the same refusal.
 *   3. VisitorReportApproval's creating guard, so even a direct model write
 *      cannot record one.
 *
 *   A policy alone would be a statement of intent. The model guard is what
 *   makes it absolute, which is what "including for Super Admin" has to mean.
 *
 * A SYSTEM-INITIATED DRAFT DISQUALIFIES NOBODY, and that is correct rather
 * than a gap. No person authored it - the public form queued it - so no person
 * is reviewing their own work, and the single authorized reviewer is the only
 * pair of eyes there is to have. A STAFF-initiated draft is different: the
 * person who asked for it cannot be the person who signs it off, however
 * senior they are.
 *
 * APPROVING PUBLISHES NOTHING TO ANYBODY OUTSIDE. Unlike a form draft, which
 * becomes the live instrument on approval, an approved visitor report becomes
 * downloadable by internal staff and nothing more. The visitor is told what
 * they were always told: that their assessment was submitted.
 */
class VisitorReportApprovalService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function approve(VisitorReportVersion $version, User $decider, ?string $remark = null): VisitorReportApproval
    {
        return $this->decide($version, $decider, AiApprovalDecision::Approved, $remark);
    }

    /**
     * Reject a draft. It is not deleted: what was proposed and turned down is
     * worth being able to look at, and the next draft is a new version beside
     * it rather than a replacement of it.
     */
    public function reject(VisitorReportVersion $version, User $decider, ?string $remark = null): VisitorReportApproval
    {
        return $this->decide($version, $decider, AiApprovalDecision::Rejected, $remark);
    }

    private function decide(
        VisitorReportVersion $version,
        User $decider,
        AiApprovalDecision $decision,
        ?string $remark,
    ): VisitorReportApproval {
        $this->assertCanDecide($decider);
        $this->assertDecidable($version);
        $this->assertNotSelfApproval($version, $decider);

        return DB::transaction(function () use ($version, $decider, $decision, $remark): VisitorReportApproval {
            $approval = new VisitorReportApproval;
            $approval->forceFill([
                'visitor_report_version_id' => $version->getKey(),
                'decision' => $decision,
                'decided_by' => $decider->getKey(),
                'decided_at' => now(),
                'remark' => $remark,
            ])->save();

            $version->forceFill([
                'status' => $decision === AiApprovalDecision::Approved
                    ? VisitorReportStatus::Approved
                    : VisitorReportStatus::Rejected,
            ])->save();

            $this->audit->log(
                action: $decision === AiApprovalDecision::Approved
                    ? AuditAction::VisitorReportApproved
                    : AuditAction::VisitorReportRejected,
                auditable: $version,
                oldValues: ['status' => VisitorReportStatus::AwaitingApproval->value],
                newValues: [
                    'status' => $version->status->value,
                    'decided_by' => (int) $decider->getKey(),
                    'version_number' => (int) $version->version_number,
                    'visitor_assessment_id' => (int) $version->visitor_assessment_id,
                ],
                actor: $decider,
            );

            return $approval->refresh();
        });
    }

    private function assertCanDecide(User $decider): void
    {
        if (! $decider->can('ai.forms.approve')) {
            throw new RuntimeException(sprintf(
                'User %d cannot decide on AI output: ai.forms.approve is required. Reading a draft '
                .'and signing it off are different acts, and Staff hold only the first.',
                (int) $decider->getKey(),
            ));
        }
    }

    private function assertDecidable(VisitorReportVersion $version): void
    {
        if ($version->status !== VisitorReportStatus::AwaitingApproval) {
            throw new RuntimeException(sprintf(
                'Visitor report version %d is [%s]. A decision is recorded only on a draft that has '
                .'produced something to review, and only once - a reversal is a new draft.',
                (int) $version->getKey(),
                $version->status->value,
            ));
        }
    }

    /**
     * Invariant I9. See the class docblock for why this exists in three places
     * rather than one.
     */
    private function assertNotSelfApproval(VisitorReportVersion $version, User $decider): void
    {
        if ($version->wasRequestedBy($decider)) {
            throw new RuntimeException(sprintf(
                'Refused: user %d requested visitor report version %d and cannot decide on it. '
                .'AI output is reviewed by a second person - ADR-014, and it holds for a Super '
                .'Admin too.',
                (int) $decider->getKey(),
                (int) $version->getKey(),
            ));
        }
    }
}

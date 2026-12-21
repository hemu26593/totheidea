<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiApprovalDecision;
use Database\Factories\VisitorReportApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * The human decision on one drafted visitor report (ADR-023).
 *
 * IT REUSES AiApprovalDecision. The vocabulary of a decision - approved or
 * rejected - is the same act in both pipelines, and a second two-case enum
 * saying the same words would be the duplication CLAUDE.md rule 14 forbids.
 * What is NOT reused is the table: ai_approvals points at ai_generations,
 * which a visitor report is not.
 *
 * THE SELF-APPROVAL INVARIANT IS ENFORCED HERE TOO (ADR-014). The policy
 * governs the paths that consult it; the service governs programmatic callers;
 * this guard governs every path, a direct write included. That is what makes
 * "including for a Super Admin" mean something, because `approve` being a
 * guarded ability only stops Gate::before short-circuiting the policy - it
 * does not stop code that never asks a policy at all.
 *
 * A SYSTEM-INITIATED DRAFT HAS NO DISQUALIFIED REVIEWER, and that is correct
 * rather than a loophole: nobody authored it, so nobody is approving their own
 * work. The rule exists to guarantee two sets of eyes on a human judgement,
 * and an automatic draft reviewed by one authorized person already has the
 * only pair there is to have.
 *
 * IMMUTABLE. A reversal is a fresh draft, not an amended verdict.
 */
#[Fillable([])]
class VisitorReportApproval extends Model
{
    /** @use HasFactory<VisitorReportApprovalFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decision' => AiApprovalDecision::class,
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $approval): void {
            $approval->assertDeciderDidNotRequestIt();
        });

        static::updating(function (): never {
            throw new RuntimeException(
                'A visitor report decision is immutable. Reversing one means drafting again, so the '
                .'original judgement and who made it stay on the record.'
            );
        });

        static::deleting(function (): never {
            throw new RuntimeException(
                'A visitor report decision is never deleted. It is the record of who signed off.'
            );
        });
    }

    /**
     * @return BelongsTo<VisitorReportVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VisitorReportVersion::class, 'visitor_report_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isApproved(): bool
    {
        return $this->decision === AiApprovalDecision::Approved;
    }

    public function isRejected(): bool
    {
        return $this->decision === AiApprovalDecision::Rejected;
    }

    /**
     * Invariant I9, at the last door.
     */
    private function assertDeciderDidNotRequestIt(): void
    {
        $version = VisitorReportVersion::query()->find($this->visitor_report_version_id);

        if ($version === null || $version->requested_by === null) {
            return;
        }

        if ((int) $version->requested_by === (int) $this->decided_by) {
            throw new RuntimeException(sprintf(
                'Refused: user %d requested visitor report version %d and cannot decide on it. '
                .'AI output is reviewed by a second person - ADR-014, and it holds for a Super '
                .'Admin too.',
                (int) $this->decided_by,
                (int) $version->getKey(),
            ));
        }
    }
}

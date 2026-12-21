<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use Database\Factories\VisitorReportVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use RuntimeException;

/**
 * One drafting attempt at a visitor's report, and its outcome (ADR-023).
 *
 * NOTHING IS FILLABLE. Every write goes through VisitorReportService, which
 * holds the transaction, the version numbering and the idempotency key. A
 * mass-assignable status would let a screen move a draft to `approved` without
 * a decision ever being recorded.
 *
 * TWO GUARDS, BOTH ON THE MODEL RATHER THAN ONLY IN THE POLICY. `update` is
 * not in authorization.guarded_abilities, so Gate::before grants it to a Super
 * Admin and VisitorReportPolicy::update() is never consulted for them. These
 * are what make the rules absolute:
 *
 *   1. `figures` is written once, at creation. It is the snapshot of the
 *      authoritative scores this draft interprets, and both exports read it.
 *      If it could be rewritten, an approved report's PDF could come to
 *      disagree with the PowerPoint rendered beside it, or with what a client
 *      was already shown.
 *   2. Once a decision is recorded the row is frozen entirely. An approved
 *      report has been handed over; editing its narrative afterwards would
 *      leave the delivered file as evidence of something the record no longer
 *      says.
 *
 * `content` IS THE VALIDATED NARRATIVE AND NOTHING ELSE. It is set only by the
 * settle path, only after the schema check and the question-reference
 * cross-checks have both passed. Its presence is the signal the rest of the
 * application reads as "this is reviewable".
 */
#[Fillable([])]
class VisitorReportVersion extends Model
{
    /** @use HasFactory<VisitorReportVersionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'status' => VisitorReportStatus::class,
            'initiation' => VisitorReportInitiation::class,
            'content' => 'array',
            'figures' => 'array',
            'tokens_used' => 'integer',
            'requested_at' => 'datetime',
            'generated_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if (array_key_exists('figures', $version->getDirty())) {
                throw new RuntimeException(sprintf(
                    'Visitor report version %d: the authoritative figures are snapshotted when the '
                    .'draft is requested and are never rewritten. A later scoring change is a new '
                    .'report, not an edit to this one.',
                    (int) $version->getKey(),
                ));
            }

            $original = $version->getOriginal('status');
            $decided = $original instanceof VisitorReportStatus
                ? $original
                : VisitorReportStatus::tryFrom((string) $original);

            if ($decided?->isDecided() === true) {
                throw new RuntimeException(sprintf(
                    'Visitor report version %d is [%s] and cannot be changed. A reversal is a fresh '
                    .'draft, so what was decided stays decided - including for a Super Admin.',
                    (int) $version->getKey(),
                    $decided->value,
                ));
            }
        });

        static::deleting(function (): never {
            throw new RuntimeException(
                'A visitor report version is never deleted. A failed attempt is provenance, and an '
                .'approved one is the record of what was handed over.'
            );
        });
    }

    /**
     * @return BelongsTo<VisitorAssessment, $this>
     */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessment::class, 'visitor_assessment_id');
    }

    /**
     * The instrument version the figures were produced against.
     *
     * @return BelongsTo<VisitorAssessmentVersion, $this>
     */
    public function instrumentVersion(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessmentVersion::class, 'visitor_assessment_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return HasOne<VisitorReportApproval, $this>
     */
    public function approval(): HasOne
    {
        return $this->hasOne(VisitorReportApproval::class);
    }

    /**
     * @return HasMany<VisitorReportArtifact, $this>
     */
    public function artifacts(): HasMany
    {
        return $this->hasMany(VisitorReportArtifact::class);
    }

    public function isApproved(): bool
    {
        return $this->status === VisitorReportStatus::Approved;
    }

    public function isAwaitingApproval(): bool
    {
        return $this->status === VisitorReportStatus::AwaitingApproval;
    }

    /**
     * Whether this draft was asked for by a particular person.
     *
     * The self-approval refusal (ADR-014) rests on this. A system-initiated
     * draft has no requester, so nobody is disqualified - which is correct: no
     * person authored it, so no person is reviewing their own work.
     */
    public function wasRequestedBy(User $user): bool
    {
        return $this->requested_by !== null
            && (int) $this->requested_by === (int) $user->getKey();
    }

    /**
     * A short, stable label for the version a download belongs to.
     */
    public function label(): string
    {
        return 'v'.$this->version_number;
    }
}

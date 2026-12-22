<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VisitorMatchDecision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's verdict on whether two assessments are the same business
 * (ADR-020).
 *
 * SEPARATE FROM THE ANSWERS, ON PURPOSE. This is the only place a staff
 * decision about a lead is written. visitor_assessments holds what the visitor
 * said and is never rewritten; this holds what we concluded about it, carries
 * who concluded it and when, and can be changed without touching a rating or a
 * score.
 *
 * NOT FILLABLE. Written only by VisitorMatchReviewService, which carries the
 * transaction and the audit entry.
 */
class VisitorMatchReview extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'decision' => VisitorMatchDecision::class,
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<VisitorAssessment, $this>
     */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessment::class, 'visitor_assessment_id');
    }

    /**
     * @return BelongsTo<VisitorAssessment, $this>
     */
    public function matched(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessment::class, 'matched_visitor_assessment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isConfirmed(): bool
    {
        return $this->decision === VisitorMatchDecision::Confirmed;
    }
}

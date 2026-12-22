<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VisitorAssessmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * One visitor's completed health check: the lead, its ratings and its scores.
 *
 * NO customer() AND NO enrollment() RELATION EXISTS, deliberately. A visitor
 * is not a customer (ADR-019), and the absence of the relation is what stops a
 * later screen quietly joining the two. If the client ever wants a lead
 * converted, that is an explicit act that creates a Customer through
 * CustomerService — it is never an implication of having answered this form.
 *
 * IMMUTABLE ONCE RECORDED, enforced HERE and not only in the policy. An
 * assessment is what a visitor said about their own business; editing it would
 * make the record evidence of nothing, and the scores and the report drafted
 * from it would no longer match the answers they came from.
 *
 * It has to be on the model because Gate::before grants a Super Admin every
 * ability that is not listed in authorization.guarded_abilities, and `update`
 * is not — nor should it be, since that list is global and Super Admins
 * legitimately update most things. A policy returning false is therefore a
 * statement of intent for Admin and Staff; this guard is what makes it
 * absolute. The same reasoning FormVersion records.
 */
#[Fillable([
    'visitor_name',
    'company_name',
    'mobile',
    'email',
    'city',
    'industry',
    'annual_turnover_range',
    'employee_count',
    'years_in_operation',
    'assessment_date',
])]
class VisitorAssessment extends Model
{
    /** @use HasFactory<VisitorAssessmentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assessment_date' => 'date',
            'submitted_at' => 'datetime',
            'employee_count' => 'integer',
            'years_in_operation' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException(
                'A visitor assessment is never rewritten: it is the record of what the visitor '
                .'answered. A correction is a fresh assessment.'
            );
        });

        static::deleting(function (): never {
            throw new RuntimeException(
                'A visitor assessment is never deleted: it is the record that the assessment '
                .'happened and of what was said about it.'
            );
        });
    }

    /**
     * @return BelongsTo<VisitorAssessmentVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessmentVersion::class, 'visitor_assessment_version_id');
    }

    /**
     * @return HasMany<VisitorAssessmentRating, $this>
     */
    public function ratings(): HasMany
    {
        return $this->hasMany(VisitorAssessmentRating::class);
    }

    /**
     * @return HasMany<VisitorAssessmentScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(VisitorAssessmentScore::class);
    }

    /**
     * Verdicts a person has recorded about THIS assessment being a repeat of
     * an earlier one (ADR-020).
     *
     * The verdicts live in their own table precisely so that reading them
     * never means writing here. Note the direction: these are reviews OF this
     * assessment, pointing back at earlier candidates.
     *
     * @return HasMany<VisitorMatchReview, $this>
     */
    public function matchReviews(): HasMany
    {
        return $this->hasMany(VisitorMatchReview::class, 'visitor_assessment_id');
    }

    /**
     * The visitor's own contact details, as given.
     *
     * Assembled here so a screen, an export and a future report all show the
     * same block without each deciding which fields it contains.
     *
     * @return array<string, string|null>
     */
    public function contactDetails(): array
    {
        return [
            'Name' => $this->visitor_name,
            'Company' => $this->company_name,
            'Mobile / WhatsApp' => $this->mobile,
            'Email' => $this->email,
            'City' => $this->city,
            'Industry' => $this->industry,
            'Annual turnover range' => $this->annual_turnover_range,
            'Employee count' => $this->employee_count === null ? null : (string) $this->employee_count,
            'Years in operation' => $this->years_in_operation === null ? null : (string) $this->years_in_operation,
        ];
    }
}

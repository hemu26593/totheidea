<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VisitorAssessmentScoreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * A computed score for one assessment: overall, one department, or one stage.
 *
 * WRITTEN ONLY BY VisitorAssessmentService, and APPEND-ONLY, exactly as
 * SubmissionScore is written only by ScoringService. Laravel is authoritative
 * for every number that reaches a report; AI may interpret and narrate a score
 * but never produces one, and this guard is what makes that structural rather
 * than a convention.
 *
 * The model guard matters more here than almost anywhere else in the
 * application, because the next phase hands these figures to a language model
 * to narrate. A model that could write this table could rewrite the figures it
 * was asked to explain.
 */
class VisitorAssessmentScore extends Model
{
    /** @use HasFactory<VisitorAssessmentScoreFactory> */
    use HasFactory;

    private static bool $writable = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw_score' => 'integer',
            'max_score' => 'integer',
            'computed_at' => 'datetime',
        ];
    }

    /**
     * The one door scores are written through.
     */
    public static function writeThrough(callable $writer): mixed
    {
        self::$writable = true;

        try {
            return $writer();
        } finally {
            self::$writable = false;
        }
    }

    protected static function booted(): void
    {
        static::creating(function (): void {
            if (! self::$writable) {
                throw new RuntimeException(
                    'visitor_assessment_scores may only be written by VisitorAssessmentService. '
                    .'Laravel is authoritative for scores; nothing else computes them, and AI never does.'
                );
            }
        });

        static::updating(function (): never {
            throw new RuntimeException(
                'Visitor assessment scores are append-only. Recompute to append a new row instead.'
            );
        });

        static::deleting(function (): never {
            throw new RuntimeException(
                'Visitor assessment scores are never deleted: they are the record of what a visitor was told.'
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
     * The percentage this score represents, for DISPLAY only.
     *
     * Derived here and never stored, because rounding belongs at the point of
     * presentation: a stored two-decimal percentage would be a second figure
     * that disagrees with the integers beside it, and a band computed from one
     * would sit up to half a mark away from the band computed from the total.
     */
    public function percentage(int $precision = 1): float
    {
        if ($this->max_score <= 0) {
            return 0.0;
        }

        return round($this->raw_score / $this->max_score * 100, $precision);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VisitorAssessmentRatingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One integer rating, 0 to 5, for one question.
 *
 * Nothing here is fillable: ratings are written by VisitorAssessmentService,
 * which is the only place the 0-5 range and the "every question answered" rule
 * are proved. A mass-assignable rating would be a way to write 7 into the
 * column without passing either.
 */
class VisitorAssessmentRating extends Model
{
    /** @use HasFactory<VisitorAssessmentRatingFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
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
     * @return BelongsTo<VisitorAssessmentQuestion, $this>
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessmentQuestion::class, 'visitor_assessment_question_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use Database\Factories\VisitorAssessmentQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of the thirty-five questions, with the two axes it is scored on.
 *
 * department and stage are cast to their enums, so a row that somehow carried
 * a value outside the canonical vocabulary fails loudly on read rather than
 * being quietly counted under nothing.
 */
#[Fillable(['position', 'department', 'stage', 'text'])]
class VisitorAssessmentQuestion extends Model
{
    /** @use HasFactory<VisitorAssessmentQuestionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'department' => HealthCheckDepartment::class,
            'stage' => ProductivityStage::class,
        ];
    }

    /**
     * @return BelongsTo<VisitorAssessmentVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VisitorAssessmentVersion::class, 'visitor_assessment_version_id');
    }
}

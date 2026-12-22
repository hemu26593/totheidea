<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The thirteen computed scores of one assessment: one overall, seven
     * departments, five stages.
     *
     * WHY PERSIST A DERIVABLE NUMBER. The same reason submission_scores exists:
     * a report is drafted from these figures, approved by a person and handed
     * over. "What did we tell this visitor?" has to stay answerable after the
     * band thresholds or the instrument have moved on, and only the stored
     * figures and the stored verdict can answer it. scheme_version records
     * which rules produced them.
     *
     * APPEND-ONLY. Recomputation appends; it never overwrites. There is
     * deliberately no unique key on (assessment, scope, dimension) — one would
     * forbid the history this table exists to keep — so "the current score" is
     * the newest computed_at, resolved in application code.
     *
     * INTEGER COLUMNS, NOT DECIMALS. Every rating is a whole number from 0 to
     * 5 and every score here is a sum of them, so the raw and maximum totals
     * are exact integers. submission_scores uses decimals because the BMP
     * instruments sum option score values; nothing here does.
     *
     * NO PERCENTAGE COLUMN. Percentages are presentation: they are derived
     * from raw/max at display time and rounded there. Storing a rounded
     * percentage would create a second figure that disagrees with the integers
     * beside it, and banding has to happen on the integers — a percentage
     * rounded to two places moves a boundary by up to half a mark.
     *
     * `band` IS STORED because it is the verdict that was delivered, not a
     * cache of one: if the client re-cuts the thresholds, what an earlier
     * visitor was told must not change.
     *
     * Written only by VisitorAssessmentService, enforced on the model.
     */
    public function up(): void
    {
        Schema::create('visitor_assessment_scores', function (Blueprint $table) {
            $table->id();

            $table->foreignId('visitor_assessment_id')
                ->constrained('visitor_assessments')
                ->cascadeOnDelete();

            // overall | department | stage. Validated in application code.
            $table->string('scope', 16);

            // The department or stage this score is for. NULL for the overall
            // score, which has no dimension.
            $table->string('dimension', 80)->nullable();

            // Exact integers: a sum of 0-5 ratings, and its denominator.
            $table->unsignedSmallInteger('raw_score');
            $table->unsignedSmallInteger('max_score');

            // The delivered verdict: a HealthBand, DepartmentPriority or
            // StageInterpretation value, according to scope.
            $table->string('band', 40);

            $table->string('scheme_version', 30);
            $table->timestamp('computed_at');

            $table->timestamps();

            // Scorecard assembly: "every department score for this assessment".
            $table->index(['visitor_assessment_id', 'scope'], 'vas_assessment_scope_idx');
            // "The current scores", i.e. the newest computation.
            $table->index(['visitor_assessment_id', 'computed_at'], 'vas_assessment_computed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_assessment_scores');
    }
};

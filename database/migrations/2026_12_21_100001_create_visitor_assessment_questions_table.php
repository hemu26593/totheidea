<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The thirty-five questions of one version, in the source order.
     *
     * DEPARTMENT AND STAGE ARE COLUMNS, not a grouping table and not something
     * encoded into a key string. They are the two axes the whole scorecard is
     * computed over: five questions make a department total out of 25, and
     * seven questions — one per department — make a stage total out of 35.
     * Parsing either axis back out of a composite key at scoring time is how
     * questions silently end up counted under the wrong heading.
     *
     * This is also the difference from the customer form engine's `questions`
     * table, which has sections but no second axis: a stage aggregates ACROSS
     * sections, which a section cannot express.
     *
     * position is the canonical 1–35 order of the client's Question Bank, and
     * it is unique per version so rendering and reporting order is
     * deterministic. The department/stage pair is unique per version too:
     * every department carries each stage exactly once, and a duplicate would
     * mean a question had been filed twice.
     *
     * CASCADE from the version, exactly as form_sections and questions
     * cascade: a question has no meaning apart from the revision it belongs
     * to. Deleting a published version is refused on the model.
     */
    public function up(): void
    {
        Schema::create('visitor_assessment_questions', function (Blueprint $table) {
            $table->id();

            // The foreign key is NAMED. Laravel would generate
            // `visitor_assessment_questions_visitor_assessment_version_id_foreign`,
            // which is 66 characters and over MySQL's 64-character ceiling
            // (ERROR 1059) — it would create happily on SQLite and fail at
            // migrate time on production.
            $table->unsignedBigInteger('visitor_assessment_version_id');
            $table->foreign('visitor_assessment_version_id', 'vaq_version_fk')
                ->references('id')->on('visitor_assessment_versions')
                ->cascadeOnDelete();

            // 1-35, the client's own Question Bank numbering.
            $table->unsignedSmallInteger('position');

            // HealthCheckDepartment / ProductivityStage values. Stored as
            // strings for portability; validated in application code.
            $table->string('department', 80);
            $table->string('stage', 20);

            $table->text('text');

            $table->timestamps();

            $table->unique(['visitor_assessment_version_id', 'position'], 'vaq_version_position_unique');
            $table->unique(['visitor_assessment_version_id', 'department', 'stage'], 'vaq_version_dept_stage_unique');
            $table->index(['visitor_assessment_version_id', 'department'], 'vaq_version_department_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_assessment_questions');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One integer rating, 0 to 5, for one question of one assessment.
     *
     * NOT NULL, AND THAT IS THE VALIDATION RULE MADE STRUCTURAL. Every
     * question must be answered; a missing rating is a validation error, not a
     * null row. Zero is a legitimate answer — the scale starts at "0 = Not
     * available" — so a nullable column would make "answered zero" and "did
     * not answer" the same stored value, which is exactly the distinction the
     * instrument depends on.
     *
     * unsignedTinyInteger holds 0-255; the 0-5 ceiling is enforced in
     * RatingSheet, because a CHECK constraint is not portable between SQLite
     * and MySQL in the form this needs.
     *
     * CASCADE from the assessment: a rating is part of it. RESTRICT to the
     * question: a question that has been answered cannot be removed, so a
     * historical rating never loses the wording it was given against.
     */
    public function up(): void
    {
        Schema::create('visitor_assessment_ratings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('visitor_assessment_id')
                ->constrained('visitor_assessments')
                ->cascadeOnDelete();

            // NAMED for the same reason as in the questions table: the
            // generated name would be 65 characters, one over MySQL's limit.
            $table->unsignedBigInteger('visitor_assessment_question_id');
            $table->foreign('visitor_assessment_question_id', 'var_question_fk')
                ->references('id')->on('visitor_assessment_questions')
                ->restrictOnDelete();

            $table->unsignedTinyInteger('rating');

            $table->timestamps();

            // One rating per question per assessment. Both columns are NOT
            // NULL, so this unique key is portable.
            $table->unique(
                ['visitor_assessment_id', 'visitor_assessment_question_id'],
                'var_assessment_question_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_assessment_ratings');
    }
};

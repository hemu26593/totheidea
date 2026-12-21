<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A human's verdict on a near-match between two assessments (ADR-020).
     *
     * WHY THIS IS ITS OWN TABLE. Two different things look alike on the
     * Visitors screen and must never be stored alike:
     *
     *   A REPEAT is a FACT. Same normalised company and same normalised email
     *   means the same person answering again, and that is derived from the
     *   keys on visitor_assessments every time it is shown. Nobody decides it,
     *   so nothing records it.
     *
     *   A POSSIBLE REPEAT is a QUESTION. Same company and same phone with a
     *   different email might be the same owner using a second address, or two
     *   employees of one business sharing a switchboard number. Only a person
     *   can tell, and their answer is what this table holds.
     *
     * Keeping the verdict here is what makes the answers immutable. A
     * `is_duplicate` column on visitor_assessments would mean a staff decision
     * writing to the row that holds what the visitor said, and an assessment
     * that is rewritten is no longer evidence of anything. Nothing in this
     * table is visible on the public form.
     *
     * UNIQUE ON THE PAIR: one verdict per pair of assessments, so confirming
     * twice is the same state and not two opinions. Changing a verdict updates
     * that row and the audit trail records the change (ADR-013).
     *
     * BOTH SIDES CASCADE. A review is meaningless without the two assessments
     * it compares - but an assessment is never deleted (the model refuses it),
     * so this is the shape of the dependency rather than an expected event.
     *
     * decided_by is RESTRICT and NOT NULL: a verdict without a person who
     * reached it is not a verdict, and a user who has reached one cannot be
     * deleted out from under it.
     */
    public function up(): void
    {
        Schema::create('visitor_match_reviews', function (Blueprint $table) {
            $table->id();

            // The later assessment - the one being looked at.
            $table->foreignId('visitor_assessment_id')
                ->constrained('visitor_assessments')
                ->cascadeOnDelete();

            // The earlier one it might be a repeat of.
            $table->unsignedBigInteger('matched_visitor_assessment_id');
            $table->foreign('matched_visitor_assessment_id', 'vmr_matched_fk')
                ->references('id')->on('visitor_assessments')
                ->cascadeOnDelete();

            // 'confirmed' or 'dismissed'. A string rather than a boolean
            // because "no row" already means "nobody has looked yet", and a
            // nullable boolean would make that three states in two columns.
            $table->string('decision', 20);

            $table->foreignId('decided_by')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestamp('decided_at');
            $table->string('note', 500)->nullable();

            $table->timestamps();

            $table->unique(
                ['visitor_assessment_id', 'matched_visitor_assessment_id'],
                'vmr_pair_unique'
            );
            $table->index('decision', 'vmr_decision_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_match_reviews');
    }
};

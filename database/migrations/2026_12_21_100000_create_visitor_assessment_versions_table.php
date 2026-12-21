<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An IMMUTABLE published revision of the Manufacturing Business Health
     * Check 360° (ADR-019).
     *
     * WHY NOT form_versions. The visitor instrument is deliberately NOT part
     * of the customer form engine. form_submissions carries a NOT NULL
     * enrollment_id AND a NOT NULL customer_id, so a visitor could only be
     * recorded there by inventing a customer and an enrolment for somebody who
     * is not a customer — which is the ownership rule that table exists to
     * enforce. And a global form_templates row is offered on every customer's
     * Forms tab and can be issued as a customer access grant, so putting the
     * visitor instrument there would make it sendable to participants by
     * accident. The two surfaces stay apart at the schema level, not by a
     * filter somebody has to remember.
     *
     * WHY VERSIONED AT ALL. A rating recorded in January must keep meaning the
     * question that was asked in January, and the band it was given must keep
     * meaning the thresholds that produced it. An assessment binds to a
     * version, never to "the instrument", so re-wording the questions or
     * re-cutting the bands later cannot rewrite what an earlier visitor was
     * asked or told.
     *
     * "At most one published version per key" is not a partial unique index —
     * those are not portable between SQLite and MySQL — so it is enforced in
     * ManufacturingHealthCheck and covered by a test.
     *
     * Every index is named explicitly. Laravel's generated names from these
     * column lists exceed MySQL's 64-character identifier ceiling and would
     * fail at migrate time on production while creating happily on SQLite.
     */
    public function up(): void
    {
        Schema::create('visitor_assessment_versions', function (Blueprint $table) {
            $table->id();

            // Stable code for the instrument this is a revision of.
            $table->string('key', 60);
            $table->unsignedSmallInteger('version_number');

            $table->string('title', 200);
            $table->text('description')->nullable();

            // draft | published | archived. Validated in application code: a
            // native ENUM is not portable between SQLite and MySQL.
            $table->string('status', 16)->default('draft');

            // Which scoring rules applied at publication. Recorded here AND on
            // every score row, so a score can be explained even if the version
            // is later archived.
            $table->string('scoring_scheme_version', 30);

            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();

            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            // Two rows claiming to be "version 2" would make an assessment's
            // provenance unresolvable.
            $table->unique(['key', 'version_number'], 'vav_key_version_unique');
            // "The current published version" — the hottest read here.
            $table->index(['key', 'status'], 'vav_key_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_assessment_versions');
    }
};

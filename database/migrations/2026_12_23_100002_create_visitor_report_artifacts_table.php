<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rendered visitor report file as DELIVERED: the bytes, their format and a
 * checksum proving they are the ones that were issued (ADR-023).
 *
 * ITS OWN TABLE RATHER THAN report_artifacts. That table's vocabulary is the
 * customer programme's - its report_key list, its polymorphic subject resolved
 * through ReportScope, which exists to answer "which business's data is this"
 * by walking an ownership chain a visitor has no place on. Its formats are pdf
 * and csv. Widening it would mean teaching customer reporting about a subject
 * that is not a customer, which is the coupling ADR-019 was written to avoid.
 *
 * STORED ON A PRIVATE DISK. A visitor report aggregates a business's whole
 * self-reported position; it must never land on a publicly readable disk,
 * where a guessed path would serve it to anybody. Authorization is checked on
 * every download, and the file is never linked from anything public.
 *
 * UNIQUE ON VERSION AND FORMAT. Rendering is deterministic - the same approved
 * version produces byte-identical output - so a second download does not
 * create a second row. One approved version has at most one PDF and one
 * PowerPoint, and both are rendered from the same stored figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_report_artifacts', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('visitor_report_version_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('format', 10);
            $table->string('disk', 50);
            $table->string('path', 500);
            $table->string('checksum_sha256', 64);
            $table->unsignedInteger('byte_size');

            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('generated_at');

            $table->timestamps();

            $table->unique(['visitor_report_version_id', 'format'], 'vrart_version_format_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_report_artifacts');
    }
};

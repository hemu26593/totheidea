<?php

declare(strict_types=1);

use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One drafting attempt at a visitor's health-check report (ADR-023).
 *
 * ITS OWN TABLE, NOT ai_generations. That table carries a NOT NULL
 * customer_id and a NOT NULL generated_by, and a visitor has neither - no
 * customer, and no requester at all when the draft is queued automatically by
 * a public submission. Reusing it would have meant inventing a dummy customer
 * and a fake requester, which is precisely the thing ADR-019 exists to
 * prevent. The customer AI pipeline is untouched and keeps working
 * independently.
 *
 * A VERSION IS AN ATTEMPT, NOT A RESULT. The row is written BEFORE the
 * provider is called, so a crash, a timeout or an outage leaves evidence
 * rather than nothing, and an operator sees `failed` with a reason and a Retry
 * button instead of a screen that looks as though nothing was ever asked.
 *
 * THE NUMBERS ARE SNAPSHOTTED HERE, in `figures`, read from the stored
 * scorecard at the moment the draft was requested. Both exports read them from
 * this column, so a PDF and a PowerPoint produced from one approved version
 * cannot disagree - and neither can drift if the scoring scheme is ever
 * revised, because the figures that were approved are the figures that were
 * approved.
 *
 * `content` HOLDS ONLY VALIDATED OUTPUT. Its presence is the whole contract of
 * the column: it means the model's answer conformed to the declared schema AND
 * passed the cross-checks that a schema cannot express - that every department
 * is present and that every cited question reference really belongs to that
 * department of this instrument version. Nothing else may write it.
 *
 * `idempotency_key` IS UNIQUE, and that is what stops duplicate versions. A
 * double-tapped Submit, a POST the browser retried and a queue retry all
 * converge on one key, so they converge on one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_report_versions', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('visitor_assessment_id')
                ->constrained()
                ->restrictOnDelete();

            // 1, 2, 3 ... per assessment. Regenerating does not replace: the
            // earlier approved report stays downloadable and a download names
            // the version it belongs to.
            $table->unsignedInteger('version_number');

            // The instrument and the scoring scheme this draft was made
            // against, denormalised so provenance survives even if the
            // assessment is later read through a different lens.
            $table->foreignId('visitor_assessment_version_id')
                ->constrained()
                ->restrictOnDelete();
            $table->string('scheme_version', 50);

            $table->string('status', 30)->default(VisitorReportStatus::Pending->value);

            // Who asked. NULL is not missing data - it is the system, which is
            // what an automatic draft after a public submission genuinely is.
            // `initiation` says which of the two this is without having to
            // read meaning into a null.
            $table->string('initiation', 20)->default(VisitorReportInitiation::System->value);
            $table->foreignId('requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('requested_at');

            // Provenance of the answer, for an operator reading a draft months
            // later and for anyone asking which model wrote what.
            $table->string('prompt_version', 50);
            $table->string('provider', 50)->nullable();
            $table->string('model_identifier', 100)->nullable();
            $table->unsignedInteger('tokens_used')->nullable();

            // What the model actually said, kept even when it did not
            // validate: reviewing the real answer is how a prompt gets fixed.
            $table->text('raw_output')->nullable();

            // Validated narrative only. See the class docblock.
            $table->json('content')->nullable();

            // The authoritative figures, as computed by this application.
            $table->json('figures');

            $table->text('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('settled_at')->nullable();

            $table->string('idempotency_key', 120);

            $table->timestamps();

            $table->unique(['visitor_assessment_id', 'version_number'], 'vrv_assessment_version_unique');
            $table->unique('idempotency_key', 'vrv_idempotency_unique');
            $table->index(['status', 'id'], 'vrv_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_report_versions');
    }
};

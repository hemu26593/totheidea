<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The human decision on one drafted visitor report (ADR-023).
 *
 * ITS OWN TABLE RATHER THAN COLUMNS ON THE VERSION, for the same reason
 * ai_approvals is: the version row legitimately changes as an attempt settles,
 * and a decision must not. Here the row is immutable once written, which is
 * what makes "a second person signed this off" a fact rather than a current
 * value.
 *
 * `decided_by` IS NOT NULL AND RESTRICTS ON DELETE. There is no system
 * approval and there never will be - the whole point of ADR-014 is that a
 * person took responsibility - so there is no null to interpret, and the
 * person who did it cannot be deleted out from under the record.
 *
 * UNIQUE ON THE VERSION. One decision per version, ever. Changing one's mind
 * is a new draft, not an overwritten verdict: a report that was approved and
 * then quietly un-approved would leave the earlier PDF in a client's inbox
 * with nothing to explain it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitor_report_approvals', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('visitor_report_version_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('decision', 20);

            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->string('remark', 500)->nullable();

            $table->timestamps();

            $table->unique('visitor_report_version_id', 'vra_version_unique');
            $table->index(['decision', 'id'], 'vra_decision_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_report_approvals');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One visitor's completed health check — the lead record (ADR-019).
     *
     * THERE IS NO customer_id AND NO enrollment_id HERE, AND THAT ABSENCE IS
     * THE POINT. A visitor is not a customer and does not become one by
     * filling this in. Adding either column, even nullable, would invite a
     * join that quietly treats a lead as a participant; leaving them out makes
     * "which programme is this visitor in?" a question that cannot be asked of
     * this table. Converting a lead into a customer, if the client ever wants
     * it, is a deliberate act that creates a Customer through CustomerService
     * and records the link in that direction.
     *
     * The visitor's own details are the workbook's VISITOR DETAILS block,
     * field for field.
     *
     * NO STATUS COLUMN, AND NO DRAFT STATE. A row is created only when a
     * complete, validated set of thirty-five ratings has been accepted, in one
     * transaction with its ratings and its scores — so there is no incomplete
     * assessment to represent, and submitted_at is therefore NOT NULL. A
     * save-and-resume flow, if the client asks for one, is a forward
     * migration; inventing the state now would mean inventing which partial
     * answers count as an assessment.
     *
     * BINDS TO THE VERSION, NEVER TO "THE INSTRUMENT". That is what keeps the
     * wording and the scoring scheme an assessment was taken against stable
     * when the next version is published. RESTRICT: a version that has been
     * answered can never be removed.
     *
     * submitted_ip is recorded for the same reason access_grants records
     * last_used_ip: this arrives on an unauthenticated public URL, and abuse
     * has to be traceable. It is not used to identify anybody.
     */
    public function up(): void
    {
        Schema::create('visitor_assessments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('visitor_assessment_version_id')
                ->constrained('visitor_assessment_versions')
                ->restrictOnDelete();

            // --- The workbook's VISITOR DETAILS block ---
            $table->string('visitor_name', 150);
            $table->string('company_name', 150);
            $table->string('mobile', 30);
            $table->string('email', 255);
            $table->string('city', 100);
            $table->string('industry', 120);
            // "Annual Turnover Range" is a range in the source, so it is text.
            // Making it numeric would mean choosing bucket boundaries the
            // client has not defined.
            $table->string('annual_turnover_range', 60)->nullable();
            $table->unsignedInteger('employee_count')->nullable();
            $table->unsignedSmallInteger('years_in_operation')->nullable();
            $table->date('assessment_date');

            $table->timestamp('submitted_at');
            $table->string('submitted_ip', 45)->nullable();

            $table->timestamps();

            // The leads list, newest first.
            $table->index('submitted_at', 'va_submitted_idx');
            // "Has this business been here before?" — looked up by a human,
            // never used to merge records automatically.
            $table->index('email', 'va_email_idx');
            $table->index('company_name', 'va_company_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_assessments');
    }
};

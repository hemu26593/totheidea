<?php

declare(strict_types=1);

use App\Domain\Visitors\VisitorIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a PUBLIC assessment needs that a domain-only one did not (ADR-020).
     *
     * THREE CHANGES, EACH FORCED BY THE PUBLIC FORM.
     *
     * 1. submission_token — ONE ASSESSMENT PER SITTING.
     *    A visitor on a phone double-taps Submit, or the connection stalls and
     *    the browser retries the POST. Both send the same form twice. The
     *    token is issued server-side when the form is rendered, travels in a
     *    hidden field, and is UNIQUE here: the second insert loses the race at
     *    the database and the service hands back the row the first one wrote.
     *    This is the only layer that actually holds. A disabled button is
     *    presentation, and a session guard is a second source of truth that a
     *    retry on a different worker never sees.
     *
     *    It is NULLABLE because it is not part of the assessment: a console
     *    import or a test records an assessment with no browser behind it, and
     *    a column that forced one would be inventing a request. On both SQLite
     *    and MySQL a UNIQUE index permits many NULLs, which is exactly the
     *    semantics wanted - "no sitting" is not a value that can collide.
     *
     *    It is NOT a capability. It authorises nothing, it is not accepted on
     *    a GET, and knowing one gains an attacker a thank-you page and no
     *    write. That is why it is recorded in the open rather than hashed, and
     *    why it is signed into the form rather than looked up from a session.
     *
     * 2. company_key / email_key / mobile_key — HOW A REPEAT IS RECOGNISED.
     *    These are NORMALISED COPIES OF THE CONTACT DETAILS, nothing more: the
     *    same three fields with the formatting taken out, so "Acme Pvt. Ltd."
     *    and "ACME  PVT LTD" are one business and "+91 98765 43210" and
     *    "098765 43210" are one phone. VisitorIdentity is the single place
     *    that decides what that means.
     *
     *    They are derived, written once with the row and never edited - they
     *    are an INDEX of what the visitor typed, not a judgement about it. No
     *    rating and no score is touched by anything here, and nothing in this
     *    migration or the matching that reads it ever rewrites an assessment:
     *    a human's verdict on a near-match is a separate row in a separate
     *    table (visitor_match_reviews). Storing the keys rather than computing
     *    them on read is what lets the match be an indexed lookup on MySQL
     *    instead of a LIKE over every lead.
     *
     * 3. city and industry become NULLABLE.
     *    The public form asks for name, company, mobile and email, and nothing
     *    else is required - a lead lost over a blank "Industry" is a lead lost
     *    for no reason. The workbook marks nothing in that block as mandatory,
     *    so requiring two of its fields was this application's rule and not the
     *    client's.
     */
    public function up(): void
    {
        Schema::table('visitor_assessments', function (Blueprint $table) {
            $table->string('submission_token', 64)->nullable()->after('submitted_ip');

            $table->string('company_key', 150)->nullable()->after('submission_token');
            $table->string('email_key', 255)->nullable()->after('company_key');
            $table->string('mobile_key', 30)->nullable()->after('email_key');

            $table->unique('submission_token', 'va_submission_token_unique');

            // The two matching rules, each an index rather than a scan:
            // company + email is a repeat, company + mobile is a candidate.
            $table->index(['company_key', 'email_key'], 'va_company_email_idx');
            $table->index(['company_key', 'mobile_key'], 'va_company_mobile_idx');
        });

        // city and industry are changed in a second statement: on SQLite a
        // column change rebuilds the table, and rebuilding it in the same
        // closure that is still adding columns and indexes to it is asking the
        // grammar to do two incompatible things at once.
        Schema::table('visitor_assessments', function (Blueprint $table) {
            $table->string('city', 100)->nullable()->change();
            $table->string('industry', 120)->nullable()->change();
        });

        $this->backfillMatchKeys();
    }

    public function down(): void
    {
        Schema::table('visitor_assessments', function (Blueprint $table) {
            $table->dropUnique('va_submission_token_unique');
            $table->dropIndex('va_company_email_idx');
            $table->dropIndex('va_company_mobile_idx');
            $table->dropColumn(['submission_token', 'company_key', 'email_key', 'mobile_key']);
        });
    }

    /**
     * Give any assessment recorded before this migration its match keys.
     *
     * Normalisation comes from VisitorIdentity rather than being restated in
     * SQL here, because two implementations of "the same business" would
     * eventually disagree and the disagreement would show up as a lead that
     * matches on one screen and not another.
     */
    private function backfillMatchKeys(): void
    {
        DB::table('visitor_assessments')
            ->select(['id', 'company_name', 'email', 'mobile'])
            ->whereNull('company_key')
            ->orderBy('id')
            ->chunk(200, function ($rows): void {
                foreach ($rows as $row) {
                    $identity = VisitorIdentity::of(
                        (string) $row->company_name,
                        (string) $row->email,
                        (string) $row->mobile,
                    );

                    DB::table('visitor_assessments')
                        ->where('id', $row->id)
                        ->update($identity->toAttributes());
                }
            });
    }
};

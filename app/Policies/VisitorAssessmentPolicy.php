<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\VisitorAssessment;

/**
 * Authorization for visitor assessments — the leads produced by the public
 * health check (ADR-019).
 *
 * THERE IS NO create(), AND THAT IS DELIBERATE. An assessment is created by a
 * visitor completing the public form, through VisitorAssessmentService, which
 * takes no internal user at all. No member of staff creates one, so there is
 * no ability to grant and nothing to authorize. Adding a create ability would
 * invite an internal screen that fabricates leads.
 *
 * THERE IS NO SCOPING BY CUSTOMER, because a visitor assessment belongs to no
 * customer. Customer isolation is about which business's data an actor may
 * reach; these rows are about businesses that are not customers, so the rule
 * that applies is the flat one: may this actor see the commercial pipeline at
 * all. That question is `visitors.view`, which is its own permission rather
 * than a reading of `customers.view` — the two audiences are genuinely
 * different.
 *
 * NOTHING IS UPDATABLE OR DELETABLE. An assessment is what a visitor said, and
 * its scores are what they were told. Editing either would make the record
 * evidence of nothing. A correction, if one is ever needed, is a fresh
 * assessment.
 */
class VisitorAssessmentPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('visitors.view');
    }

    public function view(User $actor, VisitorAssessment $assessment): bool
    {
        return $actor->can('visitors.view');
    }

    /**
     * Rule on whether a near-match is the same business (ADR-020).
     *
     * ITS OWN PERMISSION, not a reading of `visitors.view`, because this is a
     * WRITE: reading a lead and concluding something about it are different
     * acts, and a conclusion is what the next reader of the screen will treat
     * as settled.
     *
     * It is NOT an exception to "nothing is updatable". A verdict is a row in
     * visitor_match_reviews carrying who reached it and when; it does not
     * touch the assessment, its ratings or its scores, which is why this can
     * be permitted while update() below stays false for everyone.
     */
    public function review(User $actor, VisitorAssessment $assessment): bool
    {
        return $actor->can('visitors.review');
    }

    /**
     * Commission a report draft for this lead, or ask again (ADR-023).
     *
     * AUTHORIZED AGAINST THE ASSESSMENT, not against a report version, because
     * the first draft is asked for when no version exists - a policy method
     * taking a record that does not yet exist would have to be handed a fake
     * one by every caller.
     *
     * It is analysis rather than form authoring, so ai.analysis.generate: the
     * same permission a customer narrative needs. Staff hold ai.analysis.view
     * and not this - they read interpretations, they do not order them.
     *
     * It is NOT an exception to "nothing is updatable". Drafting writes a row
     * in visitor_report_versions carrying who asked and what the model said; it
     * does not touch the assessment, its ratings or its scores, which is why
     * this can be permitted while update() below stays false for everyone.
     */
    public function generateReport(User $actor, VisitorAssessment $assessment): bool
    {
        return $actor->can('visitors.view') && $actor->can('ai.analysis.generate');
    }

    /**
     * Never. What a visitor answered is not editable by staff.
     */
    public function update(User $actor, VisitorAssessment $assessment): bool
    {
        return false;
    }

    /**
     * Never, for anybody, Super Admin included. The row is the record that the
     * assessment happened and of what was said about it.
     */
    public function delete(User $actor, VisitorAssessment $assessment): bool
    {
        return false;
    }

    public function forceDelete(User $actor, VisitorAssessment $assessment): bool
    {
        return false;
    }

    public function restore(User $actor, VisitorAssessment $assessment): bool
    {
        return false;
    }
}

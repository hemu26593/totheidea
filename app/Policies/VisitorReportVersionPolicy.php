<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\VisitorReportVersion;

/**
 * Authorization for a visitor health-check report: reading a draft, asking for
 * one, deciding on it, and producing or downloading a file (ADR-023).
 *
 * FOUR DIFFERENT QUESTIONS, FOUR DIFFERENT PERMISSIONS. They are genuinely
 * different acts and the gaps between them are the design:
 *
 *   view      visitors.view + ai.analysis.view     - reading what was drafted
 *   approve   ai.forms.approve + not the requester - signing it off
 *   export    reports.export                      - writing a file that leaves
 *   download  reports.view                        - handing over an existing one
 *
 * COMMISSIONING A DRAFT IS NOT HERE. It is authorized against the ASSESSMENT -
 * VisitorAssessmentPolicy::generateReport() - because the first draft is asked
 * for when no version exists yet, and a policy method that took a record that
 * does not exist would have to be faked by its callers. One rule, one place.
 *
 * Staff hold view and download and nothing else: they can read a draft and
 * pass on a report somebody authorized has already produced, and they can
 * neither commission one, sign one off, nor create the file. That line was
 * drawn in Phase 0 for customer reports and nothing about a visitor changes
 * it - if anything a lead is more sensitive, because the business has no
 * relationship with us yet.
 *
 * `approve` IS A GUARDED ABILITY. authorization.guarded_abilities lists it, so
 * Gate::before returns null for it and a Super Admin falls through to this
 * class instead of being granted it outright. Without that entry the self-
 * approval refusal below would never be consulted for the one actor most able
 * to do damage with it.
 *
 * NOTHING IS SCOPED BY CUSTOMER, because a visitor report belongs to no
 * customer. The question is the flat one: may this actor see the commercial
 * pipeline at all. That is `visitors.view`, exactly as it is for the
 * assessment itself.
 *
 * NOTHING IS UPDATABLE OR DELETABLE. The model enforces the absolute form,
 * because `update` is not a guarded ability and Gate::before would hand it to
 * a Super Admin without consulting this class at all.
 */
class VisitorReportVersionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('visitors.view') && $actor->can('ai.analysis.view');
    }

    public function view(User $actor, VisitorReportVersion $version): bool
    {
        return $this->viewAny($actor);
    }

    /**
     * DECIDING ON AI OUTPUT. This is the method the guarded-ability list exists
     * for.
     *
     * The refusal is the self-approval invariant (I9, ADR-014): whoever asked
     * for an artifact does not decide on it. A system-initiated draft has no
     * requester and so disqualifies nobody - correctly, because no person
     * authored it, and the single authorized reviewer is the only pair of eyes
     * there is to have.
     */
    public function approve(User $actor, VisitorReportVersion $version): bool
    {
        if ($version->wasRequestedBy($actor)) {
            return false;
        }

        return $actor->can('visitors.view') && $actor->can('ai.forms.approve');
    }

    /**
     * Rejecting carries the same conditions as approving: it is the same act of
     * judgement, and a requester marking their own draft rejected would be just
     * as much a single pair of eyes.
     */
    public function reject(User $actor, VisitorReportVersion $version): bool
    {
        return $this->approve($actor, $version);
    }

    /**
     * Producing a stored file from an approved report.
     *
     * reports.export as well as the read permissions: writing a file that
     * leaves the system is a data-exfiltration boundary, which is a separate
     * decision from reading a report on screen.
     */
    public function export(User $actor, VisitorReportVersion $version): bool
    {
        return $this->view($actor, $version) && $actor->can('reports.export');
    }

    /**
     * Reading delivered bytes back.
     *
     * Rides on reports.view, exactly as a customer report artifact does - but
     * the file must already exist, which means somebody holding reports.export
     * made it.
     */
    public function download(User $actor, VisitorReportVersion $version): bool
    {
        return $this->view($actor, $version) && $actor->can('reports.view');
    }

    /**
     * A draft records what was asked and what the model said. Those are fixed;
     * the model enforces it.
     */
    public function update(User $actor, VisitorReportVersion $version): bool
    {
        return false;
    }

    /**
     * Never. A failed draft is provenance, and an approved one is the record of
     * what was handed over.
     */
    public function delete(User $actor, VisitorReportVersion $version): bool
    {
        return false;
    }
}

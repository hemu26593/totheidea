<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Events\VisitorAssessmentRecorded;
use RuntimeException;
use Throwable;

/**
 * A new assessment gets a draft report, automatically (ADR-023).
 *
 * NOT ITSELF QUEUED. All it does is write one pending row and dispatch the
 * job that does the slow work; queueing that would mean a queue entry whose
 * only purpose is to create another queue entry, and would push the row's
 * existence past the request that should guarantee it.
 *
 * IT SWALLOWS ITS OWN FAILURES, AND ONLY ITS OWN. This runs just after a
 * visitor's assessment has committed, on a public request that has already
 * succeeded. If something here went wrong - no scorecard stored, a queue
 * connection refused - the visitor must still see the confirmation they have
 * earned: their answers and scores are safely recorded, and what failed is the
 * interpretation, which is internal and retryable from the leads screen. An
 * exception escaping into the public form's response would turn a recorded
 * assessment into an error page and invite the visitor to submit again.
 *
 * It is reported rather than discarded, so a systematic failure is visible in
 * the log instead of only in the absence of drafts.
 */
class QueueVisitorReportDraft
{
    public function __construct(private readonly VisitorReportService $reports) {}

    public function handle(VisitorAssessmentRecorded $event): void
    {
        try {
            $this->reports->requestAutomatically($event->assessment);
        } catch (Throwable $e) {
            report(new RuntimeException(sprintf(
                'Could not queue the automatic report draft for visitor assessment %d. The '
                .'assessment, its ratings and its scores are recorded and unaffected; the draft '
                .'can be requested from the lead\'s detail screen.',
                (int) $event->assessment->getKey(),
            ), 0, $e));
        }
    }
}

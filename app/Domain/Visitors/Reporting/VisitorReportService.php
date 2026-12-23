<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Visitors\VisitorAssessmentService;
use App\Enums\AuditAction;
use App\Enums\VisitorReportInitiation;
use App\Enums\VisitorReportStatus;
use App\Exceptions\AiGenerationFailedException;
use App\Exceptions\AiProviderNotConfiguredException;
use App\Exceptions\AiSchemaValidationException;
use App\Jobs\DraftVisitorReportJob;
use App\Models\User;
use App\Models\VisitorAssessment;
use App\Models\VisitorReportVersion;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * REQUEST -> DRAFT -> VALIDATE. The first three stages of a visitor report,
 * and no more (ADR-023).
 *
 * This class records an attempt, calls a provider, validates what comes back
 * and settles the row. It DOES NOT approve and DOES NOT export. Collapsing
 * those in would be collapsing the moment at which a person could say no - the
 * whole reason ADR-014 separates them.
 *
 * THE ROW IS WRITTEN BEFORE THE PROVIDER IS CALLED, with the authoritative
 * figures already snapshotted on it. A crash, a timeout or an outage therefore
 * leaves evidence rather than nothing: an operator sees a draft that failed and
 * why, beside a Retry button, instead of a screen that looks as though nobody
 * ever asked.
 *
 * TWO KINDS OF FAILURE, HANDLED DIFFERENTLY ON PURPOSE.
 *
 *   A TRANSIENT transport failure - the API is unavailable, briefly out of
 *   capacity, or the request could not be completed - is THROWN, leaving the
 *   row `pending`. The queue retries it with backoff, and the operator sees
 *   "Drafting" throughout, because that is what is happening. Only when the
 *   attempts are exhausted does the job's failed() hook settle it as failed.
 *   Retrying is the right response to an outage, and nothing is lost: the
 *   answers and the scores were never touched.
 *
 *   A refusal, an unconfigured provider, a PERMANENT provider failure, or
 *   output that does not validate is SETTLED as failed immediately and does
 *   not throw. Repeating an identical call that the model already answered
 *   unusably would only spend money to fail again; what that needs is a person
 *   looking at the prompt, which is why the raw output is kept. A model that
 *   does not exist, a rejected token, a model the plan excludes and a spent
 *   daily allowance are the same case - the provider marks those permanent
 *   (see AiGenerationFailedException) and no attempt is wasted on them.
 *
 * IDEMPOTENCY IS THE UNIQUE INDEX, NOT A CHECK. A double-tapped Submit and a
 * retried POST both produce the SAME assessment - that is ADR-020's
 * submission_token doing its job - so both produce the same automatic
 * idempotency key, and the index allows one row. A queue retry carries a
 * version id and re-enters fulfil(), which refuses anything but a pending row.
 * The check below each unique key saves the work in the ordinary case; the
 * index is what holds when two requests race.
 *
 * NOTHING ABOUT A CUSTOMER PASSES THROUGH THIS SERVICE, exactly as nothing
 * does through VisitorAssessmentService. It takes no Customer, no Enrollment
 * and no AccessGrant, so it cannot be made to reach customer-owned data and
 * needs no dummy customer to exist. The signature is the guarantee.
 */
class VisitorReportService
{
    public function __construct(
        private readonly AiProvider $provider,
        private readonly VisitorReportPrompt $prompt,
        private readonly VisitorReportValidator $validator,
        private readonly VisitorAssessmentService $assessments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Queue a draft for an assessment a visitor has just submitted.
     *
     * NO ACTOR, AND NONE IS INVENTED. There is no user on a public request.
     * The version records initiation `system` and a null requester, which is
     * the truth, and the audit entry is an ActorSource::System write.
     *
     * Returns null when a draft already exists for this assessment, which is
     * what makes a retried submission harmless: the idempotency key is derived
     * from the assessment, and the assessment is the thing ADR-020 already
     * guarantees is singular.
     */
    public function requestAutomatically(VisitorAssessment $assessment): ?VisitorReportVersion
    {
        if ($this->versionsFor($assessment)->isNotEmpty()) {
            return null;
        }

        return $this->open(
            assessment: $assessment,
            actor: null,
            initiation: VisitorReportInitiation::System,
            idempotencyKey: $this->automaticKey($assessment),
        );
    }

    /**
     * An operator asks for a draft, or asks again.
     *
     * THE REAL PERSON IS RECORDED. This is the path a historical assessment
     * takes - one submitted before this module existed, which has no draft at
     * all - and the path a regeneration takes after a failure or a rejection.
     * Either way a named user asked, so a named user is who the self-approval
     * refusal will measure against.
     *
     * @throws RuntimeException when a draft is already in flight
     */
    public function request(VisitorAssessment $assessment, User $actor): VisitorReportVersion
    {
        $this->assertCanGenerate($actor);

        $inFlight = $this->versionsFor($assessment)
            ->first(fn (VisitorReportVersion $v): bool => $v->status === VisitorReportStatus::Pending);

        if ($inFlight !== null) {
            throw new RuntimeException(sprintf(
                'A draft of this report is already being written (%s). Wait for it to finish before '
                .'asking again - two drafts of the same answers would differ only by chance.',
                $inFlight->label(),
            ));
        }

        return $this->open(
            assessment: $assessment,
            actor: $actor,
            initiation: VisitorReportInitiation::Staff,
            idempotencyKey: $this->manualKey($assessment, $this->nextVersionNumber($assessment)),
        );
    }

    /**
     * Call the provider for one pending draft and settle the outcome.
     *
     * @throws AiGenerationFailedException on a transport failure, so the queue
     *                                     can retry while the row stays pending
     */
    public function fulfil(VisitorReportVersion $version): VisitorReportVersion
    {
        if ($version->status !== VisitorReportStatus::Pending) {
            // A queue retry after the work already finished. Returning the row
            // untouched is what makes a retry safe: the provider is not called
            // twice and no second version appears.
            return $version;
        }

        $figures = VisitorReportFigures::fromArray((array) $version->figures);

        try {
            // No model is pinned here: which model answers is the transport's
            // configured choice, and whichever one did is recorded below from
            // what the provider reports rather than from what we asked for.
            $response = $this->provider->generate($this->prompt->request($figures));
        } catch (AiProviderNotConfiguredException $e) {
            // Retrying an unconfigured provider cannot succeed. Settle it so an
            // operator reads the actual problem instead of watching "Drafting"
            // forever.
            return $this->settleFailed($version, $e->getMessage());
        } catch (AiGenerationFailedException $e) {
            // A TRANSIENT failure is rethrown, so the queue retries it with
            // backoff while the row stays pending and the screen keeps saying
            // "Drafting" - which is what is actually happening.
            //
            // A PERMANENT one is settled here and now. A model that does not
            // exist, a token the account may not use, a plan that excludes the
            // model, or a daily allowance that is spent will answer the same
            // way in thirty seconds and in two minutes; spending the worker's
            // remaining attempts on it only delays the moment an operator is
            // told what is wrong. In the allowance case it would also keep
            // calling an endpoint that has already said no.
            if ($e->isRetryable()) {
                throw $e;
            }

            return $this->settleFailed($version, $e->getMessage());
        }

        $version->forceFill([
            'provider' => $this->provider->name(),
            'model_identifier' => $response->modelIdentifier,
            'tokens_used' => $response->tokensUsed,
            'raw_output' => $response->text,
            'generated_at' => now(),
        ])->save();

        try {
            $narrative = $this->validator->validate($response->text, $this->prompt->schema(), $figures);
        } catch (AiSchemaValidationException $e) {
            // The raw output IS kept, above. Reading what the model actually
            // said is how a prompt gets fixed; what is not kept is any pretence
            // that it was usable.
            return $this->settleFailed($version, $e->getMessage());
        }

        return $this->settleDrafted($version, $narrative);
    }

    /**
     * Record that every attempt at the provider failed.
     *
     * Called by the job's failed() hook once the queue has exhausted its
     * retries, which is the only point at which "the API is unavailable" stops
     * being a thing worth waiting out.
     */
    public function recordTransportFailure(VisitorReportVersion $version, string $reason): VisitorReportVersion
    {
        if ($version->status !== VisitorReportStatus::Pending) {
            return $version;
        }

        return $this->settleFailed($version, $reason);
    }

    /**
     * Which transport this service was handed.
     *
     * For the status command and for tests. It reports the bound provider's
     * own name rather than re-reading configuration, so it cannot disagree
     * with what would actually be called - including when the binding is
     * RetiredAiProvider or UnconfiguredAiProvider, both of which refuse.
     */
    public function transportName(): string
    {
        return $this->provider->name();
    }

    /**
     * Every draft of this assessment's report, newest first.
     *
     * @return Collection<int, VisitorReportVersion>
     */
    public function versionsFor(VisitorAssessment $assessment): Collection
    {
        return VisitorReportVersion::query()
            ->where('visitor_assessment_id', $assessment->getKey())
            ->with(['approval', 'approval.decidedBy', 'requestedBy', 'artifacts'])
            ->orderByDesc('version_number')
            ->get();
    }

    /**
     * The draft an operator is currently looking at: the newest one.
     */
    public function currentVersion(VisitorAssessment $assessment): ?VisitorReportVersion
    {
        return $this->versionsFor($assessment)->first();
    }

    /**
     * The newest APPROVED report, which may not be the newest draft.
     *
     * That gap is the point of keeping version history. Regenerating after an
     * approved v1 leaves v1 approved and downloadable while v2 is written and
     * reviewed - so asking for a fresh interpretation never takes away the
     * report a consultant already has in their hand.
     */
    public function approvedVersion(VisitorAssessment $assessment): ?VisitorReportVersion
    {
        return $this->versionsFor($assessment)
            ->first(fn (VisitorReportVersion $v): bool => $v->isApproved());
    }

    /**
     * Open a pending draft and queue the work.
     *
     * The figures are snapshotted here, inside the transaction, from the
     * STORED scorecard - the figures as computed when the visitor submitted,
     * read back rather than recomputed. Recomputing today could silently
     * disagree with what the leads screen already shows.
     */
    private function open(
        VisitorAssessment $assessment,
        ?User $actor,
        VisitorReportInitiation $initiation,
        string $idempotencyKey,
    ): VisitorReportVersion {
        $existing = $this->byIdempotencyKey($idempotencyKey);

        if ($existing !== null) {
            return $existing;
        }

        $figures = $this->figuresFor($assessment);

        try {
            $version = DB::transaction(function () use ($assessment, $actor, $initiation, $idempotencyKey, $figures): VisitorReportVersion {
                $version = new VisitorReportVersion;
                $version->forceFill([
                    'visitor_assessment_id' => $assessment->getKey(),
                    'version_number' => $this->nextVersionNumber($assessment),
                    'visitor_assessment_version_id' => $assessment->visitor_assessment_version_id,
                    'scheme_version' => $figures->schemeVersion,
                    'status' => VisitorReportStatus::Pending,
                    'initiation' => $initiation,
                    'requested_by' => $actor?->getKey(),
                    'requested_at' => now(),
                    'prompt_version' => VisitorReportPrompt::VERSION,
                    'figures' => $figures->toArray(),
                    'idempotency_key' => $idempotencyKey,
                ])->save();

                $this->audit->log(
                    action: AuditAction::VisitorReportRequested,
                    auditable: $version,
                    newValues: [
                        'visitor_assessment_id' => (int) $assessment->getKey(),
                        'version_number' => (int) $version->version_number,
                        'initiation' => $initiation->value,
                        'prompt_version' => VisitorReportPrompt::VERSION,
                        'scheme_version' => $figures->schemeVersion,
                    ],
                    actor: $actor,
                );

                return $version->refresh();
            });
        } catch (UniqueConstraintViolationException $e) {
            // Lost a race on the idempotency key or the version number. The
            // other request wrote a complete row; this one wrote nothing.
            $winner = $this->byIdempotencyKey($idempotencyKey) ?? $this->currentVersion($assessment);

            if ($winner !== null) {
                return $winner;
            }

            throw $e;
        }

        // AFTER COMMIT, ALWAYS. The row the job reads has to exist by the time
        // a worker picks it up, and on a public submission this dispatch sits
        // behind the assessment's own transaction as well - a job that ran
        // against an uncommitted assessment would find no ratings to interpret.
        DraftVisitorReportJob::dispatch((int) $version->getKey())
            ->onQueue((string) config('ai.visitor_reports.queue', 'default'))
            ->afterCommit();

        return $version;
    }

    /**
     * The authoritative figures for one assessment.
     *
     * @throws RuntimeException when the assessment has no stored scorecard
     */
    public function figuresFor(VisitorAssessment $assessment): VisitorReportFigures
    {
        $scorecard = $this->assessments->storedScorecard($assessment);

        if ($scorecard === null) {
            throw new RuntimeException(sprintf(
                'Assessment %d has no stored scorecard, so there is nothing authoritative for a '
                .'report to rest on. A report is never drafted from recomputed figures.',
                (int) $assessment->getKey(),
            ));
        }

        $version = $assessment->version;

        if ($version === null) {
            throw new RuntimeException(sprintf(
                'Assessment %d has no instrument version, so its answers cannot be read against the '
                .'questions that were asked.',
                (int) $assessment->getKey(),
            ));
        }

        return VisitorReportFigures::assemble(
            assessment: $assessment,
            scorecard: $scorecard,
            questions: $version->questions()->get(),
            ratings: $assessment->ratings()->get(),
        );
    }

    private function settleDrafted(VisitorReportVersion $version, VisitorReportNarrative $narrative): VisitorReportVersion
    {
        return DB::transaction(function () use ($version, $narrative): VisitorReportVersion {
            $version->forceFill([
                'content' => $narrative->toArray(),
                'status' => VisitorReportStatus::AwaitingApproval,
                'failure_reason' => null,
                'settled_at' => now(),
            ])->save();

            $this->audit->log(
                action: AuditAction::VisitorReportDrafted,
                auditable: $version,
                newValues: [
                    'status' => VisitorReportStatus::AwaitingApproval->value,
                    'provider' => $version->provider,
                    'model_identifier' => $version->model_identifier,
                    'tokens_used' => $version->tokens_used,
                ],
            );

            return $version->refresh();
        });
    }

    private function settleFailed(VisitorReportVersion $version, string $reason): VisitorReportVersion
    {
        return DB::transaction(function () use ($version, $reason): VisitorReportVersion {
            $version->forceFill([
                'status' => VisitorReportStatus::Failed,
                'failure_reason' => $reason,
                'settled_at' => now(),
            ])->save();

            $this->audit->log(
                action: AuditAction::VisitorReportFailed,
                auditable: $version,
                newValues: [
                    'status' => VisitorReportStatus::Failed->value,
                    'provider' => $version->provider,
                    // The reason is kept short and carries no request
                    // internals: the providers are careful never to put a key
                    // or a raw body in one.
                    'failure_reason' => mb_substr($reason, 0, 500),
                ],
            );

            return $version->refresh();
        });
    }

    private function byIdempotencyKey(string $key): ?VisitorReportVersion
    {
        return VisitorReportVersion::query()
            ->where('idempotency_key', $key)
            ->first();
    }

    /**
     * One automatic draft per assessment, for all time.
     *
     * Derived from the assessment rather than from the moment, so a retried
     * POST - which ADR-020 already collapses onto one assessment - collapses
     * onto one draft as well.
     */
    private function automaticKey(VisitorAssessment $assessment): string
    {
        return 'visitor-report:auto:'.$assessment->getKey();
    }

    private function manualKey(VisitorAssessment $assessment, int $versionNumber): string
    {
        return 'visitor-report:manual:'.$assessment->getKey().':'.$versionNumber;
    }

    private function nextVersionNumber(VisitorAssessment $assessment): int
    {
        return 1 + (int) VisitorReportVersion::query()
            ->where('visitor_assessment_id', $assessment->getKey())
            ->max('version_number');
    }

    private function assertCanGenerate(User $actor): void
    {
        if (! $actor->can('ai.analysis.generate')) {
            throw new RuntimeException(sprintf(
                'User %d cannot commission a visitor report: ai.analysis.generate is required. '
                .'Reading an interpretation and asking for one to be written are different acts.',
                (int) $actor->getKey(),
            ));
        }
    }
}

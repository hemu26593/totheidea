<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Models\VisitorReportVersion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Drafting off the web request (CLAUDE.md architecture rule 11, ADR-023).
 *
 * A VISITOR NEVER WAITS ON A MODEL. The public form's POST records the
 * assessment, returns the confirmation, and is finished. Drafting takes
 * seconds at best and can take a minute; a visitor on an exhibition hall's
 * WiFi would see a timeout, and the thing they were waiting for is something
 * they are never shown anyway.
 *
 * IT CARRIES ONE ID, NOT A MODEL. A serialised model is a snapshot of a row
 * that may have moved. It carries the VERSION's id rather than the
 * assessment's, and that is what makes a retry safe: the pending row already
 * exists, with its figures already snapshotted, so re-entering the job cannot
 * create a second draft. fulfil() refuses anything but a pending row, so a
 * worker that died after settling leaves a retry with nothing to do.
 *
 * NO AUTHORIZATION CHECK HERE, AND THAT IS NOT AN OMISSION. The customer
 * drafting job re-checks a policy because a named user commissioned it and a
 * permission revoked in the meantime must take effect. An automatic visitor
 * draft has no actor to check - the public form queued it, and there is no
 * permission a stranger holds or loses. The staff-initiated path is authorized
 * where the request is made, in VisitorReportService::request(), before this
 * job exists; and nothing this job does is privileged - it reads an
 * already-recorded assessment, calls a provider and writes a draft that no
 * one may export until a person approves it.
 *
 * THE JOB STOPS AT A DRAFT. It never approves and never exports - those need a
 * second person, which is the whole reason the stages are separate.
 */
class DraftVisitorReportJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $visitorReportVersionId) {}

    /**
     * Attempts, from configuration.
     *
     * These cover TRANSPORT failures only. A refusal, an unconfigured provider
     * or output that does not validate is settled as failed by the service and
     * never throws, so it is never retried - repeating an identical call the
     * model already answered unusably would only spend money to fail again.
     */
    public function tries(): int
    {
        return max(1, (int) config('ai.visitor_reports.tries', 3));
    }

    /**
     * How long this job may run, derived from the HTTP timeout it wraps.
     *
     * LARAVEL'S DEFAULT OF 60 SECONDS IS TOO SHORT HERE, and the failure it
     * causes is not a timeout - it is a double charge. The provider is allowed
     * `ai.openai.timeout` seconds to answer (120 by default). A flagship
     * reasoning model writing a seven-department report regularly takes longer
     * than 60. At 60 the worker would kill the job with the request in flight;
     * at `retry_after` the queue would hand the same version to another worker,
     * which would call the provider AGAIN for a report the first call may well
     * have been about to return. The row is still `pending` throughout, so
     * fulfil()'s guard does not catch that - it refuses a settled version, not
     * a concurrent one.
     *
     * So this exceeds the HTTP timeout, and the connection's `retry_after`
     * must in turn exceed this. With the defaults that means 120 < 180 <
     * DB_QUEUE_RETRY_AFTER, which is why the runbook asks for 300 rather than
     * the framework's 90.
     *
     * IT FOLLOWS WHICHEVER PROVIDER VISITOR REPORTS ACTUALLY USE. This read
     * was `ai.openai.timeout` while OpenAI was the only one; after ADR-025 a
     * hard-coded provider name here would have left the worker's ceiling
     * pinned to a transport that is no longer called - raise
     * CLOUDFLARE_AI_TIMEOUT and the worker would still have killed the job at
     * 180 seconds with the request in flight, which is the double-call this
     * method exists to prevent. The key is composed from the configured
     * provider so the two can never drift apart, and config() reads the cached
     * array, so `config:cache` is unaffected.
     */
    public function timeout(): int
    {
        return max(60, $this->providerTimeout() + 60);
    }

    /**
     * The HTTP timeout of the provider this draft will be sent to.
     *
     * Falls back to 120 for a driver that declares none - 'null' among them,
     * which never makes a request at all.
     */
    private function providerTimeout(): int
    {
        $provider = (string) config('ai.visitor_reports.provider', 'null');

        return (int) config('ai.'.$provider.'.timeout', 120);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        /** @var array<int, int> $backoff */
        $backoff = (array) config('ai.visitor_reports.backoff', [30, 120]);

        return array_values(array_map(intval(...), $backoff));
    }

    public function handle(VisitorReportService $reports): void
    {
        $version = VisitorReportVersion::query()->find($this->visitorReportVersionId);

        if ($version === null) {
            return;
        }

        $reports->fulfil($version);
    }

    /**
     * Every attempt is spent.
     *
     * The row has been `pending` throughout, which is what an operator should
     * have seen while the queue was still trying: "Drafting", not "Failed".
     * Only now is it settled, with the reason, so the detail screen offers
     * Retry.
     */
    public function failed(?Throwable $exception): void
    {
        $version = VisitorReportVersion::query()->find($this->visitorReportVersionId);

        if ($version === null) {
            return;
        }

        app(VisitorReportService::class)->recordTransportFailure(
            $version,
            // The providers in this codebase are careful never to put a key or
            // a raw body in a message; anything else is truncated on the way
            // into the audit entry.
            $exception?->getMessage() ?? 'the draft could not be completed',
        );
    }
}

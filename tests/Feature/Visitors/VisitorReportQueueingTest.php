<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Jobs\DraftVisitorReportJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where the drafting job goes, and how long it is allowed to take.
 *
 * Both of these were wrong once, and neither announced itself. A report on the
 * `ai` queue with a worker listening only on `default` sits at Drafting forever
 * with an EMPTY failed_jobs table; a job timeout below the provider's HTTP
 * timeout gets the same report sent to the provider twice.
 */
class VisitorReportQueueingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_draft_goes_on_the_configured_queue(): void
    {
        config(['queue.default' => 'database', 'ai.visitor_reports.queue' => 'ai']);

        DraftVisitorReportJob::dispatch(1)
            ->onQueue((string) config('ai.visitor_reports.queue', 'default'));

        $this->assertSame('ai', DB::table('jobs')->value('queue'));
    }

    #[Test]
    public function an_unset_queue_name_still_lands_somewhere_a_default_worker_looks(): void
    {
        // An empty value in .env is an empty string, not an absent variable, so
        // env()'s fallback never runs. Laravel treats the empty queue name as
        // the connection default, which is why this is survivable rather than
        // silent breakage - but .env.example now names the queue outright.
        config(['queue.default' => 'database', 'ai.visitor_reports.queue' => '']);

        DraftVisitorReportJob::dispatch(1)
            ->onQueue((string) config('ai.visitor_reports.queue', 'default'));

        $this->assertSame('default', DB::table('jobs')->value('queue'));
    }

    #[Test]
    public function the_job_outlives_the_provider_call_it_wraps(): void
    {
        // Read from whichever provider visitor reports are configured to use
        // (ADR-025). This asserted `ai.openai.timeout` while OpenAI was the
        // only one; naming a provider here would let the job's ceiling drift
        // away from the call it actually wraps, which is the exact bug the
        // margin exists to prevent.
        config(['ai.visitor_reports.provider' => 'cloudflare', 'ai.cloudflare.timeout' => 120]);

        $timeout = (new DraftVisitorReportJob(1))->timeout();

        $this->assertGreaterThan(
            $this->configuredProviderTimeout(),
            $timeout,
            'A job killed mid-request gets the same report sent to the provider again.',
        );

        // And it must not quietly sit at Laravel's 60-second default.
        $this->assertGreaterThan(60, $timeout);
    }

    #[Test]
    public function raising_the_provider_timeout_raises_the_job_timeout_with_it(): void
    {
        config(['ai.visitor_reports.provider' => 'cloudflare', 'ai.cloudflare.timeout' => 300]);

        $this->assertGreaterThan(300, (new DraftVisitorReportJob(1))->timeout());
    }

    #[Test]
    public function the_margin_follows_a_change_of_provider(): void
    {
        // Whichever transport is configured, the worker must outlive it. This
        // is the invariant; the provider name is not.
        foreach ([['cloudflare', 'ai.cloudflare.timeout'], ['anthropic', 'ai.anthropic.timeout']] as [$driver, $key]) {
            config(['ai.visitor_reports.provider' => $driver, $key => 240]);

            $this->assertGreaterThan(
                240,
                (new DraftVisitorReportJob(1))->timeout(),
                "The job timeout must exceed the {$driver} HTTP timeout.",
            );
        }
    }

    /**
     * The HTTP timeout of the provider visitor reports are configured to call.
     */
    private function configuredProviderTimeout(): int
    {
        return (int) config('ai.'.config('ai.visitor_reports.provider').'.timeout', 120);
    }

    #[Test]
    public function the_shipped_retry_after_exceeds_the_job_timeout(): void
    {
        // retry_after is what decides a running job was abandoned. Below the job
        // timeout, the queue hands a live job to a second worker and the
        // provider is called twice for one report - which fulfil() does not
        // catch, because it refuses a SETTLED version, not a concurrent one.
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $jobTimeout = (new DraftVisitorReportJob(1))->timeout();

        $this->assertGreaterThan(
            $jobTimeout,
            $retryAfter,
            'DB_QUEUE_RETRY_AFTER must exceed the drafting job timeout. See the production runbook.',
        );
    }

    #[Test]
    public function the_shipped_env_example_names_the_queue_and_the_retry_window(): void
    {
        // The documentation is the deployment here: a shared host is configured
        // by copying this file, and a blank queue line taught the last reader
        // the wrong thing.
        $env = (string) file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('AI_VISITOR_REPORT_QUEUE=ai', $env);
        $this->assertStringContainsString('DB_QUEUE_RETRY_AFTER=300', $env);

        // And every worker command in the docs takes that queue.
        foreach (['docs/production-runbook.md', 'docs/README.md'] as $doc) {
            $text = (string) file_get_contents(base_path($doc));

            foreach (explode("\n", $text) as $line) {
                if (! str_contains($line, 'queue:work')) {
                    continue;
                }

                $this->assertStringContainsString(
                    '--queue=ai,default',
                    $line,
                    "A queue:work command in {$doc} does not take the ai queue: {$line}",
                );
            }
        }
    }
}

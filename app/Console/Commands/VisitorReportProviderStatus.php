<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Visitors\Reporting\VisitorReportService;
use Illuminate\Console\Command;
use Throwable;

/**
 * What the visitor report pipeline is configured to call, and nothing else.
 *
 * WRITTEN TO BE SAFE TO RUN ON PRODUCTION AND SAFE TO PASTE INTO A CHAT. It
 * prints the provider, the model, the queue and whether each credential is
 * present - a boolean, never a value, never a prefix, never a length. An
 * operator diagnosing "why is nothing drafting" needs to know that a token is
 * missing, not what it is, and a runbook step that printed a secret would make
 * every screenshot of a working system a leak.
 *
 * IT MAKES NO REQUEST. It touches no network, spends no allowance and writes
 * nothing. It answers one question - what would this deployment call? - which
 * is the question an operator actually has after an .env edit, and the one a
 * live call answers slowly and expensively.
 */
class VisitorReportProviderStatus extends Command
{
    protected $signature = 'visitor-reports:status';

    protected $description = 'Show the configured visitor report provider, model, queue and whether credentials are present. Makes no API call and prints no secret.';

    public function handle(): int
    {
        $provider = $this->driver('ai.visitor_reports.provider');

        $rows = [
            ['Provider (AI_VISITOR_REPORT_PROVIDER)', $provider],
            ['Queue (AI_VISITOR_REPORT_QUEUE)', (string) config('ai.visitor_reports.queue', 'default')],
            ['Attempts (AI_VISITOR_REPORT_TRIES)', (string) config('ai.visitor_reports.tries', 3)],
            ['Report disk', (string) config('ai.visitor_reports.disk', 'local')],
        ];

        if ($provider === 'cloudflare') {
            $rows[] = ['Model (CLOUDFLARE_AI_MODEL)', (string) config('ai.cloudflare.model')];
            $rows[] = ['Base URL', (string) config('ai.cloudflare.base_url')];
            $rows[] = ['HTTP timeout (seconds)', (string) config('ai.cloudflare.timeout')];
            $rows[] = ['Strict JSON schema', config('ai.cloudflare.strict_schema') ? 'true' : 'false'];
            // PRESENCE ONLY. Never the value, never part of it.
            $rows[] = ['CLOUDFLARE_AI_ACCOUNT_ID present', $this->present('ai.cloudflare.account_id')];
            $rows[] = ['CLOUDFLARE_AI_API_TOKEN present', $this->present('ai.cloudflare.api_token')];
        }

        // The customer-facing integration is a SEPARATE setting and is shown
        // so that an operator can see at a glance that changing one did not
        // move the other (ADR-023).
        $rows[] = ['Customer pipeline provider (AI_PROVIDER)', $this->driver('ai.provider')];

        $this->table(['Setting', 'Value'], $rows);

        $this->line('');
        $this->line('Resolved transport: '.$this->resolvedTransport());
        $this->line('');
        $this->line('No API call was made. Credentials are reported as present/absent only.');

        return self::SUCCESS;
    }

    /**
     * What the container actually binds for visitor reports.
     *
     * This is the line that catches a retired or unknown driver: the
     * configuration above can say anything, and what matters is what
     * VisitorReportService would be handed.
     */
    private function resolvedTransport(): string
    {
        try {
            return app()->make(VisitorReportService::class)->transportName();
        } catch (Throwable $e) {
            return 'could not be resolved - '.$e->getMessage();
        }
    }

    /**
     * A driver name, with an empty setting shown as what it means.
     *
     * An empty AI_PROVIDER= line and an absent one both resolve to the null
     * driver that refuses; printing a blank cell would read as a bug.
     */
    private function driver(string $key): string
    {
        $value = trim((string) config($key, ''));

        return $value === '' ? 'null (refuses to generate)' : $value;
    }

    private function present(string $key): string
    {
        return trim((string) config($key, '')) !== '' ? 'true' : 'false';
    }
}

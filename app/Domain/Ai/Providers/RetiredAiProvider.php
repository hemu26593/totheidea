<?php

declare(strict_types=1);

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\Contracts\AiProvider;
use App\Exceptions\AiProviderNotConfiguredException;

/**
 * A transport this application used to use and no longer accepts here.
 *
 * Bound when a deployment's environment still names a provider that has been
 * retired for its purpose - after ADR-025, `AI_VISITOR_REPORT_PROVIDER=openai`
 * is the one case. It refuses at generate(), not at resolution.
 *
 * WHY IT REFUSES LATE RATHER THAN EARLY. Throwing while the container builds
 * VisitorReportService would take the whole module down with it: the drafting
 * job's failed() hook resolves that same service to record WHY a draft could
 * not be written, so a binding that throws would leave every affected version
 * stuck at `pending` with nothing in the UI to explain it - the precise
 * failure mode this class exists to avoid. Refusing at the call means the
 * attempt is recorded, settled, and shown to an operator with the line to
 * change, beside a Retry button that works the moment they change it.
 *
 * It is NOT a redirect to the replacement. Silently answering from Cloudflare
 * while the environment says OpenAI would hand an operator reports from a
 * model they did not choose, which is the other half of the same mistake.
 *
 * name() reports the retired driver, so that if anything ever does record a
 * row against this provider, the row says what was actually configured.
 */
class RetiredAiProvider implements AiProvider
{
    public function __construct(private readonly string $driver) {}

    public function generate(AiRequest $request): AiResponse
    {
        throw AiProviderNotConfiguredException::retiredVisitorReportProvider();
    }

    public function name(): string
    {
        return $this->driver;
    }
}

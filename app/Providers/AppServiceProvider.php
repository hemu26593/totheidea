<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Providers\AnthropicMessagesProvider;
use App\Domain\Ai\Providers\CloudflareWorkersAiProvider;
use App\Domain\Ai\Providers\OpenAiResponsesProvider;
use App\Domain\Ai\Providers\RetiredAiProvider;
use App\Domain\Ai\Providers\UnconfiguredAiProvider;
use App\Domain\Notifications\Contracts\ChannelDispatcher;
use App\Domain\Notifications\MailChannelDispatcher;
use App\Domain\Notifications\UnconfiguredChannelDispatcher;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Events\VisitorAssessmentRecorded;
use App\Exceptions\AiProviderNotConfiguredException;
use App\Listeners\QueueVisitorReportDraft;
use App\Listeners\RecordAuthenticationAudit;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerNotificationChannel();
        $this->registerAiProvider();
    }

    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);

        Event::subscribe(RecordAuthenticationAudit::class);

        // A recorded assessment gets a draft report (ADR-023). Registered
        // explicitly rather than discovered, because this application does not
        // enable event discovery and a listener nobody can find in the source
        // is a listener nobody maintains.
        Event::listen(VisitorAssessmentRecorded::class, QueueVisitorReportDraft::class);

        $this->configureTrustedProxies();

        $this->registerSuperAdminGate();
        $this->configurePasswordRules();
        $this->registerVisitorRateLimiters();
    }

    /**
     * Volume limits for the public health check (ADR-020).
     *
     * Named limiters rather than numbers in routes/web.php, because the right
     * number depends on where the QR code is standing: a limit that is
     * sensible on a visiting card is wrong in an exhibition hall, where every
     * visitor shares the venue's single public IP.
     *
     * These bound VOLUME and nothing else. Unlike the access-grant limiter,
     * there is no guessing to slow down here - the address is public and names
     * nothing - so a 429 on this path means "too many people at once", never
     * "somebody is probing".
     */
    private function registerVisitorRateLimiters(): void
    {
        RateLimiter::for('visitor-form-open', fn (Request $request): Limit => Limit::perMinute(
            (int) config('visitors.public_form.open_per_minute', 120)
        )->by($request->ip() ?? 'unknown'));

        RateLimiter::for('visitor-form-submit', fn (Request $request): Limit => Limit::perMinute(
            (int) config('visitors.public_form.submit_per_minute', 40)
        )->by($request->ip() ?? 'unknown'));
    }

    /**
     * Super Admin holds every permission (ADR-008).
     *
     * Granted by computation rather than stored grants, so a permission added
     * later is covered without a reseed.
     *
     * The guarded-ability check is the important part: returning true for
     * everything would also bypass UserPolicy's self-lockout safeguards, which
     * exist precisely to constrain Super Admins. Those abilities fall through
     * to the policy instead (ADR-012).
     */
    /**
     * The delivery seam for notifications.
     *
     * EMAIL ONLY. MailChannelDispatcher hands the message to Laravel's Mail
     * layer, so every SMTP detail is ordinary Laravel configuration read from
     * the environment and nothing about a provider is known here. WhatsApp, SMS
     * and push remain out of scope, and a dispatch for any channel other than
     * email is a recorded failure rather than a quiet success.
     *
     * UnconfiguredChannelDispatcher is kept, not deleted. It is what
     * `NOTIFICATIONS_CHANNEL=none` binds, and it is the honest way to run with
     * notifications switched off: every dispatch is recorded as failed with the
     * reason, instead of a no-op reporting sends that never happened into the
     * one table that answers "did we actually contact this business?".
     */
    private function registerNotificationChannel(): void
    {
        // Resolved lazily rather than decided here: the container is built
        // before configuration is necessarily final, and a closure keeps the
        // choice readable from config at the moment a dispatcher is needed.
        $this->app->bind(ChannelDispatcher::class, static function ($app): ChannelDispatcher {
            return config('notifications.channel', 'mail') === 'none'
                ? $app->make(UnconfiguredChannelDispatcher::class)
                : $app->make(MailChannelDispatcher::class);
        });
    }

    /**
     * The transport seam for AI.
     *
     * DEFAULTS TO REFUSING. With no AI_PROVIDER configured the application
     * binds a provider that throws, so an unconfigured environment fails
     * clearly at the point of use rather than producing text from nowhere.
     *
     * There is deliberately no 'fake' or 'echo' driver. Production code does
     * not fabricate AI responses; a test that needs one binds its own double,
     * where it cannot be reached by a stray environment variable.
     *
     * Swapping the driver is the whole change needed to start generating.
     */
    private function registerAiProvider(): void
    {
        $this->app->bind(
            AiProvider::class,
            fn (): AiProvider => $this->makeAiProvider((string) config('ai.provider', 'null')),
        );

        // THE VISITOR MODULE CHOOSES ITS OWN TRANSPORT (ADR-023).
        //
        // A contextual binding rather than a second interface, because there
        // is only one kind of thing here - a provider - and inventing a marker
        // interface to tell two identical contracts apart would be ceremony.
        // What differs is which setting decides, and that is exactly what a
        // contextual binding expresses.
        //
        // The point is independence: configuring Cloudflare for visitor
        // reports must not silently move every customer form draft onto it,
        // and configuring Anthropic for customers must not stop visitor
        // reports working. Both resolve through makeAiProvider(), so neither
        // can reach a driver the other cannot, and 'null' refuses loudly in
        // both.
        $this->app->when(VisitorReportService::class)
            ->needs(AiProvider::class)
            ->give(fn (): AiProvider => $this->makeVisitorReportProvider());
    }

    /**
     * The visitor report transport (ADR-025).
     *
     * OPENAI IS REFUSED HERE, LOUDLY AND BY NAME. Visitor reports moved to
     * Cloudflare Workers AI because the OpenAI quota they ran on is exhausted,
     * so a deployment whose .env still carries the old
     * `AI_VISITOR_REPORT_PROVIDER=openai` must not quietly keep calling a
     * provider that cannot answer - and must not be silently rewritten onto
     * Cloudflare either, because an operator who believes they are still on
     * OpenAI would be reading reports from a model they did not choose.
     *
     * So it binds a provider that REFUSES, and the refusal names the exact
     * line to change. The draft settles as failed with that message on the
     * row, which is where an operator actually looks. The refusal is at the
     * call rather than here, because throwing while the container builds
     * VisitorReportService would also break the drafting job's failed() hook -
     * which resolves that same service to record why a draft failed. See
     * RetiredAiProvider.
     *
     * The application still boots, serves the public form, records assessments
     * and keeps every existing report downloadable while whoever runs it fixes
     * one line.
     *
     * The customer pipeline is untouched - `AI_PROVIDER=openai` still resolves
     * OpenAiResponsesProvider through makeAiProvider() below.
     */
    private function makeVisitorReportProvider(): AiProvider
    {
        $driver = (string) config('ai.visitor_reports.provider', 'null');

        if ($driver === 'openai') {
            return new RetiredAiProvider($driver);
        }

        return $this->makeAiProvider($driver);
    }

    /**
     * One driver table, used by every binding above.
     *
     * There is deliberately no 'fake' or 'echo' driver. Production code does
     * not fabricate AI responses; a test that needs one binds its own double,
     * where it cannot be reached by a stray environment variable.
     */
    private function makeAiProvider(string $driver): AiProvider
    {
        return match ($driver) {
            'null', '' => new UnconfiguredAiProvider,
            'anthropic' => $this->app->make(AnthropicMessagesProvider::class),
            'cloudflare' => $this->app->make(CloudflareWorkersAiProvider::class),
            'openai' => $this->app->make(OpenAiResponsesProvider::class),
            default => throw AiProviderNotConfiguredException::unknownProvider($driver),
        };
    }

    private function registerSuperAdminGate(): void
    {
        Gate::before(function (User $user, string $ability): ?bool {
            if (! $user->isSuperAdmin()) {
                return null;
            }

            $guarded = (array) config('authorization.guarded_abilities', []);

            return in_array($ability, $guarded, true) ? null : true;
        });
    }

    /**
     * Whose forwarded headers to believe.
     *
     * Configured here rather than in bootstrap/app.php because the config
     * repository is not bound when the middleware closure runs there, and
     * reading env() at that point would return the default the moment
     * `config:cache` had been used - which is exactly the production case this
     * setting exists for.
     *
     * TWO THINGS IN THIS SYSTEM DEPEND ON THE CALLER'S REAL ADDRESS.
     * AccessGrantRedeemer bounds token guessing per caller IP, so behind an
     * unread proxy every external request would share one address and a single
     * abuser could exhaust the budget for every participating business at once.
     * And a grant records last_used_ip, which answers nothing if it holds the
     * load balancer.
     *
     * Trusting nothing is the default and the safe direction: a forwarded
     * header is trivially forged, so it may be honoured only where a proxy is
     * known to sit in front and to overwrite it.
     */
    private function configureTrustedProxies(): void
    {
        $configured = trim((string) config('app.trusted_proxies', ''));

        if ($configured === '') {
            return;
        }

        TrustProxies::at($configured === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $configured)))));

        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
    }

    private function configurePasswordRules(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12)->letters()->numbers();

            // uncompromised() calls the Have I Been Pwned API. It is valuable in
            // production but must not be enabled where outbound HTTPS is
            // restricted: a failed lookup would block password resets entirely.
            return $this->app->isProduction()
                ? $rule->uncompromised()
                : $rule;
        });
    }
}

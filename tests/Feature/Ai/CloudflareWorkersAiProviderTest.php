<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domain\Ai\AiRequest;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Providers\CloudflareWorkersAiProvider;
use App\Domain\Ai\Providers\OpenAiResponsesProvider;
use App\Domain\Ai\Providers\RetiredAiProvider;
use App\Domain\Visitors\Reporting\VisitorReportPrompt;
use App\Domain\Visitors\Reporting\VisitorReportService;
use App\Exceptions\AiGenerationFailedException;
use App\Exceptions\AiProviderNotConfiguredException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Cloudflare Workers AI transport (ADR-025), against the shapes this
 * model's OWN published schema defines.
 *
 * Several of these exist because the generic JSON Mode page and this model's
 * `sync-input.json` / `sync-output.json` disagree, and the generic page is the
 * one a reasonable person would copy:
 *
 *   - `response_format.json_schema` is NESTED here, with a required `name`.
 *     The feature page's example is flat.
 *   - the answer is at `result.choices[0].message.content`. The REST quick
 *     start shows `result.response`, which this model does not return.
 *   - usage uses the Chat Completions token names.
 *   - HTTP 429 is BOTH "daily allowance gone" (3036) and "briefly out of
 *     capacity" (3040), and only the internal code separates them.
 *
 * No test here reaches the network: the HTTP client is faked, and
 * preventStrayRequests() makes a test that forgot to fake it fail rather than
 * call out.
 */
class CloudflareWorkersAiProviderTest extends TestCase
{
    private const ENDPOINT = 'https://api.cloudflare.com/client/v4/accounts/acct-test/ai/run/@cf/google/gemma-4-26b-a4b-it';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'ai.cloudflare.account_id' => 'acct-test',
            'ai.cloudflare.api_token' => 'cf-test-not-a-real-token',
            'ai.cloudflare.base_url' => 'https://api.cloudflare.com/client/v4',
            'ai.cloudflare.model' => '@cf/google/gemma-4-26b-a4b-it',
            'ai.cloudflare.strict_schema' => true,
            'ai.cloudflare.timeout' => 120,
        ]);
    }

    private function provider(): CloudflareWorkersAiProvider
    {
        return app(CloudflareWorkersAiProvider::class);
    }

    private function request(): AiRequest
    {
        return new AiRequest(
            instructions: 'Write the report.',
            context: 'FIGURES',
            outputSchema: ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']]],
            schemaName: 'visitor_health_check_report',
        );
    }

    /**
     * A well-formed answer, in this model's documented output shape.
     */
    private function completion(string $text): array
    {
        return [
            'result' => [
                'id' => 'chatcmpl-abc',
                'object' => 'chat.completion',
                'created' => 1766400000,
                'model' => '@cf/google/gemma-4-26b-a4b-it',
                'choices' => [
                    ['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text]],
                ],
                'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 800, 'total_tokens' => 2000],
            ],
            'success' => true,
            'errors' => [],
            'messages' => [],
        ];
    }

    /**
     * Cloudflare's documented error envelope.
     */
    private function failure(int $code, string $message): array
    {
        return [
            'result' => null,
            'success' => false,
            'errors' => [['code' => $code, 'message' => $message]],
            'messages' => [],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Endpoint, auth and payload
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function it_posts_to_the_account_and_model_path_with_a_bearer_token(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{"summary":"ok"}'))]);

        $this->provider()->generate($this->request());

        Http::assertSent(function (Request $r): bool {
            return $r->method() === 'POST'
                && $r->url() === self::ENDPOINT
                && $r->hasHeader('Authorization', 'Bearer cf-test-not-a-real-token');
        });
    }

    #[Test]
    public function the_model_id_keeps_its_slashes_in_the_path(): void
    {
        // rawurlencode() on the model would make this %40cf%2Fgoogle%2F... and
        // Cloudflare would answer 404. The model id is a path segment GROUP.
        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        $this->provider()->generate($this->request());

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/ai/run/@cf/google/gemma-4-26b-a4b-it')
            && ! str_contains($r->url(), '%2F'));
    }

    #[Test]
    public function it_sends_instructions_and_context_as_separate_turns(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        $this->provider()->generate($this->request());

        Http::assertSent(function (Request $r): bool {
            $messages = $r->data()['messages'] ?? [];

            return count($messages) === 2
                && $messages[0]['role'] === 'system'
                && $messages[0]['content'] === 'Write the report.'
                && $messages[1]['role'] === 'user'
                && $messages[1]['content'] === 'FIGURES';
        });
    }

    #[Test]
    public function structured_output_uses_the_nested_json_schema_form_this_model_documents(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        $this->provider()->generate($this->request());

        Http::assertSent(function (Request $r): bool {
            $format = $r->data()['response_format'] ?? [];

            // NESTED, not flat. The feature page's example would fail this.
            return ($format['type'] ?? null) === 'json_schema'
                && isset($format['json_schema'])
                && ($format['json_schema']['name'] ?? null) === 'visitor_health_check_report'
                && isset($format['json_schema']['schema']['type'])
                && ($format['json_schema']['schema']['additionalProperties'] ?? null) === false;
        });
    }

    #[Test]
    public function turning_strict_schema_off_falls_back_to_json_object(): void
    {
        config(['ai.cloudflare.strict_schema' => false, 'ai.cloudflare.fallback_response_format' => 'json_object']);

        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        $this->provider()->generate($this->request());

        Http::assertSent(function (Request $r): bool {
            $format = $r->data()['response_format'] ?? [];

            return ($format['type'] ?? null) === 'json_object' && ! isset($format['json_schema']);
        });
    }

    #[Test]
    public function a_request_with_no_schema_sends_no_response_format(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('plain text'))]);

        $this->provider()->generate(new AiRequest(instructions: 'Hi', context: 'There'));

        Http::assertSent(fn (Request $r): bool => ! isset($r->data()['response_format']));
    }

    /*
    |--------------------------------------------------------------------------
    | Reading the answer
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function it_reads_the_text_from_the_chat_completion_shape(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{"summary":"the answer"}'))]);

        $response = $this->provider()->generate($this->request());

        $this->assertSame('{"summary":"the answer"}', $response->text);
    }

    #[Test]
    public function it_still_reads_the_legacy_response_shape(): void
    {
        // Some catalogue models answer with result.response as a bare string,
        // and CLOUDFLARE_AI_MODEL is configurable.
        Http::fake([self::ENDPOINT => Http::response([
            'result' => ['response' => '{"summary":"legacy"}'],
            'success' => true,
            'errors' => [],
            'messages' => [],
        ])]);

        $this->assertSame('{"summary":"legacy"}', $this->provider()->generate($this->request())->text);
    }

    #[Test]
    public function it_records_the_model_the_provider_reports(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        $this->assertSame(
            '@cf/google/gemma-4-26b-a4b-it',
            $this->provider()->generate($this->request())->modelIdentifier,
        );
    }

    #[Test]
    public function it_captures_real_token_usage_not_neurons(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion('{}'))]);

        // 2000 is what the response reported. Nothing derives a Neuron count:
        // Cloudflare does not return one, and inventing one would put a
        // fabricated figure on a row that is read as fact.
        $this->assertSame(2000, $this->provider()->generate($this->request())->tokensUsed);
    }

    #[Test]
    public function an_empty_answer_is_a_failure_not_an_empty_report(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->completion(''))]);

        $this->expectException(AiGenerationFailedException::class);

        $this->provider()->generate($this->request());
    }

    #[Test]
    public function a_refusal_is_reported_as_a_refusal_and_is_not_retried(): void
    {
        Http::fake([self::ENDPOINT => Http::response([
            'result' => [
                'choices' => [['message' => ['role' => 'assistant', 'content' => null, 'refusal' => 'I cannot help with that.']]],
            ],
            'success' => true,
            'errors' => [],
            'messages' => [],
        ])]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('A refusal should not be reported as a usable answer.');
        } catch (AiGenerationFailedException $e) {
            $this->assertStringContainsString('declined', $e->getMessage());
            $this->assertFalse($e->isRetryable());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_missing_account_id_is_named_on_its_own(): void
    {
        config(['ai.cloudflare.account_id' => '']);

        $this->expectException(AiProviderNotConfiguredException::class);
        $this->expectExceptionMessageMatches('/CLOUDFLARE_AI_ACCOUNT_ID/');

        $this->provider()->generate($this->request());
    }

    #[Test]
    public function a_missing_api_token_is_named_on_its_own(): void
    {
        config(['ai.cloudflare.api_token' => '']);

        $this->expectException(AiProviderNotConfiguredException::class);
        $this->expectExceptionMessageMatches('/CLOUDFLARE_AI_API_TOKEN/');

        $this->provider()->generate($this->request());
    }

    #[Test]
    public function missing_credentials_make_no_request_at_all(): void
    {
        config(['ai.cloudflare.api_token' => '']);

        // Http::fake() is deliberately NOT called. preventStrayRequests() from
        // setUp() turns any outbound call into a failure, so this asserts that
        // an unconfigured provider does not reach the network.
        try {
            $this->provider()->generate($this->request());
        } catch (AiProviderNotConfiguredException) {
            // expected
        }

        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Error classification — the heart of the retry policy
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function an_exhausted_daily_allowance_is_permanent(): void
    {
        // 3036 and 3040 are BOTH HTTP 429. Retrying this one until 00:00 UTC
        // would be pointless, and would keep calling an endpoint that said no.
        Http::fake([self::ENDPOINT => Http::response(
            $this->failure(3036, 'You have used up your daily free allocation of 10,000 neurons.'), 429
        )]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('daily free Workers AI allocation', $e->getMessage());
        }
    }

    #[Test]
    public function a_temporary_capacity_limit_is_retried(): void
    {
        Http::fake([self::ENDPOINT => Http::response(
            $this->failure(3040, 'Capacity temporarily exceeded, please try again.'), 429
        )]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    #[Test]
    public function a_model_that_requires_a_paid_plan_is_permanent(): void
    {
        Http::fake([self::ENDPOINT => Http::response(
            $this->failure(5035, 'This model requires a Workers Paid plan.'), 403
        )]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('Workers Paid plan', $e->getMessage());
        }
    }

    #[Test]
    public function an_unknown_model_is_permanent(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->failure(5007, 'No such model'), 400)]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertFalse($e->isRetryable());
        }
    }

    #[Test]
    public function a_rejected_token_is_permanent_even_without_a_workers_ai_code(): void
    {
        // A bad token is refused by the API gateway before Workers AI sees it,
        // so there is no code in the table to match.
        Http::fake([self::ENDPOINT => Http::response(['success' => false, 'errors' => []], 401)]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('Workers AI Read and Edit', $e->getMessage());
        }
    }

    #[Test]
    public function an_unrecognised_server_error_is_retried(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['success' => false, 'errors' => []], 503)]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    #[Test]
    public function a_two_hundred_carrying_success_false_is_still_a_failure(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->failure(3040, 'Capacity temporarily exceeded.'), 200)]);

        $this->expectException(AiGenerationFailedException::class);

        $this->provider()->generate($this->request());
    }

    #[Test]
    public function a_connection_failure_is_retried(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Nothing sensitive leaks
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function no_failure_message_carries_the_token_the_account_id_or_the_url(): void
    {
        $cases = [
            [401, ['success' => false, 'errors' => []]],
            [403, $this->failure(5035, 'This model requires a Workers Paid plan.')],
            [429, $this->failure(3036, 'You have used up your daily free allocation of 10,000 neurons.')],
            [500, $this->failure(9999, 'internal')],
        ];

        foreach ($cases as [$status, $body]) {
            Http::fake([self::ENDPOINT => Http::response($body, $status)]);

            try {
                $this->provider()->generate($this->request());
                $this->fail('Expected a failure for status '.$status);
            } catch (AiGenerationFailedException $e) {
                $message = $e->getMessage();

                $this->assertStringNotContainsString('cf-test-not-a-real-token', $message);
                $this->assertStringNotContainsString('acct-test', $message);
                $this->assertStringNotContainsString('api.cloudflare.com', $message);
                $this->assertStringNotContainsString('Bearer', $message);
            }
        }
    }

    #[Test]
    public function a_vendor_message_is_clipped_rather_than_stored_whole(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->failure(9999, str_repeat('x', 5000)), 500)]);

        try {
            $this->provider()->generate($this->request());
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertLessThan(400, mb_strlen($e->getMessage()));
        }
    }

    #[Test]
    public function the_visitor_context_never_appears_in_a_failure_message(): void
    {
        Http::fake([self::ENDPOINT => Http::response($this->failure(5007, 'No such model'), 400)]);

        try {
            $this->provider()->generate(new AiRequest(
                instructions: 'Write the report.',
                context: 'SECRET-VISITOR-CONTEXT-MARKER',
                outputSchema: ['type' => 'object', 'properties' => []],
            ));
            $this->fail('Expected a failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertStringNotContainsString('SECRET-VISITOR-CONTEXT-MARKER', $e->getMessage());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Binding and configuration
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function visitor_reports_resolve_cloudflare_by_default(): void
    {
        $this->assertSame('cloudflare', app(VisitorReportService::class)->transportName());
    }

    #[Test]
    public function the_visitor_workflow_needs_no_openai_key(): void
    {
        config(['ai.openai.api_key' => null, 'ai.visitor_reports.provider' => 'cloudflare']);

        Http::fake([self::ENDPOINT => Http::response($this->completion('{"summary":"ok"}'))]);

        $this->assertSame('cloudflare', app(VisitorReportService::class)->transportName());

        // And the transport itself works with no OpenAI configuration at all.
        $this->assertSame('{"summary":"ok"}', $this->provider()->generate($this->request())->text);
    }

    #[Test]
    public function the_obsolete_openai_setting_refuses_and_names_the_replacement(): void
    {
        config(['ai.visitor_reports.provider' => 'openai']);

        $service = app(VisitorReportService::class);

        // It BINDS - the application must still boot and serve the public
        // form - and it reports the retired driver honestly.
        $this->assertSame('openai', $service->transportName());

        try {
            app(RetiredAiProvider::class, ['driver' => 'openai'])->generate($this->request());
            $this->fail('The retired provider must refuse.');
        } catch (AiProviderNotConfiguredException $e) {
            $this->assertStringContainsString('AI_VISITOR_REPORT_PROVIDER=cloudflare', $e->getMessage());
            $this->assertStringContainsString('ADR-025', $e->getMessage());
        }
    }

    #[Test]
    public function the_obsolete_setting_never_silently_calls_cloudflare(): void
    {
        config(['ai.visitor_reports.provider' => 'openai']);

        // No fake. preventStrayRequests() would fail the test on any call.
        $this->assertSame('openai', app(VisitorReportService::class)->transportName());

        Http::assertNothingSent();
    }

    #[Test]
    public function the_customer_pipeline_is_untouched_by_the_visitor_cutover(): void
    {
        config(['ai.provider' => 'openai', 'ai.visitor_reports.provider' => 'cloudflare']);

        $this->assertInstanceOf(OpenAiResponsesProvider::class, app(AiProvider::class));
        $this->assertSame('cloudflare', app(VisitorReportService::class)->transportName());
    }

    #[Test]
    public function every_setting_is_read_through_config_so_config_cache_works(): void
    {
        // env() is only safe at config-load time: once `config:cache` has run,
        // the .env file is not read and env() returns null in production. A
        // provider that called env() directly would work in development and
        // quietly lose its credentials on a cached deployment.
        $source = file_get_contents(app_path('Domain/Ai/Providers/CloudflareWorkersAiProvider.php'));

        $this->assertStringNotContainsString('env(', (string) $source);
        $this->assertStringContainsString("config('ai.cloudflare.api_token'", (string) $source);
    }

    #[Test]
    public function the_schema_projection_forces_what_strict_output_requires(): void
    {
        $projected = $this->provider()->jsonSchema([
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'nullable' => true, 'minLength' => 10],
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]],
            ],
        ]);

        $this->assertFalse($projected['additionalProperties']);
        $this->assertSame(['summary', 'items'], $projected['required']);

        // Dropped: not in the subset, which spells it type: ["x","null"].
        $this->assertArrayNotHasKey('nullable', $projected['properties']['summary']);

        // Kept: these are what make the provider hold the answer to exactly
        // seven departments rather than leaving every count to the validator.
        $this->assertSame(10, $projected['properties']['summary']['minLength']);

        // Recursive, into array items too.
        $this->assertFalse($projected['properties']['items']['items']['additionalProperties']);
    }

    #[Test]
    public function the_real_visitor_report_schema_survives_projection(): void
    {
        $schema = app(VisitorReportPrompt::class)->schema();

        $projected = $this->provider()->jsonSchema($schema);

        $this->assertSame('object', $projected['type']);
        $this->assertFalse($projected['additionalProperties']);
        $this->assertNotEmpty($projected['required']);

        // AI rule 2 made structural: no figure can come back because there is
        // nowhere for one to go. The projection must not introduce one.
        $this->assertStringNotContainsString('"integer"', json_encode($projected));
        $this->assertStringNotContainsString('"number"', json_encode($projected));
    }
}

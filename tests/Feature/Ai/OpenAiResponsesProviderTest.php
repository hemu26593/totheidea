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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The OpenAI Responses transport, against the shapes the published OpenAPI
 * specification actually defines.
 *
 * Two of these exist because the specification contradicts a common assumption:
 * `output_text` is marked SDK-only and is absent from a raw HTTP response, so
 * the text has to be walked out of `output[]`; and `store` defaults to TRUE, so
 * a request that does not say otherwise asks OpenAI to retain the response.
 *
 * No test here reaches the network: the HTTP client is faked, and a test that
 * forgot to fake it would fail rather than call out.
 */
class OpenAiResponsesProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'ai.openai.api_key' => 'sk-test-not-a-real-key',
            'ai.openai.base_url' => 'https://api.openai.com/v1',
            'ai.openai.model' => 'gpt-test',
            'ai.openai.store' => false,
            'ai.openai.strict_schema' => true,
        ]);
    }

    /**
     * A well-formed response as the raw HTTP API returns one.
     */
    private function completed(string $text): array
    {
        return [
            'id' => 'resp_abc123',
            'status' => 'completed',
            'model' => 'gpt-test-2026-01-01',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [
                        ['type' => 'output_text', 'text' => $text],
                    ],
                ],
            ],
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 800, 'total_tokens' => 2000],
        ];
    }

    #[Test]
    public function it_posts_to_the_responses_endpoint_with_a_bearer_key(): void
    {
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->completed('{"ok":true}'))]);

        $response = app(OpenAiResponsesProvider::class)->generate(new AiRequest(
            instructions: 'Interpret the figures.',
            context: 'Q1 rated 3 of 5',
        ));

        $this->assertSame('{"ok":true}', $response->text);
        $this->assertSame('gpt-test-2026-01-01', $response->modelIdentifier);
        $this->assertSame(2000, $response->tokensUsed);

        Http::assertSent(function (Request $request): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://api.openai.com/v1/responses', $request->url());
            $this->assertSame('Bearer sk-test-not-a-real-key', $request->header('Authorization')[0]);

            $body = $request->data();
            $this->assertSame('gpt-test', $body['model']);
            $this->assertSame('Interpret the figures.', $body['instructions']);
            $this->assertStringContainsString('Q1 rated 3 of 5', $body['input']);

            return true;
        });
    }

    #[Test]
    public function it_does_not_ask_openai_to_retain_the_response(): void
    {
        // `store` defaults to true in the specification, which would retain the
        // response for at least thirty days. This application says no.
        Http::fake(['api.openai.com/*' => Http::response($this->completed('{}'))]);

        app(OpenAiResponsesProvider::class)->generate(new AiRequest(
            instructions: 'x',
            context: 'y',
        ));

        Http::assertSent(fn (Request $request): bool => $request->data()['store'] === false);
    }

    #[Test]
    public function a_structured_request_puts_the_schema_directly_under_text_format(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->completed('{"a":1}'))]);

        app(OpenAiResponsesProvider::class)->generate(new AiRequest(
            instructions: 'x',
            context: 'y',
            outputSchema: [
                'type' => 'object',
                'required' => ['a'],
                'properties' => ['a' => ['type' => 'string', 'minLength' => 2]],
            ],
            schemaName: 'my_schema',
        ));

        Http::assertSent(function (Request $request): bool {
            $format = $request->data()['text']['format'];

            // Responses API nesting: name, schema and strict sit directly under
            // text.format. Chat Completions nests them one level deeper, and
            // using that shape here is silently ignored.
            $this->assertSame('json_schema', $format['type']);
            $this->assertSame('my_schema', $format['name']);
            $this->assertTrue($format['strict']);
            $this->assertArrayNotHasKey('json_schema', $format);

            // Strict mode: every object closed, every property required.
            $schema = $format['schema'];
            $this->assertFalse($schema['additionalProperties']);
            $this->assertSame(['a'], $schema['required']);

            // The length and count keywords ARE in the documented subset, so
            // they are sent rather than dropped: the provider then holds the
            // count itself instead of leaving it to the validator and a failed
            // draft. `nullable` is not in the subset and is dropped.
            $this->assertSame(2, $schema['properties']['a']['minLength']);

            return true;
        });
    }

    #[Test]
    public function the_projection_keeps_the_counts_that_make_the_report_whole(): void
    {
        // Seven departments and five stages are the shape of the report. If the
        // projection strips minItems/maxItems the provider is free to return
        // six, and the only thing that notices is a failed draft.
        $projected = app(OpenAiResponsesProvider::class)->strictSchema(
            app(VisitorReportPrompt::class)->schema()
        );

        $this->assertSame(7, $projected['properties']['departments']['minItems']);
        $this->assertSame(7, $projected['properties']['departments']['maxItems']);
        $this->assertSame(5, $projected['properties']['stages']['minItems']);
        $this->assertSame(5, $projected['properties']['stages']['maxItems']);

        // And every object in it is closed with every property required.
        $closed = function (array $node) use (&$closed): void {
            if (($node['type'] ?? null) === 'object') {
                $this->assertFalse($node['additionalProperties']);
                $this->assertSame(array_keys($node['properties']), $node['required']);

                foreach ($node['properties'] as $child) {
                    $closed($child);
                }
            }

            if (($node['type'] ?? null) === 'array' && is_array($node['items'] ?? null)) {
                $closed($node['items']);
            }
        };

        $closed($projected);

        // Nothing the subset refuses.
        $flat = json_encode($projected, JSON_THROW_ON_ERROR);

        foreach (['allOf', '"not"', 'dependentRequired', 'dependentSchemas', '"if"', 'nullable'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $flat);
        }
    }

    #[Test]
    public function the_text_is_read_out_of_the_output_array_not_output_text(): void
    {
        // `output_text` is an SDK convenience and is absent from raw HTTP.
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'model' => 'gpt-test',
            'output' => [
                ['type' => 'reasoning', 'summary' => []],
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [
                        ['type' => 'output_text', 'text' => 'first half '],
                        ['type' => 'output_text', 'text' => 'second half'],
                    ],
                ],
            ],
        ])]);

        $response = app(OpenAiResponsesProvider::class)->generate(new AiRequest(
            instructions: 'x',
            context: 'y',
        ));

        $this->assertSame('first half second half', $response->text);
    }

    #[Test]
    public function a_refusal_is_reported_as_a_failure_not_as_text(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'model' => 'gpt-test',
            'output' => [
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'refusal', 'refusal' => 'I cannot help with that.']],
                ],
            ],
        ])]);

        $this->expectException(AiGenerationFailedException::class);

        app(OpenAiResponsesProvider::class)->generate(new AiRequest(instructions: 'x', context: 'y'));
    }

    #[Test]
    public function an_incomplete_response_is_a_failure(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'incomplete',
            'incomplete_details' => ['reason' => 'max_output_tokens'],
            'model' => 'gpt-test',
            'output' => [],
        ])]);

        $this->expectException(AiGenerationFailedException::class);

        app(OpenAiResponsesProvider::class)->generate(new AiRequest(instructions: 'x', context: 'y'));
    }

    #[Test]
    public function an_http_error_does_not_carry_the_key_into_the_message(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'Incorrect API key provided: sk-test-not-a-real-key',
                'param' => null,
                'code' => 'invalid_api_key',
            ],
        ], 401)]);

        try {
            app(OpenAiResponsesProvider::class)->generate(new AiRequest(instructions: 'x', context: 'y'));
            $this->fail('A 401 should have been reported as a generation failure.');
        } catch (AiGenerationFailedException $e) {
            $this->assertStringNotContainsString('sk-test-not-a-real-key', $e->getMessage());
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringContainsString('invalid_api_key', $e->getMessage());
        }
    }

    #[Test]
    public function a_missing_key_refuses_before_any_request_is_made(): void
    {
        config(['ai.openai.api_key' => '']);
        Http::fake();

        try {
            app(OpenAiResponsesProvider::class)->generate(new AiRequest(instructions: 'x', context: 'y'));
            $this->fail('An unconfigured provider must refuse.');
        } catch (AiProviderNotConfiguredException $e) {
            $this->assertStringContainsString('OPENAI_API_KEY', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_customer_facing_provider_is_resolved_independently(): void
    {
        // Two configuration keys, two bindings. Setting one must not move the
        // other.
        //
        // This test read the other way round until ADR-025: visitor reports on
        // 'openai' and customers on 'null'. Visitor reports no longer accept
        // 'openai' - they moved to Cloudflare because that quota is gone - so
        // the pair is reversed. The invariant is unchanged and still asserted;
        // only which key holds which driver has moved.
        config([
            'ai.provider' => 'openai',
            'ai.visitor_reports.provider' => 'cloudflare',
        ]);

        // The CUSTOMER pipeline still resolves this class, and this is the
        // test that says so: OpenAI remains a supported driver for customer
        // work after the visitor cutover.
        $this->assertInstanceOf(OpenAiResponsesProvider::class, app(AiProvider::class));

        $visitorReports = app(VisitorReportService::class);
        $reflection = new \ReflectionProperty($visitorReports, 'provider');

        $this->assertInstanceOf(CloudflareWorkersAiProvider::class, $reflection->getValue($visitorReports));
    }

    #[Test]
    public function visitor_reports_no_longer_accept_this_provider(): void
    {
        // The other half of the same rule. An old deployment still carrying
        // AI_VISITOR_REPORT_PROVIDER=openai is refused by name rather than
        // obeyed or silently rewritten (ADR-025).
        config(['ai.provider' => 'openai', 'ai.visitor_reports.provider' => 'openai']);

        $visitorReports = app(VisitorReportService::class);
        $reflection = new \ReflectionProperty($visitorReports, 'provider');

        $this->assertInstanceOf(RetiredAiProvider::class, $reflection->getValue($visitorReports));

        // And the customer pipeline is untouched by that refusal.
        $this->assertInstanceOf(OpenAiResponsesProvider::class, app(AiProvider::class));
    }
}

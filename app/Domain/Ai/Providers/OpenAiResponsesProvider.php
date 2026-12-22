<?php

declare(strict_types=1);

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\Contracts\AiProvider;
use App\Exceptions\AiGenerationFailedException;
use App\Exceptions\AiProviderNotConfiguredException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * OpenAI's Responses API, behind the same one-method seam as every other
 * provider (ADR-023).
 *
 * VERIFIED AGAINST THE OFFICIAL SPECIFICATION, not recalled. Every field name
 * below was read from openai/openai-openapi `openapi.yaml` (OpenAI API spec
 * version 2.3.0): the `createResponse` operation on `POST /responses`, the
 * `CreateResponse`, `ResponseTextParam`, `TextResponseFormatJsonSchema`,
 * `Response`, `OutputMessage`, `OutputTextContent`, `RefusalContent`,
 * `ResponseUsage` and `ErrorResponse` schemas. Three things that specification
 * settles are easy to get wrong from memory and are called out where they are
 * used below:
 *
 *   - `output_text` is marked SDK-ONLY. It does not exist in the raw HTTP
 *     response, so the text is read by walking `output[]`.
 *   - `store` DEFAULTS TO TRUE, which would have OpenAI retain each response
 *     for at least thirty days. This application sends `store: false`.
 *   - the strict structured-output subset is a documentation page rather than
 *     part of the specification, so the schema projection below is
 *     conservative and `strict` can be turned off in configuration without
 *     touching code.
 *
 * WHY NO SDK. The same reasoning as AnthropicMessagesProvider: this is one
 * JSON POST with two headers. Laravel's HTTP client already handles the
 * request, the timeout, the retry and the testability. CLAUDE.md rule 12 asks
 * that a dependency be justified, and openai-php/client plus its transitive
 * tree cannot be - the abstraction that actually protects this codebase from
 * vendor coupling is AiProvider, and it is unaffected either way.
 *
 * IT SENDS, IT READS TEXT BACK, AND THAT IS ALL. No tools are declared, so the
 * model has no mechanism to act - it can only answer. Whatever comes back is
 * text bound for a validator and is never executed, evaluated or interpolated
 * into a query.
 *
 * THE KEY NEVER REACHES A LOG. The two catch blocks below deliberately discard
 * the original exception message: an HTTP client exception can carry the
 * request, and the request carries the Authorization header.
 */
class OpenAiResponsesProvider implements AiProvider
{
    /**
     * Response statuses, from the `Response` schema's `status` enum.
     */
    private const STATUS_COMPLETED = 'completed';

    public function __construct(private readonly HttpFactory $http) {}

    public function generate(AiRequest $request): AiResponse
    {
        $apiKey = (string) config('ai.openai.api_key', '');

        if (trim($apiKey) === '') {
            throw AiProviderNotConfiguredException::missingCredential('openai', 'OPENAI_API_KEY');
        }

        $model = $request->modelIdentifier ?? (string) config('ai.openai.model');

        try {
            $response = $this->http
                ->withHeaders($this->headers($apiKey))
                ->timeout((int) config('ai.openai.timeout', 120))
                ->post(rtrim((string) config('ai.openai.base_url'), '/').'/responses', $this->body($request, $model));
        } catch (ConnectionException) {
            throw AiGenerationFailedException::transport('the provider could not be reached');
        } catch (Throwable) {
            // Not the raw message. See the class docblock.
            throw AiGenerationFailedException::transport('the request to the provider could not be completed');
        }

        if ($response->failed()) {
            throw AiGenerationFailedException::transport($this->safeError($response));
        }

        $this->assertCompleted($response);

        return new AiResponse(
            text: $this->outputText($response->json('output')),
            modelIdentifier: $response->json('model') ?? $model,
            tokensUsed: $this->totalTokens($response->json('usage')),
        );
    }

    public function name(): string
    {
        return 'openai';
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $apiKey): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ];

        // Optional account scoping. Sent only when configured, because an
        // empty header is not the same as an absent one.
        $organization = trim((string) config('ai.openai.organization', ''));
        $project = trim((string) config('ai.openai.project', ''));

        if ($organization !== '') {
            $headers['OpenAI-Organization'] = $organization;
        }

        if ($project !== '') {
            $headers['OpenAI-Project'] = $project;
        }

        return $headers;
    }

    /**
     * The request body, per `CreateResponse`.
     *
     * `instructions` is the system (or developer) message; `input` is the
     * user turn, sent as a plain string because `InputParam` accepts one and
     * there is no conversation here to model.
     *
     * @return array<string, mixed>
     */
    private function body(AiRequest $request, string $model): array
    {
        $body = [
            'model' => $model,
            'instructions' => $request->instructions,
            'input' => $request->context,
            'max_output_tokens' => max(16, $request->maxTokens ?? (int) config('ai.openai.max_output_tokens', 8192)),

            // `store` defaults to TRUE in the API. This application does not
            // want a visitor's assessment interpretation retained on a vendor's
            // servers for thirty days when it has no use for the stored copy.
            'store' => (bool) config('ai.openai.store', false),
        ];

        if ($request->expectsStructuredOutput()) {
            // ResponseTextParam -> TextResponseFormatConfiguration. Note the
            // shape: for the Responses API `name`, `schema` and `strict` sit
            // DIRECTLY under `text.format`. Chat Completions nests them one
            // level deeper under `response_format.json_schema`, which is the
            // shape most often copied by mistake.
            $body['text'] = [
                'format' => [
                    'type' => 'json_schema',
                    // Named by the caller where it has a name worth echoing
                    // back; the configured default otherwise.
                    'name' => $request->schemaName
                        ?? (string) config('ai.openai.schema_name', 'structured_output'),
                    'schema' => $this->strictSchema((array) $request->outputSchema),
                    'strict' => (bool) config('ai.openai.strict_schema', true),
                ],
            ];
        }

        return $body;
    }

    /**
     * The domain's schema, projected into what strict structured output
     * accepts.
     *
     * THIS BELONGS IN THE ADAPTER, not in the domain. What a wire format
     * accepts is a vendor concern; the domain declares one schema and
     * SchemaValidator applies all of it to whatever comes back. So the bounds
     * dropped here are not lost - a model that ignores the hint is still
     * refused locally, which is where the refusal belongs anyway.
     *
     * Two things strict mode requires of every object: `additionalProperties`
     * false, and every property named in `required`. Both are forced here.
     *
     * The length and count keywords are KEPT. They were dropped once, when the
     * subset was documented only on a page this environment could not reach and
     * guessing wrong would have been a 400 on every request. The page is now
     * read: `minLength`, `maxLength`, `minItems` and `maxItems` are supported,
     * so sending them makes the provider itself hold the answer to exactly
     * seven departments and five stages, rather than leaving every count to the
     * validator and a failed draft. `nullable` is still dropped: it is not in
     * the subset, which expresses a nullable field as `type: ["x", "null"]`.
     *
     * ONE MODEL CLASS CANNOT TAKE THEM. A fine-tuned model rejects the string
     * and array constraints and answers 400, so a schema bound for one would
     * need them dropped again. Nothing here points at a fine-tuned model - they
     * do not support the Responses API structured output this class sends - and
     * this comment is the reason that matters if that ever changes.
     *
     * Unsupported in the subset and unused by this application: allOf, not,
     * dependentRequired, dependentSchemas, if, then, else. The limits are
     * 5,000 properties, 10 levels of nesting, 120,000 code points of names and
     * enum values, and 1,000 enum values; the visitor report schema is four
     * levels deep with two enums of seven and five.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function strictSchema(array $schema): array
    {
        $out = [];

        foreach ($schema as $key => $value) {
            if ($key === 'nullable') {
                continue;
            }

            $out[$key] = $value;
        }

        if (($out['type'] ?? null) === 'object') {
            /** @var array<string, mixed> $properties */
            $properties = (array) ($out['properties'] ?? []);

            foreach ($properties as $name => $child) {
                $properties[$name] = is_array($child) ? $this->strictSchema($child) : $child;
            }

            $out['properties'] = $properties;
            $out['required'] = array_values(array_map(strval(...), array_keys($properties)));
            $out['additionalProperties'] = false;
        }

        if (($out['type'] ?? null) === 'array' && is_array($out['items'] ?? null)) {
            $out['items'] = $this->strictSchema($out['items']);
        }

        return $out;
    }

    /**
     * A 200 is not the same as a finished answer.
     *
     * `Response.status` is one of completed, failed, in_progress, cancelled,
     * queued or incomplete. An `incomplete` response carries
     * `incomplete_details.reason` - most often that the output hit
     * max_output_tokens - and its truncated JSON would fail schema validation
     * with a misleading message about a missing property. Saying what actually
     * happened is the difference between an operator raising the token ceiling
     * and an operator rewriting a prompt that was fine.
     */
    private function assertCompleted(Response $response): void
    {
        $status = (string) ($response->json('status') ?? self::STATUS_COMPLETED);

        if ($status === self::STATUS_COMPLETED) {
            return;
        }

        $reason = $response->json('incomplete_details.reason')
            ?? $response->json('error.message');

        throw AiGenerationFailedException::transport(sprintf(
            'the provider returned status [%s]%s',
            $status,
            is_string($reason) && $reason !== '' ? ' ('.$reason.')' : '',
        ));
    }

    /**
     * The generated text, read out of `output[]`.
     *
     * NOT `output_text`: the specification marks that an SDK-only convenience
     * property, so it is simply absent from the HTTP response this adapter
     * receives. Reading it would have produced an empty string on every call.
     *
     * `output` holds typed items; a message item's `content` holds either
     * `output_text` parts or a `refusal`. A refusal is reported as such rather
     * than as an empty answer, because "the model declined" and "the model had
     * nothing to say" need different responses from whoever reads the failure.
     *
     * @param  mixed  $output
     */
    private function outputText($output): string
    {
        if (! is_array($output)) {
            throw AiGenerationFailedException::emptyResponse();
        }

        $text = '';
        $refusal = null;

        foreach ($output as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'message') {
                // Reasoning items and tool items are not answers. Skipping
                // them by type is what stops a leading non-message item being
                // mistaken for the content.
                continue;
            }

            foreach ((array) ($item['content'] ?? []) as $part) {
                if (! is_array($part)) {
                    continue;
                }

                if (($part['type'] ?? null) === 'output_text' && isset($part['text'])) {
                    $text .= (string) $part['text'];
                }

                if (($part['type'] ?? null) === 'refusal' && isset($part['refusal'])) {
                    $refusal = (string) $part['refusal'];
                }
            }
        }

        if (trim($text) !== '') {
            return $text;
        }

        if ($refusal !== null) {
            throw AiGenerationFailedException::transport('the model declined to answer: '.$refusal);
        }

        throw AiGenerationFailedException::emptyResponse();
    }

    /**
     * `ResponseUsage`: input_tokens, output_tokens, total_tokens.
     *
     * Note the names. Chat Completions reports prompt_tokens and
     * completion_tokens; the Responses API does not.
     *
     * @param  mixed  $usage
     */
    private function totalTokens($usage): ?int
    {
        if (! is_array($usage)) {
            return null;
        }

        if (isset($usage['total_tokens'])) {
            return (int) $usage['total_tokens'];
        }

        $input = $usage['input_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? null;

        if ($input === null && $output === null) {
            return null;
        }

        return (int) $input + (int) $output;
    }

    /**
     * A short, safe description of a provider error.
     *
     * `ErrorResponse` wraps an `Error` with type, message, param and code. The
     * status and the type are useful for diagnosis and carry nothing
     * sensitive; the raw body is not repeated, because it is stored on the
     * draft and read by people who should not be shown request internals.
     */
    private function safeError(Response $response): string
    {
        $type = $response->json('error.type');
        $code = $response->json('error.code');

        $detail = implode(', ', array_filter([
            is_string($type) ? $type : null,
            is_string($code) ? $code : null,
        ]));

        return $detail === ''
            ? 'HTTP '.$response->status()
            : sprintf('HTTP %d (%s)', $response->status(), $detail);
    }
}

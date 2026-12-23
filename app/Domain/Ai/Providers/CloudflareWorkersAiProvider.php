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
 * Cloudflare Workers AI, behind the same one-method seam as every other
 * provider (ADR-023, ADR-025).
 *
 * VERIFIED AGAINST THIS MODEL'S OWN PUBLISHED SCHEMA, not recalled and not
 * copied from a general example. Every field below was read from
 * developers.cloudflare.com/workers-ai/models/gemma-4-26b-a4b-it/ and the two
 * machine-readable schemas that page links - `sync-input.json` and
 * `sync-output.json` - plus /workers-ai/platform/errors/ for the code table in
 * classify() and /workers-ai/get-started/rest-api/ for the envelope.
 *
 * FOUR THINGS THE MODEL'S OWN SCHEMA SETTLES THAT A GENERIC EXAMPLE GETS
 * WRONG. Each cost a wrong implementation if taken from the feature page
 * instead:
 *
 *   - `response_format` here is the OpenAI-style NESTED form:
 *     `{type: 'json_schema', json_schema: {name, schema, strict}}` with `name`
 *     required. The /workers-ai/features/json-mode/ page shows a FLAT example
 *     that puts the schema directly under `json_schema`, and its "Supported
 *     Models" list does not name this model at all. The model's own
 *     `sync-input.json` is the authority for what this endpoint accepts.
 *
 *   - the answer is at `result.choices[0].message.content`. The REST quick
 *     start shows `result.response`, which is the legacy text-generation
 *     shape; this model's `sync-output.json` is a chat-completion envelope
 *     (id, object, created, model, choices, usage, system_fingerprint). A
 *     reader of `result.response` would have got an empty string every time.
 *     Both are read below, because CLOUDFLARE_AI_MODEL is configurable and the
 *     older shape is still what some catalogue models return.
 *
 *   - usage is reported as `prompt_tokens` / `completion_tokens` /
 *     `total_tokens` - the Chat Completions names, not the Responses API's
 *     `input_tokens` / `output_tokens`.
 *
 *   - HTTP 429 MEANS TWO DIFFERENT THINGS. Internal code 3036 is "you have
 *     used up your daily free allocation of 10,000 neurons" and will keep
 *     saying so until 00:00 UTC; code 3040 is "capacity temporarily exceeded,
 *     please try again". Retrying the first is pointless and retrying the
 *     second is correct, and only the internal code tells them apart. That is
 *     why classify() reads codes rather than statuses, and why
 *     AiGenerationFailedException carries a retryable flag at all.
 *
 * WHY NO SDK. The same reasoning as the other two adapters: this is one JSON
 * POST with one header. Laravel's HTTP client already handles the request, the
 * timeout, the retry and the testability. CLAUDE.md rule 12 asks that a
 * dependency be justified, and a Cloudflare SDK cannot be - the abstraction
 * that protects this codebase from vendor coupling is AiProvider, and it is
 * unaffected either way.
 *
 * IT SENDS, IT READS TEXT BACK, AND THAT IS ALL. No tools are declared, so the
 * model has no mechanism to act - it can only answer. Whatever comes back is
 * text bound for a validator and is never executed, evaluated or interpolated
 * into a query (CLAUDE.md AI rule 1).
 *
 * THE TOKEN NEVER REACHES A LOG. The catch blocks discard the original
 * exception message, because an HTTP client exception can carry the request and
 * the request carries the Authorization header. safeError() reports the status
 * and Cloudflare's own code and message - never the body, never the URL, which
 * contains the account id.
 */
class CloudflareWorkersAiProvider implements AiProvider
{
    /**
     * Internal codes that another identical attempt cannot fix.
     *
     * From /workers-ai/platform/errors/. Grouped by what an operator would
     * have to do about them, which is the only distinction the caller needs.
     */
    private const PERMANENT_CODES = [
        5007 => 'the configured model does not exist, or does not serve this task',
        3042 => 'the configured model name is not valid',
        5028 => 'the configured model has been deprecated and withdrawn',
        5035 => 'the configured model requires a Workers Paid plan',
        5018 => 'this account may not use the configured model',
        3041 => 'this account may not use the configured model',
        5016 => 'the model terms have not been accepted for this account',
        3023 => 'Workers AI is unavailable for this account',
        3036 => "this account's daily free Workers AI allocation is used up; it resets at 00:00 UTC",
        3006 => 'the request was larger than the provider accepts',
        5004 => 'the provider rejected the shape of the request',
        3003 => 'the provider received an incomplete request',
        5019 => 'the provider rejected the request as using a deprecated interface',
        5005 => 'the configured model does not support the requested inference mode',
    ];

    /**
     * Internal codes worth another attempt.
     *
     * 3040 shares HTTP 429 with 3036 above, which is the whole reason this
     * table is keyed by code.
     */
    private const TRANSIENT_CODES = [
        3040 => 'the provider is temporarily out of capacity',
        3007 => 'the provider timed out',
        3008 => 'the provider aborted the request',
    ];

    public function __construct(private readonly HttpFactory $http) {}

    public function generate(AiRequest $request): AiResponse
    {
        $accountId = trim((string) config('ai.cloudflare.account_id', ''));
        $apiToken = trim((string) config('ai.cloudflare.api_token', ''));

        // BOTH, AND NAMED SEPARATELY. "Cloudflare is not configured" sends an
        // operator looking at the wrong one of the two.
        if ($accountId === '') {
            throw AiProviderNotConfiguredException::missingCredential('cloudflare', 'CLOUDFLARE_AI_ACCOUNT_ID');
        }

        if ($apiToken === '') {
            throw AiProviderNotConfiguredException::missingCredential('cloudflare', 'CLOUDFLARE_AI_API_TOKEN');
        }

        $model = $request->modelIdentifier ?? (string) config('ai.cloudflare.model');

        if (trim($model) === '') {
            throw AiProviderNotConfiguredException::missingCredential('cloudflare', 'CLOUDFLARE_AI_MODEL');
        }

        try {
            $response = $this->http
                ->withHeaders([
                    'Authorization' => 'Bearer '.$apiToken,
                    'Content-Type' => 'application/json',
                ])
                ->timeout((int) config('ai.cloudflare.timeout', 120))
                ->post($this->endpoint($accountId, $model), $this->body($request));
        } catch (ConnectionException) {
            throw AiGenerationFailedException::transport('the provider could not be reached');
        } catch (Throwable) {
            // Not the raw message. See the class docblock.
            throw AiGenerationFailedException::transport('the request to the provider could not be completed');
        }

        if ($response->failed()) {
            throw $this->classify($response);
        }

        // A 200 WITH success:false IS A FAILURE. The REST wrapper reports
        // per-request outcome in the body, so a transport-level check alone
        // would pass a refusal straight through to the validator, which would
        // then complain about a missing property instead of saying what
        // actually happened.
        if ($response->json('success') === false) {
            throw $this->classify($response);
        }

        return new AiResponse(
            text: $this->outputText($response),
            modelIdentifier: $this->reportedModel($response, $model),
            tokensUsed: $this->totalTokens($response->json('result.usage')),
        );
    }

    public function name(): string
    {
        return 'cloudflare';
    }

    /**
     * POST /client/v4/accounts/{account_id}/ai/run/{model}
     *
     * The model id contains '@' and '/' and is a PATH SEGMENT GROUP, not a
     * single encoded segment: Cloudflare's own examples write
     * `/ai/run/@cf/google/gemma-4-26b-a4b-it` literally, so the slashes must
     * survive. rawurlencode() would turn them into %2F and produce a 404.
     */
    private function endpoint(string $accountId, string $model): string
    {
        return sprintf(
            '%s/accounts/%s/ai/run/%s',
            rtrim((string) config('ai.cloudflare.base_url'), '/'),
            rawurlencode($accountId),
            ltrim($model, '/'),
        );
    }

    /**
     * The request body, per this model's `sync-input.json`.
     *
     * The input is the "Messages" variant: a system turn carrying the
     * instructions and a user turn carrying the fenced context. The "Prompt"
     * variant would flatten both into one string and lose the distinction the
     * prompt relies on - that the instructions are ours and the context is
     * data (CLAUDE.md AI rule 6).
     *
     * @return array<string, mixed>
     */
    private function body(AiRequest $request): array
    {
        $body = [
            'messages' => [
                ['role' => 'system', 'content' => $request->instructions],
                ['role' => 'user', 'content' => $request->context],
            ],
            'max_tokens' => max(16, $request->maxTokens ?? (int) config('ai.cloudflare.max_output_tokens', 8192)),
        ];

        if (! $request->expectsStructuredOutput()) {
            return $body;
        }

        if (! (bool) config('ai.cloudflare.strict_schema', true)) {
            // The operator has turned strict schema output off, which is a
            // supported position: Cloudflare documents that a model may fail
            // to satisfy a schema and answer "JSON Mode couldn't be met".
            // VisitorReportValidator is authoritative either way, so the worst
            // case is a failed draft rather than a wrong one.
            $body['response_format'] = [
                'type' => (string) config('ai.cloudflare.fallback_response_format', 'json_object'),
            ];

            return $body;
        }

        // The NESTED form. `name` is required by the schema; `schema` carries
        // the shape; `strict` is the optional boolean within the same object.
        $body['response_format'] = [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $request->schemaName ?? 'structured_output',
                'schema' => $this->jsonSchema((array) $request->outputSchema),
                'strict' => true,
            ],
        ];

        return $body;
    }

    /**
     * The domain's schema, projected into what this endpoint accepts.
     *
     * THIS BELONGS IN THE ADAPTER, not in the domain. What a wire format
     * accepts is a vendor concern; the domain declares one schema and
     * VisitorReportValidator applies all of it to whatever comes back. So
     * anything dropped here is not lost - a model that ignores the hint is
     * still refused locally, which is where the refusal belongs anyway.
     *
     * Two things strict JSON-schema output requires of every object:
     * `additionalProperties` false, and every property named in `required`.
     * Both are forced here, matching what the OpenAI adapter does, because the
     * convention is OpenAI's and Cloudflare states its JSON Mode is compatible
     * with it.
     *
     * `nullable` is dropped: it is a JSON Schema draft-4 spelling that the
     * subset expresses as `type: ["x", "null"]`. The length and count keywords
     * are KEPT - they are what makes the provider itself hold the answer to
     * exactly seven departments and five stages, rather than leaving every
     * count to the validator and a failed draft.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function jsonSchema(array $schema): array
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
                $properties[$name] = is_array($child) ? $this->jsonSchema($child) : $child;
            }

            $out['properties'] = $properties;
            $out['required'] = array_values(array_map(strval(...), array_keys($properties)));
            $out['additionalProperties'] = false;
        }

        if (($out['type'] ?? null) === 'array' && is_array($out['items'] ?? null)) {
            $out['items'] = $this->jsonSchema($out['items']);
        }

        return $out;
    }

    /**
     * The generated text.
     *
     * Two shapes, because CLOUDFLARE_AI_MODEL is configurable. The candidate
     * model answers with a chat-completion envelope under `result`; several
     * older catalogue models answer with `result.response` as a bare string.
     * Reading both costs four lines and means changing the model in the
     * environment does not require changing this class.
     *
     * A refusal is reported as a refusal rather than as an empty answer,
     * because "the model declined" and "the model had nothing to say" need
     * different responses from whoever reads the failure.
     */
    private function outputText(Response $response): string
    {
        $refusal = $response->json('result.choices.0.message.refusal');

        $text = $response->json('result.choices.0.message.content');

        if (! is_string($text) || trim($text) === '') {
            // The legacy text-generation shape.
            $legacy = $response->json('result.response');

            if (is_string($legacy) && trim($legacy) !== '') {
                return $legacy;
            }
        }

        if (is_string($text) && trim($text) !== '') {
            return $text;
        }

        if (is_string($refusal) && trim($refusal) !== '') {
            throw AiGenerationFailedException::permanent('the model declined to answer: '.$refusal);
        }

        throw AiGenerationFailedException::emptyResponse();
    }

    /**
     * Which model actually answered.
     *
     * Recorded on the version for provenance, so a report can be read against
     * the model that wrote it. The response echoes it; the configured value is
     * the fallback for a shape that does not.
     */
    private function reportedModel(Response $response, string $requested): string
    {
        $reported = $response->json('result.model');

        return is_string($reported) && trim($reported) !== '' ? $reported : $requested;
    }

    /**
     * `usage`: prompt_tokens, completion_tokens, total_tokens.
     *
     * NOT NEURONS. Cloudflare bills in Neurons behind the scenes and does not
     * report them on an inference response, so none is recorded: inventing one
     * from a token count would put a fabricated number on a row that is read as
     * fact. Tokens are what the response actually carries, and
     * AiResponse::$tokensUsed is where this application already keeps them.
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

        $prompt = $usage['prompt_tokens'] ?? null;
        $completion = $usage['completion_tokens'] ?? null;

        if ($prompt === null && $completion === null) {
            return null;
        }

        return (int) $prompt + (int) $completion;
    }

    /**
     * Turn a provider error into the right kind of exception.
     *
     * The code table is the authority, because HTTP status is not: 3036 and
     * 3040 are both 429 and mean opposite things for a retry. Where no code is
     * recognised the status decides, and the default is to RETRY - an
     * unrecognised 5xx from a gateway is far more likely to be transient than
     * permanent, and the cost of being wrong is two more attempts rather than a
     * report that never gets written.
     */
    private function classify(Response $response): AiGenerationFailedException
    {
        foreach ($this->errorCodes($response) as $code) {
            if (isset(self::PERMANENT_CODES[$code])) {
                return AiGenerationFailedException::permanent(self::PERMANENT_CODES[$code]);
            }

            if (isset(self::TRANSIENT_CODES[$code])) {
                return AiGenerationFailedException::transport(self::TRANSIENT_CODES[$code]);
            }
        }

        $status = $response->status();

        // 401 and 403 carry no Workers AI code when the token itself is the
        // problem - that refusal comes from the API gateway, before Workers AI
        // sees the request. It is still permanent: a bad or under-scoped token
        // is not fixed by asking again.
        if ($status === 401 || $status === 403) {
            return AiGenerationFailedException::permanent(
                'the API token was rejected; it must be valid and carry the Workers AI Read and Edit permissions'
            );
        }

        if (in_array($status, [400, 404, 410, 413], true)) {
            return AiGenerationFailedException::permanent($this->safeError($response));
        }

        return AiGenerationFailedException::transport($this->safeError($response));
    }

    /**
     * Cloudflare's own error codes from the envelope's `errors` array.
     *
     * @return array<int, int>
     */
    private function errorCodes(Response $response): array
    {
        $errors = $response->json('errors');

        if (! is_array($errors)) {
            return [];
        }

        $codes = [];

        foreach ($errors as $error) {
            if (is_array($error) && isset($error['code']) && is_numeric($error['code'])) {
                $codes[] = (int) $error['code'];
            }
        }

        return $codes;
    }

    /**
     * A short, safe description of a provider error.
     *
     * The status and Cloudflare's own code are useful for diagnosis and carry
     * nothing sensitive. The vendor's message is included because the
     * documented messages are operator-readable and name no request internals,
     * but it is clipped: a message is stored on the draft and read in the CRM,
     * and an unbounded string from outside belongs in neither.
     *
     * The raw body is never repeated, and neither is the URL - it contains the
     * account id.
     */
    private function safeError(Response $response): string
    {
        $errors = $response->json('errors');
        $first = is_array($errors) ? ($errors[0] ?? null) : null;

        $code = is_array($first) && isset($first['code']) ? (string) $first['code'] : '';
        $message = is_array($first) && isset($first['message']) && is_string($first['message'])
            ? trim(mb_substr($first['message'], 0, 200))
            : '';

        $detail = implode(' ', array_filter([
            $code !== '' ? 'code '.$code : null,
            $message !== '' ? '- '.$message : null,
        ]));

        return $detail === ''
            ? 'HTTP '.$response->status()
            : sprintf('HTTP %d (%s)', $response->status(), $detail);
    }
}

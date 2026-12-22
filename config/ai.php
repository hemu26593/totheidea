<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Provider
    |--------------------------------------------------------------------------
    |
    | Which transport AiProvider resolves to. The default is 'null', which
    | binds a provider that REFUSES loudly - the same posture the notification
    | channel takes. An application with no provider configured must fail
    | clearly rather than return plausible text, because plausible text from
    | nowhere is worse than an error: it looks like an answer.
    |
    | There is deliberately no 'fake' or 'echo' driver here. Test doubles
    | belong in tests, where they cannot reach production by a misconfigured
    | environment variable.
    |
    */

    'provider' => env('AI_PROVIDER', 'null'),

    /*
    |--------------------------------------------------------------------------
    | Anthropic transport
    |--------------------------------------------------------------------------
    |
    | Credentials come from the environment and are never committed. An absent
    | key is not an error at boot - it is an error at the moment a generation
    | is attempted, which is where it can be reported honestly and recorded
    | against the generation that failed.
    |
    */

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'version' => env('ANTHROPIC_VERSION', '2023-06-01'),

        // The default model. A prompt version may pin its own
        // model_identifier for provenance, and that wins when set.
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5'),

        'max_tokens' => (int) env('ANTHROPIC_MAX_TOKENS', 4096),

        // Seconds. A web request never waits on this - generation runs in a
        // job - but an unbounded wait would still hold a worker forever.
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAI transport
    |--------------------------------------------------------------------------
    |
    | The Responses API. Field names in OpenAiResponsesProvider were read from
    | OpenAI's own published specification rather than recalled; see that
    | class's docblock for the three the specification settles and memory
    | usually gets wrong.
    |
    | Credentials come from the environment and are never committed. An absent
    | key is not an error at boot - it is an error at the moment a draft is
    | attempted, which is where it can be recorded against the draft that
    | failed and shown to an operator with a Retry button beside it.
    |
    */

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),

        // Optional account scoping. Sent only when set.
        'organization' => env('OPENAI_ORGANIZATION'),
        'project' => env('OPENAI_PROJECT'),

        // The default model. It must be one the configured account can
        // actually reach, which is why it is an environment variable rather
        // than a constant: the right answer differs per account and changes
        // faster than this file does.
        'model' => env('OPENAI_MODEL', 'gpt-6.3-astra'),

        // Includes reasoning tokens. The API's own minimum is 16; a visitor
        // report is seven departments, five stages and a priority list, so the
        // default is generous enough that a truncated answer is a signal
        // something else is wrong.
        'max_output_tokens' => (int) env('OPENAI_MAX_OUTPUT_TOKENS', 8192),

        // Seconds. A web request never waits on this - drafting runs in a job -
        // but an unbounded wait would still hold a worker forever.
        'timeout' => (int) env('OPENAI_TIMEOUT', 120),

        // The API defaults this to true, which has OpenAI retain the response
        // for at least thirty days. This application has no use for the stored
        // copy, so it opts out. Turn it on only with a reason.
        'store' => (bool) env('OPENAI_STORE_RESPONSES', false),

        // Strict structured output. The strict subset of JSON Schema is
        // documented on a page rather than in the published specification, so
        // this is a switch rather than an assumption: if a model rejects the
        // projected schema, an operator can turn it off and SchemaValidator
        // still refuses anything that does not conform.
        'strict_schema' => (bool) env('OPENAI_STRICT_SCHEMA', true),

        // Must match a-z, A-Z, 0-9, underscore or dash, at most 64 characters.
        'schema_name' => env('OPENAI_SCHEMA_NAME', 'structured_output'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cloudflare Workers AI transport (ADR-025)
    |--------------------------------------------------------------------------
    |
    | Verified against Cloudflare's own documentation rather than recalled.
    | Every field CloudflareWorkersAiProvider sends was read from the model's
    | published schema at
    | developers.cloudflare.com/workers-ai/models/gemma-4-26b-a4b-it/ - its
    | `sync-input.json` and `sync-output.json` - not from the generic JSON Mode
    | page, whose example has a DIFFERENT shape. See that class's docblock.
    |
    | Credentials come from the environment and are never committed. An absent
    | token is not an error at boot - it is an error at the moment a draft is
    | attempted, which is where it can be recorded against the draft that
    | failed and shown to an operator with a Retry button beside it.
    |
    */

    'cloudflare' => [

        // Both are required to call anything. The account id is not a secret
        // (it appears in the URL); the token is.
        'account_id' => env('CLOUDFLARE_AI_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_AI_API_TOKEN'),

        'base_url' => env('CLOUDFLARE_AI_BASE_URL', 'https://api.cloudflare.com/client/v4'),

        // The default model. Pinned in the environment rather than as a
        // constant: the right answer changes faster than this file does, and
        // an operator must be able to move off a deprecated model without a
        // code deploy.
        'model' => env('CLOUDFLARE_AI_MODEL', '@cf/google/gemma-4-26b-a4b-it'),

        // Seconds. A web request never waits on this - drafting runs in a job -
        // but an unbounded wait would still hold a worker forever.
        'timeout' => (int) env('CLOUDFLARE_AI_TIMEOUT', 120),

        // Upper bound on generated tokens. The model's context window is
        // 256,000 tokens, so this is a cost and run-time ceiling rather than a
        // model limit; a truncated answer fails schema validation, which is the
        // signal that it is set too low.
        'max_output_tokens' => (int) env('CLOUDFLARE_AI_MAX_OUTPUT_TOKENS', 8192),

        // Structured output. The model's schema accepts
        // response_format.type = json_schema with a nested json_schema object,
        // and `strict` is an optional boolean within it. This is a switch
        // rather than an assumption: Cloudflare documents that a model may
        // fail to satisfy a schema and answer "JSON Mode couldn't be met", so
        // an operator can fall back to json_object - and VisitorReportValidator
        // still refuses anything that does not conform either way.
        'strict_schema' => (bool) env('CLOUDFLARE_AI_STRICT_SCHEMA', true),

        // Sent as response_format.type when strict schema output is turned
        // off. 'json_object' asks for valid JSON without pinning the shape;
        // 'text' asks for nothing at all. The validator is authoritative in
        // every case.
        'fallback_response_format' => env('CLOUDFLARE_AI_FALLBACK_FORMAT', 'json_object'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Visitor health-check reports (ADR-023)
    |--------------------------------------------------------------------------
    |
    | A SEPARATE PROVIDER CHOICE, DELIBERATELY. The customer pipeline resolves
    | AiProvider from 'provider' above and must keep working exactly as it did;
    | the visitor module is a different instrument with a different prompt and
    | a different approval trail, and tying the two to one setting would mean
    | configuring Cloudflare for visitor reports silently moved every customer
    | form draft onto it as well.
    |
    | Both are resolved through the same factory, so neither can reach a driver
    | the other cannot, and 'null' refuses loudly in both.
    |
    */

    'visitor_reports' => [

        // Cloudflare Workers AI since ADR-025. 'openai' is NO LONGER ACCEPTED
        // here: an old deployment that still sets it gets a configuration
        // error naming the replacement, rather than a silent fall back onto a
        // paid provider whose quota is exhausted. See
        // AppServiceProvider::makeVisitorReportProvider().
        'provider' => env('AI_VISITOR_REPORT_PROVIDER', 'cloudflare'),

        // Which queue a draft is dispatched to. Drafting is a slow external
        // call and never blocks the public form (CLAUDE.md rule 11).
        'queue' => env('AI_VISITOR_REPORT_QUEUE', env('AI_QUEUE', 'default')),

        // How many times the worker may attempt one draft. A TRANSIENT
        // transport failure is worth repeating. A schema failure, a refusal,
        // an unconfigured provider, a model that does not exist and an
        // exhausted daily allowance are not: the service settles those without
        // throwing, so these attempts never cover them.
        'tries' => (int) env('AI_VISITOR_REPORT_TRIES', 3),

        // Seconds between attempts, escalating.
        'backoff' => [30, 120],

        // Where rendered PDFs and PowerPoints are stored. A private disk: a
        // visitor report aggregates a business's whole self-reported position,
        // and 'public' would make every file reachable by a guessed URL.
        'disk' => env('VISITOR_REPORTS_DISK', env('REPORTS_DISK', 'local')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Context minimisation
    |--------------------------------------------------------------------------
    |
    | Ceilings on what CustomerContextAssembler may send. The model is given
    | the smallest amount of a business's information that can answer the
    | question, never a database dump: every extra record is one more thing
    | that has left the building for no gain.
    |
    | These are caps, not targets. The assembler selects deliberately and
    | these stop a selection from growing unnoticed as the data does.
    |
    */

    'context' => [

        // Recent enrolments summarised per generation.
        'max_enrollments' => (int) env('AI_CONTEXT_MAX_ENROLLMENTS', 5),

        // Skill-area score rows carried into a narrative.
        'max_score_rows' => (int) env('AI_CONTEXT_MAX_SCORE_ROWS', 40),

        // Free-text answers carried across as quoted material.
        'max_free_text_answers' => (int) env('AI_CONTEXT_MAX_FREE_TEXT_ANSWERS', 10),

        // Characters of any single piece of customer-authored text. Truncation
        // is visible in the snapshot, so a clipped context can be recognised
        // rather than mistaken for the whole picture.
        'max_text_length' => (int) env('AI_CONTEXT_MAX_TEXT_LENGTH', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Generation is a slow external call and never blocks a web request
    | (CLAUDE.md architecture rule 11).
    |
    */

    'queue' => env('AI_QUEUE', 'default'),

];

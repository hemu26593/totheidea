<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The provider call did not produce usable output.
 *
 * Carries a short, safe reason for storage on the generation row. The message
 * is written for the person reviewing the approval queue, and never contains
 * credentials or another customer's data.
 *
 * SOME FAILURES ARE WORTH REPEATING AND SOME ARE NOT, so the exception says
 * which it is. A connection that dropped, a gateway that was briefly out of
 * capacity, a request that timed out - those are worth another attempt, and
 * $retryable is true, which is the default and the historical behaviour.
 *
 * A model that does not exist, a token the account may not use, a plan that
 * does not include the model, or a daily allowance that is spent are NOT.
 * Repeating those spends the worker's attempts to arrive at the same answer
 * several minutes later, and - in the allowance case - would keep hammering an
 * endpoint that has already said no until midnight UTC. Those construct with
 * $retryable false, and VisitorReportService::fulfil() settles them straight
 * away with the reason on the row, where an operator reads it beside a Retry
 * button they can press once the cause is actually fixed.
 *
 * The distinction is the provider's to make, because only the provider can
 * read the vendor's own error codes. Cloudflare returns HTTP 429 for both
 * "capacity temporarily exceeded" and "daily allocation exhausted"; nothing
 * above the adapter could tell those apart.
 */
class AiGenerationFailedException extends RuntimeException
{
    /**
     * Retryable by default, which is what a bare `new` has always meant here.
     *
     * The named constructors below are the ones application code should use;
     * this stays public so that a caller holding only a message - a test, or a
     * caller outside the AI domain - keeps the historical behaviour rather than
     * silently becoming permanent.
     */
    public function __construct(string $message, private readonly bool $retryable = true)
    {
        parent::__construct($message);
    }

    /**
     * A transient transport failure. Another attempt may well succeed.
     */
    public static function transport(string $reason): self
    {
        return new self("The AI provider did not return a usable response: {$reason}", true);
    }

    /**
     * A failure that another identical attempt cannot fix.
     *
     * Configuration, authorization, an unavailable model, or an exhausted
     * allowance. The reason is shown to an operator, so it says what to do.
     */
    public static function permanent(string $reason): self
    {
        return new self("The AI provider cannot answer this request: {$reason}", false);
    }

    public static function emptyResponse(): self
    {
        return new self('The AI provider returned no text content.', true);
    }

    /**
     * Whether the queue should spend another attempt on this.
     */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}

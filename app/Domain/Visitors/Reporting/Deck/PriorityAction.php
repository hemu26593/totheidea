<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

/**
 * One of the three prioritised actions the report ends on.
 *
 * FIVE PARTS, THREE DIFFERENT KINDS OF CLAIM. The brief asks each action to
 * carry evidence, an owner, a first step and a measurable follow-up, and those
 * are not the same sort of statement:
 *
 *   - `evidenceRefs` is CALCULATED. The questions and ratings it points at are
 *     this assessment's own answers, and they are validated against the
 *     instrument like any other citation.
 *   - `why` is INTERPRETATION. A reading of those ratings.
 *   - `ownerRole`, `firstStep` and `followUpMeasure` are PROPOSED. Nobody has
 *     agreed to them and nothing has measured them yet.
 *
 * `ownerRole` IS A ROLE, NEVER A PERSON. The model is told the business's
 * industry and headcount band and nothing else - it does not know who works
 * there, and it must not appear to. "Operations lead" is the shape; a name
 * would be a fabrication about a real person.
 *
 * The last four are nullable because a report approved before this format
 * existed has a priority question and its reasoning and nothing more. Null is
 * absent, and an exporter leaves the row out rather than filling it in.
 */
final readonly class PriorityAction
{
    /**
     * @param  array<int, string>  $evidenceRefs  validated question references
     */
    public function __construct(
        /** The question a consultant should raise, or the action itself. */
        public string $question,
        public string $why,
        public array $evidenceRefs,
        public ?string $ownerRole,
        public ?string $firstStep,
        public ?string $followUpMeasure,
    ) {}

    public function hasEvidence(): bool
    {
        return $this->evidenceRefs !== [];
    }

    public function citation(): string
    {
        return implode(', ', $this->evidenceRefs);
    }

    public function isComplete(): bool
    {
        return $this->ownerRole !== null
            && $this->firstStep !== null
            && $this->followUpMeasure !== null;
    }
}

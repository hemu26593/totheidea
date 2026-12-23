<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

/**
 * One evidence-backed observation about a department.
 *
 * The observation is the model's prose. The references are the questions it
 * rests on, and they have already been checked - by the time a Finding exists,
 * VisitorReportValidator has confirmed every reference names a real question
 * OF THIS DEPARTMENT. An exporter holding one of these does not need to
 * re-check anything; it prints what it is given.
 */
final readonly class Finding
{
    /**
     * @param  array<int, string>  $questionRefs
     */
    public function __construct(
        public string $observation,
        public array $questionRefs,
    ) {}

    /**
     * "Q1, Q3" - how both exports print a citation.
     */
    public function citation(): string
    {
        return implode(', ', $this->questionRefs);
    }
}

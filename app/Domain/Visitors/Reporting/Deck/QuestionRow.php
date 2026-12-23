<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

/**
 * One answered question, as a reader sees it.
 *
 * ZERO IS AN ANSWER. `rating` is an int and it is never null: the instrument
 * requires an integer 0 to 5 for every question, a blank is a validation error
 * on the public form, and VisitorReportFigures refuses to assemble an
 * incomplete answer set. So a 0 here means the business said "not in place" -
 * a real, deliberate answer - and must be rendered as a visible zero, never as
 * a blank cell, a dash or an omitted bar. That distinction is the whole reason
 * this carries an int rather than a nullable one.
 */
final readonly class QuestionRow
{
    public function __construct(
        /** The reference a narrative cites, e.g. Q3. */
        public string $ref,
        /** Position in the published instrument, 1-based. */
        public int $position,
        public string $department,
        public string $stage,
        /** Two to four words, for a slide. */
        public string $label,
        /** The question as the business was asked it. */
        public string $text,
        /** 0 to 5. Zero is an answer, not an absence. */
        public int $rating,
        public int $maxRating,
    ) {}

    /**
     * "3 / 5", the way both exports print it.
     */
    public function score(): string
    {
        return $this->rating.' / '.$this->maxRating;
    }

    /**
     * The label if the map had one, otherwise the reference, which at least
     * sends the reader to the right line of the reference section.
     */
    public function displayLabel(): string
    {
        return trim($this->label) !== '' ? $this->label : $this->ref;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

use App\Domain\Visitors\ScoreLine;

/**
 * Everything one department's slide and one PDF section show.
 *
 * WHICH QUESTION IS STRONGEST IS ARITHMETIC. WHAT IT MEANS IS NOT.
 *
 * `strongest` and `gap` are the highest- and lowest-rated questions of this
 * department, picked here, deterministically, from the ratings. The model is
 * not asked which one is weakest, because that is a comparison of integers and
 * CLAUDE.md AI rule 2 keeps those out of its hands. What the model contributes
 * is `strengthNote` and `gapNote`: a sentence saying what the rating implies.
 *
 * That split is also what makes the pair survive a tie. When three questions
 * share the lowest rating, `gap` is the first in canonical stage order and
 * `gapTiedWith` names the rest, so a reader is told "also rated 1" rather than
 * being shown one of three at random as though it were the only one.
 *
 * EVERY NARRATIVE FIELD IS NULLABLE, AND NULL MEANS ABSENT.
 *
 * A report approved before this format existed has findings and actions but no
 * discussion question, no next action and no strength or gap note - its
 * narrative was never asked for them. Null here means "this report does not
 * have one", which an exporter renders by leaving the block out. It never
 * means an empty one, and nothing substitutes a placeholder sentence: an
 * invented discussion question in a consultant's hands is worse than a shorter
 * slide. `isComplete()` is how an export decides whether to print the one
 * honest line explaining why a historical report is shorter.
 */
final readonly class DepartmentSection
{
    /**
     * @param  array<int, QuestionRow>  $questions  five, in canonical stage order
     * @param  array<int, string>  $strongestTiedWith  other questions on the same top rating
     * @param  array<int, string>  $gapTiedWith  other questions on the same bottom rating
     * @param  array<int, Finding>  $findings
     */
    public function __construct(
        public ScoreLine $line,
        public array $questions,
        public QuestionRow $strongest,
        public array $strongestTiedWith,
        public QuestionRow $gap,
        public array $gapTiedWith,
        public array $findings,
        public ?string $strengthNote,
        public ?string $gapNote,
        public ?string $discussionQuestion,
        public ?string $nextAction,
        public ?string $nextActionWhyNow,
    ) {}

    public function name(): string
    {
        return (string) $this->line->dimension;
    }

    /**
     * Whether all five questions carry the same rating.
     *
     * WHEN THEY DO, THERE IS NO STRONGEST AND NO WEAKEST. A department rated
     * 4, 4, 4, 4, 4 has no internal contrast, and `strongest` and `gap` both
     * resolve to the same question - the first in canonical order, because
     * that is what "the highest" and "the lowest" both mean when everything is
     * equal.
     *
     * Printing that one question under both "Strongest observed practice" and
     * "Most important gap" is not a tie, it is a contradiction, and a reader
     * is right to distrust a slide that does it. So both exports ask this
     * first and say "all five rated 4" instead of naming a question twice.
     *
     * This is a uniform department, NOT a missing one: every rating is
     * present and real, including when that rating is 0. A department where
     * the business answered 0 five times is uniform and is also its weakest
     * possible result - the two facts are unrelated and both get stated.
     */
    public function isUniform(): bool
    {
        return $this->strongest->rating === $this->gap->rating;
    }

    /**
     * What to print where the strongest/weakest pair would go, when there is
     * no pair to print. Empty when the department does have contrast.
     */
    public function uniformNote(): string
    {
        if (! $this->isUniform()) {
            return '';
        }

        return sprintf(
            'All %d questions in this department are rated %d out of %d, so no single question '
            .'stands out as strongest or weakest.',
            count($this->questions),
            $this->strongest->rating,
            $this->strongest->maxRating,
        );
    }

    /**
     * Whether this department carries the full redesigned set, or is a
     * historical report rendered in the new layout.
     */
    public function isComplete(): bool
    {
        return $this->discussionQuestion !== null
            && $this->nextAction !== null
            && $this->strengthNote !== null
            && $this->gapNote !== null;
    }

    /**
     * Which parts a historical report is missing, named, for the one line an
     * export prints instead of pretending they were never part of the format.
     *
     * @return array<int, string>
     */
    public function missingParts(): array
    {
        $missing = [];

        if ($this->strengthNote === null) {
            $missing[] = 'strongest practice note';
        }

        if ($this->gapNote === null) {
            $missing[] = 'gap note';
        }

        if ($this->discussionQuestion === null) {
            $missing[] = 'discussion question';
        }

        if ($this->nextAction === null) {
            $missing[] = 'next action';
        }

        return $missing;
    }

    /**
     * Every question reference this department's findings cite, de-duplicated,
     * in instrument order.
     *
     * @return array<int, string>
     */
    public function citedRefs(): array
    {
        $refs = [];

        foreach ($this->findings as $finding) {
            foreach ($finding->questionRefs as $ref) {
                $refs[$ref] = true;
            }
        }

        $ordered = [];

        foreach ($this->questions as $question) {
            if (isset($refs[$question->ref])) {
                $ordered[] = $question->ref;
            }
        }

        return $ordered;
    }

    /**
     * "also rated 4: Finance team & systems" - or an empty string.
     */
    public function strongestTieNote(): string
    {
        return $this->tieNote($this->strongestTiedWith, $this->strongest->rating);
    }

    public function gapTieNote(): string
    {
        return $this->tieNote($this->gapTiedWith, $this->gap->rating);
    }

    /**
     * @param  array<int, string>  $tied
     */
    private function tieNote(array $tied, int $rating): string
    {
        if ($tied === []) {
            return '';
        }

        return sprintf('Also rated %d: %s', $rating, implode(', ', $tied));
    }
}

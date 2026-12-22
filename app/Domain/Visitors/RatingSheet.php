<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Models\VisitorAssessmentQuestion;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * A complete, validated set of ratings for one version of the health check.
 *
 * ONE RULE, ONE IMPLEMENTATION. Every path that accepts ratings — the public
 * assessment form, a console command, a test — goes through here, so "an
 * integer from 0 to 5 for every question" is proved in exactly one place. The
 * rules are also exposed as Laravel validation rules, so a future form request
 * states the same rule rather than restating it.
 *
 * WHAT IS REFUSED, AND WHY EACH ONE MATTERS:
 *
 *   - A MISSING rating. Not defaulted to zero: zero is "Not available", a real
 *     answer about the business, and silently supplying it would put a figure
 *     the visitor never gave into a report somebody then acts on. This is why
 *     nothing in this module ever preselects a rating — there is no default to
 *     preselect.
 *   - A rating OUTSIDE 0-5. Out of range means the caller is not sending what
 *     it thinks it is; clamping would hide that behind a plausible score.
 *   - A NON-INTEGER rating. "3.5" and "3abc" are refused rather than cast,
 *     because casting turns a malformed submission into a confident number.
 *     A numeric string of an integer, which is what an HTML form always sends,
 *     IS accepted and normalised — that is transport, not imprecision.
 *   - An EXTRA rating for a question outside this version. A rating that
 *     belongs to no question of the version being answered means the form and
 *     the version have diverged, and scoring it would count it under nothing.
 *
 * Immutable once constructed, and keyed by question id rather than by position
 * so a rating can never drift onto a neighbouring question.
 */
final class RatingSheet
{
    /**
     * @param  array<int, int>  $ratings  question id => rating
     */
    private function __construct(
        private readonly array $ratings,
    ) {}

    /**
     * Validate a set of ratings against the questions actually being answered.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @param  array<array-key, mixed>  $ratings  question id => rating
     *
     * @throws InvalidArgumentException
     */
    public static function for(Collection $questions, array $ratings): self
    {
        if ($questions->isEmpty()) {
            throw new InvalidArgumentException(
                'A rating sheet needs the questions it answers. No published health check version was resolved.'
            );
        }

        $expected = $questions->map(fn (VisitorAssessmentQuestion $q): int => (int) $q->getKey())->all();

        $normalised = [];
        $missing = [];

        foreach ($questions as $question) {
            $id = (int) $question->getKey();

            if (! array_key_exists($id, $ratings) || $ratings[$id] === null || $ratings[$id] === '') {
                $missing[] = (int) $question->position;

                continue;
            }

            $normalised[$id] = self::integer($ratings[$id], (int) $question->position);
        }

        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf(
                'Every question must be rated. Missing a rating for question%s %s. '
                .'A blank is not nought: nought means "Not available", which is an answer.',
                count($missing) === 1 ? '' : 's',
                implode(', ', $missing),
            ));
        }

        $unknown = array_diff(array_map('intval', array_keys($ratings)), $expected);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Ratings were supplied for question ids [%s], which are not part of this version of the health check.',
                implode(', ', $unknown),
            ));
        }

        return new self($normalised);
    }

    /**
     * Laravel validation rules for a request carrying these ratings.
     *
     * Offered so a form request can state the same rule rather than inventing
     * a second one. It is a convenience for producing a readable error per
     * field; RatingSheet::for() remains the authority, and the service calls
     * it whether or not a request was validated first.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return array<string, array<int, string>>
     */
    public static function validationRules(Collection $questions): array
    {
        $rules = [];

        foreach ($questions as $question) {
            $rules['ratings.'.$question->getKey()] = [
                'required',
                'integer',
                'min:'.ManufacturingHealthCheck::MINIMUM_RATING,
                'max:'.ManufacturingHealthCheck::MAXIMUM_RATING,
            ];
        }

        return $rules;
    }

    /**
     * @return array<int, int> question id => rating
     */
    public function all(): array
    {
        return $this->ratings;
    }

    public function count(): int
    {
        return count($this->ratings);
    }

    public function forQuestion(VisitorAssessmentQuestion $question): int
    {
        $id = (int) $question->getKey();

        if (! array_key_exists($id, $this->ratings)) {
            throw new InvalidArgumentException(
                "This rating sheet holds no rating for question {$id}."
            );
        }

        return $this->ratings[$id];
    }

    /**
     * Accept an integer, or the numeric string an HTML form sends for one.
     * Refuse everything else rather than casting it.
     */
    private static function integer(mixed $value, int $position): int
    {
        if (is_int($value)) {
            return self::inRange($value, $position);
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return self::inRange((int) trim($value), $position);
        }

        throw new InvalidArgumentException(sprintf(
            'The rating for question %d must be a whole number from %d to %d; got [%s].',
            $position,
            ManufacturingHealthCheck::MINIMUM_RATING,
            ManufacturingHealthCheck::MAXIMUM_RATING,
            is_scalar($value) ? (string) $value : get_debug_type($value),
        ));
    }

    private static function inRange(int $value, int $position): int
    {
        if ($value < ManufacturingHealthCheck::MINIMUM_RATING || $value > ManufacturingHealthCheck::MAXIMUM_RATING) {
            throw new InvalidArgumentException(sprintf(
                'The rating for question %d must be from %d to %d; got %d.',
                $position,
                ManufacturingHealthCheck::MINIMUM_RATING,
                ManufacturingHealthCheck::MAXIMUM_RATING,
                $value,
            ));
        }

        return $value;
    }
}

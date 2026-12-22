<?php

declare(strict_types=1);

namespace Tests\Feature\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\RatingSheet;
use App\Models\VisitorAssessmentQuestion;
use Database\Seeders\ManufacturingHealthCheckSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "An integer from 0 to 5 for every question. Zero is valid. Missing is an
 * error."
 *
 * The distinction that matters most here is between NOUGHT and ABSENT. Nought
 * is "Not available" — a real statement about the business, and often the most
 * important answer on the form. Absent is a form that was not finished. If the
 * two ever collapse into one stored value, a report will confidently describe
 * a gap the visitor never reported.
 */
class RatingValidationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return Collection<int, VisitorAssessmentQuestion>
     */
    private function questions(): Collection
    {
        $this->seedAuthorization();
        $this->superAdmin();
        $this->seed(ManufacturingHealthCheckSeeder::class);

        return app(ManufacturingHealthCheck::class)->publishedVersion()->questions()->get();
    }

    /**
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return array<int, int>
     */
    private function complete(Collection $questions, int $rating = 3): array
    {
        return $questions
            ->mapWithKeys(fn (VisitorAssessmentQuestion $q): array => [(int) $q->getKey() => $rating])
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Nought is an answer
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function nought_is_a_valid_rating_for_every_question(): void
    {
        $questions = $this->questions();

        $sheet = RatingSheet::for($questions, $this->complete($questions, 0));

        $this->assertSame(35, $sheet->count());
        foreach ($questions as $question) {
            $this->assertSame(0, $sheet->forQuestion($question));
        }
    }

    #[Test]
    public function five_is_a_valid_rating_for_every_question(): void
    {
        $questions = $this->questions();

        $sheet = RatingSheet::for($questions, $this->complete($questions, 5));

        $this->assertSame(35, $sheet->count());
        foreach ($questions as $question) {
            $this->assertSame(5, $sheet->forQuestion($question));
        }
    }

    #[Test]
    #[DataProvider('everyValidRating')]
    public function every_point_on_the_scale_is_accepted(int $rating): void
    {
        $questions = $this->questions();

        $sheet = RatingSheet::for($questions, $this->complete($questions, $rating));

        $this->assertSame($rating, $sheet->forQuestion($questions->first()));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function everyValidRating(): array
    {
        return [
            '0 — Not available' => [0],
            '1 — Very poor' => [1],
            '2 — Needs major improvement' => [2],
            '3 — Average' => [3],
            '4 — Good' => [4],
            '5 — Excellent' => [5],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Missing is an error
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_missing_rating_is_refused_rather_than_defaulted_to_nought(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $dropped = $questions->firstWhere('position', 17);
        unset($ratings[(int) $dropped->getKey()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing a rating for question 17');

        RatingSheet::for($questions, $ratings);
    }

    #[Test]
    public function a_null_rating_is_refused(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[(int) $questions->firstWhere('position', 1)->getKey()] = null;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing a rating for question 1');

        RatingSheet::for($questions, $ratings);
    }

    #[Test]
    public function an_empty_string_is_refused_because_it_is_an_unanswered_radio_group(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[(int) $questions->firstWhere('position', 1)->getKey()] = '';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing a rating');

        RatingSheet::for($questions, $ratings);
    }

    #[Test]
    public function the_refusal_names_every_unanswered_question(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);

        foreach ([3, 11, 29] as $position) {
            unset($ratings[(int) $questions->firstWhere('position', $position)->getKey()]);
        }

        try {
            RatingSheet::for($questions, $ratings);
            $this->fail('An incomplete sheet should be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('questions 3, 11, 29', $e->getMessage());
            // The message explains the nought/blank distinction, because the
            // obvious "fix" for this error is to default the blank to nought.
            $this->assertStringContainsString('A blank is not nought', $e->getMessage());
        }
    }

    #[Test]
    public function an_entirely_empty_submission_is_refused(): void
    {
        $questions = $this->questions();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every question must be rated');

        RatingSheet::for($questions, []);
    }

    /*
    |--------------------------------------------------------------------------
    | Out of range, and not an integer
    |--------------------------------------------------------------------------
    */

    #[Test]
    #[DataProvider('outOfRange')]
    public function a_rating_outside_the_scale_is_refused(int $rating): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[(int) $questions->firstWhere('position', 1)->getKey()] = $rating;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be from 0 to 5');

        RatingSheet::for($questions, $ratings);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function outOfRange(): array
    {
        return [
            'minus one' => [-1],
            'six, one past the top' => [6],
            'ten' => [10],
            'a hundred' => [100],
        ];
    }

    #[Test]
    #[DataProvider('notAWholeNumber')]
    public function a_rating_that_is_not_a_whole_number_is_refused_rather_than_cast(mixed $rating): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[(int) $questions->firstWhere('position', 1)->getKey()] = $rating;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a whole number');

        RatingSheet::for($questions, $ratings);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function notAWholeNumber(): array
    {
        return [
            'a float' => [3.5],
            'a float that looks whole' => [3.0],
            'a decimal string' => ['3.5'],
            'a word' => ['three'],
            'a number with a suffix' => ['3abc'],
            'a boolean' => [true],
            'an array' => [[3]],
        ];
    }

    #[Test]
    public function the_numeric_string_an_html_form_sends_is_accepted_and_normalised(): void
    {
        $questions = $this->questions();
        $ratings = [];

        // Exactly what arrives from a set of radio inputs: every value a
        // string. That is transport, not imprecision.
        foreach ($questions as $question) {
            $ratings[(int) $question->getKey()] = '4';
        }

        $sheet = RatingSheet::for($questions, $ratings);

        $this->assertSame(4, $sheet->forQuestion($questions->first()));
        $this->assertSame([4], array_values(array_unique($sheet->all())));
    }

    #[Test]
    public function a_padded_numeric_string_is_accepted(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[(int) $questions->firstWhere('position', 1)->getKey()] = ' 2 ';

        $sheet = RatingSheet::for($questions, $ratings);

        $this->assertSame(2, $sheet->forQuestion($questions->firstWhere('position', 1)));
    }

    /*
    |--------------------------------------------------------------------------
    | Ratings that belong to no question of this version
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function a_rating_for_a_question_outside_this_version_is_refused(): void
    {
        $questions = $this->questions();
        $ratings = $this->complete($questions);
        $ratings[999999] = 5;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not part of this version');

        RatingSheet::for($questions, $ratings);
    }

    #[Test]
    public function a_sheet_cannot_be_built_without_the_questions_it_answers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No published health check version was resolved');

        RatingSheet::for(new Collection, [1 => 3]);
    }

    /*
    |--------------------------------------------------------------------------
    | The rule is stated once
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function the_validation_rules_offered_to_a_form_match_the_rule_the_sheet_enforces(): void
    {
        $questions = $this->questions();

        $rules = RatingSheet::validationRules($questions);

        $this->assertCount(35, $rules);

        foreach ($questions as $question) {
            $key = 'ratings.'.$question->getKey();

            $this->assertArrayHasKey($key, $rules);
            // required, not nullable: a blank is an error, and there is no
            // default, which is why nothing can preselect a rating.
            $this->assertSame(['required', 'integer', 'min:0', 'max:5'], $rules[$key]);
        }
    }

    #[Test]
    public function nothing_in_the_definition_supplies_a_default_rating(): void
    {
        $questions = $this->questions();

        // There is no column, constant or accessor that would give a question
        // a starting value, so a form has nothing to preselect from.
        foreach ($questions as $question) {
            $this->assertArrayNotHasKey('default_rating', $question->getAttributes());
            $this->assertArrayNotHasKey('rating', $question->getAttributes());
        }

        $this->assertFalse(defined(ManufacturingHealthCheck::class.'::DEFAULT_RATING'));
    }
}

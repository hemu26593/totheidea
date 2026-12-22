<?php

declare(strict_types=1);

namespace App\Http\Requests\Visitors;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\RatingSheet;
use App\Domain\Visitors\VisitorDetails;
use App\Models\VisitorAssessmentQuestion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;

/**
 * What a visitor is allowed to post to the public health check (ADR-020).
 *
 * authorize() RETURNS TRUE, AND THAT IS NOT A GAP. There is no actor to
 * authorize: this endpoint is reached by strangers by design, and what it
 * permits is fixed - create one assessment of your own. It reads nothing, it
 * accepts no id of an existing record, and there is no customer, enrolment,
 * grant or user anywhere in its input, so there is no scope for it to be
 * confined to. Compare the external form surface, where authorization is the
 * whole of the thing: there a token names one enrolment, and everything hangs
 * on proving it.
 *
 * THE RULES ARE NOT RESTATED HERE. The detail rules come from VisitorDetails
 * and the rating rules from RatingSheet, which are the same definitions the
 * domain enforces a second time when the assessment is recorded. This class
 * exists to turn a refusal into a field error next to the right question -
 * which a domain exception cannot do - not to be a second opinion about what
 * is valid. If the two ever disagreed, the domain would win and the visitor
 * would see a bare 500, so they are deliberately the same source.
 *
 * THE QUESTIONS COME FROM THE PUBLISHED VERSION, NEVER FROM THE REQUEST. The
 * keys iterated are the version's question ids; a posted id belonging to
 * nothing is simply not read, and a missing one is a missing answer.
 */
class SubmitHealthCheckRequest extends FormRequest
{
    /** @var Collection<int, VisitorAssessmentQuestion>|null */
    private ?Collection $questions = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(
            VisitorDetails::validationRules(),
            RatingSheet::validationRules($this->questions()),
            [
                /*
                 * The sitting this submission belongs to. Issued server-side
                 * when the form was rendered and echoed back in a hidden
                 * field, so that a double-tapped Submit and a retried POST are
                 * recognisably the same submission rather than two.
                 *
                 * REQUIRED, so that a form posted without one is a bug to fix
                 * rather than a silent second assessment. It authorises
                 * nothing, which is why its format is all that is checked.
                 */
                'submission_token' => ['required', 'string', 'size:32', 'regex:/^[0-9a-f]{32}$/'],
            ],
        );
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'visitor_name' => 'your name',
            'company_name' => 'your company name',
            'mobile' => 'your mobile / WhatsApp number',
            'email' => 'your email address',
        ];

        // "ratings.17" means nothing to a visitor. Question 12 does.
        foreach ($this->questions() as $question) {
            $attributes['ratings.'.$question->getKey()] = 'question '.$question->position;
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ratings.*.required' => 'Please choose a rating for :attribute. '
                .'Nought means "Not available", which is an answer — leaving it blank is not.',
            'ratings.*.integer' => 'Please choose one of the ratings offered for :attribute.',
            'ratings.*.min' => 'Please choose one of the ratings offered for :attribute.',
            'ratings.*.max' => 'Please choose one of the ratings offered for :attribute.',
            'submission_token.required' => 'Please reload the form and submit it again.',
            'submission_token.regex' => 'Please reload the form and submit it again.',
            'submission_token.size' => 'Please reload the form and submit it again.',
        ];
    }

    /**
     * The visitor's details, as the domain's own type.
     */
    public function details(): VisitorDetails
    {
        return new VisitorDetails(
            visitorName: (string) $this->validated('visitor_name'),
            companyName: (string) $this->validated('company_name'),
            mobile: (string) $this->validated('mobile'),
            email: (string) $this->validated('email'),
            city: $this->nullableString('city'),
            industry: $this->nullableString('industry'),
            annualTurnoverRange: $this->nullableString('annual_turnover_range'),
            employeeCount: $this->nullableInt('employee_count'),
            yearsInOperation: $this->nullableInt('years_in_operation'),
            // NOT taken from the request. The assessment date is the day the
            // server accepted it; a date a visitor could set is a date a
            // visitor could backdate.
            assessmentDate: null,
        );
    }

    /**
     * The ratings, keyed by question id.
     *
     * @return array<int, mixed>
     */
    public function ratings(): array
    {
        /** @var array<array-key, mixed> $ratings */
        $ratings = (array) $this->validated('ratings', []);

        $out = [];

        foreach ($ratings as $questionId => $rating) {
            $out[(int) $questionId] = $rating;
        }

        return $out;
    }

    public function submissionToken(): string
    {
        return (string) $this->validated('submission_token');
    }

    /**
     * @return Collection<int, VisitorAssessmentQuestion>
     */
    public function questions(): Collection
    {
        return $this->questions ??= app(ManufacturingHealthCheck::class)->publishedQuestions();
    }

    private function nullableString(string $key): ?string
    {
        $value = $this->validated($key);

        return $value === null ? null : (trim((string) $value) ?: null);
    }

    private function nullableInt(string $key): ?int
    {
        $value = $this->validated($key);

        return ($value === null || $value === '') ? null : (int) $value;
    }
}

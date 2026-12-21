<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The visitor's own details, field for field from the workbook's VISITOR
 * DETAILS block.
 *
 * A LEAD, NOT A CUSTOMER. There is no customer id, no enrolment, no batch and
 * no programme here, and nothing in this object can be turned into one. Which
 * is the point: the type itself is what stops a later screen treating a
 * visitor as a participant (ADR-019).
 *
 * FOUR FIELDS ARE REQUIRED, AND ONLY FOUR: name, company, mobile and email.
 * Those are what make the lead reachable and attributable - without them there
 * is nobody to send a report to and nothing to file it under. Everything else
 * in the block is optional, because the workbook marks nothing in it as
 * mandatory and a lead refused over a blank "Industry" is a lead lost for no
 * reason (ADR-020).
 *
 * Annual turnover is kept as free text because the source calls it a "Range"
 * and defines no buckets; employee count and years in operation are whole
 * numbers because the source names them as counts.
 */
final readonly class VisitorDetails
{
    public function __construct(
        public string $visitorName,
        public string $companyName,
        public string $mobile,
        public string $email,
        public ?string $city = null,
        public ?string $industry = null,
        public ?string $annualTurnoverRange = null,
        public ?int $employeeCount = null,
        public ?int $yearsInOperation = null,
        public ?Carbon $assessmentDate = null,
    ) {
        foreach ([
            'visitor name' => $visitorName,
            'company name' => $companyName,
            'mobile number' => $mobile,
            'email address' => $email,
        ] as $field => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("A visitor's {$field} is required.");
            }
        }

        if ($employeeCount !== null && $employeeCount < 0) {
            throw new InvalidArgumentException('Employee count cannot be negative.');
        }

        if ($yearsInOperation !== null && $yearsInOperation < 0) {
            throw new InvalidArgumentException('Years in operation cannot be negative.');
        }
    }

    /**
     * The attributes as the visitor_assessments table holds them.
     *
     * The assessment date defaults to today rather than being required: the
     * workbook has the visitor write the date they took it, and on a live form
     * that is the day they pressed submit.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'visitor_name' => trim($this->visitorName),
            'company_name' => trim($this->companyName),
            'mobile' => trim($this->mobile),
            'email' => trim($this->email),
            'city' => self::optional($this->city),
            'industry' => self::optional($this->industry),
            'annual_turnover_range' => self::optional($this->annualTurnoverRange),
            'employee_count' => $this->employeeCount,
            'years_in_operation' => $this->yearsInOperation,
            'assessment_date' => ($this->assessmentDate ?? Carbon::now())->toDateString(),
        ];
    }

    /**
     * Validation rules for a request carrying these details.
     *
     * Stated here beside the type they build, so the public form and any other
     * caller agree on the shape without restating it.
     *
     * @return array<string, array<int, string>>
     */
    public static function validationRules(): array
    {
        return [
            'visitor_name' => ['required', 'string', 'max:150'],
            'company_name' => ['required', 'string', 'max:150'],
            'mobile' => ['required', 'string', 'max:30'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'industry' => ['nullable', 'string', 'max:120'],
            'annual_turnover_range' => ['nullable', 'string', 'max:60'],
            'employee_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'years_in_operation' => ['nullable', 'integer', 'min:0', 'max:200'],
        ];
    }

    /**
     * A blank optional field is stored as NULL, never as an empty string.
     *
     * An HTML form posts an untouched text input as "", and two
     * representations of "not given" in one column means every later query has
     * to remember both.
     */
    private static function optional(?string $value): ?string
    {
        return $value === null ? null : (trim($value) ?: null);
    }
}

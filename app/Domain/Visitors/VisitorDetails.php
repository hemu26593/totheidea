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
 * Annual turnover is kept as free text because the source calls it a "Range"
 * and defines no buckets; employee count and years in operation are whole
 * numbers because the source names them as counts. Both are optional, because
 * the workbook marks nothing in this block as mandatory and refusing an
 * assessment over a blank turnover figure would lose the lead.
 */
final readonly class VisitorDetails
{
    public function __construct(
        public string $visitorName,
        public string $companyName,
        public string $mobile,
        public string $email,
        public string $city,
        public string $industry,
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
            'city' => $city,
            'industry' => $industry,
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
            'city' => trim($this->city),
            'industry' => trim($this->industry),
            'annual_turnover_range' => $this->annualTurnoverRange === null
                ? null
                : (trim($this->annualTurnoverRange) ?: null),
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
            'city' => ['required', 'string', 'max:100'],
            'industry' => ['required', 'string', 'max:120'],
            'annual_turnover_range' => ['nullable', 'string', 'max:60'],
            'employee_count' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'years_in_operation' => ['nullable', 'integer', 'min:0', 'max:200'],
        ];
    }
}

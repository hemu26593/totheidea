<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Scorecard;
use App\Domain\Visitors\ScoreLine;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Models\VisitorAssessment;
use App\Models\VisitorAssessmentQuestion;
use App\Models\VisitorAssessmentRating;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * EVERY NUMBER IN A VISITOR REPORT, AND THE ONLY PLACE EITHER EXPORT READS ONE
 * FROM (ADR-023).
 *
 * This is the snapshot that makes the whole pipeline honest. It is assembled
 * from the STORED scorecard - the figures as computed when the visitor
 * submitted, read back rather than recomputed - and written to
 * visitor_report_versions.figures before the model is called. From that point:
 *
 *   - the provider request is built from it, so the model is told the figures
 *     rather than asked for them;
 *   - the PDF reads it;
 *   - the PowerPoint reads it.
 *
 * So a PDF and a PowerPoint from one approved version cannot disagree, and
 * neither can disagree with the record. A language model has no path to a
 * number here: there is no numeric field anywhere in the narrative schema, and
 * nothing downstream would read one if there were.
 *
 * PERCENTAGES ARE DERIVED ON DEMAND AND NEVER STORED. ScoreLine::percentage()
 * rounds at the point of display, from the integer it was banded on, which is
 * the rule ADR-019 set and this class inherits rather than reinterprets.
 *
 * THE BUSINESS NAME LIVES HERE AND IS NEVER SENT TO A PROVIDER. It is added
 * locally, at render time, so a report reads as a report while the request
 * that produced its prose carried no identity at all. The same is true of the
 * assessment date, which is a fact about our records rather than an input to
 * interpretation.
 */
final readonly class VisitorReportFigures
{
    /**
     * @param  array<int, ScoreLine>  $departments  canonical department order
     * @param  array<int, ScoreLine>  $stages  canonical stage order
     * @param  array<int, array{ref: string, position: int, department: string, stage: string, text: string, rating: int}>  $questions
     * @param  array<string, string>  $profile  de-identified business context, blank values already dropped
     */
    public function __construct(
        public string $businessName,
        public string $assessmentDate,
        public string $instrumentTitle,
        public int $instrumentVersionNumber,
        public string $schemeVersion,
        public ScoreLine $overall,
        public array $departments,
        public array $stages,
        public array $questions,
        public array $profile,
        public string $caveat,
    ) {}

    /**
     * Assemble from records already resolved by the caller.
     *
     * It queries nothing. The assessment, its stored scorecard, its questions
     * and its ratings are all read by the service, inside the transaction that
     * records the attempt, so this is a pure mapping and can be exercised
     * without a database.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @param  Collection<int, VisitorAssessmentRating>  $ratings
     */
    public static function assemble(
        VisitorAssessment $assessment,
        Scorecard $scorecard,
        Collection $questions,
        Collection $ratings,
    ): self {
        $byQuestionId = $ratings->keyBy('visitor_assessment_question_id');

        $rows = [];

        foreach ($questions as $question) {
            $rating = $byQuestionId->get($question->getKey());

            if ($rating === null) {
                // Recording is one transaction: thirty-five ratings or none.
                // A gap here would mean the assessment itself is broken, and
                // interpreting a partial answer set is worse than refusing.
                throw new InvalidArgumentException(sprintf(
                    'Assessment %d has no rating for question %d. A report is never drafted from an '
                    .'incomplete answer set.',
                    (int) $assessment->getKey(),
                    (int) $question->getKey(),
                ));
            }

            $rows[] = [
                // The reference the narrative cites. Derived from the
                // question's POSITION in the instrument, never from its
                // database id: a report must be readable alongside a printed
                // questionnaire, and a primary key says nothing to anyone.
                'ref' => self::reference((int) $question->position),
                'position' => (int) $question->position,
                'department' => $question->department->value,
                'stage' => $question->stage->value,
                'text' => (string) $question->text,
                'rating' => (int) $rating->rating,
            ];
        }

        return new self(
            businessName: (string) $assessment->company_name,
            assessmentDate: $assessment->assessment_date?->format('Y-m-d')
                ?? $assessment->submitted_at?->format('Y-m-d')
                ?? '',
            instrumentTitle: (string) ($assessment->version?->title ?? ManufacturingHealthCheck::TITLE),
            instrumentVersionNumber: (int) ($assessment->version?->version_number ?? 1),
            schemeVersion: $scorecard->schemeVersion,
            overall: $scorecard->overall,
            departments: self::orderedDepartments($scorecard),
            stages: self::orderedStages($scorecard),
            questions: $rows,
            profile: self::profile($assessment),
            caveat: ManufacturingHealthCheck::CAVEAT,
        );
    }

    /**
     * How a narrative cites a question.
     */
    public static function reference(int $position): string
    {
        return 'Q'.$position;
    }

    /**
     * The position a reference names, or null if it is not a reference at all.
     */
    public static function positionOf(string $reference): ?int
    {
        if (preg_match('/^Q([1-9][0-9]{0,2})$/', trim($reference), $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Every question of one department, in instrument order.
     *
     * @return array<int, array{ref: string, position: int, department: string, stage: string, text: string, rating: int}>
     */
    /**
     * The assessment date as a reader should see it.
     *
     * It lives here rather than in either exporter because both print it and
     * they must print it the same way: the PDF and the PowerPoint are two
     * renderings of one approved report, and a reader comparing them should
     * not have to work out that 2026-12-21 and 21 Dec 2026 are the same day.
     */
    public function readableAssessmentDate(): string
    {
        $parts = explode('-', $this->assessmentDate);

        if (count($parts) !== 3) {
            return $this->assessmentDate;
        }

        $months = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

        return sprintf('%d %s %s', (int) $parts[2], $months[(int) $parts[1]] ?? $parts[1], $parts[0]);
    }

    public function questionsFor(string $department): array
    {
        return array_values(array_filter(
            $this->questions,
            static fn (array $row): bool => $row['department'] === $department,
        ));
    }

    /**
     * The references a narrative is allowed to cite for one department.
     *
     * @return array<int, string>
     */
    public function referencesFor(string $department): array
    {
        return array_map(
            static fn (array $row): string => $row['ref'],
            $this->questionsFor($department),
        );
    }

    public function departmentLine(string $department): ?ScoreLine
    {
        foreach ($this->departments as $line) {
            if ($line->dimension === $department) {
                return $line;
            }
        }

        return null;
    }

    public function stageLine(string $stage): ?ScoreLine
    {
        foreach ($this->stages as $line) {
            if ($line->dimension === $stage) {
                return $line;
            }
        }

        return null;
    }

    /**
     * The departments most in need of attention, weakest first, ties keeping
     * canonical order.
     *
     * Ordering only, exactly as Scorecard::departmentsWeakestFirst() is
     * ordering only: it names no priority of its own. The priority shown
     * against each department is the band the domain computed.
     *
     * @return array<int, ScoreLine>
     */
    public function departmentsWeakestFirst(): array
    {
        $lines = $this->departments;

        usort($lines, static fn (ScoreLine $a, ScoreLine $b): int => $a->raw <=> $b->raw);

        return $lines;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'business_name' => $this->businessName,
            'assessment_date' => $this->assessmentDate,
            'instrument_title' => $this->instrumentTitle,
            'instrument_version_number' => $this->instrumentVersionNumber,
            'scheme_version' => $this->schemeVersion,
            'overall' => self::lineToArray($this->overall),
            'departments' => array_map(self::lineToArray(...), $this->departments),
            'stages' => array_map(self::lineToArray(...), $this->stages),
            'questions' => $this->questions,
            'profile' => $this->profile,
            'caveat' => $this->caveat,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            businessName: (string) ($data['business_name'] ?? ''),
            assessmentDate: (string) ($data['assessment_date'] ?? ''),
            instrumentTitle: (string) ($data['instrument_title'] ?? ''),
            instrumentVersionNumber: (int) ($data['instrument_version_number'] ?? 1),
            schemeVersion: (string) ($data['scheme_version'] ?? ''),
            overall: self::lineFromArray((array) ($data['overall'] ?? [])),
            departments: array_map(self::lineFromArray(...), array_values((array) ($data['departments'] ?? []))),
            stages: array_map(self::lineFromArray(...), array_values((array) ($data['stages'] ?? []))),
            /** @phpstan-ignore-next-line shape is guaranteed by toArray() */
            questions: array_values((array) ($data['questions'] ?? [])),
            profile: array_map(strval(...), (array) ($data['profile'] ?? [])),
            caveat: (string) ($data['caveat'] ?? ManufacturingHealthCheck::CAVEAT),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function lineToArray(ScoreLine $line): array
    {
        return [
            'scope' => $line->scope,
            'dimension' => $line->dimension,
            'raw' => $line->raw,
            'max' => $line->max,
            'band' => $line->band,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function lineFromArray(array $data): ScoreLine
    {
        return new ScoreLine(
            scope: (string) ($data['scope'] ?? ''),
            dimension: isset($data['dimension']) ? (string) $data['dimension'] : null,
            raw: (int) ($data['raw'] ?? 0),
            max: (int) ($data['max'] ?? 0),
            band: (string) ($data['band'] ?? ''),
        );
    }

    /**
     * @return array<int, ScoreLine>
     */
    private static function orderedDepartments(Scorecard $scorecard): array
    {
        return array_values(array_map(
            static fn (HealthCheckDepartment $d): ScoreLine => $scorecard->department($d),
            HealthCheckDepartment::cases(),
        ));
    }

    /**
     * @return array<int, ScoreLine>
     */
    private static function orderedStages(Scorecard $scorecard): array
    {
        return array_values(array_map(
            static fn (ProductivityStage $s): ScoreLine => $scorecard->stage($s),
            ProductivityStage::cases(),
        ));
    }

    /**
     * The business context an interpretation legitimately needs, and nothing
     * that names anybody.
     *
     * Industry, size, turnover band and age genuinely change what advice is
     * sensible - a costing recommendation for a twelve-person job shop is not
     * the recommendation for a two-hundred-person plant - so they are carried.
     * Name, company, email, mobile, city and every database id are not, and
     * the city is excluded deliberately: it adds almost nothing to an
     * interpretation and, with an industry and a headcount beside it, narrows
     * a business down a great deal.
     *
     * Blank values are dropped rather than sent as empty strings, so the model
     * is never invited to reason about a field the visitor left alone.
     *
     * @return array<string, string>
     */
    private static function profile(VisitorAssessment $assessment): array
    {
        $profile = [
            'industry' => (string) ($assessment->industry ?? ''),
            'annual_turnover_range' => (string) ($assessment->annual_turnover_range ?? ''),
            'employee_count' => $assessment->employee_count === null
                ? ''
                : (string) $assessment->employee_count,
            'years_in_operation' => $assessment->years_in_operation === null
                ? ''
                : (string) $assessment->years_in_operation,
        ];

        return array_filter($profile, static fn (string $value): bool => trim($value) !== '');
    }
}

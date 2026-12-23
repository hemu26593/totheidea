<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

use App\Domain\Ai\SchemaValidator;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use App\Exceptions\AiSchemaValidationException;

/**
 * Model output is a PROPOSAL. This decides whether it may be shown to a
 * reviewer at all (ADR-023).
 *
 * TWO LAYERS, BECAUSE A SCHEMA CANNOT EXPRESS THE SECOND ONE.
 *
 *   1. SchemaValidator, reused unchanged. It decodes JSON and checks types,
 *      required properties, enums, counts and lengths, and refuses unknown
 *      properties. It evaluates nothing - output arrives as inert data and
 *      leaves as inert data.
 *
 *   2. The cross-checks here, which need the instrument to answer:
 *        - all seven departments present, each exactly once;
 *        - all five stages present, each exactly once;
 *        - every cited question reference exists in THIS assessment's version
 *          AND belongs to the department that cited it;
 *        - no invented money, ROI or benchmark anywhere in the prose.
 *
 * WHY CITATIONS ARE CHECKED AND NOT TRUSTED. A finding that cites Q14 under
 * Finance is a finding about a Production question filed under the wrong
 * heading - it reads as authoritative, a consultant takes it into a meeting,
 * and the business is asked about something it never answered that way. An
 * enum can constrain the department name; only the instrument can say which
 * questions are in it.
 *
 * WHY THE PROSE IS SCANNED. "Do not invent financial losses, ROI, or industry
 * benchmarks" is a rule, and a rule nothing enforces is a hope. The patterns
 * are deliberately NARROW - a currency symbol or code immediately followed by
 * digits, the literal ROI phrasings, and explicit benchmark comparisons -
 * because the cost of a false positive is a failed draft an operator must
 * retry, and the cost of a false negative is a fabricated figure in a
 * consultant's hands. Ordinary advice about costing, margins or measurement
 * contains none of these.
 *
 * A REFUSAL IS NOT AN ERROR PAGE. It settles the draft as `failed` with the
 * reason, which is what the Retry button on the detail screen is for.
 */
class VisitorReportValidator
{
    public function __construct(private readonly SchemaValidator $schema) {}

    /**
     * Patterns that mean a figure was invented.
     *
     * Each entry is [regex, what it caught] and the description is what an
     * operator reads on the failed draft, so it has to say what to do.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const FABRICATION_PATTERNS = [
        // A currency symbol or code immediately in front of a number: the
        // shape of a made-up amount. "cost per unit" and "margin" are fine.
        ['/(?:₹|\$|€|£|¥)\s*[0-9]/u', 'a currency amount'],
        ['/\b(?:INR|USD|EUR|GBP|Rs\.?)\s*[0-9]/iu', 'a currency amount'],
        ['/\b(?:lakh|lakhs|crore|crores)\b/iu', 'a currency amount'],
        // Payback and return claims.
        ['/\bROI\b/u', 'a return-on-investment claim'],
        ['/\breturn on investment\b/iu', 'a return-on-investment claim'],
        ['/\bpayback period\b/iu', 'a payback claim'],
        // Comparisons against data this report does not have.
        ['/\bindustry (?:average|benchmark|standard|norm|median)s?\b/iu', 'an industry benchmark'],
        ['/\bbenchmark(?:ed|ing)? against\b/iu', 'an industry benchmark'],
        ['/\b(?:top|bottom) [0-9]+\s*%/u', 'a percentile claim'],
        ['/\bpercentile\b/iu', 'a percentile claim'],
        ['/\bmost manufacturers\b/iu', 'a peer-group comparison'],
    ];

    /**
     * Decode, validate, cross-check, and return the narrative.
     *
     * @param  array<string, mixed>  $schema  the declared output shape
     *
     * @throws AiSchemaValidationException
     */
    public function validate(string $rawOutput, array $schema, VisitorReportFigures $figures): VisitorReportNarrative
    {
        $decoded = $this->schema->validate($rawOutput, $schema);

        $narrative = VisitorReportNarrative::fromArray($decoded);

        $violations = array_merge(
            $this->checkDepartments($narrative),
            $this->checkStages($narrative),
            $this->checkCitations($narrative, $figures),
            $this->checkPriorityEvidence($narrative, $figures),
            $this->checkForInventedFigures($narrative),
        );

        if ($violations !== []) {
            throw AiSchemaValidationException::withViolations($violations);
        }

        return $narrative;
    }

    /**
     * Seven departments, each exactly once, all canonical.
     *
     * The schema already constrains each name to the enum and the array to
     * exactly seven items, so the only failure left is a repeat - which would
     * silently leave one department unwritten while the count still looked
     * right.
     *
     * @return array<int, string>
     */
    private function checkDepartments(VisitorReportNarrative $narrative): array
    {
        $named = array_map(
            static fn (array $block): string => (string) ($block['department'] ?? ''),
            $narrative->departments,
        );

        $violations = [];

        foreach (HealthCheckDepartment::cases() as $department) {
            $count = count(array_keys($named, $department->value, true));

            if ($count === 1) {
                continue;
            }

            $violations[] = $count === 0
                ? sprintf('$.departments: no block for [%s]', $department->value)
                : sprintf('$.departments: [%s] appears %d times', $department->value, $count);
        }

        return $violations;
    }

    /**
     * @return array<int, string>
     */
    private function checkStages(VisitorReportNarrative $narrative): array
    {
        $named = array_map(
            static fn (array $block): string => (string) ($block['stage'] ?? ''),
            $narrative->stages,
        );

        $violations = [];

        foreach (ProductivityStage::cases() as $stage) {
            $count = count(array_keys($named, $stage->value, true));

            if ($count === 1) {
                continue;
            }

            $violations[] = $count === 0
                ? sprintf('$.stages: no block for [%s]', $stage->value)
                : sprintf('$.stages: [%s] appears %d times', $stage->value, $count);
        }

        return $violations;
    }

    /**
     * Every citation names a real question OF THAT DEPARTMENT.
     *
     * @return array<int, string>
     */
    private function checkCitations(VisitorReportNarrative $narrative, VisitorReportFigures $figures): array
    {
        $violations = [];

        foreach ($narrative->departments as $block) {
            $department = (string) ($block['department'] ?? '');
            $permitted = $figures->referencesFor($department);

            foreach ((array) ($block['findings'] ?? []) as $index => $finding) {
                $refs = (array) ($finding['question_refs'] ?? []);

                foreach ($refs as $ref) {
                    $reference = trim((string) $ref);
                    $path = sprintf('$.departments[%s].findings[%s].question_refs', $department, (string) $index);

                    if (VisitorReportFigures::positionOf($reference) === null) {
                        $violations[] = sprintf(
                            '%s: [%s] is not a question reference. Expected the form Q1 to Q%d.',
                            $path,
                            $reference,
                            count($figures->questions),
                        );

                        continue;
                    }

                    if (in_array($reference, $permitted, true)) {
                        continue;
                    }

                    // Distinguish "no such question" from "that question is in
                    // another department", because they are different prompt
                    // problems and an operator reading the failure should be
                    // able to tell which.
                    $existsElsewhere = false;

                    foreach ($figures->questions as $row) {
                        if ($row['ref'] === $reference) {
                            $existsElsewhere = true;
                            $violations[] = sprintf(
                                '%s: [%s] belongs to [%s], not [%s]. A finding may only cite questions '
                                .'of its own department.',
                                $path,
                                $reference,
                                $row['department'],
                                $department,
                            );

                            break;
                        }
                    }

                    if (! $existsElsewhere) {
                        $violations[] = sprintf(
                            '%s: [%s] is not a question of this assessment version.',
                            $path,
                            $reference,
                        );
                    }
                }
            }
        }

        return $violations;
    }

    /**
     * A priority's evidence names real questions OF THIS ASSESSMENT.
     *
     * Separate from checkCitations() because the rule is deliberately
     * different. A department finding may only cite its own department's
     * questions - a Finance finding citing a Production question is filed under
     * the wrong heading. A PRIORITY is allowed to cite anything, because the
     * most useful priorities usually sit across two departments: costing
     * discipline that shows up in both Finance and Inventory is one problem,
     * not two. So this checks existence and nothing about ownership.
     *
     * What it will not accept is a reference to a question this version does
     * not have. An invented reference under a priority is the most damaging
     * kind: it is the part a consultant reads out first, and "as you said in
     * Q31" about a question nobody was asked ends the conversation.
     *
     * Absent evidence_refs is not a violation here. The schema requires the
     * field on a new draft, so a missing one has already failed layer 1; a
     * report approved before the field existed is never revalidated.
     *
     * @return array<int, string>
     */
    private function checkPriorityEvidence(VisitorReportNarrative $narrative, VisitorReportFigures $figures): array
    {
        $violations = [];

        $known = array_map(
            static fn (array $row): string => (string) $row['ref'],
            $figures->questions,
        );

        foreach ($narrative->consultationPriorities as $index => $block) {
            if (! isset($block['evidence_refs'])) {
                continue;
            }

            $path = sprintf('$.consultation_priorities[%s].evidence_refs', (string) $index);

            foreach ((array) $block['evidence_refs'] as $ref) {
                $reference = trim((string) $ref);

                if (VisitorReportFigures::positionOf($reference) === null) {
                    $violations[] = sprintf(
                        '%s: [%s] is not a question reference. Expected the form Q1 to Q%d.',
                        $path,
                        $reference,
                        count($figures->questions),
                    );

                    continue;
                }

                if (! in_array($reference, $known, true)) {
                    $violations[] = sprintf(
                        '%s: [%s] is not a question of this assessment version.',
                        $path,
                        $reference,
                    );
                }
            }
        }

        return $violations;
    }

    /**
     * No money, no ROI, no benchmark - anywhere.
     *
     * @return array<int, string>
     */
    private function checkForInventedFigures(VisitorReportNarrative $narrative): array
    {
        $violations = [];

        foreach ($narrative->allText() as $path => $text) {
            if (trim($text) === '') {
                continue;
            }

            foreach (self::FABRICATION_PATTERNS as [$pattern, $description]) {
                if (preg_match($pattern, $text) !== 1) {
                    continue;
                }

                $violations[] = sprintf(
                    '$.%s: contains %s. The report states no figure the system did not calculate, '
                    .'and has no benchmark data to compare against.',
                    $path,
                    $description,
                );

                // One violation per field is enough to fail it, and listing
                // every pattern a sentence trips would bury the reason.
                break;
            }
        }

        return $violations;
    }
}

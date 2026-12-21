<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

/**
 * The written interpretation of one assessment, after it has been validated
 * (ADR-023).
 *
 * CONSTRUCTED ONLY FROM VALIDATED CONTENT. VisitorReportValidator is the one
 * thing that builds it, and only once the schema check and the
 * question-reference cross-checks have both passed. So an exporter that holds
 * one of these does not have to wonder whether the seven departments are
 * present or whether a citation is real - if it exists, they are.
 *
 * IT HOLDS NO NUMBERS, because the schema it comes from has no numeric field.
 * Every figure a report shows comes from VisitorReportFigures. A narrative
 * describes; it does not measure.
 *
 * PLAIN ARRAYS INSIDE, ON PURPOSE. This is the shape stored in
 * visitor_report_versions.content and read back on every download, so it has
 * to round-trip through JSON exactly. Wrapping each finding in its own value
 * object would add four classes and a mapping layer to carry strings that are
 * already in the right shape.
 */
final readonly class VisitorReportNarrative
{
    /**
     * @param  array{headline: string, overview: string, strengths: array<int, string>, risks: array<int, string>}  $executiveSummary
     * @param  array<int, array{department: string, findings: array<int, array{observation: string, question_refs: array<int, string>}>, actions: array<int, array{action: string, why_now: string}>}>  $departments
     * @param  array<int, array{stage: string, summary: string}>  $stages
     * @param  array<int, array{question: string, why: string}>  $consultationPriorities
     */
    public function __construct(
        public array $executiveSummary,
        public array $departments,
        public array $stages,
        public array $consultationPriorities,
    ) {}

    /**
     * @param  array<string, mixed>  $content
     */
    public static function fromArray(array $content): self
    {
        /** @phpstan-ignore-next-line shapes are guaranteed by the validator */
        return new self(
            executiveSummary: (array) ($content['executive_summary'] ?? []),
            departments: array_values((array) ($content['departments'] ?? [])),
            stages: array_values((array) ($content['stages'] ?? [])),
            consultationPriorities: array_values((array) ($content['consultation_priorities'] ?? [])),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'executive_summary' => $this->executiveSummary,
            'departments' => $this->departments,
            'stages' => $this->stages,
            'consultation_priorities' => $this->consultationPriorities,
        ];
    }

    public function headline(): string
    {
        return (string) ($this->executiveSummary['headline'] ?? '');
    }

    public function overview(): string
    {
        return (string) ($this->executiveSummary['overview'] ?? '');
    }

    /**
     * @return array<int, string>
     */
    public function strengths(): array
    {
        return array_map(strval(...), (array) ($this->executiveSummary['strengths'] ?? []));
    }

    /**
     * @return array<int, string>
     */
    public function risks(): array
    {
        return array_map(strval(...), (array) ($this->executiveSummary['risks'] ?? []));
    }

    /**
     * The block for one department, looked up by its canonical name.
     *
     * Returns null rather than throwing: an exporter that renders the
     * departments in the FIGURES' canonical order, and looks each one up here,
     * cannot be made to print them in whatever order a model happened to
     * answer in.
     *
     * @return array{department: string, findings: array<int, array{observation: string, question_refs: array<int, string>}>, actions: array<int, array{action: string, why_now: string}>}|null
     */
    public function department(string $name): ?array
    {
        foreach ($this->departments as $block) {
            if (($block['department'] ?? null) === $name) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @return array{stage: string, summary: string}|null
     */
    public function stage(string $name): ?array
    {
        foreach ($this->stages as $block) {
            if (($block['stage'] ?? null) === $name) {
                return $block;
            }
        }

        return null;
    }

    /**
     * Every piece of model-written prose in this narrative, flattened.
     *
     * Used by the validator to apply the no-invented-figures checks to all of
     * it at once, so a rule cannot be enforced on the summary and quietly
     * skipped on a department's actions.
     *
     * @return array<string, string> path => text
     */
    public function allText(): array
    {
        $out = [
            'executive_summary.headline' => $this->headline(),
            'executive_summary.overview' => $this->overview(),
        ];

        foreach ($this->strengths() as $i => $text) {
            $out["executive_summary.strengths[{$i}]"] = $text;
        }

        foreach ($this->risks() as $i => $text) {
            $out["executive_summary.risks[{$i}]"] = $text;
        }

        foreach ($this->departments as $d => $block) {
            $name = (string) ($block['department'] ?? $d);

            foreach ((array) ($block['findings'] ?? []) as $f => $finding) {
                $out["departments[{$name}].findings[{$f}].observation"] = (string) ($finding['observation'] ?? '');
            }

            foreach ((array) ($block['actions'] ?? []) as $a => $action) {
                $out["departments[{$name}].actions[{$a}].action"] = (string) ($action['action'] ?? '');
                $out["departments[{$name}].actions[{$a}].why_now"] = (string) ($action['why_now'] ?? '');
            }
        }

        foreach ($this->stages as $block) {
            $name = (string) ($block['stage'] ?? '');
            $out["stages[{$name}].summary"] = (string) ($block['summary'] ?? '');
        }

        foreach ($this->consultationPriorities as $i => $block) {
            $out["consultation_priorities[{$i}].question"] = (string) ($block['question'] ?? '');
            $out["consultation_priorities[{$i}].why"] = (string) ($block['why'] ?? '');
        }

        return $out;
    }
}

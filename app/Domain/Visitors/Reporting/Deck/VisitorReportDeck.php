<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Deck;

use App\Domain\Visitors\HealthCheckQuestionLabels;
use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Domain\Visitors\Reporting\VisitorReportFigures;
use App\Domain\Visitors\Reporting\VisitorReportNarrative;
use App\Domain\Visitors\ScoreLine;
use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;

/**
 * ONE SHAPE, THREE RENDERERS: THE CRM PREVIEW, THE PDF AND THE POWERPOINT.
 *
 * Before this existed each surface read the raw arrays itself. The Blade
 * template walked `$version->content['departments']`, the PDF walked the
 * narrative, the deck walked it again, and each one decided for itself what to
 * do about a missing key. Three readings of one report is three chances to
 * disagree, and ADR-023 already records what that costs: the PowerPoint
 * printed `2026-12-21` where the PDF printed `21 Dec 2026`, because formatting
 * a date was done twice.
 *
 * So this is assembled once and every surface reads it. A figure that appears
 * on a slide, in the PDF and on screen is the same field of the same object,
 * which is what makes the parity tests meaningful rather than coincidental.
 *
 * IT COMPUTES NO SCORE. Every number comes from VisitorReportFigures, which is
 * the snapshot taken when the assessment was recorded. What this adds is
 * ARRANGEMENT: ranking, tie detection, picking the highest and lowest rated
 * question of a department, laying the 35 ratings out as a 7x5 grid. All of
 * that is comparison and ordering of integers the domain already produced - no
 * arithmetic enters here, and a percentage is still derived by ScoreLine at
 * the point of display.
 *
 * THE NARRATIVE IS OPTIONAL, AND SO ARE MOST OF ITS FIELDS.
 *
 * A deck can be built with no narrative at all: a draft that failed, or one
 * still queued, has figures but no prose, and the CRM preview shows the
 * scorecard for it rather than an empty panel. A deck can also be built from a
 * narrative approved before this format existed, which has findings and
 * actions but no discussion questions, owner roles or follow-up measures.
 *
 * In both cases the missing parts are NULL, and null means absent. Nothing
 * here substitutes a zero, an empty string or a plausible sentence. That
 * distinction is deliberate and load-bearing: a zero rating is a real answer a
 * business gave, and a report that cannot tell "they rated this 0" from "this
 * report predates the field" will eventually print one as the other.
 */
final readonly class VisitorReportDeck
{
    /**
     * @param  array<int, RankedDepartment>  $rankedDepartments  weakest first
     * @param  array<int, DepartmentSection>  $departments  canonical order
     * @param  array<int, ScoreLine>  $stages  canonical order
     * @param  array<string, string|null>  $stageSummaries  stage value => prose, null when absent
     * @param  array<int, PriorityAction>  $priorityActions
     * @param  array<int, QuestionRow>  $questions  all 35, instrument order
     * @param  array<int, string>  $strengths
     * @param  array<int, string>  $risks
     */
    private function __construct(
        public VisitorReportFigures $figures,
        public bool $hasNarrative,
        public ?string $headline,
        public ?string $overview,
        public array $strengths,
        public array $risks,
        public array $rankedDepartments,
        public array $departments,
        public array $stages,
        public array $stageSummaries,
        public array $priorityActions,
        public array $questions,
    ) {}

    /**
     * Assemble the deck. Queries nothing; a pure function of its inputs.
     */
    public static function build(
        VisitorReportFigures $figures,
        ?VisitorReportNarrative $narrative = null,
    ): self {
        $questions = self::questionRows($figures);

        return new self(
            figures: $figures,
            hasNarrative: $narrative !== null,
            headline: self::textOrNull($narrative?->headline()),
            overview: self::textOrNull($narrative?->overview()),
            strengths: $narrative?->strengths() ?? [],
            risks: $narrative?->risks() ?? [],
            rankedDepartments: self::rank($figures->departments),
            departments: self::sections($figures, $narrative, $questions),
            stages: $figures->stages,
            stageSummaries: self::stageSummaries($narrative),
            priorityActions: self::priorities($narrative),
            questions: $questions,
        );
    }

    // ---------------------------------------------------------------- facts

    public function businessName(): string
    {
        return $this->figures->businessName;
    }

    public function overall(): ScoreLine
    {
        return $this->figures->overall;
    }

    /**
     * The headline a slide leads with.
     *
     * Falls back to a statement of fact - never to invented enthusiasm - when
     * there is no narrative, so the title slide of a failed or pending draft
     * still says something true.
     */
    public function titleLine(): string
    {
        if ($this->headline !== null) {
            return $this->headline;
        }

        return sprintf(
            '%s: %d out of %d across seven departments',
            $this->figures->instrumentTitle,
            $this->figures->overall->raw,
            $this->figures->overall->max,
        );
    }

    /**
     * How many departments sit in each priority band.
     *
     * Counting, not scoring: the band on each line was computed by the domain.
     *
     * @return array<string, int> band => count, bands in the order they appear
     */
    public function departmentsByPriority(): array
    {
        $counts = [];

        foreach ($this->figures->departments as $line) {
            $counts[$line->band] = ($counts[$line->band] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * The weakest departments, and any tied with them.
     *
     * @return array<int, RankedDepartment>
     */
    public function weakest(int $count = 3): array
    {
        return array_slice($this->rankedDepartments, 0, max(0, $count));
    }

    /**
     * The strongest department, last in the weakest-first ranking.
     */
    public function strongestDepartment(): ?RankedDepartment
    {
        $ranked = $this->rankedDepartments;

        return $ranked === [] ? null : $ranked[count($ranked) - 1];
    }

    public function section(string $department): ?DepartmentSection
    {
        foreach ($this->departments as $section) {
            if ($section->name() === $department) {
                return $section;
            }
        }

        return null;
    }

    /**
     * The 7x5 grid, as rows of departments and columns of stages.
     *
     * Each cell is exactly ONE question, because the instrument carries one
     * question per department/stage pair and HealthCheckScorer refuses to
     * score anything else. So the heatmap is not an aggregate of anything - it
     * is the 35 individual ratings, laid out. Nothing is averaged, nothing is
     * rounded, and every cell can print its own exact 0-to-5 integer.
     *
     * @return array<int, array{department: string, cells: array<int, QuestionRow>}>
     */
    public function grid(): array
    {
        $rows = [];

        foreach (HealthCheckDepartment::cases() as $department) {
            $cells = [];

            foreach (ProductivityStage::cases() as $stage) {
                $cell = $this->cell($department->value, $stage->value);

                if ($cell !== null) {
                    $cells[] = $cell;
                }
            }

            $rows[] = ['department' => $department->value, 'cells' => $cells];
        }

        return $rows;
    }

    public function cell(string $department, string $stage): ?QuestionRow
    {
        foreach ($this->questions as $question) {
            if ($question->department === $department && $question->stage === $stage) {
                return $question;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function stageColumns(): array
    {
        return array_map(
            static fn (ProductivityStage $s): string => $s->value,
            ProductivityStage::cases(),
        );
    }

    // ------------------------------------------------------------- lineage

    /**
     * Whether this report carries every part of the current format.
     *
     * False for a report approved before the redesign. Both exports print one
     * line saying so, rather than rendering a deck full of gaps that reads
     * like a bug.
     */
    public function isCurrentFormat(): bool
    {
        if (! $this->hasNarrative) {
            return false;
        }

        foreach ($this->departments as $section) {
            if (! $section->isComplete()) {
                return false;
            }
        }

        foreach ($this->priorityActions as $action) {
            if (! $action->isComplete()) {
                return false;
            }
        }

        return $this->priorityActions !== [];
    }

    /**
     * The sentence an export prints when a historical report is rendered in
     * this layout. Empty when there is nothing to explain.
     */
    public function formatNote(): string
    {
        if ($this->isCurrentFormat()) {
            return '';
        }

        if (! $this->hasNarrative) {
            return 'No interpretation has been approved for this assessment yet. '
                .'The scores below are complete and final; the written sections are not present.';
        }

        return 'This report was approved before the current report format, so some written '
            .'sections are not available for it. The scores and ratings are complete and '
            .'unchanged. Nothing has been generated to fill the gaps.';
    }

    // -------------------------------------------------------------- builders

    /**
     * @return array<int, QuestionRow>
     */
    private static function questionRows(VisitorReportFigures $figures): array
    {
        $rows = [];

        foreach ($figures->questions as $row) {
            $department = (string) $row['department'];
            $stage = (string) $row['stage'];
            $ref = (string) $row['ref'];

            $rows[] = new QuestionRow(
                ref: $ref,
                position: (int) $row['position'],
                department: $department,
                stage: $stage,
                label: HealthCheckQuestionLabels::for($department, $stage, $ref),
                text: (string) $row['text'],
                rating: (int) $row['rating'],
                maxRating: ManufacturingHealthCheck::MAXIMUM_RATING,
            );
        }

        return $rows;
    }

    /**
     * Standard competition ranking, weakest first, ties sharing a rank.
     *
     * A department's rank is one more than the number of departments strictly
     * weaker than it. Two on the same score therefore get the same rank and
     * the next rank is skipped - the gap in the sequence is itself how a
     * reader sees that something was tied.
     *
     * @param  array<int, ScoreLine>  $departments
     * @return array<int, RankedDepartment>
     */
    private static function rank(array $departments): array
    {
        $ordered = $departments;

        // Canonical order already; the comparison only has to move unequal
        // scores past each other, and PHP's sort is stable, so equal scores
        // keep that canonical order rather than an arbitrary one.
        usort($ordered, static fn (ScoreLine $a, ScoreLine $b): int => $a->raw <=> $b->raw);

        $ranked = [];

        foreach ($ordered as $line) {
            $strictlyWeaker = 0;
            $tiedWith = [];

            foreach ($departments as $other) {
                if ($other->raw < $line->raw) {
                    $strictlyWeaker++;

                    continue;
                }

                if ($other->raw === $line->raw && $other->dimension !== $line->dimension) {
                    $tiedWith[] = (string) $other->dimension;
                }
            }

            $ranked[] = new RankedDepartment(
                line: $line,
                rank: $strictlyWeaker + 1,
                tiedWith: $tiedWith,
            );
        }

        return $ranked;
    }

    /**
     * @param  array<int, QuestionRow>  $allQuestions
     * @return array<int, DepartmentSection>
     */
    private static function sections(
        VisitorReportFigures $figures,
        ?VisitorReportNarrative $narrative,
        array $allQuestions,
    ): array {
        $sections = [];

        foreach ($figures->departments as $line) {
            $name = (string) $line->dimension;

            $questions = array_values(array_filter(
                $allQuestions,
                static fn (QuestionRow $q): bool => $q->department === $name,
            ));

            if ($questions === []) {
                continue;
            }

            $block = $narrative?->department($name);

            [$strongest, $strongestTies] = self::extreme($questions, true);
            [$gap, $gapTies] = self::extreme($questions, false);

            $sections[] = new DepartmentSection(
                line: $line,
                questions: $questions,
                strongest: $strongest,
                strongestTiedWith: $strongestTies,
                gap: $gap,
                gapTiedWith: $gapTies,
                findings: self::findings($block),
                strengthNote: self::textOrNull($block['strength_note'] ?? null),
                gapNote: self::textOrNull($block['gap_note'] ?? null),
                discussionQuestion: self::textOrNull($block['discussion_question'] ?? null),
                nextAction: self::textOrNull(self::firstActionField($block, 'action')),
                nextActionWhyNow: self::textOrNull(self::firstActionField($block, 'why_now')),
            );
        }

        return $sections;
    }

    /**
     * The highest- or lowest-rated question of a department, and the others
     * sharing that rating.
     *
     * The questions arrive in canonical stage order, so the one returned is
     * the first in that order among those sharing the extreme rating - a
     * deterministic choice that both renderers make identically. The ties are
     * returned beside it precisely so that choice is never mistaken for a
     * judgement that this question matters more than the others.
     *
     * @param  array<int, QuestionRow>  $questions
     * @return array{0: QuestionRow, 1: array<int, string>}
     */
    private static function extreme(array $questions, bool $highest): array
    {
        $best = $questions[0];

        foreach ($questions as $question) {
            $better = $highest
                ? $question->rating > $best->rating
                : $question->rating < $best->rating;

            if ($better) {
                $best = $question;
            }
        }

        $tied = [];

        foreach ($questions as $question) {
            if ($question->rating === $best->rating && $question->ref !== $best->ref) {
                $tied[] = $question->displayLabel();
            }
        }

        return [$best, $tied];
    }

    /**
     * @param  array<string, mixed>|null  $block
     * @return array<int, Finding>
     */
    private static function findings(?array $block): array
    {
        $findings = [];

        foreach ((array) ($block['findings'] ?? []) as $finding) {
            $observation = self::textOrNull($finding['observation'] ?? null);

            if ($observation === null) {
                continue;
            }

            $findings[] = new Finding(
                observation: $observation,
                questionRefs: array_values(array_map(
                    static fn ($ref): string => trim((string) $ref),
                    (array) ($finding['question_refs'] ?? []),
                )),
            );
        }

        return $findings;
    }

    /**
     * The first action of a department block.
     *
     * The narrative may carry up to four; a slide shows one. The first is the
     * model's own ordering, which the instructions ask it to put most
     * important first, and taking the first is the only choice here that does
     * not require ranking prose - which nothing in this application is in a
     * position to do.
     *
     * @param  array<string, mixed>|null  $block
     */
    private static function firstActionField(?array $block, string $field): ?string
    {
        $actions = array_values((array) ($block['actions'] ?? []));

        if ($actions === []) {
            return null;
        }

        return isset($actions[0][$field]) ? (string) $actions[0][$field] : null;
    }

    /**
     * @return array<string, string|null>
     */
    private static function stageSummaries(?VisitorReportNarrative $narrative): array
    {
        $summaries = [];

        foreach (ProductivityStage::cases() as $stage) {
            $block = $narrative?->stage($stage->value);
            $summaries[$stage->value] = self::textOrNull($block['summary'] ?? null);
        }

        return $summaries;
    }

    /**
     * The three prioritised actions the report ends on.
     *
     * The narrative schema permits more; a deck shows three, because the brief
     * asks for three and because a consultant with eight priorities has none.
     * They are taken in the model's own order, which the instructions ask it to
     * put hardest and most useful first.
     *
     * @return array<int, PriorityAction>
     */
    private static function priorities(?VisitorReportNarrative $narrative): array
    {
        if ($narrative === null) {
            return [];
        }

        $actions = [];

        foreach (array_slice($narrative->consultationPriorities, 0, 3) as $block) {
            $question = self::textOrNull($block['question'] ?? null);

            if ($question === null) {
                continue;
            }

            $actions[] = new PriorityAction(
                question: $question,
                why: (string) ($block['why'] ?? ''),
                evidenceRefs: array_values(array_map(
                    static fn ($ref): string => trim((string) $ref),
                    (array) ($block['evidence_refs'] ?? []),
                )),
                ownerRole: self::textOrNull($block['owner_role'] ?? null),
                firstStep: self::textOrNull($block['first_step'] ?? null),
                followUpMeasure: self::textOrNull($block['follow_up_measure'] ?? null),
            );
        }

        return $actions;
    }

    /**
     * Absent and blank are the same thing, and both are null.
     *
     * A field the model never answered and a field it answered with spaces are
     * equally unprintable, and collapsing them here means every renderer can
     * ask one question - is it null? - rather than each inventing its own
     * emptiness check.
     */
    private static function textOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

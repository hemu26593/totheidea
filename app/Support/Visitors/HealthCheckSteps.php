<?php

declare(strict_types=1);

namespace App\Support\Visitors;

use App\Domain\Visitors\VisitorDetails;
use App\Models\VisitorAssessmentQuestion;
use Illuminate\Support\Collection;
use Illuminate\Support\MessageBag;

/**
 * The shape of the public form: one details step, then one step per
 * department.
 *
 * WHY THIS IS NOT IN THE VIEW. Grouping thirty-five questions into steps and
 * working out which step a validation error belongs to are both decisions, and
 * a decision in a Blade template is a decision nothing can test. Here they are
 * two pure functions over data the caller already has.
 *
 * WHY IT IS NOT IN THE DOMAIN EITHER. There is no such thing as a "step" in
 * the instrument - the Manufacturing Business Health Check is thirty-five
 * questions in seven departments, and the scorer neither knows nor cares that
 * a phone shows them eight screens at a time. Steps are a property of this one
 * form. If the form became a single page again tomorrow, nothing in
 * app/Domain would change.
 *
 * THE ORDER IS THE INSTRUMENT'S ORDER, taken from the questions as they come
 * out of the published version - never re-sorted here. ManufacturingHealthCheck
 * is explicit that the order is canonical and that reordering it reorders the
 * instrument, so this class preserves first-appearance order rather than
 * imposing one of its own.
 */
final class HealthCheckSteps
{
    /** The details step always sits first and is not a department. */
    public const DETAILS = 0;

    /**
     * Group the published questions into the steps the form shows.
     *
     * @param  Collection<int, VisitorAssessmentQuestion>  $questions
     * @return list<array{
     *     index: int, department: string, slug: string, accent: string,
     *     icon: string, questions: list<VisitorAssessmentQuestion>
     * }>
     */
    public static function build(Collection $questions): array
    {
        $steps = [];

        foreach ($questions as $question) {
            $department = $question->department->value;

            if (! isset($steps[$department])) {
                $style = DepartmentStyle::for($question->department);

                $steps[$department] = [
                    // Filled in below: a department's number is its position
                    // among the departments that actually have questions, so
                    // "Department 3 of 7" cannot drift from what is on screen.
                    'index' => 0,
                    'department' => $department,
                    'slug' => $style['slug'],
                    'accent' => $style['accent'],
                    'icon' => $style['icon'],
                    'questions' => [],
                ];
            }

            $steps[$department]['questions'][] = $question;
        }

        $ordered = array_values($steps);

        foreach ($ordered as $position => $step) {
            // +1 because the details step is index 0.
            $ordered[$position]['index'] = $position + 1;
        }

        return $ordered;
    }

    /**
     * The step that must be reopened after a refusal.
     *
     * A visitor who misses one rating in Quality Control should land back in
     * Quality Control, not at the top of a form they have already filled in.
     * Details errors win, because an invalid email is worth fixing before the
     * answers it is attached to.
     *
     * Returns the details step when nothing matches, which is also the right
     * answer for a fresh form.
     *
     * @param  list<array{index: int, questions: list<VisitorAssessmentQuestion>, ...}>  $steps
     */
    public static function firstStepWithError(array $steps, MessageBag $errors): int
    {
        if ($errors->isEmpty()) {
            return self::DETAILS;
        }

        foreach (array_keys(VisitorDetails::validationRules()) as $field) {
            if ($errors->has($field)) {
                return self::DETAILS;
            }
        }

        foreach ($steps as $step) {
            foreach ($step['questions'] as $question) {
                if ($errors->has('ratings.'.$question->getKey())) {
                    return $step['index'];
                }
            }
        }

        // A submission_token refusal, or anything else with no step of its
        // own: the details step is where the summary is read.
        return self::DETAILS;
    }
}

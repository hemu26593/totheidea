<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use App\Enums\HealthCheckDepartment;
use App\Enums\ProductivityStage;
use RuntimeException;

/**
 * A SHORT NAME FOR EACH OF THE THIRTY-FIVE QUESTIONS, FOR PLACES THE FULL
 * SENTENCE WILL NOT FIT.
 *
 * A department slide shows five ratings. The questions themselves run to
 * twenty-five words each - "Do you regularly review product-wise costing,
 * pricing, gross margins and operating expenses?" - and five of those on one
 * slide is a wall of text nobody reads from the back of a room. So each
 * question also has a two-to-four word label, and the full wording is printed
 * in the reference section of both exports, where a reader who wants the exact
 * question can find it.
 *
 * EVERY LABEL IS A CONDENSATION OF THE CLIENT'S OWN WORDING. Nothing here
 * introduces a concept the question does not ask about: "Product costing &
 * margins" is the question above, shortened. They are reference content, like
 * the questions, and they are not a model's work - a label that drifted
 * between drafts would make two reports of the same business disagree about
 * what was asked.
 *
 * KEYED BY DEPARTMENT AND STAGE, NOT BY POSITION OR BY ID.
 *
 * The instrument is a 7x5 grid with exactly one question per pair - the scorer
 * refuses to score anything else - so the pair is what identifies a question.
 * Keying by position would break the moment a version numbered them
 * differently, and keying by database id would mean a label could only ever be
 * found for questions that happen to be in this database.
 *
 * This matters for a REPORT THAT ALREADY EXISTS. An assessment taken months
 * ago, against a published version whose rows must never be edited (ADR-019),
 * still resolves a label for every one of its questions, because the lookup
 * needs nothing from those rows but the department and the stage they already
 * carry. No migration, no backfill, and no edit to a published instrument.
 */
final class HealthCheckQuestionLabels
{
    /**
     * @var array<string, array<string, string>> department value => stage value => label
     */
    private const LABELS = [
        'Finance & Profitability' => [
            'Planning' => 'Annual budget & targets',
            'Enabling' => 'Finance team & systems',
            'Execution' => 'Product costing & margins',
            'Monitoring' => 'Monthly financial dashboard',
            'Controlling' => 'Cost & cash correction',
        ],
        'Marketing & Sales' => [
            'Planning' => 'Documented sales strategy',
            'Enabling' => 'Sales team & CRM',
            'Execution' => 'Lead generation & follow-up',
            'Monitoring' => 'Enquiry & conversion tracking',
            'Controlling' => 'Lost-order analysis',
        ],
        'HR & Team Productivity' => [
            'Planning' => 'Structure & job clarity',
            'Enabling' => 'Recruitment & training',
            'Execution' => 'SOP adherence',
            'Monitoring' => 'Productivity KPIs',
            'Controlling' => 'Performance reviews',
        ],
        'Production & Operations' => [
            'Planning' => 'Production planning',
            'Enabling' => 'Capacity & resources',
            'Execution' => 'Schedule adherence',
            'Monitoring' => 'Output & downtime tracking',
            'Controlling' => 'Bottleneck correction',
        ],
        'Inventory & Purchase Management' => [
            'Planning' => 'Purchase planning',
            'Enabling' => 'Vendors & stock norms',
            'Execution' => 'Transaction discipline',
            'Monitoring' => 'Stock accuracy & ageing',
            'Controlling' => 'Excess & dead stock control',
        ],
        'Quality Control' => [
            'Planning' => 'Quality standards',
            'Enabling' => 'Inspection capability',
            'Execution' => 'Stage-wise inspection',
            'Monitoring' => 'Defect & complaint tracking',
            'Controlling' => 'Root cause & CAPA',
        ],
        'Business Autopilot Systems' => [
            'Planning' => 'Owner-independent processes',
            'Enabling' => 'Delegation & SOPs',
            'Execution' => 'Routine decisions delegated',
            'Monitoring' => 'MIS & dashboards',
            'Controlling' => 'Runs without the owner',
        ],
    ];

    /**
     * The label for one question.
     *
     * Falls back to the question's own reference rather than throwing or
     * inventing a name: a report for an instrument this map has not caught up
     * with should print "Q12" beside the rating, which is accurate and sends
     * the reader to the reference section, instead of failing a download.
     */
    public static function for(string $department, string $stage, string $fallback = ''): string
    {
        return self::LABELS[$department][$stage] ?? $fallback;
    }

    /**
     * Whether the map has a label for a pair.
     */
    public static function has(string $department, string $stage): bool
    {
        return isset(self::LABELS[$department][$stage]);
    }

    /**
     * Every label, for the tests that assert the map covers the instrument.
     *
     * @return array<string, array<string, string>>
     */
    public static function all(): array
    {
        return self::LABELS;
    }

    /**
     * Fail loudly if the map and the canonical vocabulary have drifted apart.
     *
     * Called by the test suite rather than at runtime: a missing label degrades
     * to a question reference and must never take a download down, but it is
     * still a defect and should be caught in CI.
     */
    public static function assertCoversTheInstrument(): void
    {
        foreach (HealthCheckDepartment::cases() as $department) {
            foreach (ProductivityStage::cases() as $stage) {
                if (! self::has($department->value, $stage->value)) {
                    throw new RuntimeException(sprintf(
                        'No short label for %s / %s. Every question of the instrument needs one, '
                        .'because a department slide shows labels and not full sentences.',
                        $department->value,
                        $stage->value,
                    ));
                }
            }
        }

        foreach (self::LABELS as $department => $stages) {
            if (HealthCheckDepartment::tryFrom($department) === null) {
                throw new RuntimeException(sprintf(
                    'The label map names [%s], which is not a department of the instrument.',
                    $department,
                ));
            }

            foreach (array_keys($stages) as $stage) {
                if (ProductivityStage::tryFrom((string) $stage) === null) {
                    throw new RuntimeException(sprintf(
                        'The label map names stage [%s] under [%s], which is not a stage of the '
                        .'instrument.',
                        (string) $stage,
                        $department,
                    ));
                }
            }
        }
    }
}

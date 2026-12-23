<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * WHERE A PIECE OF A REPORT CAME FROM, SAID ON THE PAGE.
 *
 * A consultant reads a deck in a meeting and acts on it. Three different kinds
 * of statement sit side by side in that deck and a reader cannot tell them
 * apart by tone:
 *
 *   - "Finance scored 11 out of 25" is arithmetic this application did. It is
 *     reproducible and it is not an opinion.
 *   - "Budgeting is running ahead of costing discipline" is a reading of those
 *     numbers written by a language model. It is useful and it can be wrong.
 *   - "Review product margins monthly" is a target somebody is being asked to
 *     adopt. Nothing has measured it yet; it is a proposal.
 *
 * Printing all three in the same voice is how a proposal gets quoted back as a
 * finding. So every block in the deck carries one of these, both exports show
 * a key, and the department sections and priority actions label their parts.
 *
 * This is a labelling vocabulary, not a trust level. Calculated does not mean
 * "true" - it means "we computed it from the answers given, and the answers are
 * self-reported".
 */
enum ReportElementSource: string
{
    /**
     * Computed by HealthCheckScorer from the stored ratings. Every score,
     * denominator, percentage, band, priority and ranking.
     */
    case Calculated = 'calculated';

    /**
     * Written by the configured AI provider from those figures, then
     * schema-validated and citation-checked. Prose only - it carries no
     * figure, because the schema has nowhere to put one.
     */
    case Interpretation = 'interpretation';

    /**
     * A target or next step being proposed to the business. Not a measurement,
     * and not yet agreed with anybody.
     */
    case ProposedTarget = 'proposed_target';

    /**
     * The short word that appears next to a block.
     */
    public function label(): string
    {
        return match ($this) {
            self::Calculated => 'Calculated',
            self::Interpretation => 'Interpretation',
            self::ProposedTarget => 'Proposed',
        };
    }

    /**
     * The line the key prints, once, on both exports.
     */
    public function legend(): string
    {
        return match ($this) {
            self::Calculated => 'Calculated — scored by this system from the ratings given.',
            self::Interpretation => 'Interpretation — written by AI from those scores, reviewed and approved by a person.',
            self::ProposedTarget => 'Proposed — a suggested next step or target, not a measurement.',
        };
    }

    /**
     * The key, in the order it reads.
     *
     * @return array<int, self>
     */
    public static function legendOrder(): array
    {
        return [self::Calculated, self::Interpretation, self::ProposedTarget];
    }
}

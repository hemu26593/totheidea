<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a person concluded about a possible repeat assessment (ADR-020).
 *
 * TWO CASES, AND NO THIRD. "Nobody has looked yet" is the ABSENCE of a review
 * row, not a value here: a pending case has no decider, no timestamp and
 * nothing to audit, so representing it as a decision would mean every
 * near-match carrying a row that asserts nothing.
 *
 * Neither case changes an assessment. Confirming records that two leads are
 * the same business; it does not merge them, rewrite either one, or alter a
 * single rating or score.
 */
enum VisitorMatchDecision: string
{
    /** The two assessments are the same business. */
    case Confirmed = 'confirmed';

    /** They are not - two people at one company, most often. */
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Confirmed => 'Confirmed as the same business',
            self::Dismissed => 'Not the same business',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

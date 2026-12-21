<?php

declare(strict_types=1);

namespace App\Enums;

use InvalidArgumentException;

/**
 * How one management stage reads across the whole business, out of 35.
 *
 * TRANSCRIBED, NOT INVENTED. The thresholds are the workbook's own Dashboard
 * formula, column D of the FIVE-STAGE MANAGEMENT SCORES block:
 *
 *   IF(B22<14,"Needs attention",IF(B22<25,"Improve consistency","Strong"))
 *
 * which is 0–13 Needs attention, 14–24 Improve consistency and 25–35 Strong.
 *
 * A STAGE TOTAL SPANS ALL SEVEN DEPARTMENTS — one question each — which is why
 * its denominator is 35 and not 25. Scoring a stage against 25, or a
 * department against 35, is the single easiest mistake to make here and is
 * what the mixed-answer fixtures in the test suite exist to catch.
 *
 * Banded on the integer total, never on a percentage. See HealthBand.
 */
enum StageInterpretation: string
{
    case NeedsAttention = 'Needs attention';
    case ImproveConsistency = 'Improve consistency';
    case Strong = 'Strong';

    /** The denominator: one question per department, seven departments. */
    public const MAXIMUM = 35;

    public static function fromScore(int $total): self
    {
        if ($total < 0 || $total > self::MAXIMUM) {
            throw new InvalidArgumentException(sprintf(
                'A stage total is between 0 and %d; got %d.',
                self::MAXIMUM,
                $total,
            ));
        }

        return match (true) {
            $total < 14 => self::NeedsAttention,
            $total < 25 => self::ImproveConsistency,
            default => self::Strong,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}

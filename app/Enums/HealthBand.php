<?php

declare(strict_types=1);

namespace App\Enums;

use InvalidArgumentException;

/**
 * The overall health band for a completed health check, out of 175.
 *
 * TRANSCRIBED, NOT INVENTED. The thresholds are the workbook's own Dashboard
 * formula, cell B7:
 *
 *   IF(B4<=35,"Critical",IF(B4<=70,"Weak",IF(B4<=105,"Developing",
 *     IF(B4<=140,"Good","Excellent"))))
 *
 * which is 0–35 Critical, 36–70 Weak, 71–105 Developing, 106–140 Good and
 * 141–175 Excellent. Unlike the heat-map bands the BMP side deliberately
 * refuses to guess (see ScoringService::bandFor), these ARE defined by the
 * client's own source file, so they are implemented rather than deferred.
 *
 * THE INPUT IS AN INTEGER TOTAL, never a percentage and never a rounded
 * figure. Every rating is an integer from 0 to 5 and every total is a sum of
 * them, so banding on the integer is exact; banding on a rounded percentage
 * would move the boundaries by up to half a point.
 *
 * Out-of-range totals are refused rather than clamped. A total above 175 or
 * below 0 means the caller summed the wrong thing, and silently returning
 * "Excellent" for it would hide the bug behind a plausible verdict.
 *
 * The workbook states plainly that these are "proposed internal assessment
 * bands, not industry benchmarks", and that they indicate self-reported system
 * maturity rather than an audit certification. Nothing here should be
 * presented as a certification.
 */
enum HealthBand: string
{
    case Critical = 'Critical';
    case Weak = 'Weak';
    case Developing = 'Developing';
    case Good = 'Good';
    case Excellent = 'Excellent';

    /** The denominator these bands are defined against: 35 questions x 5. */
    public const MAXIMUM = 175;

    public static function fromScore(int $total): self
    {
        if ($total < 0 || $total > self::MAXIMUM) {
            throw new InvalidArgumentException(sprintf(
                'An overall health check total is between 0 and %d; got %d.',
                self::MAXIMUM,
                $total,
            ));
        }

        return match (true) {
            $total <= 35 => self::Critical,
            $total <= 70 => self::Weak,
            $total <= 105 => self::Developing,
            $total <= 140 => self::Good,
            default => self::Excellent,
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

<?php

declare(strict_types=1);

namespace App\Enums;

use InvalidArgumentException;

/**
 * How urgently one department needs attention, from its total out of 25.
 *
 * TRANSCRIBED, NOT INVENTED. The thresholds are the workbook's own Dashboard
 * formula, column D of the DEPARTMENT SCORES block:
 *
 *   IF(B11<10,"High",IF(B11<18,"Medium","Maintain"))
 *
 * which is 0–9 High, 10–17 Medium and 18–25 Maintain.
 *
 * Note that the workbook writes the overall bands with `<=` and the department
 * and stage bands with `<`. Both spellings describe the same integer
 * boundaries, because every score here is a whole number; the comparison below
 * follows the source file's own form for this block.
 *
 * Banded on the integer total, never on a percentage. See HealthBand.
 */
enum DepartmentPriority: string
{
    case High = 'High';
    case Medium = 'Medium';
    case Maintain = 'Maintain';

    /** The denominator: five questions in a department, five marks each. */
    public const MAXIMUM = 25;

    public static function fromScore(int $total): self
    {
        if ($total < 0 || $total > self::MAXIMUM) {
            throw new InvalidArgumentException(sprintf(
                'A department total is between 0 and %d; got %d.',
                self::MAXIMUM,
                $total,
            ));
        }

        return match (true) {
            $total < 10 => self::High,
            $total < 18 => self::Medium,
            default => self::Maintain,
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

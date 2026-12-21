<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The seven departments of the Manufacturing Business Health Check 360°.
 *
 * CANONICAL AND ORDERED. The sequence transcribes the client's own source
 * documents — the Question Bank CSV and the workbook's Question Bank sheet,
 * which agree exactly — and it is the order the assessment is presented and
 * reported in. It is an ordinal position, not a score, and nothing is computed
 * from it.
 *
 * Each department carries exactly five questions, one per ProductivityStage.
 * Seven times five is the thirty-five questions of the instrument, and that
 * structure is what makes a department total "out of 25" and a stage total
 * "out of 35" mean anything.
 *
 * Stored as its string value rather than as a foreign key to a departments
 * table: the vocabulary is fixed by the instrument, exactly as
 * ProductivityStage and BusinessFunction are, so a reference table would add a
 * join and a seeding dependency without adding a decision anyone can make.
 */
enum HealthCheckDepartment: string
{
    case Finance = 'Finance & Profitability';
    case MarketingAndSales = 'Marketing & Sales';
    case HumanResources = 'HR & Team Productivity';
    case Production = 'Production & Operations';
    case Inventory = 'Inventory & Purchase Management';
    case Quality = 'Quality Control';
    case Autopilot = 'Business Autopilot Systems';

    public function sequence(): int
    {
        return match ($this) {
            self::Finance => 1,
            self::MarketingAndSales => 2,
            self::HumanResources => 3,
            self::Production => 4,
            self::Inventory => 5,
            self::Quality => 6,
            self::Autopilot => 7,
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

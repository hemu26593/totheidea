<?php

declare(strict_types=1);

namespace App\Support\Visitors;

use App\Enums\HealthCheckDepartment;

/**
 * How a department LOOKS on the public health check — and nothing else.
 *
 * SEPARATE FROM THE ENUM ON PURPOSE. HealthCheckDepartment is domain: it is
 * what the scorer groups by and what every stored score row names. A hex
 * colour and an icon are facts about one screen, and putting them on the enum
 * would mean the scorer, the exporters and the CRM all carried a public form's
 * palette around with them. The enum stays the authority on which departments
 * exist; this class only answers "what colour is that one".
 *
 * COLOUR IS NEVER THE ONLY CUE. Every place an accent is used here is paired
 * with the department's own name, its position ("Department 2 of 7"), and a
 * line icon with a distinct silhouette. A visitor who cannot distinguish
 * emerald from teal loses nothing: the heading, the counter and the shape all
 * still say which department they are in. That is why the icons are different
 * shapes rather than the same shape in seven colours.
 *
 * THE VALUES ARE CHOSEN FOR THE IVORY GROUND the public form uses, not for the
 * CRM's black. Each clears 4.5:1 against it as text, which is what lets the
 * accent carry the heading detail rather than only a decorative rule.
 */
final class DepartmentStyle
{
    /**
     * Slug, accent and icon for each department, in the instrument's order.
     *
     * The slug is what the stylesheet and the stepper address a department by,
     * so it must stay stable even if a department is ever renamed: it is
     * derived here once, not from the label at render time.
     *
     * @var array<string, array{slug: string, accent: string, icon: string}>
     */
    private const STYLES = [
        HealthCheckDepartment::Finance->value => [
            'slug' => 'finance',
            'accent' => '#0f7a52',
            // A rising bar chart: growth, and unmistakable at 20px.
            'icon' => 'M4 19h16M7 19v-6M12 19V8M17 19v-9',
        ],
        HealthCheckDepartment::MarketingAndSales->value => [
            'slug' => 'marketing',
            'accent' => '#b4532a',
            // A megaphone.
            'icon' => 'M4 10v4h3l6 4V6L7 10H4zm13-1a4 4 0 010 6',
        ],
        HealthCheckDepartment::HumanResources->value => [
            'slug' => 'people',
            'accent' => '#7a3b63',
            // Two figures.
            'icon' => 'M9 11a3 3 0 100-6 3 3 0 000 6zm-5 8a5 5 0 0110 0M17 11a3 3 0 10-2-5.2M18 19a4 4 0 00-2-3.5',
        ],
        HealthCheckDepartment::Production->value => [
            'slug' => 'production',
            'accent' => '#1f5fa8',
            // A gear.
            'icon' => 'M12 15a3 3 0 100-6 3 3 0 000 6zM12 3v2m0 14v2M5.6 5.6l1.4 1.4m10 10l1.4 1.4M3 12h2m14 0h2M5.6 18.4L7 17m10-10l1.4-1.4',
        ],
        HealthCheckDepartment::Inventory->value => [
            'slug' => 'inventory',
            'accent' => '#0e6f72',
            // Stacked boxes.
            'icon' => 'M4 8l8-4 8 4-8 4-8-4zm0 4l8 4 8-4M4 16l8 4 8-4',
        ],
        HealthCheckDepartment::Quality->value => [
            'slug' => 'quality',
            'accent' => '#8a6212',
            // A tick inside a shield.
            'icon' => 'M12 3l7 3v5c0 4.4-3 8.2-7 10-4-1.8-7-5.6-7-10V6l7-3zm-3 8.5l2.2 2.2L15.5 10',
        ],
        HealthCheckDepartment::Autopilot->value => [
            'slug' => 'autopilot',
            'accent' => '#46459b',
            // A circuit: branching automation.
            'icon' => 'M6 4v6a2 2 0 002 2h8a2 2 0 012 2v6M6 4H4m2 0h2M18 20h-2m2 0h2M9 12H7m10 0h2',
        ],
    ];

    /**
     * The whole set, keyed by the department's own value.
     *
     * Built from the enum's cases rather than from the array above, so a
     * department added to the instrument without a style here fails loudly at
     * render rather than silently losing its accent.
     *
     * @return array<string, array{slug: string, accent: string, icon: string}>
     */
    public static function all(): array
    {
        $styles = [];

        foreach (HealthCheckDepartment::cases() as $department) {
            $styles[$department->value] = self::for($department);
        }

        return $styles;
    }

    /**
     * @return array{slug: string, accent: string, icon: string}
     */
    public static function for(HealthCheckDepartment $department): array
    {
        return self::STYLES[$department->value];
    }
}

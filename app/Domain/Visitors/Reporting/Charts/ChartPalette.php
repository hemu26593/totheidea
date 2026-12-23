<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Charts;

use App\Domain\Visitors\ManufacturingHealthCheck;

/**
 * THE FILL FOR A RATING, CHOSEN SO COLOUR IS NEVER THE ONLY CHANNEL.
 *
 * These charts have to survive three different situations and each one breaks
 * a different assumption:
 *
 *   - IN COLOUR, on a screen. The easy case.
 *   - IN GRAYSCALE, on the office printer. Hue disappears entirely. Any two
 *     fills that differ only in hue become the same fill.
 *   - ON A PROJECTOR, in a room with the lights on. Contrast collapses, pale
 *     tints wash out to white, and fine text disappears from the back row.
 *
 * So the ramp is MONOTONIC IN LUMINANCE: rating 0 is the lightest and rating 5
 * the darkest, with no two levels relying on hue to be told apart. Converted to
 * grayscale the six levels land on 248, 228, 208, 183, 145 and 99 - strictly
 * decreasing, so a photocopy still reads in the right order. The values were
 * measured with the WCAG relative-luminance formula, not estimated by eye.
 *
 * AND THE NUMBER IS ALWAYS PRINTED ANYWAY. Every cell and every bar carries its
 * exact integer, in a text colour chosen per level to clear 4.5:1 against that
 * level's fill. The ramp is there to make a pattern visible at a glance; the
 * printed figure is what makes the chart correct. A reader who cannot see the
 * shading at all - colour-blind, bad projector, grayscale fax - loses nothing
 * but the glance.
 *
 * FULLER MEANS STRONGER. Rating 5 is the deepest fill, 0 the palest, so a
 * sparse pale region is a weak region. The legend says this in words on both
 * exports, because the opposite convention (dark = problem) is just as common
 * and a reader must not have to guess which one a deck is using.
 */
final class ChartPalette
{
    /**
     * Fill per rating, index 0 to 5. Measured luminance strictly decreasing.
     *
     * @var array<int, array{0: int, 1: int, 2: int}>
     */
    private const RATING_FILLS = [
        0 => [251, 248, 242],
        1 => [240, 228, 200],
        2 => [228, 207, 159],
        3 => [214, 180, 106],
        4 => [176, 142, 63],
        5 => [122, 95, 33],
    ];

    /**
     * Ink for text sitting ON that fill.
     *
     * Dark ink up to rating 4, white on rating 5 - the point at which dark ink
     * drops below 4.5:1 and white rises above it.
     *
     * @var array<int, array{0: int, 1: int, 2: int}>
     */
    private const RATING_INKS = [
        0 => [34, 34, 34],
        1 => [34, 34, 34],
        2 => [34, 34, 34],
        3 => [34, 34, 34],
        4 => [34, 34, 34],
        5 => [255, 255, 255],
    ];

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public static function fillFor(int $rating): array
    {
        return self::RATING_FILLS[self::clamp($rating)];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public static function inkFor(int $rating): array
    {
        return self::RATING_INKS[self::clamp($rating)];
    }

    /**
     * The legend both exports print under a heatmap.
     *
     * @return array<int, array{rating: int, fill: array{0: int, 1: int, 2: int}, ink: array{0: int, 1: int, 2: int}, caption: string}>
     */
    public static function ratingLegend(): array
    {
        $legend = [];

        foreach (array_keys(self::RATING_FILLS) as $rating) {
            $legend[] = [
                'rating' => $rating,
                'fill' => self::fillFor($rating),
                'ink' => self::inkFor($rating),
                'caption' => self::ratingCaption($rating),
            ];
        }

        return $legend;
    }

    /**
     * What a rating means, in the instrument's own words.
     *
     * Every level comes from ManufacturingHealthCheck::SCALE - the client's own
     * wording, all six of them, from "Not available" at 0 to "Excellent" at 5.
     * Nothing here paraphrases or re-grades them: a legend that said something
     * other than the scale the business was shown while answering would be
     * describing a different questionnaire.
     */
    public static function ratingCaption(int $rating): string
    {
        $scale = ManufacturingHealthCheck::SCALE;

        return (string) ($scale[self::clamp($rating)] ?? (string) $rating);
    }

    /**
     * Said in words, because the opposite convention is equally common.
     */
    public const SHADING_NOTE = 'Darker means a higher rating. Every cell also prints its exact rating, '
        .'so the chart reads the same in colour, in grayscale and on a projector.';

    private static function clamp(int $rating): int
    {
        return max(
            ManufacturingHealthCheck::MINIMUM_RATING,
            min(ManufacturingHealthCheck::MAXIMUM_RATING, $rating),
        );
    }
}

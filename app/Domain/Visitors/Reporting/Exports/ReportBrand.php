<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

/**
 * The house palette and the headings both exports share (ADR-023).
 *
 * ONE DEFINITION, TWO RENDERERS. A PDF and a PowerPoint produced from the same
 * approved report must look like the same document and must use the same
 * words; two copies of "Department scores" and two slightly different golds is
 * exactly how that stops being true after the first edit.
 *
 * The colours are the application's own: black, and the gold the internal
 * screens use. PDF wants them as floats from 0 to 1 and OOXML wants them as
 * six hex digits, so both forms live here, derived from the same bytes rather
 * than typed out twice.
 */
final readonly class ReportBrand
{
    /** The gold the internal UI uses: #D6B46A. */
    public const GOLD = [214, 180, 106];

    public const BLACK = [0, 0, 0];

    public const WHITE = [255, 255, 255];

    /** Body text: not quite black, which reads better at 9pt on paper. */
    public const INK = [34, 34, 34];

    /** Secondary text: labels, denominators, footers. */
    public const MUTED = [110, 110, 110];

    /** Panel fill behind a score block. */
    public const SAND = [247, 243, 234];

    /** Hairline rules and table borders. */
    public const RULE = [214, 214, 214];

    /**
     * PDF wants each channel as a fraction of one.
     *
     * @param  array{0: int, 1: int, 2: int}  $rgb
     * @return array{0: float, 1: float, 2: float}
     */
    public static function toPdf(array $rgb): array
    {
        return [
            round($rgb[0] / 255, 4),
            round($rgb[1] / 255, 4),
            round($rgb[2] / 255, 4),
        ];
    }

    /**
     * OOXML wants RRGGBB, upper case, with no leading hash.
     *
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    public static function toHex(array $rgb): string
    {
        return strtoupper(sprintf('%02X%02X%02X', $rgb[0], $rgb[1], $rgb[2]));
    }

    /**
     * The headings, in one place so the two exports cannot disagree about
     * what a section is called.
     */
    public const HEADING_OVERVIEW = 'Executive summary';

    public const HEADING_STRENGTHS = 'What is working';

    public const HEADING_RISKS = 'Where the risk sits';

    public const HEADING_DEPARTMENTS = 'Department scores and findings';

    public const HEADING_STAGES = 'Management stage summary';

    public const HEADING_PRIORITIES = 'Priority consultation questions';

    public const HEADING_FINDINGS = 'What the ratings show';

    public const HEADING_ACTIONS = 'What to do next';

    /**
     * Said on the front of both exports, and again at the foot.
     *
     * The brief requires the assessment to be labelled self-reported, and the
     * client's own caveat (carried verbatim on VisitorReportFigures) says the
     * rest. This is the shorter of the two, for places a full sentence will
     * not fit.
     */
    public const SELF_REPORTED = 'Self-reported assessment - not an audit';

    /**
     * Who may read this. Both exports say it, because a file leaves the
     * building and the screen it came from does not.
     */
    public const INTERNAL_ONLY = 'Internal document. Prepared for consultation use only.';
}

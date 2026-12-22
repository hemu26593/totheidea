<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Pdf;

/**
 * A minimal, dependency-free PDF writer for text and tables.
 *
 * WHY NOT A LIBRARY. Project rule 12 says to prefer the framework's own
 * tooling and to justify every dependency. The alternative here is an
 * HTML-to-PDF converter, which brings four packages and a CSS engine in order
 * to lay out content that is entirely under our control and consists of
 * headings and tables of strings. It would also stamp a creation date into
 * every file by default, and this phase has to produce artifacts whose
 * checksum is meaningful - "retrievable byte-identical afterwards" is a stated
 * requirement, so determinism is a feature, not an accident to work around.
 *
 * WHAT THIS IS NOT: it is not a general PDF library and must not grow into
 * one. It writes PDF 1.4 with the standard Helvetica base-14 fonts, which
 * every reader has built in, so no font is embedded and no glyph metrics are
 * needed. There is no CSS, no image support and no unicode beyond WinAnsi -
 * text outside that range is transliterated rather than silently corrupting
 * the file.
 *
 * DETERMINISTIC: the same ReportData produces byte-identical output. There is
 * no creation timestamp, no producer string containing a version, and no
 * random object ids.
 *
 * COLOUR, FILLED RECTANGLES, ABSOLUTE PLACEMENT AND PAGE FOOTERS were added
 * for the visitor health-check report (ADR-023), which has to be branded and
 * paginated. They are CAPABILITIES, not changed behaviour: every one of them
 * is opt-in, nothing is emitted unless a caller asks for it, and a document
 * that uses none of them produces exactly the bytes it produced before - which
 * the existing report tests assert. The alternative was a second PDF writer
 * beside this one, and two implementations of the same thing is the
 * duplication CLAUDE.md rule 14 forbids.
 *
 * It is still not a general PDF library and must still not grow into one.
 */
class SimplePdfDocument
{
    /** A4 in PostScript points. */
    private const PAGE_WIDTH = 595.28;

    private const PAGE_HEIGHT = 841.89;

    private const MARGIN = 40.0;

    private const LINE_HEIGHT = 14.0;

    /** @var array<int, string> completed page content streams */
    private array $pages = [];

    /** @var array<int, string> operators for the page being written */
    private array $current = [];

    private float $cursor;

    /**
     * Drawn at the foot of every page as it is closed. `{page}` and `{pages}`
     * are substituted.
     *
     * Null by default, so a document that never calls footer() emits nothing
     * extra and keeps its previous bytes exactly.
     */
    private ?string $footerTemplate = null;

    /** @var array{0: float, 1: float, 2: float} */
    private array $footerColour = [0.45, 0.45, 0.45];

    /**
     * Pages hold a placeholder until render() knows the total, because a
     * footer reading "Page 3 of 7" cannot be written when page 3 is closed.
     */
    private const PAGE_COUNT_PLACEHOLDER = '#PAGECOUNT#';

    public function __construct()
    {
        $this->cursor = self::PAGE_HEIGHT - self::MARGIN;
    }

    public function usableWidth(): float
    {
        return self::PAGE_WIDTH - (2 * self::MARGIN);
    }

    /**
     * Write one line of text, breaking to a new page when the margin is
     * reached.
     *
     * @param  array{0: float, 1: float, 2: float}|null  $rgb  null leaves the default black
     */
    public function text(
        string $value,
        float $size = 10.0,
        bool $bold = false,
        float $indent = 0.0,
        ?array $rgb = null,
    ): void {
        if ($this->cursor - self::LINE_HEIGHT < self::MARGIN) {
            $this->breakPage();
        }

        $operators = sprintf(
            'BT /%s %s Tf %s %s Td (%s) Tj ET',
            $bold ? 'F2' : 'F1',
            $this->num($size),
            $this->num(self::MARGIN + $indent),
            $this->num($this->cursor),
            $this->escape($value),
        );

        // No colour means no colour operator, so a document that never asks
        // for one produces exactly the bytes it always did.
        $this->current[] = $rgb === null
            ? $operators
            : sprintf(
                'q %s %s %s rg %s Q',
                $this->num($rgb[0]),
                $this->num($rgb[1]),
                $this->num($rgb[2]),
                $operators,
            );

        $this->cursor -= self::LINE_HEIGHT;
    }

    /**
     * Vertical space, without drawing anything.
     */
    public function gap(float $points = 8.0): void
    {
        $this->cursor -= $points;

        if ($this->cursor < self::MARGIN) {
            $this->breakPage();
        }
    }

    /**
     * A horizontal rule across the usable width.
     */
    public function rule(): void
    {
        if ($this->cursor - 4 < self::MARGIN) {
            $this->breakPage();
        }

        $this->current[] = sprintf(
            '%s %s m %s %s l S',
            $this->num(self::MARGIN),
            $this->num($this->cursor),
            $this->num(self::PAGE_WIDTH - self::MARGIN),
            $this->num($this->cursor),
        );

        $this->cursor -= 6;
    }

    /**
     * Wrap a long string to the usable width and write it as several lines.
     *
     * @param  float|null  $width  wrap to this width instead of the whole page - a column
     * @param  array{0: float, 1: float, 2: float}|null  $rgb  null leaves the default black
     */
    public function paragraph(
        string $value,
        float $size = 9.0,
        float $indent = 0.0,
        ?float $width = null,
        ?array $rgb = null,
        bool $bold = false,
    ): void {
        $charWidth = $size * 0.5; // Helvetica averages close to half the point size.
        $available = ($width ?? $this->usableWidth()) - $indent;
        $perLine = max(12, (int) floor($available / $charWidth));

        foreach (explode("\n", wordwrap($value, $perLine, "\n", true)) as $line) {
            $this->text($line, $size, $bold, $indent, $rgb);
        }
    }

    /**
     * Where the next line will be written, in points from the page's bottom.
     */
    public function cursor(): float
    {
        return $this->cursor;
    }

    public function pageWidth(): float
    {
        return self::PAGE_WIDTH;
    }

    public function pageHeight(): float
    {
        return self::PAGE_HEIGHT;
    }

    public function margin(): float
    {
        return self::MARGIN;
    }

    /**
     * Move the cursor to an absolute height, without drawing.
     *
     * Used after a banner has been painted at a known position, so the body
     * starts below it rather than wherever the banner's own text happened to
     * leave the cursor.
     */
    public function moveTo(float $y): void
    {
        $this->cursor = $y;
    }

    /**
     * Reserve vertical space, breaking the page first if it will not fit.
     *
     * A heading followed by its first row is the case this exists for: without
     * it, a department heading lands at the foot of a page and its findings
     * start on the next one.
     */
    public function keepTogether(float $points): void
    {
        if ($this->cursor - $points < self::MARGIN) {
            $this->breakPage();
        }
    }

    /**
     * A filled rectangle, in absolute page coordinates.
     *
     * Wrapped in q/Q so the fill colour cannot leak into whatever is drawn
     * next - a leaked non-stroking colour would silently repaint every later
     * glyph on the page.
     *
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    public function rect(float $x, float $y, float $width, float $height, array $rgb): void
    {
        $this->current[] = sprintf(
            'q %s %s %s rg %s %s %s %s re f Q',
            $this->num($rgb[0]),
            $this->num($rgb[1]),
            $this->num($rgb[2]),
            $this->num($x),
            $this->num($y),
            $this->num($width),
            $this->num($height),
        );
    }

    /**
     * Text at an absolute position, with no cursor movement and no page break.
     *
     * The escape hatch banners and footers need: both draw relative to the
     * page rather than to the flow, and a footer in particular is drawn while
     * the page is being closed, where moving the cursor would recurse.
     *
     * @param  array{0: float, 1: float, 2: float}|null  $rgb  null leaves the default black
     */
    public function textAt(
        string $value,
        float $x,
        float $y,
        float $size = 10.0,
        bool $bold = false,
        ?array $rgb = null,
    ): void {
        $operators = sprintf(
            'BT /%s %s Tf %s %s Td (%s) Tj ET',
            $bold ? 'F2' : 'F1',
            $this->num($size),
            $this->num($x),
            $this->num($y),
            $this->escape($value),
        );

        $this->current[] = $rgb === null
            ? $operators
            : sprintf(
                'q %s %s %s rg %s Q',
                $this->num($rgb[0]),
                $this->num($rgb[1]),
                $this->num($rgb[2]),
                $operators,
            );
    }

    /**
     * Draw a footer on every page from here on.
     *
     * `{page}` and `{pages}` are substituted. The total is not known when a
     * page is closed, so it is written as a placeholder and resolved in
     * render() - which is the only point at which the count is final.
     *
     * @param  array{0: float, 1: float, 2: float}|null  $rgb
     */
    public function footer(string $template, ?array $rgb = null): void
    {
        $this->footerTemplate = $template;

        if ($rgb !== null) {
            $this->footerColour = $rgb;
        }
    }

    public function breakPage(): void
    {
        $this->drawFooter(count($this->pages) + 1);

        $this->pages[] = implode("\n", $this->current);
        $this->current = [];
        $this->cursor = self::PAGE_HEIGHT - self::MARGIN;
    }

    /**
     * The footer for the page being closed.
     *
     * Absolute placement, so it cannot move the cursor or trigger the page
     * break it is already inside.
     */
    private function drawFooter(int $pageNumber): void
    {
        if ($this->footerTemplate === null) {
            return;
        }

        $this->textAt(
            value: str_replace(
                ['{page}', '{pages}'],
                [(string) $pageNumber, self::PAGE_COUNT_PLACEHOLDER],
                $this->footerTemplate,
            ),
            x: self::MARGIN,
            y: self::MARGIN / 2,
            size: 8.0,
            bold: false,
            rgb: $this->footerColour,
        );
    }

    /**
     * The finished document.
     */
    public function render(): string
    {
        if ($this->current !== []) {
            $this->breakPage();
        }

        if ($this->pages === []) {
            $this->pages[] = '';
        }

        $pageCount = count($this->pages);

        // Resolve "{pages}" NOW, before any /Length is computed. Substituting
        // afterwards would leave every content stream declaring a length that
        // no longer matches its bytes, and a reader would reject the file.
        if ($this->footerTemplate !== null) {
            $this->pages = array_map(
                static fn (string $stream): string => str_replace(
                    self::PAGE_COUNT_PLACEHOLDER,
                    (string) $pageCount,
                    $stream,
                ),
                $this->pages,
            );
        }

        // Object layout, fixed so ids never depend on content:
        //   1 catalog · 2 pages · 3 F1 · 4 F2 · then page/content pairs.
        $objects = [];
        $kids = [];

        for ($i = 0; $i < $pageCount; $i++) {
            $kids[] = (5 + ($i * 2)).' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', $kids),
            $pageCount,
        );
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($this->pages as $i => $stream) {
            $pageId = 5 + ($i * 2);
            $contentId = $pageId + 1;

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] '
                .'/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                $this->num(self::PAGE_WIDTH),
                $this->num(self::PAGE_HEIGHT),
                $contentId,
            );

            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream) + 1,
                $stream,
            );
        }

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $max = max(array_keys($objects));

        $pdf .= "xref\n0 ".($max + 1)."\n";
        $pdf .= "0000000000 65535 f \n";

        for ($id = 1; $id <= $max; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }

        // No /CreationDate and no versioned /Producer: the same report data
        // must always produce the same bytes.
        $pdf .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            $max + 1,
            $xrefOffset,
        );

        return $pdf;
    }

    /**
     * Fixed-format numbers - locale-independent, and stable across runs.
     */
    private function num(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * PDF string escaping, over WinAnsi.
     *
     * Characters outside the encoding are transliterated rather than written
     * raw, which would produce a file a reader renders as mojibake or refuses.
     */
    private function escape(string $value): string
    {
        $value = str_replace(["\r", "\n", "\t"], ' ', $value);

        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $value);

        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
        }

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    }
}

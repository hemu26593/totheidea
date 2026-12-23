<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

/**
 * The Office Open XML skeleton of a .pptx, and the shapes a slide is built
 * from (ADR-023).
 *
 * A GENUINE .pptx, NOT A PICTURE OF ONE. Every heading, sentence and table
 * cell below is a real DrawingML text run, so a consultant can open the file,
 * retype a recommendation, add a slide and present from it. That is the whole
 * requirement: an export staff can USE during a consultation, not a read-only
 * rendering of the PDF.
 *
 * WHY HAND-WRITTEN XML. The same reasoning as SimplePdfDocument and
 * ZipPackage. The parts a deck of plain text and tables needs are a dozen
 * short documents whose content is entirely under our control; the library
 * alternative brings a tree and a writer for shapes, charts, media and
 * animation that this report does not use. CLAUDE.md rule 12 asks that a
 * dependency be justified rather than assumed, and this one cannot be.
 *
 * IT ADDS NO PHP EXTENSION. Strings and ZipPackage, nothing else - no ext-zip,
 * no ext-dom, no ext-gd. Escaping is explicit rather than left to a writer.
 *
 * DETERMINISTIC. Shape ids are assigned in document order, there is no
 * timestamp in any part, and ZipPackage fixes the archive's own dates - so the
 * same approved report produces byte-identical output and its stored checksum
 * means something.
 *
 * SIXTEEN BY NINE, because that is what a projector and a laptop in a meeting
 * room both are.
 */
class PresentationPackage
{
    /** English Metric Units per inch. */
    public const EMU_PER_INCH = 914400;

    public const SLIDE_WIDTH = 12192000;

    public const SLIDE_HEIGHT = 6858000;

    private const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /**
     * The table graphic's own namespace, which is NOT NS_A with /table appended:
     * a graphicData under any other uri is dropped rather than drawn, and the
     * slide then opens with an empty frame where the table should be.
     */
    private const NS_TABLE = 'http://schemas.openxmlformats.org/drawingml/2006/table';

    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var array<int, string> each slide's shape tree */
    private array $slides = [];

    private int $shapeId = 1;

    public function __construct(private readonly string $title) {}

    /**
     * Inches to EMU, for laying a slide out in units a person can reason about.
     */
    public static function inches(float $inches): int
    {
        return (int) round($inches * self::EMU_PER_INCH);
    }

    /**
     * Add one slide, given the shapes that make it up.
     *
     * @param  array<int, string>  $shapes
     */
    public function addSlide(array $shapes): void
    {
        $this->slides[] = implode('', $shapes);
    }

    public function slideCount(): int
    {
        return count($this->slides);
    }

    /**
     * A filled rectangle - the brand bands and panels.
     *
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    public function rectangle(int $x, int $y, int $width, int $height, array $rgb): string
    {
        return sprintf(
            '<p:sp><p:nvSpPr><p:cNvPr id="%d" name="Band %d"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>'
            .'<p:spPr><a:xfrm><a:off x="%d" y="%d"/><a:ext cx="%d" cy="%d"/></a:xfrm>'
            .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
            .'<a:solidFill><a:srgbClr val="%s"/></a:solidFill><a:ln><a:noFill/></a:ln></p:spPr>'
            .'<p:txBody><a:bodyPr/><a:lstStyle/><a:p/></p:txBody></p:sp>',
            $id = $this->shapeId++,
            $id,
            $x,
            $y,
            $width,
            $height,
            ReportBrand::toHex($rgb),
        );
    }

    /**
     * A text box.
     *
     * `normAutofit` asks PowerPoint to shrink the text if it overflows, which
     * it applies on open. Together with generous boxes it is what keeps a long
     * recommendation readable instead of clipped - and because the text is a
     * real run rather than an image, a consultant can also just resize the box.
     *
     * @param  array<int, array{text: string, size?: int, bold?: bool, colour?: array{0: int, 1: int, 2: int}, bullet?: bool, space?: int, align?: string}>  $paragraphs
     */
    public function textBox(int $x, int $y, int $width, int $height, array $paragraphs, string $anchor = 't'): string
    {
        $body = '';

        foreach ($paragraphs as $paragraph) {
            $body .= $this->paragraph($paragraph);
        }

        if ($body === '') {
            $body = '<a:p/>';
        }

        return sprintf(
            '<p:sp><p:nvSpPr><p:cNvPr id="%d" name="Text %d"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>'
            .'<p:spPr><a:xfrm><a:off x="%d" y="%d"/><a:ext cx="%d" cy="%d"/></a:xfrm>'
            .'<a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/></p:spPr>'
            .'<p:txBody><a:bodyPr wrap="square" anchor="%s" lIns="0" tIns="0" rIns="0" bIns="0">'
            .'<a:normAutofit/></a:bodyPr><a:lstStyle/>%s</p:txBody></p:sp>',
            $id = $this->shapeId++,
            $id,
            $x,
            $y,
            $width,
            $height,
            $anchor,
            $body,
        );
    }

    /**
     * A table.
     *
     * TABLES ARE WHY LONG TEXT SURVIVES THIS FORMAT. PowerPoint grows a row's
     * height to fit its cells when the file is opened, so a four-line
     * recommendation pushes the table taller rather than disappearing below a
     * fixed box - which is the behaviour the brief's "without clipping" needs
     * from a format that does no layout of its own.
     *
     * @param  array<int, int>  $columnWidths  EMU, summing to the table width
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, string>>  $rows
     */
    public function table(int $x, int $y, array $columnWidths, array $headings, array $rows, int $fontSize = 1100): string
    {
        $grid = '';

        foreach ($columnWidths as $width) {
            $grid .= sprintf('<a:gridCol w="%d"/>', $width);
        }

        $body = $this->tableRow($headings, $fontSize, true);

        foreach ($rows as $index => $row) {
            $body .= $this->tableRow(
                array_map(strval(...), array_values($row)),
                $fontSize,
                false,
                // Banding by hand rather than by table style: the deck carries
                // no tableStyle of its own, and an explicit fill is what makes
                // the brand colours survive whatever theme a reader applies.
                $index % 2 === 1,
            );
        }

        return sprintf(
            '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="%d" name="Table %d"/>'
            .'<p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr>'
            .'<p:nvPr/></p:nvGraphicFramePr>'
            .'<p:xfrm><a:off x="%d" y="%d"/><a:ext cx="%d" cy="%d"/></p:xfrm>'
            .'<a:graphic><a:graphicData uri="%s"><a:tbl>'
            .'<a:tblPr firstRow="1"/><a:tblGrid>%s</a:tblGrid>%s</a:tbl></a:graphicData></a:graphic>'
            .'</p:graphicFrame>',
            $id = $this->shapeId++,
            $id,
            $x,
            $y,
            array_sum($columnWidths),
            // A nominal height. PowerPoint recomputes it from the rows on open,
            // which is exactly what we want it to do.
            max(1, count($rows) + 1) * self::inches(0.32),
            self::NS_TABLE,
            $grid,
            $body,
        );
    }

    /**
     * A table whose cells carry their own fill and ink - the heatmap.
     *
     * WHY A TABLE AND NOT THIRTY-FIVE RECTANGLES. Both are vector shapes and
     * both print identically. The difference is what happens when a consultant
     * opens the file to adapt it before a meeting: a table is ONE object whose
     * cells can be retyped, recoloured, widened or deleted as a unit, and it
     * keeps its grid when the slide is resized. Thirty-five free rectangles
     * plus thirty-five text boxes is seventy objects that only look like a grid
     * until somebody nudges one, and no way to edit a cell except to find the
     * rectangle and the label separately and move both.
     *
     * The fill still comes from ChartPalette, so the printed grid is exactly
     * what the PDF draws with rectangles - the two renderers differ in
     * mechanism and agree on output.
     *
     * @param  array<int, int>  $columnWidths  EMU, summing to the table width
     * @param  array<int, array{text: string, bold?: bool, size?: int, fill?: array{0: int, 1: int, 2: int}, ink?: array{0: int, 1: int, 2: int}, align?: string}>  $headings
     * @param  array<int, array<int, array{text: string, bold?: bool, size?: int, fill?: array{0: int, 1: int, 2: int}, ink?: array{0: int, 1: int, 2: int}, align?: string}>>  $rows
     */
    public function styledTable(int $x, int $y, array $columnWidths, array $headings, array $rows, float $rowHeight = 0.42): string
    {
        $grid = '';

        foreach ($columnWidths as $width) {
            $grid .= sprintf('<a:gridCol w="%d"/>', $width);
        }

        $body = $this->styledRow($headings, $rowHeight);

        foreach ($rows as $row) {
            $body .= $this->styledRow(array_values($row), $rowHeight);
        }

        return sprintf(
            '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="%d" name="Table %d"/>'
            .'<p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr>'
            .'<p:nvPr/></p:nvGraphicFramePr>'
            .'<p:xfrm><a:off x="%d" y="%d"/><a:ext cx="%d" cy="%d"/></p:xfrm>'
            .'<a:graphic><a:graphicData uri="%s"><a:tbl>'
            .'<a:tblPr firstRow="1"/><a:tblGrid>%s</a:tblGrid>%s</a:tbl></a:graphicData></a:graphic>'
            .'</p:graphicFrame>',
            $id = $this->shapeId++,
            $id,
            $x,
            $y,
            array_sum($columnWidths),
            (count($rows) + 1) * self::inches($rowHeight),
            self::NS_TABLE,
            $grid,
            $body,
        );
    }

    /**
     * @param  array<int, array{text: string, bold?: bool, size?: int, fill?: array{0: int, 1: int, 2: int}, ink?: array{0: int, 1: int, 2: int}, align?: string}>  $cells
     */
    private function styledRow(array $cells, float $rowHeight): string
    {
        $row = '';

        foreach ($cells as $cell) {
            $fill = $cell['fill'] ?? ReportBrand::WHITE;
            $ink = $cell['ink'] ?? ReportBrand::INK;

            $row .= sprintf(
                '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/>%s</a:txBody>'
                .'<a:tcPr marL="%d" marR="%d" marT="%d" marB="%d" anchor="ctr">'
                .'<a:lnL w="6350"><a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:lnL>'
                .'<a:lnR w="6350"><a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:lnR>'
                .'<a:lnT w="6350"><a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:lnT>'
                .'<a:lnB w="6350"><a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:lnB>'
                .'<a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:tcPr></a:tc>',
                $this->paragraph([
                    'text' => (string) $cell['text'],
                    'size' => (int) ($cell['size'] ?? 1100),
                    'bold' => (bool) ($cell['bold'] ?? false),
                    'colour' => $ink,
                    'space' => 0,
                    'align' => (string) ($cell['align'] ?? 'ctr'),
                ]),
                self::inches(0.04),
                self::inches(0.04),
                self::inches(0.03),
                self::inches(0.03),
                $rule = ReportBrand::toHex(ReportBrand::RULE),
                $rule,
                $rule,
                $rule,
                ReportBrand::toHex($fill),
            );
        }

        return sprintf('<a:tr h="%d">%s</a:tr>', self::inches($rowHeight), $row);
    }

    /**
     * The finished archive.
     */
    public function render(): string
    {
        $zip = new ZipPackage;

        $zip->add('[Content_Types].xml', $this->contentTypes());
        $zip->add('_rels/.rels', $this->rootRelationships());
        $zip->add('docProps/core.xml', $this->coreProperties());
        $zip->add('ppt/presentation.xml', $this->presentation());
        $zip->add('ppt/_rels/presentation.xml.rels', $this->presentationRelationships());
        $zip->add('ppt/presProps.xml', $this->presentationProperties());
        $zip->add('ppt/viewProps.xml', $this->viewProperties());
        $zip->add('ppt/tableStyles.xml', $this->tableStyles());
        $zip->add('ppt/theme/theme1.xml', $this->theme());
        $zip->add('ppt/slideMasters/slideMaster1.xml', $this->slideMaster());
        $zip->add('ppt/slideMasters/_rels/slideMaster1.xml.rels', $this->slideMasterRelationships());
        $zip->add('ppt/slideLayouts/slideLayout1.xml', $this->slideLayout());
        $zip->add('ppt/slideLayouts/_rels/slideLayout1.xml.rels', $this->slideLayoutRelationships());

        foreach ($this->slides as $index => $shapes) {
            $number = $index + 1;

            $zip->add("ppt/slides/slide{$number}.xml", $this->slide($shapes));
            $zip->add("ppt/slides/_rels/slide{$number}.xml.rels", $this->slideRelationships());
        }

        return $zip->render();
    }

    /**
     * XML text escaping.
     *
     * ENT_XML1 rather than the HTML default, and explicit rather than left to a
     * writer, because every string in this deck is prose a language model
     * wrote: an unescaped ampersand or angle bracket would produce a file
     * PowerPoint simply refuses to open. Control characters are stripped
     * because XML 1.0 cannot represent them at all.
     */
    public static function escape(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * @param  array{text: string, size?: int, bold?: bool, colour?: array{0: int, 1: int, 2: int}, bullet?: bool, space?: int, align?: string}  $paragraph
     */
    private function paragraph(array $paragraph): string
    {
        $text = (string) ($paragraph['text'] ?? '');
        $size = (int) ($paragraph['size'] ?? 1200);
        $bold = (bool) ($paragraph['bold'] ?? false);
        $colour = $paragraph['colour'] ?? ReportBrand::INK;
        $bullet = (bool) ($paragraph['bullet'] ?? false);
        $space = (int) ($paragraph['space'] ?? 300);
        // Left unless a caller asks otherwise. A heatmap cell holds one digit
        // and wants it centred; everything else reads left.
        $align = (string) ($paragraph['align'] ?? 'l');

        $properties = sprintf(
            '<a:pPr marL="%d" indent="%d" algn="%s"><a:lnSpc><a:spcPct val="100000"/></a:lnSpc>'
            .'<a:spcBef><a:spcPts val="%d"/></a:spcBef>%s</a:pPr>',
            $bullet ? self::inches(0.22) : 0,
            $bullet ? -self::inches(0.22) : 0,
            in_array($align, ['l', 'ctr', 'r'], true) ? $align : 'l',
            $space,
            $bullet
                ? '<a:buFont typeface="Arial"/><a:buChar char="&#8226;"/>'
                : '<a:buNone/>',
        );

        if (trim($text) === '') {
            return '<a:p>'.$properties.'</a:p>';
        }

        return sprintf(
            '<a:p>%s<a:r><a:rPr lang="en-GB" sz="%d"%s dirty="0">'
            .'<a:solidFill><a:srgbClr val="%s"/></a:solidFill>'
            .'<a:latin typeface="Arial"/><a:cs typeface="Arial"/></a:rPr>'
            .'<a:t>%s</a:t></a:r></a:p>',
            $properties,
            $size,
            $bold ? ' b="1"' : '',
            ReportBrand::toHex($colour),
            self::escape($text),
        );
    }

    /**
     * @param  array<int, string>  $cells
     */
    private function tableRow(array $cells, int $fontSize, bool $heading, bool $banded = false): string
    {
        $fill = match (true) {
            $heading => ReportBrand::BLACK,
            $banded => ReportBrand::SAND,
            default => ReportBrand::WHITE,
        };

        $colour = $heading ? ReportBrand::GOLD : ReportBrand::INK;

        $row = '';

        foreach ($cells as $cell) {
            $row .= sprintf(
                '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/>%s</a:txBody>'
                .'<a:tcPr marL="%d" marR="%d" marT="%d" marB="%d" anchor="t">'
                .'<a:lnB w="6350" cap="flat" cmpd="sng" algn="ctr"><a:solidFill>'
                .'<a:srgbClr val="%s"/></a:solidFill></a:lnB>'
                .'<a:solidFill><a:srgbClr val="%s"/></a:solidFill></a:tcPr></a:tc>',
                $this->paragraph([
                    'text' => $cell,
                    'size' => $fontSize,
                    'bold' => $heading,
                    'colour' => $colour,
                    'space' => 0,
                ]),
                self::inches(0.08),
                self::inches(0.08),
                self::inches(0.05),
                self::inches(0.05),
                ReportBrand::toHex(ReportBrand::RULE),
                ReportBrand::toHex($fill),
            );
        }

        return sprintf('<a:tr h="%d">%s</a:tr>', self::inches(0.32), $row);
    }

    private function contentTypes(): string
    {
        $overrides = '';

        for ($number = 1; $number <= count($this->slides); $number++) {
            $overrides .= sprintf(
                '<Override PartName="/ppt/slides/slide%d.xml" ContentType="application/vnd.'
                .'openxmlformats-officedocument.presentationml.slide+xml"/>',
                $number,
            );
        }

        return $this->declaration()
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-'
            .'officedocument.presentationml.presentation.main+xml"/>'
            .'<Override PartName="/ppt/presProps.xml" ContentType="application/vnd.openxmlformats-'
            .'officedocument.presentationml.presProps+xml"/>'
            .'<Override PartName="/ppt/viewProps.xml" ContentType="application/vnd.openxmlformats-'
            .'officedocument.presentationml.viewProps+xml"/>'
            .'<Override PartName="/ppt/tableStyles.xml" ContentType="application/vnd.openxmlformats-'
            .'officedocument.presentationml.tableStyles+xml"/>'
            .'<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-'
            .'officedocument.theme+xml"/>'
            .'<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.'
            .'openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            .'<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.'
            .'openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            .$overrides
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-'
            .'package.core-properties+xml"/>'
            .'</Types>';
    }

    private function rootRelationships(): string
    {
        return $this->declaration()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/officeDocument" Target="ppt/presentation.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/'
            .'relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'</Relationships>';
    }

    /**
     * No dcterms:created and no dcterms:modified, deliberately.
     *
     * Both are optional, and both would stamp the moment of rendering into the
     * file - which would mean the same approved report produced two different
     * checksums on two different afternoons, and a stored checksum that proved
     * nothing.
     */
    private function coreProperties(): string
    {
        return $this->declaration()
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/'
            .'core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" '
            .'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.self::escape($this->title).'</dc:title>'
            .'</cp:coreProperties>';
    }

    private function presentation(): string
    {
        $ids = '';

        for ($number = 1; $number <= count($this->slides); $number++) {
            // Slide ids must be 256 or greater, and the relationship ids below
            // start at rId2 because rId1 is the slide master.
            $ids .= sprintf('<p:sldId id="%d" r:id="rId%d"/>', 255 + $number, $number + 1);
        }

        return $this->declaration()
            .sprintf(
                '<p:presentation xmlns:a="%s" xmlns:r="%s" xmlns:p="%s" saveSubsetFonts="1">'
                .'<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
                .'<p:sldIdLst>%s</p:sldIdLst>'
                .'<p:sldSz cx="%d" cy="%d"/><p:notesSz cx="6858000" cy="9144000"/>'
                .'</p:presentation>',
                self::NS_A,
                self::NS_R,
                self::NS_P,
                $ids,
                self::SLIDE_WIDTH,
                self::SLIDE_HEIGHT,
            );
    }

    private function presentationRelationships(): string
    {
        $relationships = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/'
            .'officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>';

        for ($number = 1; $number <= count($this->slides); $number++) {
            $relationships .= sprintf(
                '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/'
                .'2006/relationships/slide" Target="slides/slide%d.xml"/>',
                $number + 1,
                $number,
            );
        }

        $next = count($this->slides) + 2;

        $relationships .= sprintf(
            '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/presProps" Target="presProps.xml"/>'
            .'<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/viewProps" Target="viewProps.xml"/>'
            .'<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/theme" Target="theme/theme1.xml"/>'
            .'<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/tableStyles" Target="tableStyles.xml"/>',
            $next,
            $next + 1,
            $next + 2,
            $next + 3,
        );

        return $this->declaration()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$relationships
            .'</Relationships>';
    }

    private function presentationProperties(): string
    {
        return $this->declaration()
            .sprintf('<p:presentationPr xmlns:a="%s" xmlns:r="%s" xmlns:p="%s"/>', self::NS_A, self::NS_R, self::NS_P);
    }

    private function viewProperties(): string
    {
        return $this->declaration()
            .sprintf('<p:viewPr xmlns:a="%s" xmlns:r="%s" xmlns:p="%s"/>', self::NS_A, self::NS_R, self::NS_P);
    }

    /**
     * An empty style list with the default id Office writes.
     *
     * The tables here set their own fills and borders, so no style is applied -
     * but the part is present and related, because Office always relates one
     * and its absence is the kind of difference a strict reader notices.
     */
    private function tableStyles(): string
    {
        return $this->declaration()
            .sprintf(
                '<a:tblStyleLst xmlns:a="%s" def="{5C22544A-7EE6-4342-B048-85BDC9FD1C3A}"/>',
                self::NS_A,
            );
    }

    private function slide(string $shapes): string
    {
        return $this->declaration()
            .sprintf(
                '<p:sld xmlns:a="%s" xmlns:r="%s" xmlns:p="%s"><p:cSld><p:spTree>'
                .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
                .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/>'
                .'<a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
                .'%s</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>',
                self::NS_A,
                self::NS_R,
                self::NS_P,
                $shapes,
            );
    }

    private function slideRelationships(): string
    {
        return $this->declaration()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            .'</Relationships>';
    }

    private function slideMaster(): string
    {
        return $this->declaration()
            .sprintf(
                '<p:sldMaster xmlns:a="%s" xmlns:r="%s" xmlns:p="%s"><p:cSld><p:bg>'
                .'<p:bgPr><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill>'
                .'<a:effectLst/></p:bgPr></p:bg><p:spTree>'
                .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
                .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/>'
                .'<a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
                .'</p:spTree></p:cSld>'
                .'<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" '
                .'accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" '
                .'accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
                .'<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
                .'</p:sldMaster>',
                self::NS_A,
                self::NS_R,
                self::NS_P,
            );
    }

    private function slideMasterRelationships(): string
    {
        return $this->declaration()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/slideLayout" Target="../slideLayouts/slideLayout1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/theme" Target="../theme/theme1.xml"/>'
            .'</Relationships>';
    }

    /**
     * One blank layout.
     *
     * Every slide here places its own shapes at absolute positions, so a
     * layout with placeholders would only fight them. Blank is honest about
     * that, and is a layout type PowerPoint offers itself.
     */
    private function slideLayout(): string
    {
        return $this->declaration()
            .sprintf(
                '<p:sldLayout xmlns:a="%s" xmlns:r="%s" xmlns:p="%s" type="blank" preserve="1">'
                .'<p:cSld name="Blank"><p:spTree>'
                .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
                .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/>'
                .'<a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
                .'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>',
                self::NS_A,
                self::NS_R,
                self::NS_P,
            );
    }

    private function slideLayoutRelationships(): string
    {
        return $this->declaration()
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
            .'relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>'
            .'</Relationships>';
    }

    /**
     * The theme.
     *
     * A slide master must reference one, and the schema requires a complete
     * format scheme - three fill styles, three line styles, three effect
     * styles and three background fill styles - so this is the shortest theme
     * that is actually valid rather than the shortest that looks plausible.
     *
     * The accent colours are the house palette, so a consultant who adds a
     * shape or a chart to the deck gets the brand rather than Office blue.
     */
    private function theme(): string
    {
        $gold = ReportBrand::toHex(ReportBrand::GOLD);
        $ink = ReportBrand::toHex(ReportBrand::INK);
        $sand = ReportBrand::toHex(ReportBrand::SAND);
        $muted = ReportBrand::toHex(ReportBrand::MUTED);

        $fill = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>';

        $line = '<a:ln w="9525" cap="flat" cmpd="sng" algn="ctr"><a:solidFill>'
            .'<a:schemeClr val="phClr"/></a:solidFill><a:prstDash val="solid"/></a:ln>';

        return $this->declaration()
            .sprintf(
                '<a:theme xmlns:a="%s" name="TotheIdea">'
                .'<a:themeElements>'
                .'<a:clrScheme name="TotheIdea">'
                .'<a:dk1><a:srgbClr val="%s"/></a:dk1>'
                .'<a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>'
                .'<a:dk2><a:srgbClr val="000000"/></a:dk2>'
                .'<a:lt2><a:srgbClr val="%s"/></a:lt2>'
                .'<a:accent1><a:srgbClr val="%s"/></a:accent1>'
                .'<a:accent2><a:srgbClr val="000000"/></a:accent2>'
                .'<a:accent3><a:srgbClr val="%s"/></a:accent3>'
                .'<a:accent4><a:srgbClr val="%s"/></a:accent4>'
                .'<a:accent5><a:srgbClr val="%s"/></a:accent5>'
                .'<a:accent6><a:srgbClr val="%s"/></a:accent6>'
                .'<a:hlink><a:srgbClr val="%s"/></a:hlink>'
                .'<a:folHlink><a:srgbClr val="%s"/></a:folHlink>'
                .'</a:clrScheme>'
                .'<a:fontScheme name="TotheIdea">'
                .'<a:majorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
                .'<a:minorFont><a:latin typeface="Arial"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont>'
                .'</a:fontScheme>'
                .'<a:fmtScheme name="TotheIdea">'
                .'<a:fillStyleLst>%s%s%s</a:fillStyleLst>'
                .'<a:lnStyleLst>%s%s%s</a:lnStyleLst>'
                .'<a:effectStyleLst>'
                .'<a:effectStyle><a:effectLst/></a:effectStyle>'
                .'<a:effectStyle><a:effectLst/></a:effectStyle>'
                .'<a:effectStyle><a:effectLst/></a:effectStyle>'
                .'</a:effectStyleLst>'
                .'<a:bgFillStyleLst>%s%s%s</a:bgFillStyleLst>'
                .'</a:fmtScheme>'
                .'</a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>',
                self::NS_A,
                $ink,
                $sand,
                $gold,
                $muted,
                $sand,
                $gold,
                $ink,
                $gold,
                $muted,
                $fill,
                $fill,
                $fill,
                $line,
                $line,
                $line,
                $fill,
                $fill,
                $fill,
            );
    }

    private function declaration(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
    }
}

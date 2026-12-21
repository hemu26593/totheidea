<?php

declare(strict_types=1);

namespace App\Domain\Visitors;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The one permanent public address of the health check, and its QR code
 * (ADR-020).
 *
 * PERMANENT IS THE WHOLE POINT. The URL carries no token, no version, no
 * campaign and no id of any kind — it is a bare path. That is what lets the QR
 * code be printed on a banner, a visiting card or a stall backdrop and keep
 * working after the questionnaire is reauthored: the form resolves the
 * currently published version at request time, so a new version changes what
 * the page asks and nothing about where it lives.
 *
 * It is therefore NOT a capability, and it is the opposite of an access grant
 * (ADR-015). A grant is a secret that names one enrolment and expires; this is
 * a public address that names nobody and never expires. Nothing is authorised
 * by holding it, because there is nothing behind it to reach: the page shows a
 * blank form and accepts one, and no visitor can read anything through it.
 *
 * WHY A LIBRARY FOR THE QR. bacon/bacon-qr-code was already in the dependency
 * tree — Laravel Fortify uses it for two-factor codes — and is now required
 * directly rather than used by accident through another package's lockfile.
 * It is not a new dependency and nothing new was installed for it. Writing a
 * QR encoder by hand would mean implementing Reed–Solomon error correction and
 * mask-pattern selection, and a subtle mistake there produces a code that
 * scans on the phone it was tested with and fails on a stranger's — which is
 * the one failure nobody would find out about.
 *
 * SVG, because print quality means vector. A raster file has a resolution and
 * a printer will eventually want a bigger one; an SVG has none and scans
 * identically at a 20 mm sticker and a 2 m backdrop. It also needs no imaging
 * extension to be installed on the server.
 */
class PublicAssessmentLink
{
    /**
     * Rendered edge, in SVG user units. A deliberate, documented default.
     */
    public const SIZE = 1024;

    /**
     * The permanent public URL.
     *
     * Built from the route, not from a configured string, so it cannot drift
     * away from the route that actually serves it.
     */
    public function url(): string
    {
        return route('visitors.health-check');
    }

    /**
     * The QR code as an SVG document, encoding exactly url() and nothing else.
     *
     * No tracking parameter is appended. A query string would make the printed
     * code and the copied link two different URLs, and the first thing anybody
     * would do on finding that out is wonder which one is right.
     */
    public function qrCodeSvg(?int $size = null): string
    {
        $writer = new Writer(new ImageRenderer(
            // margin 4 is the quiet zone the QR specification asks for. A
            // tighter one still scans on a screen and starts failing on paper
            // next to other ink, which is where this code lives.
            new RendererStyle($size ?? self::SIZE, margin: 4),
            new SvgImageBackEnd,
        ));

        return $writer->writeString(
            $this->url(),
            Encoder::DEFAULT_BYTE_MODE_ENCODING,
            // QUARTILE (~25% recoverable) rather than LOW, because these are
            // printed, and printed things get scuffed, folded and
            // photographed at an angle. The cost is a slightly denser code,
            // which does not matter at print sizes.
            ErrorCorrectionLevel::Q(),
        );
    }

    /**
     * The filename a printer receives.
     */
    public function qrCodeFilename(): string
    {
        return 'totheidea-health-check-360-qr.svg';
    }
}

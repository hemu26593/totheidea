<?php

declare(strict_types=1);

namespace App\Http\Controllers\Visitors;

use App\Domain\Visitors\PublicAssessmentLink;
use App\Http\Controllers\Controller;
use App\Models\VisitorAssessment;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The printable QR code for the public health check (ADR-020).
 *
 * INTERNAL, unlike the form it points at. The code itself encodes a public
 * address and is meant to be printed on a banner - but handing out the file is
 * an operator's act, so the download is authenticated and asks the same
 * permission as the leads screen it is offered from. That is not protecting a
 * secret; it is keeping the application's own surfaces consistent about who
 * may use them.
 *
 * SVG. Print quality means vector: a raster file has a resolution and a
 * printer will eventually want a larger one, while this scans identically on a
 * 20 mm sticker and a 2 m backdrop.
 *
 * The code is GENERATED ON EVERY REQUEST and stored nowhere. There is nothing
 * to cache - it is a deterministic function of one unchanging URL - and a
 * stored copy would be a second answer to "where does the QR point?" that
 * could outlive a change to the route.
 */
class HealthCheckQrCodeController extends Controller
{
    public function __construct(private readonly PublicAssessmentLink $link) {}

    public function __invoke(): Response
    {
        // Authorized here as well as by the route's can: middleware, because a
        // controller that can only be reached one way today can be reached
        // another way tomorrow.
        Gate::authorize('viewAny', VisitorAssessment::class);

        return response($this->link->qrCodeSvg(), 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => 'attachment; filename="'.$this->link->qrCodeFilename().'"',
            // A printed code must not be served from a stale cache after the
            // route it encodes has moved.
            'Cache-Control' => 'no-store, private',
        ]);
    }
}

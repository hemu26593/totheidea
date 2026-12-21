<?php

declare(strict_types=1);

namespace App\Http\Controllers\Visitors;

use App\Domain\Visitors\Reporting\VisitorReportExportService;
use App\Http\Controllers\Controller;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Handing over an approved visitor report (ADR-023).
 *
 * A CONTROLLER AND NOT A LIVEWIRE ACTION, because a download is a plain HTTP
 * response with its own content type and disposition - a Livewire round trip
 * cannot be one, and the two things a component can do instead (a redirect to
 * a signed URL, or a base64 payload in the page) are both worse: the first
 * puts the file behind something other than the policy, and the second puts a
 * business's whole assessment in the DOM.
 *
 * INTERNAL, ALWAYS. The route sits inside the authenticated group with
 * `can:visitors.view`, the policy is checked again here on the record itself,
 * and the file comes off a private disk. Nothing about this path is reachable
 * by a visitor, and the visitor is told what they were always told: that their
 * assessment was submitted. There is no public link, no email attachment and
 * no score.
 *
 * IT RENDERS ON DEMAND WHEN AUTHORIZED TO. An approved report has no file
 * until somebody asks for one, so the first authorized request produces it and
 * every later one serves the stored bytes. Somebody holding reports.view but
 * not reports.export can download a file that exists and cannot bring one into
 * being - which is the same line the customer report artifacts draw, and the
 * reason the refusal below says which permission is missing rather than just
 * failing.
 *
 * THIN. It resolves the version, delegates to the export service - which
 * authorizes, insists on approval, renders, stores and records - and returns a
 * response. It holds no rule of its own.
 */
class VisitorReportDownloadController extends Controller
{
    public function __invoke(
        VisitorReportVersion $reportVersion,
        string $format,
        VisitorReportExportService $exports,
    ): Response {
        Gate::authorize('download', $reportVersion);

        $artifact = $exports->artifactFor($reportVersion, $format);

        if ($artifact === null) {
            if (Gate::denies('export', $reportVersion)) {
                throw new AccessDeniedHttpException(
                    'This report has not been exported yet, and producing a file needs '
                    .'reports.export. Ask somebody who holds it to generate the download.'
                );
            }

            $artifact = $exports->export($reportVersion, $format, auth()->user());
        }

        $bytes = $exports->contents($artifact, auth()->user());

        return response($bytes, 200, [
            'Content-Type' => $artifact->mediaType(),
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf(
                'attachment; filename="%s"',
                $exports->filenameFor($reportVersion, $format),
            ),
            // A report about a business is not something to leave in a shared
            // cache or a proxy on the way to the browser.
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The formats this route accepts, for the route constraint.
     *
     * @return array<int, string>
     */
    public static function formats(): array
    {
        return VisitorReportArtifact::FORMATS;
    }
}

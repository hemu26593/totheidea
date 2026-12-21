<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting;

use App\Domain\Visitors\Reporting\Exports\VisitorReportPdf;
use App\Domain\Visitors\Reporting\Exports\VisitorReportPptx;
use App\Enums\AuditAction;
use App\Models\User;
use App\Models\VisitorReportArtifact;
use App\Models\VisitorReportVersion;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Turning an approved report into files, and handing those files over
 * (ADR-023).
 *
 * THE ORDER MATTERS AND IS DELIBERATE:
 *
 *   1. authorize   - the actor may export, per VisitorReportVersionPolicy
 *   2. require approval - an unapproved draft has no file and never will
 *   3. render      - the stored figures and the validated narrative, nothing else
 *   4. store + record - the file, its checksum, and who made it
 *
 * NOTHING UNAPPROVED IS EXPORTABLE. That refusal is the point of the whole
 * module: a model wrote an interpretation of a stranger's business, and until
 * a person who did not commission it has read and signed it off, there is no
 * file to hand anybody. A draft is readable on screen by authorized staff and
 * nowhere else.
 *
 * BOTH FORMATS READ THE SAME SAVED DATA. VisitorReportPdf and
 * VisitorReportPptx are both handed the same version and both read its
 * `figures` and `content` columns. Neither computes a number. So a PDF and a
 * PowerPoint of one approved report cannot disagree, which is the brief's
 * requirement and also the only way a consultation works.
 *
 * RENDERING IS DETERMINISTIC, so a second export of the same version produces
 * identical bytes - no creation timestamps in either writer, and fixed dates
 * in the archive. That is why one version has at most one file per format: the
 * row is reused rather than a second identical file being written beside it.
 *
 * FILES ARE PRIVATE. The configured disk is a private one; nothing links to a
 * path, nothing is served from public storage, and every retrieval
 * re-authorizes and re-verifies the checksum before handing bytes over.
 *
 * ARTIFACTS ARE NEVER READ BACK AS A DATA SOURCE. Nothing here extracts a
 * figure from a stored file. The figures are on the version; the file only
 * answers the different question of what was handed over, and only the bytes
 * can answer that.
 */
class VisitorReportExportService
{
    public function __construct(
        private readonly VisitorReportPdf $pdf,
        private readonly VisitorReportPptx $pptx,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Produce the file for one approved report, or return the one already
     * produced.
     */
    public function export(VisitorReportVersion $version, string $format, User $actor): VisitorReportArtifact
    {
        $this->assertFormatIsKnown($format);

        if (Gate::forUser($actor)->denies('export', $version)) {
            throw new RuntimeException(sprintf(
                'User %d cannot export a visitor report: reports.export is required. Writing a file '
                .'that leaves the system is a separate decision from reading a report on screen.',
                (int) $actor->getKey(),
            ));
        }

        $this->assertApproved($version);

        $existing = $this->artifactFor($version, $format);

        if ($existing !== null) {
            return $existing;
        }

        $bytes = $this->render($version, $format);
        $checksum = hash('sha256', $bytes);
        $disk = (string) config('ai.visitor_reports.disk', 'local');
        $path = $this->pathFor($version, $format, $checksum);

        try {
            return DB::transaction(function () use ($version, $format, $actor, $bytes, $checksum, $disk, $path): VisitorReportArtifact {
                Storage::disk($disk)->put($path, $bytes);

                $artifact = new VisitorReportArtifact;
                $artifact->forceFill([
                    'visitor_report_version_id' => $version->getKey(),
                    'format' => $format,
                    'disk' => $disk,
                    'path' => $path,
                    'checksum_sha256' => $checksum,
                    'byte_size' => strlen($bytes),
                    'generated_by' => $actor->getKey(),
                    'generated_at' => now(),
                ])->save();

                $fresh = $artifact->refresh();

                $this->audit->log(
                    action: AuditAction::VisitorReportExported,
                    auditable: $fresh,
                    newValues: [
                        'visitor_report_version_id' => (int) $version->getKey(),
                        'visitor_assessment_id' => (int) $version->visitor_assessment_id,
                        'version_number' => (int) $version->version_number,
                        'format' => $format,
                        'checksum_sha256' => $checksum,
                        'byte_size' => strlen($bytes),
                    ],
                    actor: $actor,
                );

                return $fresh;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Two people clicked Download at the same moment. Rendering is
            // deterministic, so the row the other request wrote describes
            // byte-identical content; this one wrote nothing.
            $winner = $this->artifactFor($version, $format);

            if ($winner !== null) {
                return $winner;
            }

            throw $e;
        }
    }

    /**
     * The delivered bytes, verified against the checksum recorded when they
     * were issued.
     *
     * A RETRIEVAL, not a data source: the caller gets a file to hand over,
     * never a figure to compute with.
     */
    public function contents(VisitorReportArtifact $artifact, User $actor): string
    {
        $version = $artifact->version;

        if ($version === null) {
            throw new RuntimeException(sprintf(
                'Visitor report artifact %d has no report version, so there is nothing to authorize '
                .'the download against.',
                (int) $artifact->getKey(),
            ));
        }

        if (Gate::forUser($actor)->denies('download', $version)) {
            throw new RuntimeException(sprintf(
                'User %d cannot download a visitor report: visitors.view, ai.analysis.view and '
                .'reports.view are required.',
                (int) $actor->getKey(),
            ));
        }

        $disk = Storage::disk($artifact->disk);

        if (! $disk->exists($artifact->path)) {
            throw new RuntimeException(sprintf(
                'Visitor report artifact %d is recorded but its file is missing from disk [%s].',
                (int) $artifact->getKey(),
                (string) $artifact->disk,
            ));
        }

        $bytes = (string) $disk->get($artifact->path);

        if (hash('sha256', $bytes) !== $artifact->checksum_sha256) {
            // The record says what was issued. If the file no longer matches,
            // it is not the file that was issued, and handing it over would be
            // worse than refusing.
            throw new RuntimeException(sprintf(
                'Visitor report artifact %d does not match its recorded checksum; the stored file is '
                .'not the one that was delivered.',
                (int) $artifact->getKey(),
            ));
        }

        $this->audit->log(
            action: AuditAction::VisitorReportDownloaded,
            auditable: $artifact,
            newValues: [
                'visitor_report_version_id' => (int) $artifact->visitor_report_version_id,
                'format' => (string) $artifact->format,
                'checksum_sha256' => (string) $artifact->checksum_sha256,
            ],
            actor: $actor,
        );

        return $bytes;
    }

    public function artifactFor(VisitorReportVersion $version, string $format): ?VisitorReportArtifact
    {
        return VisitorReportArtifact::query()
            ->where('visitor_report_version_id', $version->getKey())
            ->where('format', $format)
            ->first();
    }

    /**
     * What the browser should call the downloaded file.
     *
     * IT NAMES THE VERSION. "Which version is this?" is asked of a file sitting
     * in somebody's Downloads folder weeks later, so the answer has to be in
     * its name rather than only in a database row.
     */
    public function filenameFor(VisitorReportVersion $version, string $format): string
    {
        $figures = VisitorReportFigures::fromArray((array) $version->figures);

        $business = Str::of($figures->businessName)
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9]+/', '-')
            ->trim('-')
            ->lower()
            ->limit(60, '')
            ->value();

        return sprintf(
            'health-check-360-%s-%s.%s',
            $business === '' ? 'report' : $business,
            $version->label(),
            $format,
        );
    }

    /**
     * Rendering, dispatched by format.
     *
     * The two renderers are the only thing that differs between the formats.
     * Everything else - approval, authorization, storage, checksum, audit - is
     * identical, because the decision being made is identical.
     */
    private function render(VisitorReportVersion $version, string $format): string
    {
        return match ($format) {
            VisitorReportArtifact::FORMAT_PDF => $this->pdf->render($version),
            VisitorReportArtifact::FORMAT_PPTX => $this->pptx->render($version),
            default => throw new InvalidArgumentException("Unknown visitor report format [{$format}]."),
        };
    }

    /**
     * A path that carries its own checksum, under a per-assessment folder.
     */
    private function pathFor(VisitorReportVersion $version, string $format, string $checksum): string
    {
        return sprintf(
            'visitor-reports/%d/%d-%s.%s',
            (int) $version->visitor_assessment_id,
            (int) $version->version_number,
            substr($checksum, 0, 12),
            $format,
        );
    }

    private function assertApproved(VisitorReportVersion $version): void
    {
        if ($version->isApproved()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Visitor report version %d is [%s] and cannot be exported. A report is drafted by a '
            .'model and becomes a file only once a person who did not request it has approved it '
            .'- ADR-014.',
            (int) $version->getKey(),
            $version->status->value,
        ));
    }

    private function assertFormatIsKnown(string $format): void
    {
        if (! in_array($format, VisitorReportArtifact::FORMATS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown visitor report format [%s]. Expected one of: %s.',
                $format,
                implode(', ', VisitorReportArtifact::FORMATS),
            ));
        }
    }
}

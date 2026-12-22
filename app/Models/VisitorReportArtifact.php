<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VisitorReportArtifactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * A rendered visitor report file as delivered (ADR-023).
 *
 * NEVER A DATA SOURCE. Nothing reads a figure back out of a stored file. The
 * figures live on the approved version; this records only which bytes were
 * handed over, which is a different question and needs a different answer.
 *
 * IMMUTABLE, ON THE MODEL. Re-rendering an approved version produces identical
 * bytes - the layout code is deterministic and the figures cannot change - so
 * there is nothing legitimate to update. The guard is here rather than only in
 * the policy because `update` is unguarded and Gate::before would hand it to a
 * Super Admin.
 */
#[Fillable([])]
class VisitorReportArtifact extends Model
{
    /** @use HasFactory<VisitorReportArtifactFactory> */
    use HasFactory;

    public const FORMAT_PDF = 'pdf';

    public const FORMAT_PPTX = 'pptx';

    /** @var array<int, string> */
    public const FORMATS = [
        self::FORMAT_PDF,
        self::FORMAT_PPTX,
    ];

    /**
     * What a browser should be told each format is.
     *
     * Here rather than in the controller so the download route cannot label a
     * .pptx as something a client's machine then refuses to open.
     *
     * @var array<string, string>
     */
    public const MEDIA_TYPES = [
        self::FORMAT_PDF => 'application/pdf',
        self::FORMAT_PPTX => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'byte_size' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException(
                'A visitor report artifact is immutable. It is the record of exactly which bytes '
                .'were handed over.'
            );
        });

        static::deleting(function (): never {
            throw new RuntimeException(
                'A visitor report artifact is never deleted. It is the record of what was handed over.'
            );
        });
    }

    /**
     * @return BelongsTo<VisitorReportVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VisitorReportVersion::class, 'visitor_report_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function mediaType(): string
    {
        return self::MEDIA_TYPES[$this->format] ?? 'application/octet-stream';
    }
}

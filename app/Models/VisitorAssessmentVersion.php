<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VisitorAssessmentVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * An immutable published revision of the health check.
 *
 * This is the load-bearing record of the visitor module: an assessment binds
 * here, so this row and its questions are the evidence of what was actually
 * asked and which scoring scheme applied. Once published, the only permitted
 * change is archival.
 *
 * Enforced on the model rather than in a policy, for the same reason
 * FormVersion does it: a policy cannot make an invariant absolute, because
 * Gate::before short-circuits policies for a Super Admin on unguarded
 * abilities.
 *
 * Mass-assignment note: nothing about publication is fillable. Publishing goes
 * through ManufacturingHealthCheck, which holds the one-published-version
 * invariant.
 */
#[Fillable(['key', 'version_number', 'title', 'description', 'scoring_scheme_version'])]
class VisitorAssessmentVersion extends Model
{
    /** @use HasFactory<VisitorAssessmentVersionFactory> */
    use HasFactory;

    /**
     * Attributes that may still change after publication.
     *
     * Archiving a published version is permitted; rewriting it is not.
     *
     * @var array<int, string>
     */
    private const MUTABLE_AFTER_PUBLICATION = ['status', 'archived_at', 'updated_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if ($version->getOriginal('status') === 'draft') {
                return;
            }

            $rewritten = array_diff(array_keys($version->getDirty()), self::MUTABLE_AFTER_PUBLICATION);

            if ($rewritten !== []) {
                throw new RuntimeException(sprintf(
                    'Visitor assessment version %d is published and cannot be rewritten (%s). '
                    .'Author the next version instead.',
                    $version->getKey(),
                    implode(', ', $rewritten),
                ));
            }
        });

        static::deleting(function (self $version): never {
            throw new RuntimeException(
                'A visitor assessment version is never deleted: assessments bind to it as '
                .'evidence of what was asked and how it was scored.'
            );
        });
    }

    /**
     * @return HasMany<VisitorAssessmentQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(VisitorAssessmentQuestion::class)->orderBy('position');
    }

    /**
     * @return HasMany<VisitorAssessment, $this>
     */
    public function assessments(): HasMany
    {
        return $this->hasMany(VisitorAssessment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }
}

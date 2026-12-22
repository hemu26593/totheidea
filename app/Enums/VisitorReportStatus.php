<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where one visitor-report drafting attempt stands (ADR-023).
 *
 * FIVE STATES, NOT SIX. The customer pipeline distinguishes `succeeded` from
 * `awaiting_approval` because a successful generation there still has to be
 * turned into a draft form version before there is anything to review. A
 * visitor report has no such step: validated output IS the draft, so the
 * moment it validates there is something for a person to look at. Collapsing
 * the two here is not a shortcut - keeping a `succeeded` state nothing ever
 * leaves would be a stage with no decision in it.
 *
 * `failed` IS TERMINAL FOR THAT ATTEMPT AND IS RETAINED. The answers and the
 * scores are untouched; what failed is the interpretation. An operator sees
 * the reason and can ask again, which creates the next version rather than
 * resurrecting this one - so "it failed twice" stays visible.
 */
enum VisitorReportStatus: string
{
    /** Recorded before the provider is called, so an outage leaves evidence. */
    case Pending = 'pending';

    /** The provider refused, could not be reached, or answered unusably. */
    case Failed = 'failed';

    /** A validated draft exists and a human decision is outstanding. */
    case AwaitingApproval = 'awaiting_approval';

    /** A second person signed it off. Only now may it be exported. */
    case Approved = 'approved';

    case Rejected = 'rejected';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * A decision has been recorded and nothing further happens to this row.
     */
    public function isDecided(): bool
    {
        return $this === self::Approved || $this === self::Rejected;
    }

    /**
     * Asking again is the sensible next action.
     *
     * A failed attempt, or one a reviewer turned down - both leave the
     * assessment without a usable report, and both are answered by drafting
     * afresh rather than by editing what is there.
     */
    public function invitesRetry(): bool
    {
        return $this === self::Failed || $this === self::Rejected;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Drafting',
            self::Failed => 'Draft failed',
            self::AwaitingApproval => 'Awaiting approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who asked for a visitor report to be drafted (ADR-023).
 *
 * TWO KINDS OF REQUEST, AND THE DIFFERENCE IS RECORDED RATHER THAN INFERRED.
 * A draft queued automatically when a visitor submits the public form has no
 * requester - there is no user on that request, and inventing one would be a
 * lie in the audit trail that later reads as a named person having asked. A
 * draft an operator asks for on the detail screen has a real requester, and
 * that user is recorded.
 *
 * It is NOT derivable from `requested_by` being null alone: a column that
 * means two things depending on how you read it is how "the system did it" and
 * "we lost the user id" become indistinguishable. This enum says which.
 *
 * It also carries a consequence. A system-initiated draft has no generator who
 * could be disqualified from approving it, so any authorized reviewer may sign
 * it off. A staff-initiated one cannot be approved by the person who asked for
 * it (ADR-014), and that is checked against `requested_by`.
 */
enum VisitorReportInitiation: string
{
    /** Queued by a public submission. No user was present. */
    case System = 'system';

    /** A named internal user asked, on the lead's detail screen. */
    case Staff = 'staff';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::System => 'Drafted automatically on submission',
            self::Staff => 'Requested by staff',
        };
    }
}

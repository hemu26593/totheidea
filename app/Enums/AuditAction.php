<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Auditable actions (ADR-013).
 *
 * The authentication and RBAC cases came from Step 2. The BMP domain cases
 * below are the set Step 3B section 6.1 requires; they are declared here in
 * Phase 0 so that every later phase writes through one audit vocabulary
 * rather than growing a second audit system.
 *
 * The audit_logs schema extension that accompanies them — source and
 * access_grant_id — belongs to Phase 1, because its foreign key needs the
 * access_grants table.
 */
enum AuditAction: string
{
    // Authentication
    case Login = 'auth.login';
    case Logout = 'auth.logout';
    case LoginFailed = 'auth.login_failed';
    case LoginBlockedInactive = 'auth.login_blocked_inactive';
    case PasswordReset = 'auth.password_reset';

    // User administration
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserDeleted = 'user.deleted';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';

    // Roles and permissions
    case RoleAssigned = 'user.role_assigned';
    case RoleRevoked = 'user.role_revoked';
    case RolePermissionsChanged = 'role.permissions_changed';

    // Customers and enrolments
    case CustomerCreated = 'customer.created';
    case CustomerUpdated = 'customer.updated';
    case CustomerArchived = 'customer.archived';
    case CustomerContactConsentChanged = 'customer_contact.consent_changed';
    case EnrollmentCreated = 'enrollment.created';
    case EnrollmentWithdrawn = 'enrollment.withdrawn';
    case EnrollmentCompleted = 'enrollment.completed';
    case TermsAccepted = 'terms.accepted';

    // External access
    case AccessGrantIssued = 'access_grant.issued';
    case AccessGrantUsed = 'access_grant.used';
    case AccessGrantRevoked = 'access_grant.revoked';
    // A refused redemption. The caller is told nothing about why; staff can
    // see it here. A security path with no record of its failures is a blind
    // spot, and this is the only unauthenticated write path in the system.
    case AccessGrantDenied = 'access_grant.denied';

    // Forms, submissions and scoring
    case FormVersionPublished = 'form_version.published';
    case SubmissionSubmitted = 'submission.submitted';
    case SubmissionAmended = 'submission.amended';

    // Sessions and assignments
    //
    // Step 3B requires an audit entry on curriculum change, on schedule
    // change, cancellation and completion, and on assignment release and
    // closure. The four Step 2 cases below cover only marking and reviewing,
    // so the remaining events are named here rather than logged under a
    // borrowed action.
    case CurriculumChanged = 'curriculum.changed';
    case SessionScheduled = 'session.scheduled';
    case SessionRescheduled = 'session.rescheduled';
    case SessionCompleted = 'session.completed';
    case SessionCancelled = 'session.cancelled';
    case AttendanceMarked = 'attendance.marked';
    case AttendanceAmended = 'attendance.amended';
    case AssignmentReleased = 'assignment.released';
    case AssignmentClosed = 'assignment.closed';
    case AssignmentSubmitted = 'assignment.submitted';
    case AssignmentAccepted = 'assignment.accepted';
    case AssignmentReturned = 'assignment.returned';

    // Trackers
    case MmdEntryAmended = 'mmd_entry.amended';
    // Step 3B, table 31: "audit_logs on change". A revised target changes
    // every target-versus-actual conclusion drawn after it, so what it was
    // must survive.
    case MmdTargetSet = 'mmd_target.set';
    // Step 3B, table 29: "Amendable with audit - actuals arrive after
    // planning."
    case TimeGridAmended = 'time_grid_entry.amended';
    case FundPlanApproved = 'fund_plan.approved';

    // Business systems
    case HrPolicyPublished = 'hr_policy.published';
    case HrPolicyAcknowledged = 'hr_policy.acknowledged';

    // Outputs and AI
    case ReportGenerated = 'report.generated';
    case ReportExported = 'report.exported';
    // Step 3B table 40 requires an audit entry when a prompt version is
    // published. The Step 3B section 6.1 list names only generated/approved/
    // rejected, so this fourth action is added to satisfy table 40's own
    // requirement rather than reuse ai.generated, which would make the audit
    // trail report a prompt publication as an AI invocation.
    case AiPromptPublished = 'ai.prompt_published';
    case AiGenerated = 'ai.generated';
    case AiApproved = 'ai.approved';
    case AiRejected = 'ai.rejected';

    // Visitors and leads (ADR-019, ADR-020)
    //
    // A visitor assessment arrives on a public URL with no user behind it, so
    // its entry is an ActorSource::System write - the only kind of write in
    // this application that is neither an internal user nor an access grant.
    // It is recorded because an unauthenticated write path with no trail is a
    // blind spot, exactly as access_grant.denied is.
    case VisitorAssessmentRecorded = 'visitor_assessment.recorded';
    // A staff verdict on whether two leads are the same business. Recorded
    // because it is a judgement that changes how a lead is read, and because
    // changing one's mind later should show as a change rather than replace
    // the earlier conclusion silently.
    case VisitorMatchReviewed = 'visitor_match.reviewed';

    // Visitor health-check reports (ADR-023)
    //
    // A draft queued automatically by a public submission has no actor at all,
    // so its entry is another ActorSource::System write - the audit trail is
    // where "nobody asked for this, the form did" is recorded, and inventing a
    // requester to avoid a null would be a lie that later reads as a named
    // person having commissioned it.
    case VisitorReportRequested = 'visitor_report.requested';
    // The provider answered and the answer validated. Separate from
    // `requested` because the gap between them is where an outage lives.
    case VisitorReportDrafted = 'visitor_report.drafted';
    // The provider refused, could not be reached, or answered unusably.
    // Recorded because a failure is provenance too, and because repeated
    // failures are a pattern worth being able to see.
    case VisitorReportFailed = 'visitor_report.failed';
    case VisitorReportApproved = 'visitor_report.approved';
    case VisitorReportRejected = 'visitor_report.rejected';
    // A rendered file was produced. Export is a data-exfiltration boundary,
    // so it is recorded with the checksum of exactly which bytes were made.
    case VisitorReportExported = 'visitor_report.exported';
    // Somebody read a stored report back. Recorded separately from the export
    // because handing a file to a person is a different act from making it.
    case VisitorReportDownloaded = 'visitor_report.downloaded';

    public function label(): string
    {
        return match ($this) {
            self::Login => 'Signed in',
            self::Logout => 'Signed out',
            self::LoginFailed => 'Failed sign-in',
            self::LoginBlockedInactive => 'Sign-in blocked (inactive)',
            self::PasswordReset => 'Password reset',
            self::UserCreated => 'User created',
            self::UserUpdated => 'User updated',
            self::UserDeleted => 'User deleted',
            self::UserActivated => 'User activated',
            self::UserDeactivated => 'User deactivated',
            self::RoleAssigned => 'Role assigned',
            self::RoleRevoked => 'Role revoked',
            self::RolePermissionsChanged => 'Role permissions changed',
            self::CustomerCreated => 'Customer created',
            self::CustomerUpdated => 'Customer updated',
            self::CustomerArchived => 'Customer archived',
            self::CustomerContactConsentChanged => 'Contact consent changed',
            self::EnrollmentCreated => 'Enrolment created',
            self::EnrollmentWithdrawn => 'Enrolment withdrawn',
            self::EnrollmentCompleted => 'Enrolment completed',
            self::TermsAccepted => 'Terms accepted',
            self::AccessGrantIssued => 'Access grant issued',
            self::AccessGrantUsed => 'Access grant used',
            self::AccessGrantRevoked => 'Access grant revoked',
            self::AccessGrantDenied => 'Access grant refused',
            self::FormVersionPublished => 'Form version published',
            self::SubmissionSubmitted => 'Submission submitted',
            self::SubmissionAmended => 'Submission amended',
            self::CurriculumChanged => 'Curriculum changed',
            self::SessionScheduled => 'Session scheduled',
            self::SessionRescheduled => 'Session rescheduled',
            self::SessionCompleted => 'Session completed',
            self::SessionCancelled => 'Session cancelled',
            self::AttendanceMarked => 'Attendance marked',
            self::AttendanceAmended => 'Attendance amended',
            self::AssignmentReleased => 'Assignment released',
            self::AssignmentClosed => 'Assignment closed',
            self::AssignmentSubmitted => 'Assignment submitted',
            self::AssignmentAccepted => 'Assignment accepted',
            self::AssignmentReturned => 'Assignment returned',
            self::MmdEntryAmended => 'MMD entry amended',
            self::MmdTargetSet => 'MMD target set',
            self::TimeGridAmended => 'Time grid entry amended',
            self::FundPlanApproved => 'Fund plan approved',
            self::HrPolicyPublished => 'HR policy published',
            self::HrPolicyAcknowledged => 'HR policy acknowledged',
            self::ReportGenerated => 'Report generated',
            self::ReportExported => 'Report exported',
            self::AiPromptPublished => 'AI prompt version published',
            self::AiGenerated => 'AI generation created',
            self::AiApproved => 'AI generation approved',
            self::AiRejected => 'AI generation rejected',
            self::VisitorAssessmentRecorded => 'Health check submitted by a visitor',
            self::VisitorMatchReviewed => 'Possible repeat assessment reviewed',
            self::VisitorReportRequested => 'Visitor report draft requested',
            self::VisitorReportDrafted => 'Visitor report drafted',
            self::VisitorReportFailed => 'Visitor report drafting failed',
            self::VisitorReportApproved => 'Visitor report approved',
            self::VisitorReportRejected => 'Visitor report rejected',
            self::VisitorReportExported => 'Visitor report file produced',
            self::VisitorReportDownloaded => 'Visitor report downloaded',
        };
    }

    /**
     * Security-significant actions, for filtering the audit view.
     */
    public function isSecurityEvent(): bool
    {
        return in_array($this, [
            self::RoleAssigned,
            self::RoleRevoked,
            self::RolePermissionsChanged,
            self::UserDeleted,
            self::UserDeactivated,
            self::LoginBlockedInactive,
            // External access is the one unauthenticated write path in the
            // system, so issuing, using and revoking a grant are security
            // events in the same sense as a role change.
            self::AccessGrantIssued,
            self::AccessGrantUsed,
            self::AccessGrantRevoked,
            self::AccessGrantDenied,
        ], true);
    }
}

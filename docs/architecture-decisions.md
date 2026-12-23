# Architecture Decision Records

This file records architecture decisions for the BMP Digital Platform, with the
context that motivated each one and its consequences.

Decisions are append-only. If a decision is later reversed, add a new ADR that
supersedes the old one and mark the old one as superseded — do not quietly edit
history.

**Status legend:** `Accepted` · `Superseded by ADR-NNN` · `Deprecated`

---

## ADR-001: Laravel 13 is the application framework

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Laravel 13 is the application framework for the BMP Digital Platform.

### Context

The platform is a data-driven, form-heavy administrative application with
server-side authorisation requirements, background processing needs, and an
expected future AI integration. Laravel provides first-party support for all of
these — Eloquent, policies, queues, validation, migrations, and a mature testing
story — without assembling them from third-party parts.

Laravel 13 requires PHP ^8.3. The environment runs PHP 8.4.19, which satisfies
this with headroom.

### Consequences

- The framework's conventions govern structure; deviating from them needs a
  reason recorded here.
- The project inherits Laravel's release cadence and support window, and should
  track patch releases within the 13.x line.
- Laravel's built-in tooling (Pint, PHPUnit, Vite integration) is used in
  preference to alternatives, in line with ADR-002's bias against extra
  dependencies.

---

## ADR-002: The application is a modular monolith

**Status:** Accepted
**Date:** 2026-08-31

### Decision

The application is built as a modular monolith: a single deployable application,
internally organised into clear domain modules with explicit boundaries.

### Context

The BMP domain is cohesive — customers, batches, sessions, forms, assessments,
and reporting are tightly related and frequently queried together. Splitting
these across services would introduce network boundaries, distributed
transactions, and operational overhead for a team and workload that do not
require them.

At the same time, a structureless monolith degrades. Domain modules with
explicit boundaries keep the codebase navigable and preserve the option to
extract a service later if a genuine scaling or organisational need appears.

### Consequences

- Business logic belongs in service/domain classes, not controllers.
- Modules communicate through defined interfaces rather than reaching into each
  other's internals.
- Microservices are not to be introduced (see `CLAUDE.md`, Architecture rule 13).
  Reversing this requires a superseding ADR.
- Long-running work is handled with queued jobs inside the monolith, not by
  splitting out a service.

---

## ADR-003: Customers/businesses are NOT authentication users

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Customers (the businesses enrolled in the BMP programme) are domain records. They
are **not** authentication principals. There is no customer login.

### Context

It is a common and costly modelling error to conflate "an entity the system holds
data about" with "an account that logs in". Doing so drags authentication
concerns — passwords, sessions, resets, lockouts, MFA — into what should be a
plain domain entity, and it blurs the authorisation model: it becomes unclear
whether a check is asking "who is acting?" or "whose data is this?".

In the BMP programme, internal staff operate the platform on behalf of
customers. Customers do not need and are not intended to have direct access.

### Consequences

- The `Customer` model must not use `Authenticatable`, and must not carry
  credentials.
- `Customer` and `User` are separate models with separate tables and separate
  lifecycles.
- "Which customer does this record belong to?" is an ownership question answered
  by a foreign key; "who is allowed to see it?" is an authorisation question
  answered by a policy. These stay distinct.
- If customer-facing access is ever required, it must be designed deliberately
  under a new ADR — not by adding a login to the `Customer` model.

---

## ADR-004: Only internal authorized users will eventually authenticate

**Status:** Accepted — deferral resolved by ADR-009 (2026-08-31)
**Date:** 2026-08-31

> **Update.** The core decision below still holds: internal users are the only
> authentication principals. The *deferral* it describes is finished. ADR-009
> selected session authentication with Laravel Fortify, ADR-008 and ADR-010
> settled roles and permissions, and the `users` table now carries `is_active`,
> `last_login_at` and `last_login_ip`. The two consequences about "before the
> starter kit decision is made" and the table being "otherwise untouched" are
> therefore historical, and are kept unedited per the append-only convention.

### Decision

The only authentication principals are authorised internal users. Authentication
is intentionally deferred; the starter kit will be selected and configured as a
separate, explicit step.

### Context

Authentication is a security-critical boundary and the choice of starter kit
(session-based, SPA, or API token) constrains the front-end architecture. Making
that choice as a side effect of scaffolding would lock in a decision that
deserves its own deliberation.

Deferring it is safe precisely because ADR-003 removes customer authentication
from scope — there is no second, harder auth surface waiting.

### Consequences

- No custom authentication, customer authentication, or BMP-specific auth logic
  is to be written before the starter kit decision is made.
- The default `users` table from Laravel's baseline migrations exists but is
  otherwise untouched.
- Authorisation is enforced server-side via policies, independent of whichever
  authentication mechanism is chosen (see `CLAUDE.md`, Architecture rules 5 and 8).
- Internal user roles/permissions will be designed alongside the starter kit
  decision.

---

## ADR-005: SQLite is used for the current development environment

**Status:** Accepted
**Date:** 2026-08-31

### Decision

The development environment uses SQLite, with the database file at
`database/database.sqlite`. The test suite uses in-memory SQLite.

### Context

No MySQL server is available in the current development environment: no `mysql`
or `mysqld` binary is installed, no database process is running, and nothing is
listening on port 3306. SQLite requires no server, is supported first-class by
Laravel 13 (it is the skeleton's default), and the required PHP extensions
(`pdo_sqlite`, `sqlite3`) are present.

This unblocks foundation work without provisioning infrastructure prematurely.

### Consequences

- `DB_DATABASE` is left unset so Laravel resolves the absolute path via
  `database_path()`, which is independent of the working directory.
- `phpunit.xml` pins tests to `:memory:`, so tests never touch development data.
- SQLite and MySQL differ in type affinity, strictness, constraint enforcement,
  and concurrency. Migrations and queries must be written portably, and
  SQLite-specific behaviour must not be relied upon.
- This is a development-environment decision only. It does not determine the
  production database — see ADR-006.

---

## ADR-006: MySQL is the intended production relational database

**Status:** Accepted
**Date:** 2026-08-31

### Decision

MySQL is the intended production relational database, unless changed during
architecture review.

### Context

MySQL is the expected production target for this platform. Recording it now
means development work can be kept portable from the start, rather than
discovering SQLite-specific assumptions at deployment time.

This decision is explicitly provisional and is a scheduled topic for
architecture review, where the production data store will be confirmed against
real requirements (expected data volume, reporting and analytics workload,
concurrency, hosting, and operational support).

### Consequences

- Development must avoid SQLite-only constructs so the MySQL switch is
  mechanical.
- `.env.example` carries commented MySQL settings as the documented path
  forward.
- Before production, the application must be run against a real MySQL instance,
  with the full migration set and test suite executed against it. Passing tests
  on SQLite is not evidence that the schema is MySQL-correct.
- If architecture review selects a different database, that decision supersedes
  this ADR and must be recorded as a new ADR.

---

## ADR-007: Internal users only; customers do not authenticate

**Status:** Accepted
**Date:** 2026-08-31
**Extends:** ADR-003

### Decision

Only internal staff authenticate. Public registration is not enabled and no
customer-facing authentication surface exists.

### Context

ADR-003 established that customers are domain records rather than authentication
principals. This ADR records how that is enforced in the implementation.

Fortify's features are opt-in: `Features::registration()` is simply absent from
`config/fortify.php`, so the `/register` route is never registered. There is no
controller to reach, nothing to remember to delete during an upgrade, and no
"disabled" flag that could be flipped by accident.

Accounts are created by authorized staff through user administration.

### Consequences

- `RegistrationDisabledTest` asserts the feature is off, no `register` route
  name exists, and both `/register` endpoints return 404. It is a regression
  test against a future Fortify upgrade re-enabling the feature.
- Any future customer-facing access must be designed under a new ADR, and must
  not be delivered by adding authentication to the `Customer` model.

---

## ADR-008: Three V1 roles — Super Admin, Admin, Staff

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Exactly three roles exist: `super-admin`, `admin`, `staff`. No others are
created. Super Admin is granted through `Gate::before()` rather than stored
permission grants.

### Context

Roles are defined as explicit allowlists in `config/authorization.php`, never by
subtraction. "Full access minus four permissions" would silently grant every
permission added in future to that role, before anyone reviewed the decision.

Super Admin is the exception, and is deliberately computed rather than stored:
a permission added next year is covered automatically, with no reseed and no
second source of truth that can drift from the config.

### Consequences

- The seeder stores no permissions against `super-admin`; `Gate::before` is the
  only grant path. `PermissionMatrixTest` asserts a Super Admin holds a
  permission that does not exist in the config at all.
- `UserRole::rank()` (Staff 1, Admin 2, Super Admin 3) exists solely for the
  privilege-hierarchy comparisons in ADR-012. It is never persisted on the user.
- Adding a fourth role requires a superseding ADR. `PermissionMatrixTest`
  asserts the role set is exactly these three.

---

## ADR-009: Session-based authentication

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Cookie/session authentication via Laravel's `web` guard with the database
session driver, using Laravel Fortify as the authentication backend. No API
tokens, no OAuth, no SPA token exchange. Email verification is not enabled.

### Context

This is a server-rendered internal application; session authentication is the
simplest correct choice. The **database** session driver specifically is what
makes forced logout and immediate revocation possible — see ADR-013's
deactivation requirements. A file or cookie driver could not be indexed by user.

Fortify was chosen over Breeze, Jetstream, and the official starter kits because
its features are opt-in flags rather than generated code to delete, and because
it provides the security-sensitive plumbing (login throttling, single-use reset
tokens, password confirmation) that would otherwise be hand-written.

Email verification is not enabled because accounts are created by an
administrator who already controls the address; a verification round-trip would
add a step without adding assurance.

### Consequences

- Login throttling is keyed on **email + IP together**. IP alone locks out a
  whole office behind one NAT; email alone lets anyone lock out a colleague
  whose address they know.
- "Remember me" is deliberately not offered: a long-lived authentication cookie
  is a poor trade on an internal administrative tool.
- A failed password-reset-link request returns the same response as a successful
  one (`NonEnumeratingPasswordResetLinkResponse`). Laravel's default reports
  "We can't find a user with that email address", which turns the public
  endpoint into an account-enumeration oracle.
- Two-factor authentication and passkeys are not enabled; Fortify ships the
  dependencies, so enabling either is a config change plus a migration.

---

## ADR-010: Role and permission based authorization

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Authorization is permission-based, using `spatie/laravel-permission`. Roles and
permissions are defined in `config/authorization.php` and reconciled into the
database by an idempotent seeder. Application code never names a role.

### Context

The chain is `User → Role → Permission → Policy/Middleware → Action`. Code asks
about capabilities (`$user->can('customers.edit')`), never about identity
(`$user->hasRole('admin')`). This keeps the role set changeable without auditing
every call site.

Spatie earns its place because it integrates with Laravel's native `Gate`:
`can()`, `@can`, `authorize()` and `can:` middleware all work unchanged, so
call sites stay framework-standard and the package remains removable.

Defining permissions in config rather than a management UI means permission
names are version-controlled, code-reviewed, and diffable.

### Consequences

- Spatie's `role:` middleware is deliberately **unused** — using it would put
  role names back into application code.
- Wildcard permissions are not enabled. `users.*` would silently absorb every
  future `users` permission, reintroducing definition-by-subtraction.
- The seeder deletes permissions and roles absent from the config, so a rename
  cannot leave an orphaned grant behind.
- **Spatie caches the permission map.** Every code path that mutates roles or
  permissions must call `forgetCachedPermissions()`. Forgetting this produces
  authorization that is correct in tests and stale in production — the seeder
  and the test base class both reset it explicitly.
- `PermissionMatrixTest` asserts every (role × permission) pair against the
  config in both directions, so the specification and the implementation cannot
  drift.

---

## ADR-011: Customer deletion is replaced by archival

**Status:** Accepted
**Date:** 2026-08-31

### Decision

There is no `customers.delete` permission. Customer removal in normal operations
is `customers.archive` — a reversible soft-removal.

### Context

Permanently destroying a customer would cascade to its batches, sessions,
assessments and attendance records. Those are programme delivery evidence and
may carry retention obligations. An accidental hard delete is unrecoverable and
also destroys the audit trail's subject.

Archival covers every legitimate operational need: the customer disappears from
working views while the record and its history remain.

### Consequences

- `customers.delete` does not exist as a permission. `PermissionMatrixTest`
  asserts its absence, so reintroducing it requires a deliberate, reviewed
  change rather than an incidental one.
- Genuine erasure (a GDPR request, for example) is a separate, deliberate
  process to be designed under its own ADR — not a permission granted to a role
  for day-to-day use.
- Archive/restore semantics belong to the customer module and are not built yet.

---

## ADR-012: Role assignment is protected by privilege hierarchy

**Status:** Accepted
**Date:** 2026-08-31

### Decision

Two server-side invariants govern user administration:

1. **A user may only assign roles ranked at or below their own.** Admin may
   assign Admin and Staff, never Super Admin. Staff may assign nothing.
2. **A user may only act on users they rank at or above.** Admin cannot modify,
   demote, deactivate or delete a Super Admin.

Plus self-protection: no user may change their own role, deactivate their own
account, or delete their own account, at any rank.

### Context

This closes the escalation path in the original permission model. Admin held
`users.create` and `users.edit` but not `roles.manage` — which looked safe, but
`roles.manage` governs *defining* roles, and nothing governed *assigning* one to
a user. Since role assignment happens on the user form, an Admin could have
created a Super Admin, or granted it to themselves, bypassing every Admin
exclusion in two clicks.

`users.assign_role` was added as a distinct permission, and the rank invariant
enforces the boundary independently of it.

**Note on rank equality:** the general principle "never assign a role with
privilege equal to or higher than your own" and the explicit rule "Admin can
assign Admin or Staff" conflict at rank equality. The explicit per-role rule was
implemented (Admin may assign Admin), on the grounds that lateral assignment is
not escalation and an organisation needs more than one person able to create
Admins. Tightening to strictly-lower is a one-line change in
`UserService::canAssignRole()`.

### The `Gate::before` caveat

Super Admin is granted every permission through `Gate::before`. Returning `true`
unconditionally would also short-circuit the policies implementing the
safeguards above — the guards would not apply to the only role able to trigger
them.

`config('authorization.guarded_abilities')` lists `delete`, `deactivate` and
`assignRole`. `Gate::before` returns `null` for those, so they fall through to
`UserPolicy`. `SuperAdminSafeguardsTest` asserts this directly.

### Lockout protection

At least one **active** Super Admin must exist at all times. Deletion,
deactivation and demotion are the same event from the invariant's perspective
and pass through one guard, inside a transaction using `lockForUpdate()` so two
concurrent demotions cannot each observe one remaining Super Admin and both
proceed, leaving zero.

**`lockForUpdate()` is a no-op on SQLite**, which serialises writes globally.
The guard is therefore correct but not genuinely exercised in development.

**Validation against MySQL is deliberately deferred** until staging or
production infrastructure exists (decided 2026-08-31). No MySQL server is
available in the current environment, so the alternative would be either
provisioning one prematurely or writing an unverifiable claim. The deferral is
recorded here as an accepted, tracked risk rather than an oversight: the first
staging environment must run the full suite against MySQL and exercise
concurrent demotion specifically, before the guard can be relied on in anger.

Over HTTP this guard is largely subsumed by the self-action rule — only a Super
Admin outranks a Super Admin, so any *active* Super Admin actor implies the
target is not the last active one. Its real value is for console commands,
queued jobs and races, where no policy has run.

### Consequences

- Recovery from a violated invariant is `php artisan bmp:promote-super-admin`,
  which runs outside the HTTP authorization stack. **Shell access to the server
  is therefore equivalent to Super Admin** and must be governed accordingly.
  The promotion is audited.
- Provision at least two Super Admins. With exactly one, that account can never
  be demoted or deactivated by anyone.
- The role select in the UI is filtered for convenience only; the server
  re-checks the rank rule on save. Submitting a role absent from the list is
  rejected, not accepted.

---

## ADR-013: Audit logging is part of the authentication/RBAC foundation

**Status:** Accepted
**Date:** 2026-08-31

### Decision

A reusable, append-only `audit_logs` table and an `AuditLogger` service are part
of this phase rather than a later one. Authentication and user-administration
events are recorded through it.

### Context

The Super Admin safeguards and the privilege hierarchy are only as good as the
ability to see when they were exercised. Without an audit trail, a role
assignment or a deactivation leaves no evidence of who did it or when — and
Admin is deliberately denied `audit.view` precisely so the log is a check on
Admin behaviour, which only works if it exists.

The table is polymorphic and the enum is extensible so future domain modules
record through the same architecture rather than growing their own.

### Consequences

- Entries are immutable: `AuditLog` throws on update and delete. An audit trail
  that can be edited is not evidence.
- `AuditLogger` redacts password and token attributes unconditionally, whatever
  the caller passes — the log is read by more people than the records it
  describes.
- `actor_label` denormalises the actor's email so the trail stays readable after
  the actor's account is deleted (`actor_id` is nulled by the foreign key).
- Updates record only the attributes that actually changed, so the entry shows
  the change rather than a full copy of the record twice.
- Customer and BMP domain auditing is **not** built. Only the reusable
  foundation and the auth/RBAC events exist.

---

## ADR-014: AI-generated forms require independent approval

**Status:** Accepted
**Date:** 2026-08-31

### Decision

`ai.forms.generate` and `ai.forms.approve` are separate permissions, and a user
may not approve an AI form generation they personally generated. The future
AI form-generation record must carry `generated_by`.

No AI functionality is implemented in this phase — this records the
authorization architecture it must be built against.

### Context

Both permissions are currently granted to Admin and Super Admin. Without a
further rule, one person can generate a form and approve their own output,
making approval a workflow step rather than a control.

This matters more for AI output than for human work: model output is a
*proposal* that must be independently validated before it drives assessment
(CLAUDE.md, AI rules 2 and 3). An unreviewed AI-generated form could shape
scoring for an entire batch.

Recording it now is deliberate, because it is a **data-model** constraint: the
generation record needs `generated_by` from its first migration. Retrofitting
provenance onto existing rows later is far harder than including it.

### Consequences

- The future `AiFormGenerationPolicy::approve()` must return false when
  `$generation->generated_by === $user->id`, regardless of permissions held.
- Super Admin may approve where operationally appropriate, but the self-approval
  rule should apply to them too by default — `approve` should be added to
  `guarded_abilities` when that policy is built, so `Gate::before` does not
  bypass it. This is the same trap ADR-012 documents.
- An organisation with exactly one Admin cannot approve AI forms at all without
  a Super Admin. That is the intended consequence of separating the duties.
- `ai.analysis.generate` and `ai.analysis.view` carry no equivalent rule:
  analysis is advisory output, not an approval gate.

---

## ADR-015: External participants act through a capability, never an account

**Status:** Accepted
**Date:** 2026-09-09

### Decision

A participating business reaches the platform through exactly two
unauthenticated routes:

```
GET  /external/forms/{token}
POST /external/forms/{token}
```

The token in the path is the whole of the authority. It is presented again on
every request and re-validated from the database by `AccessGrantRedeemer`;
nothing about the caller survives between requests. `GET` calls `authorize()`
and consumes nothing, so a link may be opened, half-filled and reopened. `POST`
saves progress the same way, and only submitting reaches `redeem()` and spends
one of the grant's uses.

No customer, enrolment, form, version or submission identifier is accepted from
the request. Every one of them is resolved from the grant, so there is nothing
in a URL or a payload for a participant to substitute.

This does not weaken ADR-003, ADR-004 or ADR-007, and it must not be read as
softening them. There is still no Customer login, no customer password, no
customer guard, no customer session and no customer dashboard. A `Customer` is
still not `Authenticatable`. What exists is a scoped, expiring capability for
one action on one resource — closer to a signed URL than to an account.

### Context

The AccessGrant domain was built in Phase 5 and was complete: hashed tokens,
scope asserted at issue and again at redemption, atomic use counting, uniform
refusals. What it never had was an HTTP surface, so a business could not
actually fill in its own form; staff had to capture answers on their behalf.
Phase 11 UAT raised that as the one CRITICAL gap in the workflow.

The alternative — a customer portal with accounts — was rejected for the same
reasons ADR-003 records. An account is a standing identity that must be
provisioned, recovered, revoked and audited, and it grants access to whatever
that identity can reach. A capability grants one action on one resource and
then expires whether anyone remembers it or not.

### Consequences

- The default-deny route audit in `RouteAuthorizationTest` now carries one
  documented exclusion. Any *other* route that leaves the authenticated area
  still fails that test.
- Two rate limits apply, doing different jobs. Route-level `throttle` bounds
  request volume. The redeemer's own limiter bounds token *guessing*, and it
  counts refusals rather than uses — a participant re-presents their token on
  every saved answer, so counting successes would lock a business out of its
  own link partway through a long form.
- The external view is a plain HTML form rather than a Livewire component, so
  it works with no JavaScript on an unknown device. It shares the question-type
  mapping with the internal renderer through `AnswerValueMapper`; neither view
  writes an answer itself.

## Final permission matrix (V1)

42 permissions across 7 groups. Legend: **✔** granted · **·** not granted ·
**RANK** granted subject to the ADR-012 rank rule.

Super Admin resolves through `Gate::before` and holds no stored grants; the
column shows the effective result.

| Permission | Super Admin | Admin | Staff |
| --- | :---: | :---: | :---: |
| **User administration** | | | |
| `users.view` | ✔ | ✔ | · |
| `users.create` | ✔ | ✔ | · |
| `users.edit` | ✔ | ✔ | · |
| `users.delete` | ✔ | · | · |
| `users.assign_role` | ✔ | RANK | · |
| `roles.manage` | ✔ | · | · |
| **Customer management** | | | |
| `customers.view` | ✔ | ✔ | ✔ |
| `customers.create` | ✔ | ✔ | · |
| `customers.edit` | ✔ | ✔ | ✔ |
| `customers.archive` | ✔ | ✔ | · |
| **BMP operations** | | | |
| `batches.view` | ✔ | ✔ | ✔ |
| `batches.create` | ✔ | ✔ | · |
| `batches.edit` | ✔ | ✔ | · |
| `batches.archive` | ✔ | ✔ | · |
| `sessions.view` | ✔ | ✔ | ✔ |
| `sessions.create` | ✔ | ✔ | ✔ |
| `sessions.edit` | ✔ | ✔ | ✔ |
| `sessions.complete` | ✔ | ✔ | ✔ |
| `sessions.archive` | ✔ | ✔ | · |
| `forms.view` | ✔ | ✔ | ✔ |
| `forms.create` | ✔ | ✔ | · |
| `forms.edit` | ✔ | ✔ | · |
| `forms.publish` | ✔ | ✔ | · |
| `forms.archive` | ✔ | ✔ | · |
| `assessments.view` | ✔ | ✔ | ✔ |
| `assessments.manage` | ✔ | ✔ | ✔ |
| `attendance.view` | ✔ | ✔ | ✔ |
| `attendance.manage` | ✔ | ✔ | ✔ |
| `assignments.view` | ✔ | ✔ | ✔ |
| `assignments.create` | ✔ | ✔ | ✔ |
| `assignments.edit` | ✔ | ✔ | ✔ |
| `assignments.complete` | ✔ | ✔ | ✔ |
| `assignments.archive` | ✔ | ✔ | · |
| **Analytics** | | | |
| `analytics.view` | ✔ | ✔ | ✔ |
| **Reports** | | | |
| `reports.view` | ✔ | ✔ | ✔ |
| `reports.export` | ✔ | ✔ | · |
| **AI** | | | |
| `ai.forms.generate` | ✔ | ✔ | · |
| `ai.forms.approve` | ✔ | ✔ | · |
| `ai.analysis.generate` | ✔ | ✔ | · |
| `ai.analysis.view` | ✔ | ✔ | ✔ |
| **System** | | | |
| `settings.manage` | ✔ | · | · |
| `audit.view` | ✔ | · | · |

**Totals:** Super Admin 42 (computed) · Admin 38 stored · Staff 19 stored.

Permissions alone do not decide user administration. The rank rules and
self-protection guards in ADR-012 apply on top, which is why an Admin holding
`users.edit` still cannot edit a Super Admin.

---

## ADR-016: A confirmed customer enters the programme by batch assignment alone

**Status:** Accepted
**Date:** 2026-09-15

### Context

The client confirmed a change to the business rule: every customer entered into
this system is already a final, confirmed customer. The workflow the operator
performed until now was

```
Customer → (activate) → Enrol → Batch
```

which asked them to complete two further actions after creating a record that
was, by the client's account, already complete.

Two things are worth separating, because the brief that prompted this named
only the first. There was never a payment gate: nothing in the codebase blocked
any feature on payment, `enrollments.payment_due_date` is nullable and read only
by notification trigger 7, and an enrolment has always been `status = 'enrolled'`
from the moment it exists. What did exist was a `prospect` customer status with
a separate **Activate** action, and an enrolment step the operator had to
remember on a different screen.

### Decision

Programme entry is one action. `CustomerService::createInBatch()` creates the
customer and, when a batch is chosen, the enrolment, inside one transaction. A
customer is created with `status = 'active'`, because a confirmed customer was
never a prospect.

**Enrollment is retained, unchanged, as an internal record.** Twelve tables
carry a NOT NULL `enrollment_id` and resolve customer isolation through it
(ADR-004); it is also what keeps a repeat participant's two runs apart. It is no
longer a step anybody performs — the UI speaks of Programme and Batch, and the
word "enrol" has left the operator's vocabulary — but it remains the ownership
spine and nothing about its structure, its service or its policy has moved.

The same action captures the primary contact, because a form link is addressed
to one and a business created without one could not be sent anything until
somebody reopened the record. It is created through `CustomerContactService`
with its existing primary flag — the flag `RecipientResolver`,
`Customer::primaryContact()` and `FormLinkService` already read — so there is no
second primary-contact mechanism, and managing contacts after that (further
contacts, promotion, consent, archiving) stays on the customer's own screen,
which already does all of it.

Assignment stays optional, so a customer may still be recorded before their
batch is known, and changing which batch an existing customer sits in remains on
the Programme screen, where it carries its own history. The contact block is
optional on the same grounds, with one condition: a name without an address is
refused, because `RecipientResolver` skips a contact that has no email and such
a row would quietly defeat the reason the block exists.

### Consequences

`payment_due_date` and `PaymentDueTrigger` were kept at the time, on the
grounds that they were a reminder rather than a prerequisite. **ADR-017
supersedes that**: the client has since confirmed the application tracks no
payment information at all, and both are gone.

The `prospect` status remains a valid value and stays in
`CustomerDirectory::STATUSES`, so rows created under the previous rule are
unchanged and still listable. The column default is untouched; status is set on
the insert instead, so nothing outside `CustomerService` changes behaviour.

No migration was required, and no existing data was rewritten.


---

## ADR-017: No onboarding, no enrolment workflow, no payment information

**Status:** Accepted
**Date:** 2026-10-10

### Context

ADR-016 made batch assignment the whole of programme entry but stopped short of
removing the machinery behind it. The Programme tab still exposed enrol,
withdraw and complete as actions; `prospect` still existed as a customer status;
and `payment_due_date` survived on the argument that a reminder is not a gate.

The client has now settled all three. Every customer added to this system is
already onboarded, confirmed and in a batch. There is no prospect queue, no
enrolment step, and no payment information this application needs to hold.

### Decision

**Enrolment is now wholly internal.** The Livewire component, its view, its
route and its workspace tab are deleted. A customer's batch is shown read-only
on their own page, with no action on the row. Enrolment itself is retained
unchanged as the ownership spine - twelve tables carry a NOT NULL
`enrollment_id` and resolve customer isolation through it, and it is what keeps
a repeat participant's two runs apart - but `CustomerService::createInBatch` is
now the only thing that creates one.

**The batch and the primary contact are required when a customer is created.**
This follows from the deletion rather than decorating it: with no enrolment
screen, nothing downstream would supply a missing batch, and a business with no
contact cannot be sent a form link. Accepting either would create a record the
application has no way to finish.

**`prospect` is retired.** It described a stage this business does not have, and
offering it as a filter sent staff looking for a queue that does not exist. The
column default becomes `active` and existing non-archived rows are moved to
`active`. Archived customers are deliberately excluded: archival is a real end
state, and reviving one would lose history.

**Payment tracking is gone entirely** - the column, the trigger, its content,
its configuration and its tests.

### Consequences

`EnrollmentService::withdraw()` and `::complete()` keep their tests but have no
caller in the UI. They are deliberately left: `enrollments.status` is read
across the application, and deleting its only writers would freeze the column
at `enrolled` forever - a larger semantic change than was asked for, and one
that would have to be undone the first time a participant withdraws.

Historical `notification_dispatches` rows with `trigger_key = 'payment_due'`
survive and still render: `NotificationContent::for()` falls back to a generic
message for a key it does not recognise, so removing the trigger orphans
nothing.

The create-customer screen now refuses when no batch exists, pointing at the
Batches screen. That is a real ordering requirement, not a defect: a programme
with no batch has nowhere to put a participant.

---

## ADR-018: The participant questionnaire, and handing a form link to the operator

**Status:** Accepted
**Date:** 2026-10-13

### Context

The client's own instrument - the Participant Business Analysis Questionnaire by
Raajul Parekh, twelve sections and forty-nine questions - has to exist in the
application as data, be given to every new participant, and be completable by a
business with no account.

Two existing decisions stood in the way of the last part. `FormLinkService` was
written to email the link and deliberately NOT to return the URL, on the
grounds that nothing upstream had any use for it and returning it would invite
it into a log or a view. And `MAIL_MAILER` defaults to `log` in this project,
with no transport configured anywhere - so "email the link" currently means
"write the link into `laravel.log`", which no business will ever read.

The result was a workflow that looked complete and delivered nothing.

### Decision

**The questionnaire is reference content, not demonstration data.**
`ParticipantQuestionnaireSeeder` publishes it through the real form engine -
`FormBuilderService` for every row, `FormPublishingService` for the version -
and is registered in `DatabaseSeeder` alongside roles and the first
administrator. It is idempotent in the strongest available sense: a published
version is immutable because submissions bind to it as the record of what was
asked, so an already-published questionnaire is left exactly as it is. Changing
the instrument means authoring the next version on the Form templates screen.

**Nothing on it is scored.** Its last section is titled "Business Readiness
Score", and its questions are categorical with no numeric mapping defined
anywhere by the client. The template is unscored, no question carries a
`max_score` and no option carries a `score_value`. Section 12 is a heading
carried verbatim, exactly as G / C / M is.

**Only Section 1 is required.** The source document marks nothing as mandatory.
Those eight answers are what attribute the rest to a business; requiring more
would be inventing a rule and would let a blank field block a submission.

**Association with a customer is the scoped link, and nothing else.** The
questionnaire is one global template answered by every business, so there is no
per-customer assignment row to create - what makes it *this* business's form is
an access grant for (their enrolment, the published version, `complete_form`).
That grant is the association, the authority and the audit entry at once.
`ParticipantQuestionnaire::assign()` issues it when a customer is entered into a
batch, and refuses to issue a second while one is live, so editing a customer or
re-running a seeder cannot produce a duplicate.

**The issued URL is now returned to the operator who issued it, once.** This
reverses the "never returned" rule above, and the reasoning that supported it:
with no mail transport, a link nobody can copy is a link nobody can send. The
plaintext token still exists only in memory for one response, still reaches no
row, no log, no job payload and no redirect of its own, and the database still
holds only its SHA-256 hash. `FormLinkService::issue()` returns it inside
`IssuedLink`; `send()` keeps its old behaviour for the Send button; and
`deliveryIsConfigured()` decides whether a message is also pushed out, treating
`log` and `array` as what they are - not transports.

**`questions.visible_when` finally has an evaluator.** The document asks which
platform performs best and then, only when the answer is Other, which platform
that is. `QuestionVisibility` reads a two-field rule (one controlling question,
the option values that reveal this one) and nothing more: it is not an
expression language and it is never executed. A question whose condition is
unmet is not shown, is never counted as an outstanding required answer, and has
any answer it already holds cleared by `SubmissionService::pruneHiddenAnswers()`
- because a retracted answer that survives into a report is worse than no answer
at all. A malformed or dangling rule shows the question, since dropping a
question from an instrument somebody is assessed on is the worse failure.

### Consequences

`CustomerService::createInBatch()` now returns `ProgrammeEntry` rather than
`Customer`: the action produces a link that cannot be fetched back afterwards,
so it has to come out with the result. The questionnaire link is issued AFTER
the customer's transaction commits - a message must not go out for a customer
that was then rolled back, and a refusal must not destroy a customer who is
otherwise complete. A refusal is reported on the result instead, and the
operator sees what did not happen.

A deployment that has not been seeded has no questionnaire. That is a
legitimate state and not a precondition for a customer: entry still succeeds,
and the screen says why no link was created.

`demo:reset` clears `form_templates`, so the demo pipeline republishes the
questionnaire too. The demonstration dataset therefore contains six forms -
five demonstration instruments and the client's real one - and its customers
hold genuinely issued links rather than fabricated tokens.

---

## ADR-019: Visitors are not customers, and the health check is not a customer form

**Status:** Accepted
**Date:** 2026-12-21

### Context

The client runs a public-facing instrument, the **Manufacturing Business Health
Check 360°**, as a lead-generation exercise. A manufacturer answers 35 rated
questions from a permanent public URL or QR code, without an account and without
any prior relationship, and the business gets back an internally reviewed
report. The person answering is a *visitor*: someone who may never become a
customer, and who must not be treated as one by the act of answering.

Two source files define the instrument, and both were supplied by the client:

- `TotheIdea_Google_Form_Question_Bank.csv` — the exact wording and order of the
  35 questions, as a linear scale from 0 ("Not available") to 5 ("Excellent").
- `TotheIdea_Manufacturing_Health_Check_360.xlsx` — the visitor fields, the
  rating labels, the scoring formulas and the dashboard interpretations.

The two were compared row by row before any code was written. They agree
exactly: same department, same stage, same question text, same order, including
the en dash in question 35. Neither file is read at runtime.

The application already has a form engine (ADR-015, ADR-018), a scoring service,
an AI generation + approval pipeline (ADR-014) and a report artifact layer. The
question was whether a visitor assessment is one more thing that engine does.

It is not, and the obstruction is structural rather than stylistic:

1. **`form_submissions` requires both an enrolment and a customer.**
   `enrollment_id` and `customer_id` are each NOT NULL with RESTRICT. A visitor
   has neither. Recording one there means inventing a customer and an enrolment
   for somebody who has not bought anything — exactly the fabrication that
   `Enrollment`'s own ADR-017 exists to prevent.
2. **A global form template is offered to every customer.**
   `Livewire\Customers\Forms::availableTemplates()` returns every global
   template with a published version. A visitor instrument published there would
   appear on every customer's Forms tab and be issuable as a customer access
   grant, which is the opposite of what it is for.
3. **`questions` has one axis, and the health check has two.** Questions belong
   to a section; the health check's questions belong to a *department* and a
   *stage*, and a stage total aggregates across all seven departments. The
   second axis would have to be smuggled into `bank_key` or `skill_area_id` and
   parsed back out at scoring time — a scoring rule hidden in a string.
4. **`ScoringService` writes `submission_scores`**, which are keyed to those
   customer-bound submissions, so the scoring half could not be reused either.

### Decision

**The visitor module has its own five tables and shares none of the
customer-owned ones.** `visitor_assessment_versions`,
`visitor_assessment_questions`, `visitor_assessments`,
`visitor_assessment_ratings` and `visitor_assessment_scores`. Not one of them
carries a `customer_id`, an `enrollment_id`, a `batch_id` or an
`access_grant_id`, and no BMP table gained a column pointing the other way.
`VisitorAssessment` has no `customer()`, `enrollment()`, `batch()` or
`accessGrant()` relation — not an omission, an invariant, and
`VisitorIsolationTest` asserts the absence of each by schema introspection and
by reflection, because a deliberate absence that nothing checks is a comment.

The separation is also carried in the signatures: `VisitorAssessmentService`
accepts no `Customer`, no `Enrollment`, no `User` and no `AccessGrant`. There
is no parameter through which a visitor assessment could be attributed to a
customer, so the rule cannot be broken by a caller passing the wrong thing.

**What is reused is the conventions, not the tables.** A published version is
immutable and refuses to be rewritten or deleted, exactly as `FormVersion` does.
Positions are unique within a version. An answered version is RESTRICT, never
cascade. Scores go through a `writeThrough()` gate that only the owning service
opens, and are append-only, exactly as `SubmissionScore` is. The seeder is
idempotent by refusal, exactly as `ParticipantQuestionnaireSeeder` is. One rule,
one implementation — the five stages are `ProductivityStage`, the enum the BMP
domain already declares, not a second copy of the same five words.

**The instrument lives in code and is published by a seeder.**
`ManufacturingHealthCheck` holds the canonical definition — all 35 questions
with their department and stage — as application code, and
`ManufacturingHealthCheckSeeder` publishes it from `DatabaseSeeder`. Production
never reads a spreadsheet: the workbook and the CSV are source documents that
were compared, transcribed once and verified against the stored rows, and they
are not deployed. Running the seeder again publishes nothing: an already
published version is left exactly as it is, and existing assessments therefore
keep the wording and the scoring scheme they were assessed against.

**Scoring is deterministic application code, and the bands are implemented
rather than deferred.** `HealthCheckScorer` is pure: no database, no clock, no
request. It groups each rating by the question's *own* department and stage,
never by position arithmetic, so a question filed under the wrong heading
changes the answer rather than hiding. The three band sets come from the
client's own workbook formulas, verbatim:

- department total /25 — `0–9` High, `10–17` Medium, `18–25` Maintain
- stage total /35 — `0–13` Needs attention, `14–24` Improve consistency,
  `25–35` Strong
- overall total /175 — `0–35` Critical, `36–70` Weak, `71–105` Developing,
  `106–140` Good, `141–175` Excellent

This is the difference between this module and the heat-map bands that
`ScoringService::bandFor()` still refuses to guess: there, no mapping exists and
inventing one would be inventing the client's product; here, the client defined
the thresholds themselves and the application implements what they wrote.
Scores are stored as integers, bands are computed from those integers, and a
percentage is derived from the applicable denominator for display only —
`percentage()` is a method on `ScoreLine` and `VisitorAssessmentScore`, and
there is no percentage column anywhere.

The workbook's own caveat travels with the instrument, as
`ManufacturingHealthCheck::CAVEAT`: these are proposed internal assessment
bands, not industry benchmarks, and a score indicates self-reported system
maturity, not an audit certification.

**Every question requires an integer from 0 to 5, and nothing is preselected.**
`RatingSheet` refuses a missing answer, a null, an empty string, a non-integer,
anything out of range, and any rating for a question outside the version — and
it does so *before* the transaction opens, so an incomplete submission writes
nothing at all rather than a partial row. Zero is a valid answer and a blank is
not nought; the refusal says so, because the two are different claims about a
business. No default, no preselected value, no `DEFAULT_RATING` constant exists
for a UI to inherit.

**An assessment is a record, so it is never rewritten.**
`visitor_assessments` has no `status` column and no draft state: a row exists
only once 35 validated ratings have been accepted. The model refuses `updating`
and `deleting` outright. This is enforced on the model and not only in the
policy, because `Gate::before` grants a Super Admin every ability outside
`authorization.guarded_abilities` — the policy alone would not stop one, and
`VisitorIsolationTest` records that fact rather than wishing it away. A
correction is a fresh assessment. A re-score appends.

**Reading leads is its own permission.** `visitors.view` is a new permission in
`config/authorization.php`, held by Admin and Staff and resolved for Super Admin
through `Gate::before`. It is not a reading of `customers.view`, because a
visitor is not a customer and the two audiences will not stay aligned. Export
stays behind `reports.export`, which Staff does not hold. There is no `create`
ability on `VisitorAssessmentPolicy`: visitors create their own assessments, and
no internal user enters a lead on their behalf.

### Consequences

The BMP domain's own guards had to be made aware of the new tables, and each was
made *stricter* in the process rather than merely wider:
`SchemaIntegrityTest` now names the five visitor tables in a `VISITOR_TABLES`
allowlist and separately asserts that none of them owns customer data, so "no
table beyond the current phase may exist" still holds; `DomainVocabularyTest`
asserts the exact enum filenames instead of counting them; and `ScoringTest`
asserts per gate which service opens it, instead of tallying the files that
mention `writeThrough(`.

**The AI pipeline cannot be reused as it stands, and must not be bent to fit.**
`ai_generations.customer_id` is NOT NULL ("there is no unscoped generation") and
`generated_by` is NOT NULL ("an external access grant can never invoke it").
Drafting a visitor report through that table would require a dummy customer or a
fabricated requester, and both are refused. A later phase therefore needs a
parallel provenance record for visitor report drafts, which **reuses ADR-014's
invariant rather than weakening it**: the user who requests a draft can never be
the user who approves it, `approve` stays in `guarded_abilities` so
`Gate::before` cannot bypass it, and the approval row stays unique per draft. A
visitor report becomes downloadable only once an authorized reviewer has
approved it; nothing is published to anyone on the model's say-so.

`report_artifacts` *is* reusable: it is already polymorphic on
`subject_type`/`subject_id` with a nullable `generated_by`, so a visitor
assessment can be its subject and an unattributed artifact is already a valid
state. `ReportScope::customerIdFor()` fails closed on an unknown subject type,
which is the correct default; extending it for a subject that has no owning
customer is a deliberate change to make when that phase is built, not a
side-effect of this one.

This phase registers no route and no screen, and `VisitorIsolationTest` asserts
that: the only unauthenticated surface in the application is still the two
external form routes of ADR-015. The public URL and the QR code are a later
phase, and when they arrive the token is not the authority — there is nothing to
authorize, because a visitor assessment grants access to nothing.

---

## ADR-020: The public health check is an address, not a capability

**Status:** Accepted
**Date:** 2026-12-21

### Context

ADR-019 built the visitor health-check domain with no route and no screen. This
decision adds the three surfaces that make it usable: one permanent public form
for visitors, a printable QR code that resolves to it, and the internal
Visitors & leads list and detail screens.

The application already had exactly one unauthenticated surface — the external
participant form of ADR-015 — and that one is built on a very specific idea: the
token *is* the authority. It is re-validated from the database on every request,
it is scoped to one customer's one form, and spending it is a write. Reusing
that shape here was the obvious first instinct and it is wrong, because the two
surfaces answer different questions.

An ADR-015 link answers **"may this person see this form?"**. There is
customer-owned data behind it, so something has to decide. The health-check URL
answers nothing: there is no record behind it, no customer, no prior
relationship, and nothing to read. It is printed on a banner at an exhibition
and handed to strangers. A capability that everyone holds is not a capability —
it is an address.

That distinction is not pedantry. It decides what the URL may contain (nothing
per-visitor, or printed material expires), what it may reveal (nothing about
anyone who answered before), what rate limiting means (a hall full of people
behind one NAT address is normal traffic, not an attack), and what "submitted
twice" means (one person's phone, not two claims on one grant).

Three further forces shaped this phase:

1. **Exhibition-hall networks drop requests.** A visitor on a shared stand
   connection taps Submit, sees nothing happen, and taps again. The browser
   itself may retry a POST it believes was lost. Both produce two identical
   requests, and both must produce one assessment.
2. **The same business answers more than once.** The client expects a manufacturer
   to retake the health check later, and expects two colleagues from one company
   to answer separately. Those are different events with the same company name,
   and the staff screen has to tell them apart without the application guessing.
3. **Phase 1's rows are immutable.** `VisitorAssessment` blocks `update` and
   `delete` on the model itself, not merely in the policy. Anything this phase
   learns about an assessment after the fact cannot be written onto it.

### Decision

**The public form is a plain HTML form, not a Livewire component.** A Livewire
component is a set of publicly invocable endpoints; exposing one anonymously
means every public method on it is an anonymous endpoint. A `<form method="POST">`
has exactly one. It also works with JavaScript disabled and survives a single
failed request without losing the sitting, which matters more on a stand
connection than live validation does.

**Idempotency is a UNIQUE index, not a disabled button.** The server issues a
`submission_token` when it renders the form, the form carries it back, and
`visitor_assessments.submission_token` is UNIQUE. `VisitorAssessmentService`
checks for the token before it writes and catches
`UniqueConstraintViolationException` if the check and the insert race: the loser
rolls back its whole transaction and returns the winner's assessment. The
disabled Submit button and the re-rendered confirmation are courtesies on top.
The guarantee is in the schema, where a slow connection cannot reach it.

The confirmation is **rendered from the POST**, not redirected to. A redirect
would turn a reload into a fresh GET and a fresh token; rendering directly means
a reload re-posts the same token, which by the rule above writes nothing.

**A repeat is a fact; a possible repeat is a question.** Those are different
kinds of claim and they are stored differently:

- *Repeat assessment* — same normalised company **and** same normalised email.
  This is derived on read by `RepeatAssessmentResolver` from
  `company_key`/`email_key` and is never stored as a verdict. The preceding
  assessment is whichever one of that identity was submitted immediately before,
  so a third sitting links to the second and the second to the first.
- *Possible repeat* — same normalised company and same normalised mobile, with a
  **different** email. The application cannot know whether that is one person
  with two addresses or two colleagues sharing an office number, so it does not
  decide. An authorized user confirms or dismisses it, and that decision is a row
  in `visitor_match_reviews` — a separate table, with its own actor, timestamp
  and audit entry.

Keeping the verdict in its own table is what lets Phase 1's immutability stand.
There is no `status`, `reviewed_at`, `is_duplicate` or `repeat_of_id` column on
`visitor_assessments`, and `SchemaIntegrityTest` asserts that there is not.

**The normalised keys are an index of what the visitor typed, not a judgement
about it.** `VisitorIdentity` lowercases and strips non-alphanumerics from the
company, lowercases and trims the email, and keeps the last ten digits of the
mobile so that `+91 98765 43210` and `098765 43210` match. It deliberately does
*not* strip legal suffixes, undo Gmail's dots and plus-addressing, or
transliterate: each of those would merge two businesses that a human can tell
apart, and a false merge is worse than a missed one when the output is a sales
conversation. The original values are stored untouched alongside.

**The QR code encodes the bare URL and nothing else.** It is rendered as SVG, so
it is vector art at any print size and needs no imaging extension, and it is
generated on demand from `route('visitors.health-check')` rather than stored.
There is no version, campaign or token in the query string, so printed material
stays valid when the questionnaire's published version changes — which is the
whole point of a permanent code. `bacon/bacon-qr-code` was already present as a
transitive dependency of Laravel Fortify; this phase promotes it to a direct
requirement rather than adding one.

**The visitor sees a confirmation and nothing else.** No score, no band, no
indication that the application recognised their company, and no link to an
earlier assessment. A public form that reveals "we have seen you before" reveals
one business's activity to whoever is holding the phone.

**Reviewing a match is its own permission.** `visitors.view` is a read;
confirming or dismissing a possible repeat is a write, so it is
`visitors.review`, granted explicitly to Admin and Staff in
`config/authorization.php`. The Livewire screens authorize in `mount()` and again
in `render()` and in every action, the assessment identifier is `#[Locked]`, and
`Show::decide()` re-reads the assessment and re-checks that the candidate is one
the resolver actually produced before it writes — a request body cannot nominate
an arbitrary pair.

**`city` and `industry` became optional.** The brief requires name, company,
mobile and email; everything else is a nicety. A required field a visitor cannot
answer is a lead lost at the stand, so `VisitorDetails` takes them as nullable
and the columns were made nullable to match. The four identifying fields stay
required, and every rating stays required — zero is an answer, blank is not.

**Rate limits are deliberately generous** (`config/visitors.php`: 120 opens and
40 submissions per minute per IP). A QR code at a trade fair means a hundred
visitors sharing one NAT address; a limit tuned for a login form would refuse
the event it exists to serve. There is deliberately no "enabled" switch: a
permanent printed URL that an operator can silently turn off is a dead end
nobody notices.

### Consequences

The application now has **four** unauthenticated routes, not two, and the tests
that policed "exactly two" were extended rather than relaxed.
`VisitorIsolationTest` asserts the exact four controller methods, that no
Livewire component is reachable unauthenticated, and separately that the public
health check is an address and not a capability — it accepts no identifier of
any kind from the request. `ExternalFormAccessTest`,
`ExternalAccessUatTest` and `RouteAuthorizationTest` each name the new routes
with the reason they are public, so adding a fifth still breaks a test.

Three things remain open and are not faults:

- **CSRF applies to the public POST.** A visitor who leaves the form open past
  the session lifetime gets a 419 and loses their answers. The alternative —
  exempting the route — trades a rare annoyance for a permanently forgeable
  endpoint, so the token stays. If it proves to bite in the field, the fix is a
  longer session lifetime for that one route, not an exemption.
- **No honeypot or CAPTCHA.** Both reject real visitors some of the time, and at
  this volume a junk lead costs a staff member ten seconds while a rejected one
  costs a customer. Revisit when there is evidence of abuse, not before.
- **Still no visitor-facing result.** The visitor is told their assessment was
  submitted, and that is all the application promises. Drafting, approving and
  delivering the report is Phase 3, under ADR-014's two-person rule and with the
  parallel provenance record ADR-019 specifies — `ai_generations` still cannot be
  reused, because it demands a customer and a requester a visitor does not have.

---

## ADR-021: A freshly issued link is handed over, never stored

**Status:** Accepted
**Date:** 2026-12-21

### Context

ADR-018 reversed the earlier "the URL is never returned" rule and let
`FormLinkService::issue()` hand the link's URL back to the operator who asked
for it, because this deployment has no mail transport configured and a link
nobody can copy is a link nobody can send. `IssuedLink` records the lifetime
that reversal assumes: the plaintext exists for one response and is "never
stored, audited, logged, queued or put into a redirect of its own".

It was stored. Both screens handed the URL over by flashing it into the
session, and `SESSION_DRIVER` here is `database`:

```php
session()->flash('issued_link', ['url' => $link->url, ...]);
```

On the **customer-creation** path that flash had to outlive a redirect —
`save()` flashed, then redirected to the business page, which rendered the
panel — so the URL was written into a `sessions` row and stayed there until the
operator's next request consumed it.

This was verified by observation rather than inference, against an isolated
database with `SESSION_DRIVER=database` and `SESSION_ENCRYPT=false`, driving
both real screens over HTTP with session middleware enabled:

- Holding the redirect, the `sessions` row carried `issued_link.url`, 80
  characters including the 43-character single-use token.
- Abandoning the redirect — the tab closed, the connection lost, the operator
  who never arrives — left it there, still present with no further request
  made. Nothing else consumes a flash, so it would have stayed until the
  session was rewritten or garbage-collected, up to `SESSION_LIFETIME`.

A literal `LIKE '%/external/forms/%'` search of the `payload` column found
nothing in either state, which is how it went unnoticed: the payload is JSON
inside base64, and `json_encode` escapes the slashes, so the route never
appears in the stored text as written.

The **Forms tab** path did not persist it. That screen renders the panel in the
very response that issues the link, so the flash was written and read inside
one request and was gone before the session was saved. It was correct, but only
incidentally — by Livewire's flash handling in an update response, not by
anything the code asked for.

### Decision

**A link is rendered by the response that issues it, and that response does not
redirect.** The redirect was the whole reason a store was needed: there is
nowhere to carry a URL across one except somewhere that outlives the response,
and every such place outlives it by too much. Creating a customer now shows the
link panel on the screen the operator is already on, with a link to the new
business record to follow once they have copied it. Editing a customer, and
creating one that got no link, still redirect — with nothing to hand over there
is nothing to stay for.

**The URL is held in a protected property for the duration of that one
request** — `App\Livewire\Concerns\HandsOverIssuedLink`, used by both screens so
there is one implementation of the rule. Not a session flash, which is a write
to a store. Not a public Livewire property either: Livewire serialises public
properties into the component snapshot and sends them to the browser on every
subsequent update, which would keep a single-use token travelling for as long
as the page stayed open. Protected properties are not serialised and do not
survive the request, which is exactly the lifetime the plaintext should have.

**The business page no longer renders an issued-link panel at all.** It was the
redirect's destination and the only reason the flash existed.

Nothing else changed: fourteen-day expiry, single use, revocation of the
previous link on reissue, the audit entry, and email delivery where a transport
is configured are all untouched, and `IssuedLinkHandoverTest` pins each of them
alongside the handover itself.

**No session configuration was changed.** Encrypting sessions, shortening their
lifetime or moving the driver would each be a site-wide change made for one
feature, and none of them makes storing a capability correct — an encrypted
store is still a store.

### Consequences

Copying a link is still one action, and the operator now sees it before they
navigate rather than on a page they are redirected to, where a refresh made it
vanish. Refreshing either screen issues nothing, revokes nothing, and does not
show the link again, which is the behaviour a single-use token requires:
`IssuedLinkHandoverTest` asserts all three, and that a link copied before three
refreshes still opens the questionnaire signed out.

The regression test fails against the old handover with the defect named —
*"A form link reached the session store. Offending keys: issued_link.url"* —
and it decodes the payload rather than searching the column, so the escaping
that hid this cannot hide it again.

**One thing this decision does not address, found while verifying it.** On
redemption, the *recipient's own* session row carries the form URL under
`_previous.url`, Laravel's record of the last page visited, which `StartSession`
writes for every route in the `web` group. That is the token holder's own
session, holding a link already in their address bar and history, so it is a
different question from staff handover and is deliberately out of this ADR's
scope. It is worth answering separately, because it puts live plaintext tokens
of in-flight links in the `sessions` table and so undoes, for their lifetime,
the hashing that `access_grants` exists to provide.

---

## ADR-022: The framework must not record a capability URL as a previous page

**Status:** Accepted
**Date:** 2026-12-21

### Context

ADR-021 stopped the *staff* side of a form link reaching session storage.
Verifying it surfaced the other side of the same problem, in the recipient's
own session rather than the operator's.

`Illuminate\Session\Middleware\StartSession::storeCurrentUrl()` records
`$request->fullUrl()` under `_previous.url` for every GET that resolves to a
route, so that `back()` and the post-login intended redirect have somewhere to
go. For `/external/forms/{token}` that URL **is** the credential: the path
carries the plaintext single-use token, and `SESSION_DRIVER` here is
`database`. A participant opening their own link therefore wrote a live token
into a `sessions` row.

Observed in an isolated database with `SESSION_DRIVER=database` and
`SESSION_ENCRYPT=false`, driving the real routes:

```
row 0: user_id=1    keys=[_token _previous _flash login_web_<hash>]  route_at=[]
row 1: user_id=null keys=[_token _previous _flash]                   route_at=[_previous.url (len 80)]
```

Row 1 is the recipient's. Eighty characters, the forty-three-character token
among them. As with ADR-021 a `LIKE '%/external/forms/%'` against the column
finds nothing, because the payload is JSON inside base64 and `json_encode`
escapes the slashes.

This matters because `access_grants` stores only a SHA-256 hash of the token,
precisely so that database access does not yield working links. A row carrying
the plaintext undoes that for every link currently being filled in. It is a
narrower exposure than the staff one — it is the token holder's own session,
holding a link already in their address bar and history — but it is the same
class of mistake and it is in the same table.

### Decision

**The write is prevented where it happens, scoped by route.**
`App\Http\Middleware\StartSessionWithoutCapabilityUrls` extends the framework's
`StartSession` and overrides `storeCurrentUrl()`: for the two routes named in
its `CAPABILITY_ROUTES` constant it does not record the URL, and for every
other route it calls the parent unchanged.

It has to be done there rather than in a middleware appended to the route
group, because of where the write sits in the request:

```php
$response = $next($request);     // every route middleware has now finished
$this->storeCurrentUrl(...);     // the write
$this->addCookieToResponse($response, $session);
$this->saveSession($request);    // persisted here
```

Nothing a route can attach runs between those last two lines, so anything that
cleared `_previous.url` from inside the pipeline would be overwritten a moment
later. The replacement is registered for the `web` group in
`bootstrap/app.php`; the *scoping* is the override's own route check, which is
asserted by name so that renaming the prefix cannot silently reopen it.

It also **clears** an existing grant-bearing previous URL when it sees one, so
a session that already carries one stops carrying it at its next request rather
than at its expiry. No production sessions were purged.

**Skipping the write is safe on this surface**, which was checked path by path
rather than assumed. `_previous.url` has two consumers — `back()` and the
intended-URL redirect — and the external form uses neither:
`ExternalFormController` contains no `back()`, no `url()->previous()` and no
`validate()`; a missing required answer returns the rendered form directly
rather than redirecting; the save path redirects to a named route it builds
from the token it was handed; and a recipient never logs in, so there is no
intended URL. The framework already skips this write for AJAX, prefetch and
precognitive requests, so a GET that leaves the previous URL alone is an
ordinary state for the application to be in.

**Sessions and CSRF are untouched.** The session still starts, still persists
and still carries the token the form's POST is checked against. Only one
attribute is withheld, on two routes.

### Consequences

No configuration change is needed to deploy this: it is code, and it applies
wherever the application runs, on any session driver.

The public health check keeps the framework's behaviour, and should: ADR-020
makes its URL an *address* rather than a capability, so there is nothing in it
to withhold. `ExternalFormSessionExposureTest` asserts that, asserts that an
ordinary authenticated route still records its previous URL, and checks the
recipient's session after the first GET, a save and its redirect, a resume, a
refused submission, a successful submission, a spent link and an unknown token.
It decodes the payload rather than searching the column, inspects every
persisted field rather than one known key, asserts that a row exists at all so
it cannot pass vacuously, and checks the session state the request finished
with as well as the row — because Laravel's test client does not keep one
session id across every request, so a row scan alone can inspect a stale row.
Six of its eleven tests fail against the unfixed code.

One thing deliberately left alone: hosting access logs. A web server that logs
request paths logs these URLs too. That is a real exposure and a separate
surface, with its own owner and its own fix, and nothing in this decision
should be read as a claim about it. The claim here is about application session
storage only.

---

## ADR-023: A visitor report is drafted by a model, settled by a person, and rendered from figures the model never saw

**Status:** Accepted
**Date:** 2026-12-21

### Context

ADR-019 and ADR-020 end at a scored, immutable assessment and three internal
screens. The remaining ask is the part a consultant actually carries into a
meeting: a written interpretation of those scores, reviewed by someone, as a
PDF and a PowerPoint.

Three things made this awkward to bolt onto what already existed.

**`ai_generations` cannot hold it.** That table requires a customer and a
requesting user. A visitor has neither, and ADR-019's whole point is that
inventing one is the mistake this module exists not to make. The same applies
to `report_artifacts`, which carries customer `ReportScope` ownership.

**The model must not be the source of any number.** CLAUDE.md's AI rule 2 is
not a style preference here: the scores are the client's own workbook formulas,
already computed deterministically, and a report that quietly re-derived them
in prose would be wrong in a way nobody would notice until a meeting.

**Two files must say the same thing.** A PDF and a deck rendered independently
from the same database will drift the moment either is edited.

### Decision

**Three tables of its own.** `visitor_report_versions`,
`visitor_report_approvals` and `visitor_report_artifacts`. A version belongs to
an assessment and to the instrument version that was answered; it carries no
`customer_id`, no `enrollment_id` and no `access_grant_id`, and its
`requested_by` is nullable because an automatic draft has no staff member to
credit. `VisitorReportService` accepts no `Customer`, `Enrollment` or
`AccessGrant` — the signature is the guarantee, exactly as it is for
`VisitorAssessmentService`.

**The figures are snapshotted onto the version before the provider is called,
and both exports read that snapshot.** `VisitorReportFigures` is assembled from
the stored scores, not recomputed, written into an immutable `figures` column
(the model throws on any attempt to change it), and handed to
`VisitorReportPdf` and `VisitorReportPptx` alike. The two files agree because
there is one set of numbers, not two renderings of a query. Formatting that
both files do — the readable assessment date, for instance — lives on the
figures for the same reason.

**The model is asked for prose and nothing else.** `VisitorReportPrompt`'s
schema contains no `integer` and no `number` field anywhere: an executive
summary, findings and actions per department, a sentence per stage, and
consultation questions. A test asserts the absence, because a numeric field
added later would be the whole failure mode reintroduced quietly.

**Every finding must cite questions, and the citations are checked.**
`VisitorReportValidator` runs the schema, then cross-checks that each of the
seven departments and five stages appears exactly once, and that every
`question_refs` entry parses, exists in *this* instrument version, and belongs
to the department it was cited under. It also refuses output carrying a
currency amount, an ROI or payback claim, an industry benchmark, a percentile
or a peer-group comparison — the five things the brief forbids and a model will
otherwise supply unprompted. A violation fails the draft; it does not get
edited into shape.

**References are positions, never ids.** A question is `Q7` because it is the
seventh question of the published version. No primary key, no token and no
identifying field reaches the provider: not the visitor's name, the company
name, the email, the mobile, the city, or the submitting IP. The non-identifying
profile that does go — industry, turnover range, employee count, years in
operation — goes inside a block the instructions name as data. The business
name is joined to the report locally, at render time.

**Two failure classes, handled differently.** A transport failure escapes
`fulfil()` so the queue retries it while the row stays `pending`; the job's
`failed()` hook settles it as `failed` once the attempts are spent. A refusal,
an unconfigured provider or output that fails validation settles immediately,
because retrying those changes nothing. Either way the assessment, its answers
and its scores are untouched, and authorized staff can ask for another version.

**Drafting is queued after the transaction commits.**
`VisitorAssessmentRecorded` implements `ShouldDispatchAfterCommit`, so a
rolled-back submission queues nothing, and the visitor sees the existing
confirmation whatever the provider is doing. A listener, rather than a call in
the controller, so every recording path drafts.

**Duplicates are prevented by a UNIQUE index**, as they are on the public form:
`idempotency_key` is derived from the assessment for an automatic draft and
from the assessment plus the next version number for a manual one, the write
catches `UniqueConstraintViolationException` and returns the winner, and
`fulfil()` refuses any version that is not `pending`. A double-click, a retried
POST and a redelivered job all converge on one row.

**Existing assessments are not touched by deployment.** The migrations create
three tables and do nothing else — asserted by a test that reads them — so
nothing historical is sent anywhere when they run. A historical assessment gets
a report when an authorized person presses Generate on its detail screen, and
that request is recorded as `staff`-initiated against them.

**The no-self-approval rule is enforced three times over.**
`VisitorReportVersionPolicy::approve()` refuses a decider who requested the
version; `VisitorReportApprovalService` checks it again; and
`VisitorReportApproval` refuses the row on `creating`. `approve` is already in
`authorization.guarded_abilities`, so `Gate::before` does not reach it and a
Super Admin is bound by it too — a test asserts precisely that.

**Export and download are separate permissions.** Producing a file asks
`reports.export`; fetching one that already exists asks `reports.view`. Staff
hold the second and not the first, which is the existing data-exfiltration
boundary and not a new one. Downloads are authenticated, authorized on the
record, private (`no-store`, `nosniff`, `attachment`), checksum-verified on the
way out, and audited. A visitor is told what they were always told: that their
assessment was submitted.

**Neither export adds a PHP extension.** The PDF extends the existing
dependency-free `SimplePdfDocument`; the `.pptx` is written by
`ZipPackage`, a deterministic PKZIP writer that deflates with `gzdeflate` where
zlib is present and stores the entry where it is not. `ext-zip` and `ext-gd`
are **not** required, which is what makes this deployable on the shared host
the application already runs on. The only configuration a deployment adds is
`OPENAI_API_KEY` and, optionally, `OPENAI_MODEL`.

### Consequences

Pointing visitor reports at OpenAI does not move the customer-facing AI
integration with it: `AppServiceProvider` resolves `AiProvider` from
`ai.provider` for everything, and a contextual binding resolves it from
`ai.visitor_reports.provider` for `VisitorReportService` alone. Two keys, two
bindings, one seam.

Two details of the OpenAI Responses API were checked against the published
OpenAPI specification rather than recalled, and both would have been bugs. The
`output_text` field is marked as supported in the Python and JavaScript SDKs
only and does not appear in a raw HTTP response, so the text is walked out of
`output[]`; and `store` defaults to **true**, retaining the response for at
least thirty days, so the provider sends `store: false` unless configured
otherwise. Strict mode's JSON-Schema subset could not be read when this was written, so
the projection in `OpenAiResponsesProvider::strictSchema()` dropped the length
and count keywords rather than guess. The guide has since been read (see the
Phase 4 note below) and they are now sent.

Version history is preserved rather than overwritten. Regenerating creates
version *n+1* and leaves an approved version *n* approved and downloadable;
every artifact and every filename names the version it belongs to. A decided
version can never be reopened, and no version can be deleted, enforced on the
model because `Gate::before` would otherwise hand a Super Admin the update.

What a visitor report still does not do: it does not reach the visitor. There
is no public link, no email attachment, and no score on the confirmation page.
That is not an oversight to be fixed later without a decision — it is the
boundary ADR-019 drew, and a lead-generation instrument that tells the lead its
own answer has given away the consultation.

### Phase 4 note: the strict subset, read rather than guessed

`gpt-6.3-astra` was verified against OpenAI's own model catalogue: it is the
current flagship, its page lists `v1/responses` as **Supported** and
`structured_outputs` among its supported features, and the structured-output
guide names it as the model to start new projects with. The request shape this
code sends — `text: { format: { type: "json_schema", name, strict, schema } }` —
is the shape that guide documents.

The guide also settles what ADR-023 left open. The strict subset **does**
support `minLength`, `maxLength`, `minItems` and `maxItems`; it requires
`additionalProperties: false` and every property in `required` on every object;
it refuses `allOf`, `not`, `dependentRequired`, `dependentSchemas`, `if`,
`then` and `else`; and its limits are 5,000 properties, 10 levels of nesting,
120,000 code points and 1,000 enum values.

So `strictSchema()` now keeps the counts. That is not cosmetic: with them the
provider itself holds the report to exactly seven departments and five stages,
instead of returning six and leaving `VisitorReportValidator` to fail the draft
after the tokens have been spent. `nullable` is still dropped — it is not in
the subset, which spells a nullable field `type: ["x", "null"]`.

One class of model still cannot take them: a **fine-tuned** model rejects the
string and array constraints outright. Nothing here points at one, and they do
not support this structured-output path anyway, but a schema bound for one
would need the old projection back.

What remains unverifiable from here is not the documentation but the account:
whether a given API project can actually call `gpt-6.3-astra` depends on its
usage tier and its billing, and no amount of reading settles it. That is one
real request, and it is the owner's to make.

---

## ADR-024: The public health check keeps one POST and gains a stepper that is only an enhancement

**Status:** Accepted
**Date:** 2026-12-22

### Context

ADR-020 built the public form as one page: thirty-five questions in seven
departments, every one on screen at once, posted in a single request. It was
right about the architecture and wrong about the experience. The instrument is
answered by a manufacturing business owner standing at an exhibition stand, on
their own phone, in hall lighting — and what that person was handed was a black
page of thirty-five near-identical grey questions with no visible end.

Three specific problems, none of them cosmetic:

**Nothing told the visitor how far through they were.** Thirty-five questions
of equal visual weight, no grouping a reader could feel, no count. The only way
to learn how much was left was to scroll to the bottom.

**Dark grey on black is the wrong contrast for the setting.** The CRM's palette
is built for staff at a desk on a known machine; `#7f7f7f` on `#080808` is a
deliberate, comfortable hierarchy there. Outdoors on a phone it is a wall.

**The form promised something the application does not do.** "We need your
name, business, number and email so we can send your results back", and
"your results are reviewed before they are sent to you". Nothing is sent. The
assessment is reviewed internally and a person decides what happens next —
which is the sequence ADR-019 and ADR-023 exist to protect. A lead-generation
form that opens with a promise it cannot keep is worse than a plain one.

### Decision

**The server still renders one form containing every step, and the page still
posts exactly once.** Steps are hidden in the browser, by script, after the
page has loaded. Back and Continue move between them and never touch the
network, because `hidden` is not `disabled` and a hidden radio is still
serialised with the rest. Delete the script and the page is the long form
ADR-020 built — working, not degraded — which is also exactly what a visitor
with scripting switched off is served, and what four tests assert.

This is the narrow amendment to ADR-020's "no client-side state". There is now
client-side state, and it is one integer: which step is on screen. It is never
persisted, never sent, and never consulted by the server. Everything ADR-020
decided for a reason is unchanged: plain HTML and not Livewire, one POST, the
token as the idempotency key, the confirmation rendered from the POST rather
than redirected to, no identifier accepted from the request, and nothing told
to the visitor but that it arrived.

**The palette is scoped by overriding tokens, not by adding utilities.** Every
utility in the application resolves a `--color-*` custom property, so
redefining those properties on `html.hc` re-themes the public form — shared
components included — without one new class name and without reaching the CRM.
`html.hc` also outranks the `:root` Tailwind emits them at, so no `!important`
is needed. The CRM is black; this one page is ivory; the opt-in is a single
class on one layout.

**Colour is given meaning, and is never the only carrier of it.** Each
department has an accent, a line icon with a silhouette of its own, a name and
a number. A visitor who cannot distinguish emerald from teal loses nothing.
The accents live in `DepartmentStyle`, deliberately outside
`HealthCheckDepartment`: the enum is what the scorer groups by and what every
stored score row names, and it has no business carrying a hex code.

**Progress is counted, never inferred.** The counter reads radios that are
actually checked. Visiting a step cannot raise it and skipping one cannot
either, which is the only way "8 of 35 answered" can be worth printing.

**A refusal reopens the step it is about.** `HealthCheckSteps::firstStepWithError`
maps the error bag back to a step server-side, so a visitor who missed one
rating in Quality Control returns to Quality Control with every other answer
intact — not to the top of a form they have already filled in.

### Consequences

The public form is the only screen in the application with scripted behaviour
of its own and the only one that is not black. Both are now load-bearing: a
future change that moves the stepper's hiding to the server would break the
no-scripting path, and a utility written against a literal colour rather than a
token would not follow the scoped theme.

The decorative seven-segment wheel must stay decorative. It is drawn as seven
arcs of identical length and weight whatever the visitor answers, because there
is no partial state it can be in, and therefore no way to read it as a result.
On a page whose entire point is that the visitor is shown no score, a motif
that could be mistaken for one would be the leak.

Two things the browser does not do that this depends on, both found the hard
way and both commented where they bite: `element.hidden = true` sets nothing on
an `<svg>`, because `SVGElement` does not implement that IDL attribute; and
Tailwind's preflight `svg { display: block }` outranks the browser's own
`[hidden]` rule, so the attribute needs restoring in the scoped block.

---

## ADR-025: Visitor report drafting moves to Cloudflare Workers AI, and OpenAI is refused by name

**Status:** Accepted
**Date:** 2026-12-22

### Context

ADR-023 built visitor report drafting on OpenAI's Responses API behind the
`AiProvider` seam, and deliberately gave it a *separate* configuration key from
the customer pipeline so that the two could move independently. That
independence is now being used for the first time: the OpenAI quota the visitor
reports ran on is exhausted, and the business needs the reports regardless.

Cloudflare Workers AI is the replacement. It has a free daily allocation, which
matters for an instrument answered by strangers at an exhibition stand, and it
is one authenticated JSON POST — the same shape the two existing adapters
already are.

Three things made this more than a find-and-replace.

**The documentation disagrees with itself, and the generic page is the wrong
one.** Workers AI's JSON Mode feature page shows `response_format.json_schema`
as a *flat* object and lists six supported models, none of them the candidate.
The candidate model's own published schema — `sync-input.json`, linked from its
catalogue page — shows the OpenAI-compatible *nested* form, with `name`
required inside `json_schema`. The same split appears on the way back: the REST
quick start shows `result.response`, while this model's `sync-output.json` is a
chat-completion envelope whose text is at `result.choices[0].message.content`.
An implementation written from the feature page would have sent a payload the
model rejects and then read an empty string out of whatever came back.

**HTTP 429 means two opposite things.** Internal code `3036` is "you have used
up your daily free allocation of 10,000 neurons" and will say so until 00:00
UTC. Code `3040` is "capacity temporarily exceeded, please try again". Retrying
the first is pointless and keeps calling an endpoint that has already refused;
retrying the second is correct. Nothing above the adapter can tell them apart,
because the HTTP status is identical.

**There is already a failed draft in production.** A real assessment, with real
answers and real scores, whose OpenAI attempt failed on quota. Whatever happened
next could not ask that visitor to submit again, could not rewrite the record of
what was actually attempted, and could not regenerate every historical report on
deploy.

### Decision

**A third adapter, not a rewrite.** `CloudflareWorkersAiProvider` implements the
same one-method `AiProvider` contract as the other two and is registered in the
same driver table. Nothing above the seam changed: the prompt, the schema, the
validator, the approval rules and both exporters are untouched, and the
customer-facing integration keeps OpenAI as a supported driver.

**Every wire detail comes from the model's own schema, and the class says so.**
The four points above are documented at the lines that depend on them, with the
generic-page shape named as the thing *not* to copy. Both response shapes are
read, because `CLOUDFLARE_AI_MODEL` is configurable.

**A failure now says whether it is worth repeating.**
`AiGenerationFailedException` carries a `retryable` flag; the provider sets it
from Cloudflare's own error-code table, and `VisitorReportService::fulfil()`
rethrows a transient failure for the queue to retry while settling a permanent
one immediately with the reason on the row. A spent daily allowance, a model
that does not exist, a rejected token and a model the plan excludes are all
permanent. An unrecognised 5xx is retried, because the cost of being wrong that
way is two more attempts rather than a report that is never written.

**`AI_VISITOR_REPORT_PROVIDER=openai` is refused, not obeyed and not
rewritten.** Obeying it keeps calling a provider that cannot answer; silently
redirecting it to Cloudflare hands an operator reports from a model they did not
choose. So that value binds `RetiredAiProvider`, which refuses at the call with
a message naming the line to change. It refuses *at the call* rather than at
container resolution, because the drafting job's `failed()` hook resolves the
same service to record why a draft failed — a binding that threw would leave
every affected version stuck at `pending` with nothing in the UI to explain it,
which is the precise failure this is meant to prevent.

**The recorded provider is written after the call, from the provider that
answered.** It already was; this ADR makes it a rule. A pending version claims no
provider, and the job carries an id rather than a serialised model, so a job
queued before the cutover is fulfilled by whatever the worker resolves when it
runs, and the column cannot disagree with reality.

**Tokens are recorded; Neurons are not.** Cloudflare bills in Neurons and does
not report them on an inference response. Deriving one from a token count would
put a fabricated number on a row that is read as fact, so `tokens_used` carries
what the response actually returns and nothing claims a Neuron figure or a
number of free reports per day.

### Consequences

The worker's timeout now derives from the *configured* visitor provider rather
than from `ai.openai.timeout`. Left alone, raising `CLOUDFLARE_AI_TIMEOUT` would
have been killed by a worker ceiling still pinned to a transport that is no
longer called — which is the double-call the margin exists to prevent.

Historical records stay historical. No migration touches
`visitor_report_versions`, so a draft that really was written by
`openai`/`gpt-6.3-astra` still says so, and an approved report keeps its text,
its attribution and its downloadable files. Retrying a failed version creates a
*new* version beside the old one rather than overwriting it.

Cloudflare documents that a model may fail to satisfy a requested schema and
answer "JSON Mode couldn't be met", so `CLOUDFLARE_AI_STRICT_SCHEMA` can be
turned off to fall back to `json_object`. `VisitorReportValidator` stays
authoritative either way: the worst case is a failed draft, never a wrong one.

Rate limits and the free allocation are Cloudflare's, not ours: 300 requests per
minute for text generation, and 10,000 Neurons per day on Workers Free, resetting
at 00:00 UTC. An exhausted allowance is a readable failure on the row with a
Retry button beside it, not a silent stall.

---

## ADR-026 — The visitor report is a consulting deck and a management document

**Status:** Accepted
**Date:** 2026-12-23
**Supersedes nothing.** Extends ADR-023.

### Context

ADR-023 shipped the visitor health-check report as two files: a PDF and a
`.pptx`. They were correct — every figure came from the immutable `figures`
snapshot, nothing identifying left the building, and the two agreed with each
other. They were also both essentially the same linear document, one of them
cut into slides. Neither was a thing a consultant would walk into a room with.

Three problems were structural rather than cosmetic:

1. **Three readings of one report.** The PDF and the `.pptx` read
   `VisitorReportFigures`, but the CRM preview walked `$version->content`
   itself. Three surfaces, three independent interpretations of what a missing
   field meant and which question counted as a department's strongest.
2. **Order was an accident.** `departmentsWeakestFirst()` leaned on PHP 8's
   stable sort. Two departments on the same score came out in an order no rule
   decided, and nothing told the reader they were tied.
3. **Nothing was visual.** No ranked chart, no grid. Thirty-five ratings were
   presented as prose and tables, which is the format in which a reader
   notices nothing.

### Decision

**One shared structure: `VisitorReportDeck`.** The CRM preview, the PDF and the
`.pptx` all render from it. It is built from the stored `figures` and the
stored `content`, and it **computes no score** — it arranges, compares and
ranks what the scorer already produced. `HealthCheckScorer` remains the only
place the arithmetic lives.

**Ties are explicit.** Standard competition ranking: a department's rank is the
number of departments strictly weaker than it, plus one. Tied departments share
a rank, the skipped rank is itself the signal, and each names the others.

**Absent is not zero.** A rating of 0 is a real answer from the business. A
missing narrative field is a report approved before this format existed. The
deck keeps them apart — `null` for absent, the integer for a rating — and both
exports say which one they are looking at rather than printing a blank.

**A uniform department has no strongest question.** Where all five ratings are
equal, "the highest" and "the lowest" are the same question, and printing it
under both headings is a contradiction. `isUniform()` collapses the pair into
one statement, and the prompt tells the model so it writes about the department
instead of about one question twice.

**Charts are drawn, not embedded.** A ranked bar chart and a 7×5 heatmap, both
built from renderer-agnostic models (`BarChartModel`, `HeatmapModel`) and drawn
as native shapes in each format. The heatmap aggregates nothing: the instrument
is exactly one question per department/stage pair, so the 35 cells **are** the
35 ratings.

**Colour is never the only channel.** The six-step ramp was measured before it
was used: relative luminance decreases monotonically (0.941 → 0.124), the
grayscale values are 248, 228, 208, 183, 145, 99, and the chosen ink clears
4.5:1 contrast at every level. Every cell and every bar also prints its exact
integer, so the charts read in colour, in grayscale and on a washed-out
projector.

### Why the PowerPoint has no native `c:chart`

A real OOXML chart would give a reader "Edit Data". It would also mean
hand-writing a nested `.xlsx` inside the `.pptx` — a zip within a zip — on a
host with **no `ext-zip`**, with no copy of PowerPoint available to test the
result against. A malformed chart part does not degrade; it triggers a repair
prompt, and a deck that asks to be repaired in front of a client is worse than
one without a chart object.

So: native vector shapes for the heatmap and the bars, and real editable
PowerPoint tables for the figures. Every text run is editable, every shape is
movable, the deck always opens, and nothing depends on an extension the target
host does not have. Revisit only with a `.pptx` validated against actual
PowerPoint.

### What did not change

Approved reports are not regenerated. The redesign changes how a stored version
is **rendered**, never the version itself: `figures` stays immutable, approved
content stays untouched, and a historical report renders through the new deck
with a plain line saying which sections it predates. Export remains
render-once-and-reuse, so no download costs an AI call. Downloads stay
internal-only, authorised on the record and audited. Second-person approval is
unchanged, as are the QR form and the queue.

The prompt was extended (`visitor-report-v2`) and still contains **no `integer`
and no `number` field anywhere** — the model is asked for prose, and Laravel
supplies every figure. Which question is a department's strongest is decided by
comparing integers in application code; the model is told which question that
is, so the note and the slide cannot describe different ones.

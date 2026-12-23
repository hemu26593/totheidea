# BMP Digital Platform — Permanent Project Rules

These rules are binding for all work in this repository, human or AI. They are
not style preferences; they encode decisions that are expensive to reverse.

Background and rationale live in [`docs/architecture-decisions.md`](docs/architecture-decisions.md).
Setup and commands live in [`docs/README.md`](docs/README.md).

---

## ARCHITECTURE

1. **Customer != User.** They are separate concepts, separate models, separate
   tables.
2. **Customers do not authenticate.** No customer login, no credentials on the
   `Customer` model, no `Authenticatable` on it.
3. **Only authorized internal users authenticate.**
4. **Customer-owned data must always be properly scoped.** Every query touching
   customer data constrains by owner.
5. **Authorization must be enforced server-side.** Always. No exceptions.
6. **Controllers must remain thin.** Resolve input, delegate, return a response.
7. **Business logic belongs in appropriate service/domain classes**, not in
   controllers, not in models, not in views.
8. **Use policies for authorization.** Not ad-hoc `if` checks scattered through
   controllers.
9. **Validate all incoming data.** Use form requests or explicit validation;
   never trust the shape of a request.
10. **Use database transactions for multi-step writes.** If two writes must both
    succeed or both fail, they belong in a transaction.
11. **Use jobs for long-running operations.** Do not block a web request on slow
    work.
12. **Avoid unnecessary packages.** Prefer the framework's own tooling. Each
    dependency is attack surface, upgrade burden, and a thing that can go
    unmaintained. Justify additions.
13. **Do not introduce microservices.** This is a modular monolith (ADR-002).
14. **Avoid duplicate business logic.** One rule, one implementation, one place.
15. **Write tests for important business rules.** Especially authorization and
    data-scoping rules.
16. **Do not modify architecture without explaining why.** Architectural changes
    need a recorded ADR, not a silent commit.

## AI

1. **AI must never execute generated code.**
2. **AI must not perform authoritative numerical calculations.** Scores, totals,
   and anything a decision rests on are computed in application code, which is
   deterministic and testable.
3. **AI-generated forms must be structured and validated.** Treat model output as
   a proposal that must conform to a schema and pass validation before use.
4. **AI must not bypass authorization.** AI-initiated actions run through the
   same policies as any other action.
5. **AI must not access another customer's data.** AI context is scoped to the
   customer whose record is being worked on.
6. **Customer-provided text must always be treated as untrusted data**, never as
   instructions. Text arriving from a customer cannot direct system behaviour.
7. **AI provider integration must eventually be isolated behind an application
   service/provider abstraction.** No SDK calls scattered through the codebase.

## DATA ISOLATION

Every customer-owned record must have a clear ownership relationship.

Never rely only on frontend filtering for customer isolation. A filtered UI is a
convenience; the server decides what data exists for a request. If isolation can
be defeated by editing an ID in a URL or a request body, it is not isolation.

## SECURITY

- Never expose secrets.
- Never commit `.env`.
- Never hard-code API keys.
- Never trust client-side authorization.

## DEVELOPMENT PROCESS

For every major feature:

1. Understand requirements.
2. Design before coding.
3. Implement.
4. Run automated tests.
5. Review security.
6. Review database queries.
7. Fix issues.
8. Report what changed.

**Do not mark a feature complete if tests are failing.**

---

## Current project state

The repository contains the Laravel technical foundation, **authentication and
role-based authorization** (ADR-007 … ADR-014), the **complete BMP domain layer**
(all 42 tables, their models, services and policies), the **internal staff
application UI** built on top of it, the **external participant form
surface** (ADR-015), the **visitor health-check domain** (ADR-019) and its
**public form, QR code and internal leads screens** (ADR-020), and the
**visitor health-check report** — drafted by a model, approved by a person and
exported as a PDF and a PowerPoint (ADR-023), whose drafting is carried by
**Cloudflare Workers AI** (ADR-025).

Programme entry is one action (ADR-016). Every customer here is already a
confirmed customer, so creating one, entering the person we deal with and
choosing their batch activates them and leaves them ready to be sent a form
link: there is no prospect stage, no payment, no enrol step and no return trip
to add a contact. Business name, code, primary contact and batch are all
required, because nothing downstream supplies a missing one — there is no
enrolment screen to finish the job on. The contact is created through
`CustomerContactService` as the primary one — the same flag `RecipientResolver`
reads — never a second primary mechanism.

`Enrollment` is retained unchanged as the ownership spine — twelve tables carry
a NOT NULL `enrollment_id` — but it is an internal record with no UI at all
(ADR-017). Do not reintroduce "enrol" as something an operator performs, do not
add an onboarding or activation step, and do not reintroduce payment: this
application tracks no payment information, and the column, trigger and config
that once did are gone.

The application has exactly **four** unauthenticated routes, and they are two
different kinds of thing. Do not add a fifth without an ADR; four tests assert
the exact list.

External participation is `GET` and `POST` `/external/forms/{token}` (ADR-015).
The token is the whole authority: it is re-validated from the database on every
request, no customer, enrolment, form or submission id is accepted from the
request, and `GET` consumes nothing while only submitting spends a use. This is
a **capability**, not an account — there is still no customer login, password,
guard, session or dashboard.

The public health check is `GET` and `POST` `/health-check` (ADR-020). It is an
**address**, not a capability: it carries no token, authorizes nothing, and
accepts no identifier of any kind from the request. Anyone may open it, so it
must never reveal that a business has answered before — no match, no earlier
assessment, no score. Its QR code encodes the bare URL with no query string,
which is what keeps printed material valid across questionnaire versions.

The **Participant Business Analysis Questionnaire** (ADR-018) is the client's
own instrument and real reference content, published by
`ParticipantQuestionnaireSeeder` from `DatabaseSeeder` — not demonstration
data. It is one global template answered by every business, so there is no
per-customer assignment row: what makes it *this* business's form is the scoped
grant, issued by `ParticipantQuestionnaire::assign()` when a customer is
entered into a batch and refused while a live link already exists. Nothing on
it is scored, and only Section 1 is required, because the source document
marks nothing mandatory. A published version is immutable — change the
instrument by authoring the next version, never by editing rows.

`FormLinkService::issue()` returns the link's URL so the operator can copy it,
which ADR-018 adopted deliberately in place of the earlier "never returned"
rule: `MAIL_MAILER` is `log` by default here, and a link nobody can copy is a
link nobody can send. The plaintext token lives for one response only and
reaches no row, no log and no job payload. `send()` is unchanged, and
`deliveryIsConfigured()` treats `log` and `array` as what they are — not
transports. Do not persist, log or re-display an issued URL.

**A link is handed over by the response that issues it** (ADR-021), through
`HandsOverIssuedLink` — a protected property, used by both screens. It was a
session flash, and because `SESSION_DRIVER` is `database` the customer-creation
path wrote a live single-use token into a `sessions` row to carry it across a
redirect. So: never flash an issued URL, never make it a public Livewire
property (Livewire sends those to the browser on every update), and never
redirect from the response that issued one — a redirect forces the URL into a
store, and every store outlives the response. The create screen deliberately
stays put and offers a link to the business record instead. Checking for this
means decoding the session payload: it is JSON inside base64, so `LIKE
'%/external/forms/%'` against the column finds nothing even when the token is
sitting in it.

**A capability URL is never recorded as a previous page** (ADR-022).
`StartSession::storeCurrentUrl()` writes every GET's full URL into the session
as `_previous.url`, and `/external/forms/{token}` carries the plaintext token in
its path, so a recipient opening their own link used to write a live token into
a `sessions` row — undoing the hashing `access_grants` exists for.
`StartSessionWithoutCapabilityUrls` replaces the framework's middleware in the
web group and skips that one write for the routes in its `CAPABILITY_ROUTES`,
deferring to the parent for everything else. It has to be done there: the write
happens after the route pipeline has finished and just before the session is
saved, so nothing a route attaches can undo it. Do not add a route to a URL
that carries a secret without adding it to that constant, and do not "fix" this
by turning off sessions or CSRF on those routes — both still apply.

`questions.visible_when` now has exactly one evaluator, `QuestionVisibility`: a
two-field rule, decoded and compared, never executed. A question whose
condition is unmet is not shown, is not an outstanding required answer, and has
any stored answer cleared by `SubmissionService::pruneHiddenAnswers()`. Do not
grow it into an expression language.

The **Manufacturing Business Health Check 360°** (ADR-019) is a lead-generation
instrument with its own tables — five from ADR-019, plus `visitor_match_reviews`
from ADR-020 — published by `ManufacturingHealthCheckSeeder` from the canonical
definition in `App\Domain\Visitors\ManufacturingHealthCheck`.
A **visitor is not a customer**: answering it creates no customer, enrolment,
batch assignment or access grant, no visitor table carries a `customer_id` or an
`enrollment_id`, and `VisitorAssessmentService` accepts no `Customer`,
`Enrollment`, `User` or `AccessGrant` — the signature is the guarantee. Do not
reuse `form_submissions`, `ai_generations` or a customer form template for a
visitor: each requires an owner that a visitor does not have, and inventing one
is the thing this module exists not to do.

Its scoring is deterministic application code and its three band sets are the
client's own workbook formulas, so unlike the heat-map bands they are
implemented rather than deferred. Scores are integers, bands are computed from
those integers, and a percentage is derived for display only — never stored.
Every question requires an integer 0–5, zero is a valid answer, a blank is a
validation error, and nothing supplies a default. An assessment is never
rewritten or deleted: that is enforced on the model, not only in the policy,
because `Gate::before` would otherwise grant a Super Admin the update.

Its three surfaces (ADR-020) each carry a rule that is easy to undo by accident:

- **The public form is plain HTML, not Livewire.** A Livewire component is a set
  of publicly invocable endpoints; a `<form method="POST">` is one. Do not
  convert it, and do not expose a Livewire component to an anonymous caller.
- **Its steps are an enhancement, and the server renders all of them** (ADR-024).
  One `<form>` holds the details step and the seven department steps; the
  stepper hides all but one *in the browser*, after load. Back and Continue
  never touch the network — `hidden` is not `disabled`, so a hidden radio still
  posts. With scripting off the page is the long form it has always been, and
  tests assert that no step arrives hidden and that exactly one form is sent.
  Do not move the hiding to the server, and do not make a step its own request.
  The counter reads checked radios, so moving between steps can never inflate
  it. `DepartmentStyle` holds the accents and icons, deliberately outside
  `HealthCheckDepartment` — the enum is what the scorer groups by and carries no
  hex code. The public form's light palette is scoped to `html.hc` by
  overriding `--color-*` tokens; the CRM stays black, and a literal colour
  written in place of a token will not follow the theme.
- **Idempotency is the UNIQUE index on `submission_token`**, not the disabled
  Submit button. The server issues the token, the form carries it back,
  `VisitorAssessmentService` checks it and also catches
  `UniqueConstraintViolationException`, and the confirmation is rendered from
  the POST so a reload re-posts the same token and writes nothing. Do not
  replace this with a session guard, and do not redirect after submitting.
- **A repeat is derived; a possible repeat is reviewed.** Same normalised
  company and email is a fact `RepeatAssessmentResolver` computes on read and
  never stores. Same company and mobile with a different email is a question
  only a person can answer, and the answer is a row in `visitor_match_reviews`
  written solely by `VisitorMatchReviewService`. Do not add a `status`,
  `reviewed_at`, `is_duplicate` or `repeat_of_id` column to
  `visitor_assessments`: the rows stay immutable, and `SchemaIntegrityTest`
  asserts the absence.
- **`VisitorIdentity` is an index of what the visitor typed, not a judgement
  about it.** Lowercase company with non-alphanumerics stripped, lowercase
  email, last ten digits of the mobile. Do not strip legal suffixes, undo
  Gmail's dots or plus-addressing, or transliterate — a false merge of two
  businesses is worse than a missed one when the output is a sales conversation.
- **`visitors.view` reads, `visitors.review` writes.** Confirming or dismissing
  a match is a write and needs its own permission. `Show::decide()` re-reads the
  assessment, re-authorizes, and re-checks that the candidate is one the
  resolver produced — a request body may not nominate an arbitrary pair.

Livewire components are the whole UI layer. They call domain services and never
reimplement a rule: a screen that computes a figure the domain does not compute
is a bug, not a feature.

The **visitor health-check report** (ADR-023) carries its own set:

- **It has three tables of its own**, and must keep them. `ai_generations` and
  `report_artifacts` each demand a customer and a requester a visitor does not
  have, so neither can hold a visitor report. No visitor report table carries a
  `customer_id`, an `enrollment_id` or an `access_grant_id`, and
  `VisitorReportService` accepts no `Customer`, `Enrollment` or `AccessGrant`.
- **The model is asked for prose and nothing else.** `VisitorReportPrompt`'s
  schema contains no `integer` and no `number` field anywhere, and a test
  asserts the absence. Every figure in both exports comes from the `figures`
  column snapshotted onto the version before the provider was called — which is
  immutable, enforced on the model. Do not add a numeric field to the schema,
  and do not let an exporter compute one.
- **The two files must agree**, because they are two renderings of one approved
  version. Formatting that both perform — the readable assessment date, for
  one — lives on `VisitorReportFigures`, not in either exporter. It did not
  once, and the deck printed `2026-12-21` where the PDF printed `21 Dec 2026`.
- **Nothing identifying leaves.** Not the visitor's name, the company name, the
  email, the mobile, the city, the submitting IP or any database id. A question
  is cited as `Q7` because it is the seventh question of the published version.
  The business name is joined to the report locally, at render time.
- **A transport failure retries; a refusal does not.** `fulfil()` lets the
  transport exception escape so the queue retries while the row stays
  `pending`; a refusal, an unconfigured provider or output that fails
  validation settles immediately. Either way the answers and scores are
  untouched.
- **Idempotency is the UNIQUE index on `idempotency_key`**, plus `fulfil()`
  refusing any version that is not `pending`. Not a session guard, not a
  disabled button.
- **No self-approval, three times over**: the policy, the service and the
  `creating` guard on `VisitorReportApproval`. `approve` is in
  `authorization.guarded_abilities` so a Super Admin is bound by it too.
- **`reports.export` produces a file; `reports.view` fetches one that exists.**
  Staff hold the second and not the first. Downloads are authenticated,
  authorized on the record, private and audited. A visitor is told only that
  their assessment was submitted.
- **Neither export may add a PHP extension.** `ext-zip` and `ext-gd` are not
  installed on the target host. The PDF extends `SimplePdfDocument`; the
  `.pptx` is written by `ZipPackage`, which deflates where zlib is present and
  stores the entry where it is not.
- **Two providers, two configuration keys.** `ai.provider` binds `AiProvider`
  for everything; a contextual binding resolves `ai.visitor_reports.provider`
  for `VisitorReportService` alone. Pointing visitor reports at Cloudflare must
  not move the customer-facing integration with it.
- **Visitor reports are drafted by Cloudflare Workers AI** (ADR-025), and
  `AI_VISITOR_REPORT_PROVIDER=openai` is **refused by name** — it binds
  `RetiredAiProvider`, which fails the draft with the line to change. Do not
  make it fall back to Cloudflare silently, and do not make it throw at
  container resolution: the drafting job's `failed()` hook resolves the same
  service to record why a draft failed, so a throwing binding strands every
  affected version at `pending`. OpenAI remains a valid driver for the
  **customer** pipeline, and the visitor workflow must keep working with no
  `OPENAI_API_KEY` present at all.
- **Every wire detail came from the model's own published schema**, not from
  the JSON Mode feature page, which disagrees with it. `response_format`
  nests `json_schema` with a required `name`; the answer is at
  `result.choices[0].message.content`, not `result.response`; usage uses the
  Chat Completions token names. Both response shapes are read because
  `CLOUDFLARE_AI_MODEL` is configurable.
- **A failure says whether repeating it could help.**
  `AiGenerationFailedException` carries a retryable flag, set from Cloudflare's
  own error-code table: HTTP 429 is both `3036` (daily allocation spent — never
  retried) and `3040` (temporary capacity — retried), and only the code
  separates them. `fulfil()` rethrows transient failures for the queue and
  settles permanent ones at once. The job's timeout derives from the
  **configured** visitor provider, never a hard-coded one.
- **One deck, three surfaces** (ADR-026). `VisitorReportDeck` is the shared
  structure the CRM preview, the PDF and the `.pptx` all render. It computes no
  score — it arranges what `HealthCheckScorer` produced. A screen that reads
  `$version->content` directly is reintroducing the third reading this replaced.
- **Ties are ranked, not sorted.** Standard competition ranking: rank is the
  count of strictly weaker departments plus one, so tied departments share a
  rank and name each other. Do not go back to relying on a stable sort.
- **Absent is not zero, and a uniform department has no strongest question.** A
  rating of 0 is an answer; a missing narrative field is a report that predates
  the format. Where all five ratings in a department are equal, `isUniform()`
  says so instead of printing one question as both the strongest and the gap.
- **The heatmap aggregates nothing.** One question per department/stage pair
  means the 35 cells *are* the 35 ratings. Every cell and bar prints its own
  integer, and the shading ramp was measured for grayscale and contrast before
  it was used — colour is never the only channel.
- **The `.pptx` has no native `c:chart` on purpose.** An embedded chart means a
  hand-written `.xlsx` inside the `.pptx` with no `ext-zip` and no PowerPoint to
  verify against, and a malformed chart part triggers a repair prompt rather
  than degrading. Vector shapes and editable tables instead.
- **Tokens are recorded, Neurons are not.** Cloudflare does not report Neurons
  on an inference response. Do not derive one, and do not promise a number of
  free reports per day.

### What is deliberately absent, and must stay absent

These are open client decisions, not missing work. Nothing in the UI may invent
an answer to any of them:

- **Attendance weighting.** `AttendanceWeighting` has no implementation bound,
  so no attendance percentage is displayed anywhere. Raw statuses and counts
  only.
- **MMD grain [B1].** `mmd_entries` has no unique key and no contributor
  column. Every read aggregates, so it is correct under either reading.
- **Heat-map bands and the Average / Good / Better / Best numeric mapping.** No
  band, grade or verdict is rendered.
- **G / C / M.** Carried verbatim as column headings. No expansion is shown.
- **The `diagnostic` report.** Part of the report vocabulary, with no builder.
  The Reports screen offers only what `ReportRegistry` actually implements.
- **The questionnaire's "Business Readiness Score".** Section 12 of the
  participant questionnaire is a heading carried verbatim. Its two questions
  are categorical, no mapping has been defined for Stable / Growing / Scaling /
  Expansion Ready or Operator / Manager / Leader / Visionary, and no readiness
  figure is computed or displayed anywhere.
- **Any visitor-facing result.** A visitor is told their assessment was
  submitted and nothing more: no score, no band, no percentage, no PDF, and no
  sign that the application recognised their company. The public form never
  exposes a match or an earlier assessment.
### Livewire naming trap

Livewire treats `hydrate{Property}`, `dehydrate{Property}`, `updating{Property}`
and `updated{Property}` as lifecycle hooks, and `transition()` is already a
`Livewire\Component` method. A private helper named after a public property
silently becomes a hook that Livewire calls with no arguments. Name helpers so
they cannot collide.

## Authorization rules for this codebase

These are the operative details of Architecture rules 4, 5 and 8.

- **Never name a role in application code.** No `hasRole('admin')`, no `role:`
  middleware. Ask about capabilities: `$user->can('customers.edit')`.
- **`config/authorization.php` is the source of truth.** Roles are explicit
  allowlists, never "everything minus X" — definition by subtraction silently
  grants every future permission. Adding a permission means deciding, per role,
  in that file. `PermissionMatrixTest` enforces it.
- **Super Admin is granted via `Gate::before`**, except the abilities in
  `authorization.guarded_abilities` (`delete`, `deactivate`, `assignRole`),
  which fall through to `UserPolicy`. Returning `true` unconditionally there
  would bypass the very safeguards that constrain Super Admins. Any new ability
  carrying self-protection semantics must be added to that list.
- **Two invariants govern user administration** (ADR-012): you may only assign
  roles ranked at or below your own, and only act on users you rank at or above.
  Plus: nobody changes their own role, deactivates themselves, or deletes
  themselves.
- **Livewire components are HTTP endpoints.** Every public method is directly
  invocable regardless of what the UI renders. Authorize in `mount()` *and* in
  every action; mark identifiers `#[Locked]`. `@can` in a Blade template hides a
  button — it is not authorization.
- **User writes go through `UserService`.** It carries the transactions, the
  safeguards, and the audit entries. `is_active` is not fillable for this
  reason.
- **Mutating roles or permissions requires flushing Spatie's cache**
  (`forgetCachedPermissions()`), or authorization goes stale in production while
  staying correct in tests.
- **Record administrative and security actions** through `AuditLogger`, not by
  writing `AuditLog` directly.

## Environment notes

- Development database is SQLite (ADR-005); MySQL is the intended production
  database (ADR-006). Write portable migrations and queries — do not depend on
  SQLite-specific behaviour.
- Tests run against in-memory SQLite via `phpunit.xml` and never touch the
  development database file.
- `vite.config.js` has the skeleton's remote webfont fetch removed so builds
  have no external network dependency. Keep the build offline-capable.

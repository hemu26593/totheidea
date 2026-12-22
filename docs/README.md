# BMP Digital Platform

## Project purpose

The BMP Digital Platform is the digital system that supports the delivery and
administration of the BMP programme for totheidea.

The platform is operated by internal staff on behalf of the customers
(businesses) enrolled in the programme. Customers are records the platform holds
data *about* — they are not accounts that log in. Only authorised internal users
authenticate. See `ADR-003` and `ADR-004` in
[architecture-decisions.md](architecture-decisions.md).

This repository currently contains the technical foundation plus authentication
and role-based authorization. No BMP domain functionality (customers, batches,
sessions, forms, assessments, reporting, AI) has been built yet.

## Technology stack

| Layer | Choice | Version |
| --- | --- | --- |
| Framework | Laravel | 13.29.0 |
| Language | PHP | **8.4.1 or later** (`composer.json` requires `^8.4.1`; twenty Symfony packages require `>=8.4.1`) |
| Dependency manager | Composer | 2.8.12 |
| JavaScript runtime | Node.js | 22.22.2 |
| Package manager | npm | 10.9.7 |
| Build tool | Vite | 8.x (via `laravel-vite-plugin`) |
| CSS | Tailwind CSS | 4.x |
| Auth backend | Laravel Fortify | 1.39 |
| Authorization | spatie/laravel-permission | 8.3 |
| UI components | Livewire | 4.4 |
| Tests | PHPUnit | 12.5.x |
| Formatting | Laravel Pint | 1.x |

The application is structured as a modular monolith (`ADR-002`).

## Development database

Development uses **SQLite**, because no MySQL server is available in the current
development environment (`ADR-005`).

The database file lives at `database/database.sqlite`. `DB_DATABASE` is
deliberately left unset in `.env`, so Laravel resolves the path via
`database_path('database.sqlite')` — an absolute path that works no matter which
directory a command is run from.

The test suite does **not** use this file. `phpunit.xml` pins tests to an
in-memory SQLite database (`DB_DATABASE=:memory:`), so running tests never reads
or mutates development data.

**MySQL is the intended production database** (`ADR-006`). Because SQLite and
MySQL differ in type affinity, constraint enforcement, and concurrency
behaviour, migrations and queries should be written to be portable, and the
switch should be validated against a real MySQL instance before production.

## First-time setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed          # roles, permissions, the Super Admin, the two instruments
npm install
npm run build
```

Seeding is not optional: without `RolePermissionSeeder` no roles or permissions
exist, and without `SuperAdminSeeder` there is no account that can sign in. See
[First sign-in](#first-sign-in) for setting the initial credentials.

`db:seed` also publishes the client's own instrument — the Participant Business
Analysis Questionnaire, twelve sections and forty-nine questions — which every
new participant is given on entry. It can be run on its own, and is safe to
run again:

```bash
php artisan db:seed --class=ParticipantQuestionnaireSeeder
```

It adds nothing twice and rewrites nothing: a published form version is
immutable, because submissions bind to it as the record of what was asked. If
the questionnaire needs to change, author the next version on **Form
templates** and publish it; outstanding links keep asking the version they were
issued against.

`db:seed` also publishes the client's second instrument — the **Manufacturing
Business Health Check 360°**, seven departments of five questions each, which a
visitor answers about their own business. It too can be run on its own, and is
safe to run again:

```bash
php artisan db:seed --class=ManufacturingHealthCheckSeeder
```

It publishes once and then refuses: an already-published version is left exactly
as it is, so assessments keep the wording and the scoring scheme they were
assessed against. The 35 questions, their departments and their stages live in
`App\Domain\Visitors\ManufacturingHealthCheck`, in application code — nothing
in production reads a spreadsheet. Changing the instrument means authoring the
next version, never editing published rows. The seeder attributes the
publication to a user, so it does nothing at all if no user exists yet; it runs
after `SuperAdminSeeder` for that reason.

**Giving a participant their questionnaire.** Creating a customer in a batch
issues their link and shows it on the create screen itself, in the response
that issued it — the plaintext token is stored nowhere, so it cannot be shown
again. Copy it there (the screen offers a link to the new business record to
follow once you have), or issue a fresh one from the customer's **Forms** tab
with *Get link to copy*. Neither screen redirects while it is holding a link,
and neither writes it to the session: carrying a single-use token across a
request means putting it in a store that outlives the response (ADR-021). A
message is emailed as well only when a real `MAIL_MAILER` is configured; `log`
and `array` are not transports, so nothing is pushed through an unconfigured
service and the operator sends the link themselves. Issuing again always
replaces the previous link.

## How to run the application

```bash
php artisan serve
```

The application is then available at <http://127.0.0.1:8000>.

For active frontend work, run the Vite dev server alongside it so assets rebuild
on change:

```bash
npm run dev
```

Laravel 13 also ships a combined runner that starts the server, queue worker, log
tailer, and Vite together:

```bash
composer dev
```

## How to run tests

```bash
php artisan test
```

Or run PHPUnit directly for more control:

```bash
./vendor/bin/phpunit --testdox          # readable test names
./vendor/bin/phpunit --filter=SomeTest  # a single test
```

Tests must pass before a feature is considered complete. See the development
process rules in the root `CLAUDE.md`.

## Demonstration data

One command fills a local database with a realistic Business Mastery Programme
— twelve fictional Gujarat manufacturing businesses, their contacts, four
batches, the six-session curriculum, six published forms (five demonstration
instruments and the client's real questionnaire), submissions,
attendance, assignments, trackers and reports:

```bash
php artisan demo:reset          # asks before it deletes
php artisan demo:reset --force  # skips the prompt
```

**It deletes data.** Every safeguard is deliberate:

- It runs only when `APP_ENV` is `local`, `development` or `testing`. That is
  an allowlist, not a check for production, so an environment nobody
  anticipated — `staging`, `uat` — is refused rather than wiped.
- It never runs `migrate:fresh`, so it cannot drop the schema.
- It clears only the domain tables, child before parent, leaving `users`,
  roles and permissions alone. The Super Admin created by `SuperAdminSeeder`
  survives and you stay signed in. The command never creates or prints a
  password.
- It is re-runnable: the second run produces the same dataset, not two of
  everything.

Every business is fictional and every address is under `.example.test`, which
is reserved and cannot reach a real inbox. Mail is not sent — `MAIL_MAILER=log`
locally writes it to `storage/logs`.

The data is written through the same domain services the application uses, so
enrolments, publication, scoring and access grants obey every rule the real
screens obey. Two things are deliberately not seeded: AI generations, which
would mean calling a provider (the Generations screen stays empty until you
run one), and an external form link's plaintext token, which is never
persisted by design — press **Send form link** on a customer's Forms screen to
produce a working one.

## How to build frontend assets

```bash
npm run build     # production build, writes to public/build/
npm run dev       # dev server with hot reload
```

Note: the stock Laravel skeleton downloads the *Instrument Sans* webfont from
`fonts.bunny.net` during `vite build`. That has been removed from
`vite.config.js` so builds have no external network dependency. The font stack
in `resources/css/app.css` still names Instrument Sans first and falls back to
system fonts; self-hosting the font files later requires no config change.

## Authentication and authorization

Internal staff sign in at `/login`. There is no public registration and no
customer login — see ADR-007. Accounts are created by authorized staff at
`/users`.

Three roles exist: Super Admin, Admin, Staff (ADR-008). Authorization is
permission-based; `config/authorization.php` is the source of truth and the
seeder reconciles the database to it. Never write `$user->hasRole('admin')` —
ask about capabilities instead:

```php
$user->can('customers.edit');
$this->authorize('update', $user);
```

The full permission matrix is in
[architecture-decisions.md](architecture-decisions.md).

### First sign-in

`php artisan db:seed` creates the initial Super Admin. Set the credentials
through the environment rather than editing code:

```bash
BMP_SUPER_ADMIN_EMAIL=you@example.com \
BMP_SUPER_ADMIN_PASSWORD='a-strong-password' \
php artisan db:seed --class=SuperAdminSeeder
```

If `BMP_SUPER_ADMIN_PASSWORD` is unset, a password is generated and printed
once. **Provision a second Super Admin**: with exactly one, that account can
never be demoted or deactivated, because the last-Super-Admin guard refuses.

### Break-glass recovery

If no usable Super Admin remains:

```bash
php artisan bmp:promote-super-admin someone@example.com
```

This runs outside the HTTP authorization stack by design, so **shell access to
the server is equivalent to Super Admin**. The promotion is audited.

## Code style

```bash
./vendor/bin/pint          # apply formatting
./vendor/bin/pint --test   # check without modifying
```

## The internal application

Everything below `/dashboard` is the internal staff application. There is **no
customer login** anywhere in it: a customer is a business, not an account, and
external participation happens through scoped, expiring access grants.

| Area | Route |
|---|---|
| Operations console | `/dashboard` |
| Customer directory | `/customers` |
| Customer workspace | `/customers/{customer}` and its tabs |
| Batches, sessions, assignments | `/batches`, `/sessions`, `/assignments` |
| Attendance register | `/attendance` |
| A form submission | `/forms/{submission}` |
| Reports | `/reports` |
| Notification dispatches | `/notifications` |
| AI queue, one generation, prompt library | `/ai/generations`, `/ai/generations/{id}`, `/ai/prompts` |
| Administration | `/admin/...`, `/users` |

### Where the UI's rules live

- **Reusable components** are anonymous Blade components in
  `resources/views/components/ui/`. Prefer one of those to new markup.
- **The sidebar** is `App\Support\Navigation`. It asks the same permission the
  route's `can:` middleware asks, so a visible link is never a link the actor
  is then refused. It is a convenience, never authorization.
- **Customer-scoped screens** use `App\Livewire\Concerns\AuthorizesCustomerWorkspace`:
  a `#[Locked]` customer id, re-read from the database on every request, plus
  `assertOwnedByWorkspace()` for any record id that arrives from the browser.
- **Domain refusals** surface through
  `App\Livewire\Concerns\ReportsDomainFailures` as form errors rather than a
  500 — except an isolation failure, which is a 404, because whether another
  customer's record exists is itself information.

### The rule every Livewire component follows

Authorize on `mount()` **and** in every action. A public method on a Livewire
component is an HTTP endpoint whatever the rendered page offers, so
`@can` in a template hides a button and authorizes nothing.

## Visitors and leads

The **Manufacturing Business Health Check 360°** is a lead-generation
instrument, answered by a visitor about their own manufacturing business. A
visitor is **not** a customer: answering it creates no customer, no enrolment,
no batch assignment and no access grant, and nothing in the module can attribute
an assessment to a customer — `VisitorAssessmentService` accepts no `Customer`,
`Enrollment`, `User` or `AccessGrant`, so there is no parameter through which it
could happen. ADR-019 records why it has its own five tables rather than reusing
the customer form engine.

| Piece | Where |
|---|---|
| The canonical 35 questions, scale and caveat | `App\Domain\Visitors\ManufacturingHealthCheck` |
| Answer validation (0–5, every question, nothing preselected) | `App\Domain\Visitors\RatingSheet` |
| Deterministic scoring, pure | `App\Domain\Visitors\HealthCheckScorer` |
| The only writer of assessments, ratings and scores | `App\Domain\Visitors\VisitorAssessmentService` |
| Bands | `App\Enums\HealthBand`, `DepartmentPriority`, `StageInterpretation` |

Scoring follows the client's own workbook formulas: a department total out of 25
(0–9 High, 10–17 Medium, 18–25 Maintain), a stage total out of 35 across all
seven departments (0–13 Needs attention, 14–24 Improve consistency, 25–35
Strong), and an overall total out of 175 (0–35 Critical, 36–70 Weak, 71–105
Developing, 106–140 Good, 141–175 Excellent). Scores are stored as integers and
bands are computed from those integers; a percentage is derived for display
only, from the applicable denominator, and is never stored. The workbook's own
caveat travels with the instrument: these are proposed internal assessment
bands, not industry benchmarks.

An assessment is a record of what a visitor said, so it is never rewritten.
There is no draft state — a row exists only once all 35 ratings have been
validated — and the model refuses an update or a delete whoever attempts it,
including a Super Admin, because `Gate::before` would otherwise grant it. A
correction is a fresh assessment; a re-score appends.

Reading leads needs `visitors.view`, which Admin and Staff hold. Confirming or
dismissing a possible repeat is a write, so it needs `visitors.review`, which
Admin and Staff also hold. There is no ability to create an assessment
internally: visitors create their own.

### The three surfaces

ADR-020 adds the public form, the QR code and the internal screens.

| Surface | Path | Who |
|---|---|---|
| Public health check | `/health-check` | Anyone, no sign-in |
| Visitors & leads list | `/visitors` | `visitors.view` |
| One assessment | `/visitors/{assessment}` | `visitors.view` |
| Printable QR code (SVG) | `/visitors/qr-code` | `visitors.view` |

**Menu path:** sign in, then **Operations → Visitors & leads** in the sidebar.
The list header carries the public URL in a read-only field to copy, and a
*Download QR code* button.

`/health-check` is an **address, not a capability**. Unlike an ADR-015
participant link, it carries no token, authorizes nothing and reveals nothing:
it accepts no customer, assessment or version identifier from the request, and
it never tells a visitor that the business has answered before. That is why the
printed QR code stays valid when the questionnaire's published version changes —
it encodes the bare URL and nothing else. The QR is rendered on demand as SVG,
so it is vector art at any print size.

Submitting is **idempotent**. The server issues a `submission_token` with the
form, and the column is UNIQUE, so a double-tapped Submit or a POST the browser
retried after a stalled connection produces exactly one assessment. The
confirmation is rendered from the POST rather than redirected to, so a reload
re-posts the same token and writes nothing. The visitor sees one sentence and no
score.

### Repeat assessments

Two different claims, stored two different ways, so that Phase 1's immutable
rows stay immutable:

- **Repeat assessment** — same normalised company *and* email. Derived on read
  by `RepeatAssessmentResolver`; never stored. The detail screen links to the
  immediately preceding sitting, so a third links to the second.
- **Possible repeat** — same normalised company and mobile, *different* email.
  The application does not decide whether that is one person or two colleagues:
  an authorized user confirms or dismisses it, and that verdict is a row in
  `visitor_match_reviews` with its own actor, timestamp and audit entry. No
  status column was added to `visitor_assessments`.

`VisitorIdentity` does the normalising — lowercase company with non-alphanumerics
stripped, lowercase email, last ten digits of the mobile, so `+91 98765 43210`
and `098765 43210` match. It deliberately does not strip legal suffixes or undo
Gmail's dots, because a false merge of two businesses is worse than a missed one.
The values the visitor typed are stored untouched beside the keys.

### Trying it locally, without touching existing data

None of these commands reset a database, clear a cache store or run
`demo:reset`. The two migrations only add columns and one new table:

```bash
composer install                  # picks up bacon/bacon-qr-code as a direct require
php artisan migrate               # 2 new migrations: adds columns, adds visitor_match_reviews
php artisan db:seed --class=ManufacturingHealthCheckSeeder   # no-op if already published
npm run build
php artisan serve
```

`migrate` adds `submission_token`, `company_key`, `email_key` and `mobile_key`
to `visitor_assessments`, makes `city` and `industry` nullable, and creates
`visitor_match_reviews`. Existing assessments keep their rows; the migration
backfills their match keys from the contact details already stored. Nothing is
deleted and no existing column changes meaning.

### Five-minute acceptance test

1. Sign in as an Admin or Staff user and open **Operations → Visitors & leads**.
   Copy the public URL, and download the QR code. Scan the SVG with a phone — it
   must resolve to exactly that URL.
2. On a phone, open `/health-check`. All 35 questions appear, grouped by
   department, with six options each and **nothing preselected**.
3. Fill the four required contact fields, answer 34 questions and leave one
   blank. Submit. It is refused, the refusal names the question, and your other
   answers are still there.
4. Set that question to **0** and submit. Zero is a valid answer. You see only
   *"Thank you. Your assessment has been submitted to TotheIdea."* — no score.
5. Reload the confirmation page, or submit the same sitting twice. Only one
   assessment exists.
6. Submit twice more as the same person at the same company. The list shows
   **Repeat assessment**; the detail screen links the third to the second and the
   second to the first, and names the real departments and stages.
7. Submit once as a colleague — same company, same office number, a different
   email. The list shows **Possible repeat**, and the detail screen offers
   *Confirm* and *Dismiss*. Dismiss it: the earlier assessments are unchanged.
8. With a queue worker running, open the first lead. The **Health check report**
   panel moves from *Drafting* to *Awaiting approval*. Approve it as a different
   user from the one who requested it, then download both files. The business
   name, the overall score out of 175, the band and every department score must
   read the same in the PDF and in the deck.
9. Sign out and open `/visitors` and `/visitors/1`. Both redirect to sign-in. A
   user without `visitors.view` gets 403.

### The health check report (ADR-023)

When an assessment is recorded, a draft report is queued — **after** the
database transaction commits, so a rolled-back submission queues nothing and
the visitor sees the confirmation whatever the provider is doing. A model
writes the interpretation; every number, percentage, band and priority comes
from the figures the application computed and snapshotted onto the version
before the provider was called. The PDF and the PowerPoint read that same
snapshot, which is why they agree.

**Configuration.** All server-side:

| Variable | Default | What it does |
| --- | --- | --- |
| `AI_VISITOR_REPORT_PROVIDER` | `cloudflare` | Which provider drafts visitor reports. Independent of `AI_PROVIDER`, which the customer-facing integration uses. **`openai` is refused** — see below. |
| `CLOUDFLARE_AI_ACCOUNT_ID` | *(none)* | Required. Without it a draft settles as **Draft failed** naming this variable, and the answers and scores are untouched. |
| `CLOUDFLARE_AI_API_TOKEN` | *(none)* | Required. Needs the **Workers AI / Read** and **Workers AI / Edit** permissions. |
| `CLOUDFLARE_AI_MODEL` | `@cf/google/gemma-4-26b-a4b-it` | The model to ask. See the note below before changing it. |
| `CLOUDFLARE_AI_BASE_URL` | `https://api.cloudflare.com/client/v4` | Override for a proxy or a compatible endpoint. |
| `CLOUDFLARE_AI_MAX_OUTPUT_TOKENS` | `8192` | Upper bound on one response. |
| `CLOUDFLARE_AI_TIMEOUT` | `120` | Seconds the provider may take. The worker's own timeout is derived from this, plus 60. |
| `CLOUDFLARE_AI_STRICT_SCHEMA` | `true` | Send the output shape as a strict JSON schema. Turn it off to fall back to `json_object`; the validator stays authoritative either way. |
| `AI_VISITOR_REPORT_QUEUE` | `AI_QUEUE`, else the default queue | Which queue the drafting job goes on. |
| `AI_VISITOR_REPORT_TRIES` | `3` | Attempts before a **transient** transport failure is settled as failed. Permanent failures are settled at once and spend no attempts. |
| `VISITOR_REPORTS_DISK` | `REPORTS_DISK`, else `local` | Where the generated files are stored. Must be a **private** disk. |

The customer-facing integration keeps its own settings (`AI_PROVIDER`,
`OPENAI_API_KEY`, `ANTHROPIC_API_KEY` and the rest). **The visitor workflow
needs none of them** and works with no `OPENAI_API_KEY` present at all.

### Getting the two Cloudflare values

**Account ID** — Cloudflare dashboard → **Workers & Pages** → **Overview**. It
is in the **Account details** panel on the right, labelled *Account ID*, with a
copy button. It also appears in the dashboard URL after `/dashboard/`.

**API token** — dashboard → your profile menu (top right) → **My Profile** →
**API Tokens** → **Create Token** → scroll to **Custom token** → **Get started**:

1. **Token name:** something you will recognise, e.g. `bmp-visitor-reports`.
2. **Permissions:** add **two** rows, both needed —
   - `Account` · `Workers AI` · **Read**
   - `Account` · `Workers AI` · **Edit**
3. **Account Resources:** `Include` · the one account these reports belong to.
4. **Client IP Address Filtering / TTL:** optional; leave blank unless you have
   a fixed egress IP for the host.
5. **Continue to summary** → **Create Token**, then copy the token **once** —
   Cloudflare does not show it again.

Paste it into `.env` as `CLOUDFLARE_AI_API_TOKEN`. Never paste it into a chat,
a ticket or a commit.

### Checking what is configured, safely

```bash
php artisan visitor-reports:status
```

Prints the provider, model, queue, attempts, disk and whether each credential is
**present** — a true/false, never a value, never a prefix, never a length. It
makes **no API call**, spends no allowance and writes nothing, so it is safe to
run on production and safe to paste into a ticket.

### What it costs, and the free allocation

Workers AI is included in both the Free and Paid Workers plans. Cloudflare's
published free allocation is **10,000 Neurons per day**, resetting at **00:00
UTC**; above that, the Workers Paid plan bills at $0.011 per 1,000 Neurons.
`@cf/google/gemma-4-26b-a4b-it` is priced at **$0.10 per million input tokens
and $0.30 per million output**.

**This repository does not claim how many reports a day that is.** Cloudflare
bills in Neurons and does not report Neurons on an inference response, so
nothing here converts one to the other, and `tokens_used` on a version is the
token count the response actually returned. Watch the real figure in the
dashboard's Workers AI usage panel.

If the allowance runs out, a draft settles as **Draft failed** reading *"this
account's daily free Workers AI allocation is used up; it resets at 00:00
UTC"*, and nothing is retried until an operator presses **Retry**. The answers
and the scores are untouched.

**About the model.** `@cf/google/gemma-4-26b-a4b-it` was checked against
Cloudflare's own catalogue page for it, and against the two machine-readable
schemas that page links. Its task is text generation, its context window is
256,000 tokens, and its published input schema accepts
`response_format: {type: "json_schema", …}` — which is what a structured report
needs. It is **not** on the pricing page's list of models that require a paid
billing method, so it is callable on Workers Free.

Two details came from that schema rather than from the general JSON Mode
documentation, which disagrees with it, and both matter if you change the model:

- `response_format.json_schema` is **nested**, with `name` required inside it.
  The feature page shows a flat example. The adapter sends the nested form.
- the answer is at `result.choices[0].message.content`, not `result.response`,
  which is what the REST quick start shows. The adapter reads **both**, so an
  older catalogue model still works.

The JSON Mode page also lists six "supported models" and does not name this
one; its own published schema does accept the parameter. Cloudflare separately
documents that a model may fail to satisfy a requested schema and answer *"JSON
Mode couldn't be met"* — if that happens, set `CLOUDFLARE_AI_STRICT_SCHEMA=false`
to fall back to `json_object`. `VisitorReportValidator` refuses non-conforming
output either way, so the worst case is a failed draft, never a wrong report.

Rate limit: Cloudflare's documented default for text generation is **300
requests per minute**, and this model takes that default.

**Being documented is not the same as being callable.** Whether a particular
API project can call a given model depends on its usage tier and billing, and
only a real request settles it. The smoke test below is what settles it.

**A queue worker must be running**, or drafts sit at *Drafting*:

```bash
php artisan queue:work --queue=ai,default
```

**Generating and downloading a report**, from the menu:

1. **Operations → Visitors & leads**, then open a lead.
2. The **Health check report** panel shows the current state. For an assessment
   recorded before this feature existed, it offers **Generate report** — nothing
   historical is sent anywhere by running the migrations.
3. When the worker finishes, the panel shows **Awaiting approval** with the
   drafted summary, the per-department findings and their question citations.
4. A **different** authorized user presses **Approve** (or **Reject**, with a
   remark). The person who asked for the draft cannot approve it — including a
   Super Admin, because `approve` is a guarded ability.
5. **Download PDF** and **Download PowerPoint** appear on the approved version.
   Both are authenticated, authorized on the record, and audited.

**Permissions.** Generating asks `ai.analysis.generate`; approving asks
`ai.forms.approve`; producing a file asks `reports.export`; fetching one that
already exists asks `reports.view`. Staff hold `reports.view` and not
`reports.export`, which is the existing data-exfiltration boundary.

**What the visitor gets: nothing new.** No score, no band, no email attachment
and no public link. The confirmation page is the one it always was.

**No PHP extension is added.** The PDF extends the dependency-free writer the
customer reports already use; the `.pptx` is written by a hand-rolled
deterministic ZIP writer that deflates through `gzdeflate` where zlib is
present and stores the entry where it is not. `ext-zip` and `ext-gd` are not
required.

### Smoke-testing a real Cloudflare call

**No live call has been made from this repository.** Every automated test fakes
the HTTP client, and `Http::preventStrayRequests()` means a test that forgot to
would fail rather than reach the network. The transport is verified against this
model's own published input and output schemas — the endpoint, the bearer
header, the nested `json_schema` form, how `result.choices[0].message.content`
and the legacy `result.response` are both read, how a refusal is reported, how
every documented error code is classified, and that neither the token nor the
account id nor the URL ever reaches an exception message — but a schema is not a
server, so run this once on a machine that has a token.

Do this on a scratch database. **Never paste a token into a chat, a ticket or a
commit** — put it in `.env`, which is not in version control.

```bash
# 1. In .env, on the machine that holds the token:
#      AI_VISITOR_REPORT_PROVIDER=cloudflare
#      CLOUDFLARE_AI_ACCOUNT_ID=<the account id>
#      CLOUDFLARE_AI_API_TOKEN=<the token>
#      CLOUDFLARE_AI_MODEL=@cf/google/gemma-4-26b-a4b-it
#      AI_VISITOR_REPORT_QUEUE=ai
#      QUEUE_CONNECTION=database
php artisan config:clear

# 2. Confirm what is configured, without calling anything.
php artisan visitor-reports:status
#    Expect: provider cloudflare, the model you set, queue ai,
#            both credentials present = true, resolved transport cloudflare.

# 3. A scratch database, so nothing real is touched.
#    CHECK THE TARGET FIRST — this is destructive:
php artisan tinker --execute="echo config('database.connections.'.config('database.default').'.database');"
php artisan migrate:fresh --seed

# 4. A worker in one terminal.
php artisan queue:work --queue=ai,default -v
```

Then, in a browser:

1. Open `/health-check`, fill the four contact fields with **fictional**
   details, answer all 35 questions and submit. You should see only the
   confirmation — no score, no band, no download.
2. Watch the worker. `DraftVisitorReportJob` should run and finish without an
   exception.
3. Open the lead under **Operations → Visitors & leads**. The panel should read
   **Awaiting approval**, and the drafted text should refer to the answers you
   actually gave — a business that budgets annually but rates product-wise
   costing poorly should get a costing recommendation, and each finding should
   cite question numbers that belong to that department.
4. Check `visitor_report_versions` for `provider`, `model_identifier` and
   `tokens_used`. `provider` should read `cloudflare`, and a non-null
   `tokens_used` is the proof that a real response came back.
5. Approve it as a **second** user and download both files.

**If it fails**, the panel shows the reason and nothing is lost:

| What you see | What it means |
| --- | --- |
| `AI_VISITOR_REPORT_PROVIDER=openai is no longer supported` | The deployment still names the retired provider. Change that one line to `cloudflare`, `config:cache`, restart the worker. |
| `[CLOUDFLARE_AI_ACCOUNT_ID] is not set` / `[CLOUDFLARE_AI_API_TOKEN] is not set` | The value did not reach the running process. `config:clear`, and check the worker was restarted after the `.env` change — a worker holds the old configuration. |
| `the API token was rejected; it must be valid and carry the Workers AI Read and Edit permissions` | HTTP 401/403 from the gateway. Usually a token with only **Read**. Recreate it with both permissions. The token itself never reaches the message or the log. |
| `the configured model requires a Workers Paid plan` | Code 5035. Pick a model that does not, or enable Workers Paid deliberately. Nothing is billed by this failure. |
| `the configured model does not exist, or does not serve this task` / `the configured model name is not valid` | Codes 5007 / 3042. Check `CLOUDFLARE_AI_MODEL` against the catalogue — the `@cf/...` prefix and every slash matter. |
| `this account's daily free Workers AI allocation is used up; it resets at 00:00 UTC` | Code 3036. Nothing is retried; press **Retry** after the reset or move to Workers Paid. |
| `the provider is temporarily out of capacity` | Code 3040. This one **is** retried automatically, up to `AI_VISITOR_REPORT_TRIES`. |
| A validation failure listing violations | The response came back but did not conform — a citation outside the department, a missing department, or an invented figure. The raw output is kept on the version so you can read what arrived. If it recurs, try `CLOUDFLARE_AI_STRICT_SCHEMA=false`. |

Press **Retry** on the lead once the cause is fixed. Each attempt is a new
version, so what failed stays on the record.

## Deploying to production

Server requirements, environment variables, the deploy sequence, queue worker and
scheduler configuration, storage layout, backups, rollback and a smoke test are
in [`production-runbook.md`](production-runbook.md).

Two things there are worth knowing before you read the rest of it: the
development database is SQLite and production is MySQL (ADR-005, ADR-006), and
`php artisan config:cache` stops Laravel reading `.env` — so it must run *after*
the environment file is complete, never before.

What differs between the two database engines, what was changed to make them
agree, and how to run the suite against a real MySQL server is in
[`mysql-compatibility.md`](mysql-compatibility.md).

## Repository conventions

- `CLAUDE.md` (repository root) holds the permanent architecture, AI, data
  isolation, security, and process rules. Read it before making changes.
- `docs/architecture-decisions.md` records architecture decisions. Add a new ADR
  rather than silently revising an existing one.
- Never commit `.env`. It is git-ignored; `.env.example` is the tracked
  template and must not contain real secrets.

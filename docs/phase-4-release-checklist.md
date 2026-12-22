# Phase 4 — release verification: Visitors / Leads

Verified on branch `claude/visitors-health-check-360`, from commit `3919004`.
Nothing here was merged or deployed.

Scope was verification, fixes for confirmed defects, and deployment
instructions. Three defects were found and fixed; they are listed under
VERIFIED with what the symptom would have been.

---

## VERIFIED

### The Cloudflare Workers AI configuration (ADR-025)

`@cf/google/gemma-4-26b-a4b-it` was checked against Cloudflare's own catalogue
page and the two machine-readable schemas that page links, not against memory,
a third-party list, or the general JSON Mode guide — which disagrees with the
model's own schema in two places that would each have produced a broken
integration.

| Claim | Source | Result |
|---|---|---|
| The model exists and is current | `developers.cloudflare.com/workers-ai/models/gemma-4-26b-a4b-it/` | Present; Text Generation, Cloudflare-hosted, 256,000-token context |
| It is available on Workers Free | `/workers-ai/platform/pricing/` | **Not** on the "requires a paid billing method" list |
| It accepts a JSON schema | that model's own `sync-input.json` | `response_format` → `{type:"json_schema", json_schema:{name*, schema, strict}}` |
| Where the answer is | that model's own `sync-output.json` | `result.choices[0].message.content` — **not** `result.response` |
| What usage it reports | same | `prompt_tokens`, `completion_tokens`, `total_tokens`. No Neuron figure. |
| Endpoint and auth | `/workers-ai/get-started/rest-api/` | `POST /client/v4/accounts/{id}/ai/run/{model}`, `Authorization: Bearer`; token needs Workers AI **Read** and **Edit** |
| Error codes | `/workers-ai/platform/errors/` | 18 codes classified; 3036 and 3040 are **both HTTP 429** and mean opposite things for a retry |
| Rate limit | `/workers-ai/platform/limits/` | Text generation default **300 rpm**; this model takes the default |
| Free allocation | `/workers-ai/platform/pricing/` | 10,000 Neurons/day, resets 00:00 UTC. **No report-per-day figure is derived from it.** |

**Being documented is not the same as being callable.** Only a real request
settles whether this account and token can reach this model. That request is
PENDING, below.

### The OpenAI configuration

> **Superseded for visitor reports by ADR-025.** Visitor report drafting no
> longer uses OpenAI, and `AI_VISITOR_REPORT_PROVIDER=openai` is refused by
> name. This section remains an accurate record of what was verified for the
> Phase 4 release, and still applies to the **customer-facing** integration,
> which may use `AI_PROVIDER=openai`.

`gpt-6.3-astra` was checked against OpenAI's own model catalogue, not against
memory or a third-party list.

| Claim | Source | Result |
|---|---|---|
| The model exists and is current | `developers.openai.com/api/docs/models` | Flagship; the docs name it as the model to start new projects with |
| It supports the Responses API | its model page, Endpoints table | `v1/responses` **Supported** |
| It supports structured output | its model page, Supported features | `structured_outputs` listed |
| The request shape is right | the structured-output guide | `text.format = {type, name, schema, strict}` — what this code sends |
| It is reachable at our tier | — | **Cannot be settled without a key.** See REQUIRES OWNER ACTION |

**Cost.** It is the most expensive model of the family: $8 per million input
tokens, $40 per million output. One report sends roughly 2,500 tokens and is
capped at 8,192 out, so **about $0.35 a report at worst**. `gpt-6.2-sol` is $2
and $10 — a quarter of the cost — and supports the same endpoint and the same
structured output. Worth comparing a handful of reports on each before
settling; the model is one environment variable, and every draft records which
one wrote it.

**Defect fixed — the schema was sending less than the API accepts.**
`strictSchema()` stripped `minLength`, `maxLength`, `minItems` and `maxItems`
before every request. That was a deliberately conservative choice made in Phase
3 when the guide page could not be reached. The page has now been read: those
keywords **are** in the strict subset. With them restored the provider itself
holds the model to exactly seven departments and five stages; without them a
short answer was only caught afterwards by `VisitorReportValidator`, which
fails the draft after the tokens have been spent. `nullable` is still dropped —
it is not in the subset.

### The end-to-end acceptance run

Run against a disposable SQLite database. **The resolved target was printed and
asserted before any destructive command**, and the script refuses to run unless
the path is the scratch one.

| Check | Result |
|---|---|
| QR encodes the bare URL, no query string | yes |
| `GET /health-check` signed out | 200, server issued a submission token |
| `GET` consumes nothing | 0 assessments after the GET |
| CSRF is enforced | a POST without the token is **419** |
| `POST /health-check` signed out | 200 |
| Assessments created | **exactly 1** |
| Report versions created | **exactly 1** |
| Jobs queued | **exactly 1**, on the `ai` queue |
| Reload re-posts the same token | still 1 / 1 / 1 — nothing written |

Ratings told a deliberate story: Q1 annual budgeting **5**, Q3 product-wise
costing **1**, Q24 inventory monitoring **2**, everything else 3. Result
**104 / 175, band Developing** (Finance 15/25, Inventory 14/25).

**What the visitor is told.** The confirmation page was searched for the score,
the maximum, the band, a percent sign, the words "score" and "band", a
department name, the caveat text and any database id. **All absent.** The
visitor reads only that the assessment was submitted and that it is a
self-assessment.

### The report, reviewed

| Check | Result |
|---|---|
| All seven departments present | yes, in CRM, PDF and PPTX |
| All five stages present | yes, in all three |
| CRM vs PDF vs PPTX — every score and band | **identical**, checked field by field |
| Arithmetic | departments sum to 104, stages sum to 104, both match the overall |
| PDF page breaks | 4 pages, nothing clipped, footers correct, `Page n of 4` |
| Slide breaks | 13 slides, **no shape overflows the slide** |
| PowerPoint editable | 29 text frames, **11 real tables**; a cell was edited, saved and re-read |
| Readable date agrees | both print `22 Dec 2026`, neither prints the raw ISO |
| Nothing identifying sent to the provider | name, company, email, mobile, city, host — **all absent** from the request |

The prompt was dumped and inspected. It gives the model `Q1 [Planning] rated 5`
and `Q3 [Execution] rated 1` adjacent in the same department block, and the
instructions tell it to read ratings against each other, naming the
budgeting-versus-costing contrast as the worked example. The signal a
consultant needs is demonstrably in front of the model.

**The sample narrative came from a test double, not from a provider.** The report
says so itself, on its last page: *Written by: test-double test-double-v1*.
Judging whether the model actually finds the costing weakness, ties the
inventory recommendation to the ratings, and gives a practical first action
needs a real call — see PENDING.

### The live-host queue instructions

**Defect fixed — reports would never have drafted on shared hosting.** The
cron example ran `queue:work` with no `--queue`, so the worker took only
`default` while `DraftVisitorReportJob` goes on `ai`. Reproduced: the job
landed on `ai`, the documented cron drained and exited, and the job was still
waiting. The corrected command drains it. **`failed_jobs` stays empty in this
fault**, which is what makes it look like nothing is wrong.

The same omission was in the supervisor config and in the go-live smoke check
(`queue:work --once` "a worker can claim a job" — which would have passed while
reports sat untouched). All three now name the queue.

**Defect fixed — a slow report would have been billed twice.** The job set no
`timeout`, so it inherited Laravel's 60 seconds, while the provider is allowed
120. Worse, `retry_after` was 90. A call taking two minutes would have been
killed at 60 and handed to a second worker at 90 — a second provider call for
the same report. `fulfil()` does not catch this: it refuses a *settled*
version, not a concurrent one. The job now derives its timeout from the HTTP
timeout (180s) and `DB_QUEUE_RETRY_AFTER` defaults to 300.

The required order is now asserted by a test: the configured provider's timeout
(`CLOUDFLARE_AI_TIMEOUT`) < job timeout <
`retry_after`.

`.env.example` also had `AI_VISITOR_REPORT_QUEUE=` blank. An empty value in
`.env` is an empty string, not an absent variable, so `env()`'s fallback never
ran. Laravel treats the empty queue name as the connection default, so it
happened to work — but it taught the reader the wrong thing. It now says `ai`.

Operator steps for telling apart *waiting for a worker*, *provider failure* and
*awaiting approval* are in the production runbook, under "Telling the three
report states apart, from the menu".

### Database safety

The developer's database was **not touched**. Verified by checksum before and
after the whole phase: `d6cd35fb80f4e7f77033389eed64b9b8` both times, holding
only the 61-row migrations ledger and zero application rows. Every verification
script checks its resolved target and exits rather than run against anything
but the disposable one.

### Customer questionnaire links

Still work, independently of the visitor QR. Proven live: a questionnaire grant
was issued for a fictional customer and fetched (200) in the same run as the
visitor QR (200), neither depending on the other. 118 tests covering the
participant questionnaire, external forms, link issuing and the unauthenticated
route list all pass.

### Test results, reported separately

Run twice: once on the dependencies as committed at `a1bd1a4`, and again after
the scoped dependency update.

| | Tests | Assertions | Skipped | Failures |
|---|---|---|---|---|
| **SQLite** before the update | 1527 passed | 12,254 | 6 | **0** |
| **SQLite** after the update | **1527 passed** | 12,256 | 6 | **0** |
| **MySQL 8.4.13** before | 1533 | 12,264 | 6 | **0** |
| **MySQL 8.4.13** after | **1533** | 12,266 | 6 | **0** |

Laravel Pint: **PASS, 586 files** (on v1.33.0 after the update).
`npm run build`: clean, `app-BWNDT0OZ.css` 54.00 kB — byte-identical hash
before and after, as expected since no frontend dependency moved.

### The workflows most exposed to a framework update, re-checked

Targeted suites, after the update:

| Workflow | Tests |
|---|---|
| Login, passwords, registration | 189 passed |
| Permissions, roles, user policy and service | 151 passed |
| Customers | 176 passed |
| Participant questionnaire, external forms, form links | 168 passed |
| Visitors | 260 passed |
| Visitor reports | 69 passed |

And live, on the disposable database, because a passing suite and a working
screen are not the same claim:

- **Login** on Fortify v1.45.0: `GET /login` 200 with a CSRF token, a wrong
  password rejected, the correct one redirecting to `/dashboard` with the
  session authenticated. `GET /register` still **404** (ADR-007 holds).
- **Role permissions** resolve exactly as configured: Staff hold
  `visitors.view`, `visitors.review` and `reports.view` but **not**
  `reports.export` or `ai.forms.approve`; Admin holds those but **not**
  `users.delete`; Super Admin holds all.
- **Livewire customer creation** on v4.4.13: an admin created a customer
  through the component — status `active`, primary contact created, one
  enrollment row, which is programme entry as one action. A Staff user was
  **refused at mount with 403** and created nothing. (Livewire renders an
  authorization failure as a 403 response rather than letting it escape, so
  the status is what to assert — a first probe that expected a thrown
  exception reported a false regression.)
- **The private participant form**: a grant was issued and the link fetched,
  200.
- **The public visitor QR form**: signed out, exactly one assessment, one
  report version, one job on the `ai` queue; a reload re-posted the same token
  and wrote nothing; the confirmation leaked no score, band, percentage,
  department or id.
- **The queued report** drafted, was approved by someone other than the
  requester, and exported to both formats. CRM, PDF and PPTX still agree on
  every figure and band; 4 pages, 13 slides, 11 editable tables, no shape
  overflowing a slide.

**The provider in all of these was a test double, clearly labelled.** The
report prints its own provenance on its last page: *Written by: test-double
test-double-v1*.

---

## PENDING

**One live Cloudflare Workers AI generation through the database queue.** No
authorized Cloudflare test token is available in this environment, and a fake
response was not substituted. Everything up to and including the provider call
is verified against this model's own published schemas; the call itself is not.

> Superseded, ADR-025: visitor report drafting moved from OpenAI to Cloudflare
> Workers AI. The OpenAI live check below this line is no longer the one to run.
> It is kept because the customer-facing integration may still use OpenAI.

To run it on the live host, with the two values already in `.env` as
`CLOUDFLARE_AI_ACCOUNT_ID` and `CLOUDFLARE_AI_API_TOKEN` (never pasted into a
chat, never echoed):

```bash
# 1. Confirm what is configured. Prints presence, never a value, and calls
#    nothing.
php artisan config:clear
php artisan visitor-reports:status
#    Expect: provider cloudflare / model @cf/google/gemma-4-26b-a4b-it /
#            queue ai / both credentials present = true /
#            resolved transport: cloudflare

# 2. Submit one health check through the public form in a signed-out browser.
#    Use FICTIONAL contact details. Answer Finance Q1 (annual budget) 5 and
#    Finance Q3 (product-wise costing) 1, and everything else 3 — the narrative
#    should then say something specific about costing.

# 3. Drain the queue once, in the foreground, and watch it.
php artisan queue:work --queue=ai,default --once -vv

# 4. Read the outcome off the row, not the logs.
php artisan tinker --execute='
  $v = App\Models\VisitorReportVersion::latest("id")->first();
  echo $v->status->value." ".$v->provider." ".$v->model_identifier
     ." tokens=".$v->tokens_used." ".($v->failure_reason ?? "")."\n";'
```

`awaiting_approval` with `cloudflare`, the model identifier and a non-zero token
count is a pass. `failed` prints the reason on the row and on the lead screen;
the troubleshooting table in `docs/README.md` maps each documented Cloudflare
error code to what to do about it.

Then read the draft and answer one question that no automated test can:
**does it actually identify the weak costing answer**, rather than saying
something generic about finance? Approve it as a second user and open both
files.

Until that runs, treat the narrative quality clauses of the review as unproven:
the exports, figures, permissions and queueing are verified, the model's
writing is not.

---

## REQUIRES OWNER ACTION

1. **Confirm the API project can actually call `gpt-6.3-astra`.** Being in the
   documentation is not the same as being enabled for a given project — that
   depends on usage tier and billing, and only a real request settles it. The
   key holder can list what the project can reach with
   `GET https://api.openai.com/v1/models`. Decide `gpt-6.3-astra` against
   `gpt-6.2-sol` on the cost note above.

2. **Put the key on the server, server-side only.** Never in the repository,
   never in a chat message, never in a command that gets logged.

3. **Set `DB_QUEUE_RETRY_AFTER=300` and `AI_VISITOR_REPORT_QUEUE=ai`** in the
   production `.env`, and make the cron match (below). The defaults are now
   correct in `config/` and `.env.example`, but an existing `.env` on the host
   will still carry the old values.

4. **Make sure the host runs PHP 8.4.1 or newer.** `composer.json` now
   declares `php: ^8.4.1`, so a PHP 8.3 host is refused at `composer install`
   with the reason named rather than appearing to work. Confirm on the host
   with `composer check-platform-reqs --lock --no-dev`.

5. **Provision at least two Super Admins** before go-live, per the runbook.

---

## Dependency advisories — resolved

Audited from the lockfile, production and development separated, before and
after a scoped update.

| | Packages affected | Advisories | Critical | High |
|---|---|---|---|---|
| Production **before** | 18 | 152 | 1 | 42 |
| Production **after** | **0** | **0** | 0 | 0 |
| Dev-only before | 1 (`laravel/pint`) | 1 | 0 | 0 |
| Dev-only after | **0** | **0** | 0 | 0 |

`composer audit --locked --no-dev` now reports *No security vulnerability
advisories found.* All 152 cleared. **Nothing was suppressed, ignored or
written off as unreachable** — every advisory was fixed by moving the package.

### What moved, and why that set

Composer was given an explicit package list, never an unrestricted
`composer update`. The list was found by starting from the 18 packages
carrying advisories and adding only what Composer itself named as blocking,
one round at a time: `laravel/passkeys`, `laravel/prompts`,
`guzzlehttp/promises`, `guzzlehttp/psr7`. It converged after three rounds on
22 packages.

That matters, because the obvious `--with-all-dependencies` on the same 18
roots moves **72** packages and includes **`brick/math` 0.18.0 → 1.0.0, a major
version**. The explicit list moves **26** and keeps `brick/math` at 0.18.0.

`brick/math` 1.0.0 turned out not to be required by anything: `ramsey/uuid`
4.9.3 caps it at `<=0.18`, 4.10.0 merely *permits* `^1.0`, and every other
dependent already allowed it. Composer was simply taking the highest available.
Leaving `ramsey/uuid` alone keeps the cap and the major bump never arises —
**so no major upgrade and no `composer.json` constraint change was needed.**

Two consequences worth seeing:

- Most of Symfony stayed on the 8.1 line (`http-kernel`, `mailer`, `routing`,
  `serializer` → 8.1.15) rather than being dragged to 8.2.
- `laravel/fortify` v1.39.0 → v1.45.0 brings `laravel/passkeys` v0.2.1 →
  v0.3.1 with it. A 0.x minor is a breaking change by convention, and Fortify
  is the authentication package, so this is the riskiest single move in the
  set. It was taken deliberately: Fortify's two advisories are both on the
  **login path** — a throttle bypass using characters the database collation
  ignores, and login timing that reveals whether an email is registered — and
  the login path is reachable by anyone who can see the sign-in page. The
  passkeys code it drags along is disabled and unrouted. Login was re-tested
  live afterwards.

### The 26 package changes

```
guzzlehttp/guzzle              8.1.0    => 8.8.1      laravel/prompts      v0.3.24 => v0.3.29
guzzlehttp/promises            3.0.2    => 3.2.0      league/commonmark    2.10.0  => 2.11.1
guzzlehttp/psr7                3.1.0    => 3.7.0      livewire/livewire    v4.4.3  => v4.4.13
laravel/fortify                v1.39.0  => v1.45.0    nesbot/carbon        3.13.2  => 3.16.1
laravel/framework              v13.29.0 => v13.48.0   spomky-labs/cbor-php 3.3.3   => 3.5.0
laravel/passkeys               v0.2.1   => v0.3.1     spomky-labs/pki-fw   1.6.1   => 1.6.4
symfony/error-handler          v8.1.5   => v8.2.2     symfony/mime         v8.1.6  => v8.2.2
symfony/http-foundation        v8.1.6   => v8.2.2     symfony/routing      v8.1.6  => v8.1.15
symfony/http-kernel            v8.1.6   => v8.1.15    symfony/serializer   v8.1.6  => v8.1.15
symfony/mailer                 v8.1.5   => v8.1.15    vlucas/phpdotenv     v5.7.0  => v5.8.1
web-auth/cose-lib              4.7.1    => 4.9.0      web-auth/webauthn-lib 5.3.8  => 5.3.19
laravel/pint (dev only)        v1.30.5  => v1.33.0

new: spomky-labs/aes-key-wrap v7.0.1, symfony/polyfill-deepclone v1.44.1,
     symfony/polyfill-php81 v1.38.1, symfony/polyfill-time v1.42.0
```

`laravel/pint` is development-only and cannot reach the production artifact,
but it carried an arbitrary-file-write advisory and the fix was in-constraint,
so it was taken rather than left in the toolchain.

`composer validate` reports `./composer.json is valid`. `composer.json` itself
is **unchanged** — every move fits the constraints already declared.

### The two Laravel advisories, checked against the real request path

Step 1 asked for these to be verified rather than taken on trust. The advisory
text is not publicly readable from this environment — GitHub access here is
scoped to this repository, and Packagist publishes the titles without
descriptions — so they were tested against the application instead.

| | CVE-2026-142612 (JSON body) | CVE-2026-142610 (numeric exponent) |
|---|---|---|
| Fixed in | 13.38.0 | 13.44.1 |
| Reproduced on v13.29.0? | **No** | **No** |

- **Deep JSON nesting never reaches Laravel.** PHP's own `json_decode` depth
  limit is 512; at depth 5,000 it refuses outright. Timings were flat at 0.7–0.9 ms
  from depth 1,000 to 50,000.
- **Large JSON bodies cost linear time, not quadratic.** A 100,000-key object,
  a 5 MB string and a 200,000-element array cost 98 ms, 116 ms and 187 ms.
- **Every one was rejected 419 before validation** — CSRF applies to the public
  POST, and the route is additionally throttled to 40 submissions per minute
  per IP.
- **Extreme exponents are rejected in under 2 ms.** `1e1000000` and a
  100,001-digit integer both fail the `integer` rule immediately, and the same
  held for the `numeric` rule at `1e10000000`.

So the claim in the earlier draft of this checklist — that these were reachable
through the public health-check form — **was overstated, and is corrected
here.** The patch was taken anyway: not reproducing two plausible vectors is
not the same as proving no vector exists, and the exact one is not published
where this environment can read it.

### PHP version — found, then fixed

**The deployment floor is PHP 8.4.1, not 8.3.** Twenty Symfony packages require
`php >=8.4.1`, while `composer.json` declared `php: ^8.3`. That was
**pre-existing** — the same twenty required it at commit `a1bd1a4`, before the
dependency update — and it meant `composer install` failed on a PHP 8.3 host
with nothing in the declared constraint to warn anyone first.

The root requirement is now `^8.4.1`, in its own commit. Only two lines of
`composer.lock` changed with it — the `content-hash` and the `platform.php`
entry. **Every one of the 136 locked packages keeps its exact version, commit
reference, dist URL and shasum**; this was verified field by field, and
Composer itself reported *Nothing to modify in lock file*.

What that buys, demonstrated on both versions:

| | `composer check-platform-reqs --lock --no-dev` |
|---|---|
| **PHP 8.4.29** | every requirement `success`, **exit 0** |
| **PHP 8.3.6** | `php 8.3.6  symfony/clock requires php (>=8.4.1)  failed`, **exit 1** |

`composer validate --strict` passes on both.

Run this on the host before release:

```bash
php -v                                         # must report 8.4.1 or newer
composer check-platform-reqs --lock --no-dev   # exits non-zero if anything is missing
```

## Production commands

All non-destructive. None of them drops, truncates or reseeds anything, and
both seeders below were run twice against a populated database to confirm it:
versions stayed at 1, questions at 35, and the existing assessment survived.

```bash
# --- migrations -------------------------------------------------------
php artisan migrate --force          # never migrate:fresh, never migrate:refresh

# --- permissions ------------------------------------------------------
php artisan db:seed --class="Database\Seeders\RolePermissionSeeder" --force
php artisan permission:cache-reset   # or authorization goes stale in production

# --- the health check instrument --------------------------------------
php artisan db:seed --class="Database\Seeders\ManufacturingHealthCheckSeeder" --force

# --- assets -----------------------------------------------------------
npm ci
npm run build                        # no external network needed; webfont fetch is removed

# --- configuration caching --------------------------------------------
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
# After ANY .env change, re-run config:cache or the old values stay live.

# --- queue ------------------------------------------------------------
php artisan queue:restart            # on every deploy, or workers run old code
```

Queue processing, shared hosting (cron every 5 minutes):

```cron
*/5 * * * * cd /home/USER/bmp && /usr/local/bin/php artisan queue:work --queue=ai,default --stop-when-empty --tries=3 --max-time=240 >> storage/logs/queue.log 2>&1
```

With a supervisor instead:

```ini
command=php /var/www/bmp/artisan queue:work database --queue=ai,default --sleep=3 --tries=3 --max-time=3600
```

`--queue=ai,default` is the part that must not be dropped. Without it every
visitor report stays at *Drafting* and `failed_jobs` stays empty.

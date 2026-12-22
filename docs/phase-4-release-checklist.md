# Phase 4 — release verification: Visitors / Leads

Verified on branch `claude/visitors-health-check-360`, from commit `3919004`.
Nothing here was merged or deployed.

Scope was verification, fixes for confirmed defects, and deployment
instructions. Three defects were found and fixed; they are listed under
VERIFIED with what the symptom would have been.

---

## VERIFIED

### The OpenAI configuration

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

**The sample narrative came from a test double, not from OpenAI.** The report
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

The required order is now asserted by a test: `OPENAI_TIMEOUT` < job timeout <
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

| | Tests | Assertions | Skipped | Failures |
|---|---|---|---|---|
| **SQLite** (in-memory, `phpunit.xml`) | **1527 passed** | 12,254 | 6 | **0** |
| **MySQL 8.4.13** (`phpunit.mysql.xml`) | **1533** | 12,264 | 6 | **0** |

Laravel Pint: **PASS, 586 files**.

---

## PENDING

**One live OpenAI generation through the database queue.** No authorized test
key is available in this environment, and a fake response was not substituted.
Everything up to and including the provider call is verified; the call itself
is not.

To run it on the live host, with a key already in `.env` as `OPENAI_API_KEY`
(never pasted into a chat, never echoed):

```bash
# 1. Point visitor reports at OpenAI and confirm the key is present.
php artisan config:clear
php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php";
  $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  echo "provider: ".config("ai.visitor_reports.provider")."\n";
  echo "model:    ".config("ai.openai.model")."\n";
  echo "key:      ".(config("ai.openai.api_key") ? "present" : "MISSING")."\n";'

# 2. Submit one health check through the public form in a signed-out browser.

# 3. Drain the queue once, in the foreground, and watch it.
php artisan queue:work --queue=ai,default --once -vv

# 4. Read the outcome off the row, not the logs.
php artisan tinker --execute='
  $v = App\Models\VisitorReportVersion::latest("id")->first();
  echo $v->status->value." ".$v->provider." ".$v->model_identifier
     ." tokens=".$v->tokens_used." ".($v->failure_reason ?? "")."\n";'
```

`awaiting_approval` with a real model identifier and a non-zero token count is
a pass. `failed` prints the reason on the row and on the lead screen.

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

4. **Decide on the dependency advisories** (next section).

5. **Provision at least two Super Admins** before go-live, per the runbook.

---

## Dependency advisories

Audited from the current lock, production and development separated.

| | Packages affected | Advisories | Critical | High |
|---|---|---|---|---|
| **Production** | 18 | 152 | 1 | 42 |
| Dev-only (extra) | 1 (`laravel/pint`) | 1 | 0 | 0 |

**The single critical is not reachable in this deployment.** It is
`spomky-labs/pki-framework` 1.6.1, "name constraints are never enforced during
certification path validation" — X.509 path validation, reached only through
Fortify's WebAuthn/passkey support. Passkeys are **not enabled**
(`config/fortify.php` omits the feature) and `route:list` registers no passkey
route. The same applies to 18 more highs in that package and to
`web-auth/*` and `spomky-labs/cbor-php`. **It becomes a genuine critical the
day someone turns passkeys on** — so it should be fixed before that, not
because of this release.

What *is* reachable, and matters for this release:

| Package | Installed | Fixed in | Why it is reachable here |
|---|---|---|---|
| `laravel/framework` | v13.29.0 | 13.44.1 | DoS via crafted JSON body, and numeric validation exhaustion via extreme exponents — **the public health-check form accepts posted integers from anyone** |
| `symfony/http-foundation` | v8.1.6 | 8.1.15 | Multipart FileBag pointing at server files; ReDoS via the `Cache-Control` request header — every request path |
| `symfony/mime`, `symfony/mailer` | v8.1.6 | 8.1.15 | Quadratic and memory-exhaustion parsing of email headers — reachable once `MAIL_MAILER` is a real transport |
| `guzzlehttp/guzzle` | 8.1.0 | 8.8.1 | Proxy request header used as the HTTP proxy on CLI — the queue worker is CLI and the OpenAI provider goes through it |
| `league/commonmark` | 2.10.0 | 2.11.1 | GFM table ReDoS; no application code calls it, so low practical exposure |
| `symfony/serializer` | v8.1.6 | 8.1.15 | Several highs; no application code calls it |

**Every one of these is fixed by a patch-level release inside the constraints
already in `composer.json`.** No constraint needs widening.

**This was deliberately not done here**, per the instruction to keep broad
dependency upgrades in a separate change. A plain `composer update` moves about
60 packages and includes `brick/math` 0.18.0 → 1.0.0, a major bump — too much
to fold into a release-verification commit. `composer.lock` is unchanged; the
audit ran `--dry-run` and the lock was diffed afterwards to confirm it.

Recommended as its own change, before this goes live:

```bash
composer update --with-all-dependencies \
  laravel/framework symfony/http-foundation symfony/http-kernel \
  symfony/mime symfony/mailer symfony/serializer symfony/routing \
  symfony/error-handler guzzlehttp/guzzle league/commonmark \
  nesbot/carbon livewire/livewire laravel/fortify vlucas/phpdotenv
composer audit --locked --no-dev
php artisan test          # expect 1527 passing
```

Then `spomky-labs/*` and `web-auth/*` separately, or whenever passkeys are
considered.

---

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

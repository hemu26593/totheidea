# BMP Digital Platform — Production Runbook

Operational reference for deploying and running the BMP Digital Platform.
Architecture decisions live in [`architecture-decisions.md`](architecture-decisions.md);
binding engineering rules live in [`../CLAUDE.md`](../CLAUDE.md).

This runbook describes how to deploy. **Nothing here has been executed against a
production server**, and no production infrastructure is configured yet — there
is no backup job, no monitoring, and no host. Treat every section as a checklist
to carry out, not a description of something already running.

---

## 1. Server requirements

| | |
|---|---|
| PHP | **8.4.1 or later** — `composer.json` requires `^8.4.1` |
| PHP extensions | `ctype` `curl` `dom` `fileinfo` `filter` `hash` `mbstring` `openssl` `pcre` `pdo` `pdo_mysql` `session` `tokenizer` `xml` `zip` `intl` |
| Database | **MySQL 8.0+** (ADR-006). InnoDB, `utf8mb4` / `utf8mb4_0900_ai_ci` |
| Web server | nginx or Apache, document root **`public/`** |
| Node | 20+ **for the build only** — not needed at runtime |
| Composer | 2.x |
| Process supervisor | systemd or supervisor, for the queue worker |
| Cron | for the scheduler |

> **8.4.1, not 8.3.** Twenty Symfony 8.x packages in the lock require
> `php >=8.4.1`, so `composer install` fails outright on a PHP 8.3 host. The
> root `composer.json` now declares `^8.4.1` to match, which means a wrong host
> is refused at install time with the reason named, instead of appearing to
> work. Confirm before deploying:
>
> ```bash
> composer check-platform-reqs --lock --no-dev   # exits non-zero if anything is missing
> ```


Outbound HTTPS is required only if the AI provider or a mail provider is
enabled. The frontend build has no external network dependency (`vite.config.js`
has the skeleton's remote webfont fetch removed) — keep it that way.

## 2. Environment

Copy `.env.example` to `.env` and fill it in. It carries **names and empty
placeholders only** — never commit a real value into it.

```
APP_NAME="BMP Digital Platform"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://bmp.example.com          # https, and the real host

DB_CONNECTION=mysql
DB_HOST=...
DB_PORT=3306
DB_DATABASE=bmp
DB_USERNAME=...
DB_PASSWORD=...

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database
FILESYSTEM_DISK=local
REPORTS_DISK=local                       # MUST stay on a private disk

LOG_CHANNEL=stack
LOG_LEVEL=warning                        # `debug` in production is noise and leak risk

MAIL_MAILER=smtp                         # see section 9
MAIL_HOST=... MAIL_PORT=... MAIL_USERNAME=... MAIL_PASSWORD=...
MAIL_FROM_ADDRESS="programme@example.com"

TRUSTED_PROXIES=                         # see below — set this behind a proxy

BMP_SUPER_ADMIN_EMAIL=ops@example.com    # NOT the example default
BMP_SUPER_ADMIN_PASSWORD=                # leave empty: one is generated and printed once

AI_PROVIDER=null                         # 'anthropic' + a key to enable generation
ANTHROPIC_API_KEY=

AI_VISITOR_REPORT_PROVIDER=cloudflare    # resolved separately from AI_PROVIDER (ADR-025)
CLOUDFLARE_AI_ACCOUNT_ID=                # required for visitor reports
CLOUDFLARE_AI_API_TOKEN=                 # required — Workers AI Read AND Edit
CLOUDFLARE_AI_MODEL=@cf/google/gemma-4-26b-a4b-it   # on the Workers Free plan
AI_VISITOR_REPORT_QUEUE=ai               # name it; an empty value is NOT an absent one
VISITOR_REPORTS_DISK=                    # defaults to REPORTS_DISK — keep it PRIVATE
```

**Visitor reports need a queue worker and two Cloudflare values.** Without a
worker (section 6) a draft sits at *Drafting* forever; without the account id or
the token it settles as *Draft failed* naming the missing variable, and the
assessment, its answers and its scores are untouched. Neither state loses data,
and authorized staff can retry from the lead's detail screen once the cause is
fixed.

**Check what is configured without calling anything:**

```bash
php artisan visitor-reports:status
```

It prints the provider, model, queue and whether each credential is present —
true or false, never a value. It makes no API call, so it is safe on production
and safe to paste into a ticket.

### 2a. Cutting over from OpenAI (ADR-025)

Visitor report drafting moved from OpenAI to Cloudflare Workers AI. If this
deployment predates that change, its `.env` still says
`AI_VISITOR_REPORT_PROVIDER=openai`.

**That value is now refused.** The application still boots, still serves the
public form, still records assessments and still serves every existing
download — but a draft settles as *Draft failed* reading *"AI_VISITOR_REPORT_PROVIDER=openai
is no longer supported…"*. It is refused rather than redirected on purpose:
obeying it keeps calling a provider whose quota is gone, and silently switching
it would hand you reports from a model you did not choose.

Replace these lines:

```diff
-AI_VISITOR_REPORT_PROVIDER=openai
-OPENAI_API_KEY=sk-...
-OPENAI_MODEL=gpt-6.3-astra
-OPENAI_STORE_RESPONSES=false
+AI_VISITOR_REPORT_PROVIDER=cloudflare
+CLOUDFLARE_AI_ACCOUNT_ID=<account id>
+CLOUDFLARE_AI_API_TOKEN=<token with Workers AI Read + Edit>
+CLOUDFLARE_AI_MODEL=@cf/google/gemma-4-26b-a4b-it
```

Then:

```bash
php artisan config:cache          # or config:clear if you do not cache
php artisan queue:restart         # a RUNNING worker holds the OLD configuration
php artisan visitor-reports:status
```

**Which old settings can be retired safely:**

| Setting | Retire? |
|---|---|
| `OPENAI_MODEL`, `OPENAI_STORE_RESPONSES`, `OPENAI_STRICT_SCHEMA`, `OPENAI_MAX_OUTPUT_TOKENS`, `OPENAI_TIMEOUT`, `OPENAI_BASE_URL`, `OPENAI_ORGANIZATION`, `OPENAI_PROJECT`, `OPENAI_SCHEMA_NAME` | **Yes**, if `AI_PROVIDER` is not `openai`. Visitor reports read none of them. |
| `OPENAI_API_KEY` | **Yes**, if `AI_PROVIDER` is not `openai`. Revoke it at OpenAI too — an unused key is still a live key. |
| `AI_VISITOR_REPORT_QUEUE`, `AI_VISITOR_REPORT_TRIES`, `VISITOR_REPORTS_DISK` | **No.** Unchanged and still read. |
| `AI_PROVIDER`, `ANTHROPIC_API_KEY` | **No.** The customer-facing integration is separate and untouched. |

**No migration runs, and nothing regenerates.** Old reports keep their text,
their `openai` attribution and their files. The cutover changes what the *next*
draft calls, nothing else.

Then, on the server and only on the server:

```bash
php artisan key:generate      # writes APP_KEY into .env
```

**`APP_KEY` is not a formality.** Everything encrypted — sessions, cookies, any
encrypted column — is unreadable without it. Back it up with the database; a
restored database and a lost key together are not a recoverable system.

**`TRUSTED_PROXIES`** — leave it empty when the server is reachable directly.
Behind a load balancer or CDN, set it to the proxy's address, a comma-separated
list, or `*` when nothing can reach the app except through that proxy. Two
things depend on the caller's real address: the external form link's per-IP rate
limiting (an unread proxy makes every participant share one address, so one
abuser throttles everyone), and the IP recorded against a used access grant.

## 3. Deploy

```bash
# 1. Code
git clone <repo> /var/www/bmp && cd /var/www/bmp
git checkout <release tag>

# 2. PHP dependencies — no dev packages on a production host
composer install --no-dev --optimize-autoloader --no-interaction

# 3. Frontend assets. public/build is NOT in version control, so this must run
#    on the deploy host (or the built directory must be shipped to it).
npm ci
npm run build

# 4. Permissions: the web user must own the two writable trees, and nothing else
chown -R www-data:www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 775 {} \;

# 5. Public symlink for public/storage -> storage/app/public
php artisan storage:link

# 6. Schema
php artisan migrate --force        # --force: production refuses interactively

# 7. First install only — creates the initial Super Admin and prints its
#    password ONCE. Never run db:seed again on a populated database.
php artisan db:seed --force

# 8. Caches — AFTER .env is in place, never before (see the warning below)
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

> **Order matters at step 8.** `config:cache` stops Laravel reading `.env` at
> all. Cache before the environment file is complete and the application runs on
> config defaults, silently. If you change `.env` afterwards, re-run
> `config:cache` — nothing else picks the change up.

Zero-downtime deploys (Envoyer, Deployer, a symlinked `current/`) work normally.
Keep `storage/` and `.env` outside the release directory and symlink them in.

## 4. Web server

nginx, the relevant parts:

```nginx
server {
    listen 443 ssl http2;
    server_name bmp.example.com;
    root /var/www/bmp/public;          # public/ — NEVER the project root

    index index.php;
    charset utf-8;

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # 20 MB uploads are accepted by the application; the web server has to agree
    client_max_body_size 21m;

    location ~ /\.(?!well-known).* { deny all; }
}
```

Also set `upload_max_filesize` and `post_max_size` to at least `21M` in
`php.ini`, or the 20 MB document limit the application enforces is unreachable.

**Serving the project root instead of `public/` would expose `.env`.** It is the
single most damaging web-server misconfiguration available; check it explicitly.

## 4a. GoDaddy shared hosting

Shared hosting differs from a VPS in ways that decide the deployment, so treat
this section as authoritative over section 3 where they disagree.

### What is NOT available

| | |
|---|---|
| Composer on the server | often absent → run `composer install --no-dev` **locally** and upload `vendor/` |
| Node / npm on the server | absent → run `npm run build` **locally** and upload `public/build/` |
| A process supervisor | absent → the queue runs from cron (section 6) |
| `proc_open` | frequently disabled → why the scheduler uses `Schedule::call()` (section 7) |
| Root / a chosen PHP binary | use the cPanel PHP selector; set it to **8.4.1 or later** |

**Visitor report exports need nothing from this list.** The PDF and the
PowerPoint are written in pure PHP — the `.pptx` by a hand-rolled ZIP writer
that uses `gzdeflate` where zlib is present and stores entries where it is not
— so **`ext-zip` and `ext-gd` are not required** and neither export adds a
dependency to `composer.json`. The only thing a visitor report needs that the
rest of the application does not is outbound HTTPS to `api.openai.com`.

`public/build/` is **not** in version control, so a `git pull` alone never
produces a working front end. Build it and ship it.

### Directory layout

The application must sit **outside** the document root, with only `public/`
inside it. Two ways to get there:

**Preferred — repoint the document root.** In cPanel, set the domain's document
root to `bmp/public`. Nothing else changes and `public/index.php` works as
shipped.

```
/home/USER/
├── bmp/                     ← the application, NOT web-reachable
│   ├── app/  bootstrap/  config/  database/  resources/  routes/  storage/  vendor/
│   ├── artisan
│   ├── .env                 ← outside the document root: unreachable by URL
│   └── public/              ← cPanel document root points HERE
│       ├── index.php  .htaccess  favicon.ico  robots.txt
│       └── build/           ← uploaded, not built on the server
└── public_html/             ← left unused, or used by another site
```

**Fallback — if the document root cannot be changed.** Put the application in
`/home/USER/bmp` as above, move the *contents* of `public/` into `public_html/`,
and edit the two paths in `public_html/index.php`:

```php
require __DIR__.'/../bmp/vendor/autoload.php';
$app = require_once __DIR__.'/../bmp/bootstrap/app.php';
```

(also adjust the `maintenance.php` path on line 9). This edit must be re-applied
after every deploy that replaces `index.php`, which is why the first option is
preferred.

> **Never put the whole application inside `public_html`.** Doing so puts `.env`
> — database credentials, `APP_KEY`, mail password — one URL away. It is the
> single most damaging mistake available on this platform.

### Writable directories

```bash
chmod -R 775 storage bootstrap/cache
```

Nothing else needs to be writable. On cPanel the web user and the FTP/SSH user
are usually the same account, so ownership is normally already correct.

### `storage:link`

**Not required by this application.** Nothing is served from the public disk —
no `Storage::url()`, no `asset('storage/…')` anywhere in the codebase. Documents
and reports live on the private disk and are streamed by a controller that checks
ownership and a policy first. If a shared host blocks symlinks, nothing breaks.

### `.htaccess`

The one that ships in `public/` is the standard Laravel front-controller rewrite
and is all that is needed, provided `mod_rewrite` is enabled (it is, on GoDaddy
Linux plans). If the host requires a PHP version selector directive, cPanel adds
its own `AddHandler` line — leave it in place.

### PHP settings to check in the cPanel PHP selector

| Setting | Value | Why |
|---|---|---|
| PHP version | **8.4.1+** | `composer.json` requires `^8.4.1`, matching the twenty Symfony packages that require `>=8.4.1`. Verify with `composer check-platform-reqs --lock --no-dev`. |
| `upload_max_filesize` | ≥ 21M | the app accepts 20 MB documents |
| `post_max_size` | ≥ 21M | same |
| `memory_limit` | ≥ 256M | report generation |
| `max_execution_time` | ≥ 120 | report generation and the cron worker |

Required extensions: `ctype curl dom fileinfo filter hash iconv json libxml
mbstring openssl pcre pdo pdo_mysql session tokenizer xml`. All are standard on
cPanel.

## 5. HTTPS

Terminate TLS at the web server or the load balancer and redirect port 80.
`SESSION_SECURE_COOKIE` defaults to **true** whenever `APP_ENV=production`, so
the session cookie will not be sent over plain HTTP — which also means the
application is unusable over HTTP in production, by design. Behind a proxy, set
`TRUSTED_PROXIES` (section 2) or Laravel will not believe the request is secure
and will generate `http://` URLs.

## 6. Queue worker

Four jobs are queued: notification dispatch, day-plan carry-forward, AI form
generation, and **visitor report drafting**. The connection is `database`, so no
broker is needed. Nothing in the queue path uses `proc_open` — jobs run inside
the worker process.

**Visitor report drafting is the one job that does not use the default queue.**
It goes on whatever `AI_VISITOR_REPORT_QUEUE` names — `ai` in `.env.example` —
so every worker command below names both queues. A worker listening only on
`default` drains normally, exits reporting nothing wrong, and leaves every
report sitting at *Drafting* with an empty `failed_jobs` table. Queue order is
significant: `--queue=ai,default` drains `ai` first.

### On a VPS or anywhere with a process supervisor

```ini
# /etc/supervisor/conf.d/bmp-worker.conf
[program:bmp-worker]
command=php /var/www/bmp/artisan queue:work database --queue=ai,default --sleep=3 --tries=3 --max-time=3600
directory=/var/www/bmp
user=www-data
autostart=true
autorestart=true
numprocs=2
redirect_stderr=true
stdout_logfile=/var/log/bmp/worker.log
stopwaitsecs=3600
```

### On shared hosting (GoDaddy) — cron, because there is no supervisor

A long-running daemon is not available: there is no supervisor, and shared hosts
kill long processes. Drive the queue from cron instead, with a worker that
**exits when the queue is empty**:

```cron
*/5 * * * * cd /home/USER/bmp && /usr/local/bin/php artisan queue:work --queue=ai,default --stop-when-empty --tries=3 --max-time=240 >> storage/logs/queue.log 2>&1
```

- `--queue=ai,default` is **not optional**. Without it the worker takes only
  `default` and every visitor report stays at *Drafting*. Match this list to
  `AI_VISITOR_REPORT_QUEUE` and `AI_QUEUE`.
- `--stop-when-empty` makes the worker drain the queue and exit, so it never
  becomes a long-running process.
- `--max-time=240` caps it below the 5-minute cron interval, so two workers
  never overlap.
- Every job is idempotent, so a job picked up twice cannot double-write.
- **Latency is the cron interval.** A notification queued at 10:01 sends at
  10:05. A report submitted at 10:01 starts drafting at 10:05 and is ready to
  review a minute or two later. That is the trade shared hosting imposes;
  tighten the interval if the plan allows it.

Restart the worker on every deploy (`php artisan queue:restart`) or it keeps
running the old code.

### Timeouts must be ordered, or a report is billed twice

Three numbers have to stay in this order:

| Setting | Default | Why |
|---|---|---|
| `CLOUDFLARE_AI_TIMEOUT` | 120s | How long the provider gets to answer. |
| `DraftVisitorReportJob::timeout()` | 180s | Derived as the above + 60, from **whichever provider is configured** for visitor reports. The worker must not kill a request that is still in flight. |
| `DB_QUEUE_RETRY_AFTER` | **300s** | The queue must not hand a *running* job to a second worker. |

The framework's default `retry_after` is **90 seconds**, which is below the job
timeout. Left at 90, a provider call that takes two minutes is treated as
abandoned at 90 seconds and the same report is sent to the provider a second
time — a duplicate charge for a draft the first call was about to return. The
drafting row is still `pending` while the call is in flight, so the service's
idempotency guard does not catch this: it refuses a *settled* version, not a
concurrent one. **Set `DB_QUEUE_RETRY_AFTER=300`.**

If you raise `CLOUDFLARE_AI_TIMEOUT`, raise the other two with it.

Also keep `--max-time` above the job timeout where you can. At `--max-time=240`
a draft starting at second 200 is cut off at 240 and retried on the next cron
run; that is safe, just slower.

Failures are visible in three places: the `failed_jobs` table, the dispatch's own
`status`/`error`/`attempts` columns, and the Notifications screen.

### Telling the three report states apart, from the menu

When someone reports that a health check report "isn't working", the panel on
the lead says which of three different problems it is. **Operations → Visitors
& leads → open the lead → Health check report.**

| What the panel shows | What it means | What to do |
|---|---|---|
| **Drafting**, and it stays there for more than two cron intervals | The job is queued and no worker has taken it. Almost always the `--queue` list. | On the server: `php artisan queue:monitor database:ai` or `SELECT queue, count(*) FROM jobs GROUP BY queue`. If rows sit on `ai`, the cron is missing `--queue=ai,default`. `failed_jobs` will be empty — that is the signature of this fault, not evidence that nothing is wrong. |
| **Draft failed**, with a reason | The worker ran and the provider refused, was unreachable, or returned something that did not validate. The reason is printed on the panel. | Fix the cause (key, model name, billing, network), then press **Retry** on the lead. The answers and scores are untouched; the retry becomes the next version and the failed one stays on the record. |
| **Awaiting approval** | Nothing is wrong. The draft is written and is waiting for a person. | A user who did **not** request it opens the lead and presses **Approve** or **Reject**. Downloads appear only after approval. |

A fourth state is worth naming because it looks like a fault and is not: a lead
assessed before this feature existed shows **no report at all** and offers
*Generate report*. Nothing historical is drafted by deploying.

### Retrying an assessment whose OpenAI draft failed

This is the case the cutover exists for: a real lead whose draft failed because
the OpenAI quota was exhausted. Nothing about it needs the visitor again.

Finish section 2a first (`visitor-reports:status` showing `cloudflare` and both
credentials `true`, and the worker restarted). Then:

1. **Operations → Visitors & leads.** Find the lead. The list shows the company
   name and when the assessment was submitted.
2. **Open it**, and scroll to **Health check report**. It reads **Draft failed**
   with the old reason — an HTTP 429 and an exhausted quota.
3. Press **Retry**. The button is there whenever the newest version has failed
   or been rejected. It needs the `ai.analysis.generate` permission.
4. The panel changes to **Drafting**. One cron interval later (section 6) it
   should read **Awaiting approval**. If it stays at *Drafting* for more than two
   intervals, it is the `--queue` list — see the table above.
5. **Review the draft.** Read it against the answers on the same screen. The
   failed attempt is still listed beneath it, with its original reason and its
   `openai` attribution: the history is kept, not overwritten.
6. **Approve it as a different user.** The person who pressed *Retry* cannot
   approve their own request — not even a Super Admin. Sign in as a second
   authorized user, open the same lead, and press **Approve**. A remark is
   optional and is never sent to a provider.
7. **Download both files.** *Download PDF* and *Download PowerPoint* appear only
   after approval, and only for a user holding `reports.view`. Both are rendered
   from the same approved version, so they agree; the new ones say
   *Written by: cloudflare @cf/google/gemma-4-26b-a4b-it*.

Every answer, every department total and the overall score are the ones the
visitor gave. Only the narrative is new.

## 7. Scheduler

One cron entry drives everything:

```cron
* * * * * cd /home/USER/bmp && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

| Command | Cadence | Notes |
|---|---|---|
| `bmp:notifications:sweep` | hourly, minute 0 | Finds due notifications and queues them. Safe to run often — the dedupe key decides what has already been handled. |
| `bmp:day-plans:carry-forward` | daily at 00:15 | Moves unfinished tasks to the next day. Re-running cannot duplicate a task. |

**Both are registered with `Schedule::call()`, not `Schedule::command()`, and
that is a hosting requirement rather than a preference.** `Schedule::command()`
launches the command in a separate process via Symfony's Process, which refuses
to start when `proc_open` is disabled — and it does that on the foreground path,
not only under `runInBackground()`. Shared hosting routinely disables
`proc_open`. Registered the way they are, both tasks run inside the same PHP
process and need nothing beyond PHP itself.
`SharedHostingSchedulerTest` fails if that ever regresses.

### If your plan cannot run cron every minute

Laravel's scheduler only fires a task when `schedule:run` happens to execute
during that task's due minute. A coarse cron silently skips tasks:

| Cron interval | `bmp:notifications:sweep` (minute 0) | `bmp:day-plans:carry-forward` (00:15) |
|---|---|---|
| every minute | runs | runs |
| every 5 min (`*/5`) | runs | runs |
| every 15 min (`*/15`) | runs | runs |
| every 30 min (`*/30`) | runs | **never runs** |
| hourly at :00 | runs | **never runs** |

If the plan cannot hit 00:15, do not leave it broken — call the commands from
cron directly and skip the scheduler for them:

```cron
0  * * * * cd /home/USER/bmp && /usr/local/bin/php artisan bmp:notifications:sweep    >> storage/logs/schedule.log 2>&1
15 0 * * * cd /home/USER/bmp && /usr/local/bin/php artisan bmp:day-plans:carry-forward >> storage/logs/schedule.log 2>&1
```

Both commands are idempotent, so this loses only `withoutOverlapping()` — which
the commands do not depend on for correctness.

Use the absolute path to the PHP binary cPanel gives you (often
`/usr/local/bin/ea-php83`), not a bare `php`, which on cPanel often resolves to
an older version.

## 8. Storage

| Path | Contents | Reachable by URL? |
|---|---|---|
| `storage/app/private/documents/{customer}/` | uploaded documents | **No** |
| `storage/app/private/reports/…` | generated PDF/CSV artifacts | **No** |
| `storage/app/public/` | nothing today | Yes, via `public/storage` |

Both documents and reports are written to the **private** disk and served only
through a controller that re-checks ownership and consults a policy. Filenames on
disk are generated by Laravel, so a participant's filename never becomes part of
a path.

**Never set `REPORTS_DISK=public`.** A report aggregates a whole business's
position; the public disk is published by `storage:link` and needs no
authorization to read.

Back up `storage/app/private` — it holds the only copy of every uploaded
document. Report artifacts are regenerable from the database, but restoring them
is cheaper than regenerating.

## 9. Mail and notifications

Both paths are email, and both work once SMTP is configured. They are separate
mechanisms, and it is worth knowing which is which.

### Required environment variables

```
MAIL_MAILER=smtp
MAIL_HOST=smtpout.secureserver.net       # GoDaddy, or any provider
MAIL_PORT=465
MAIL_USERNAME=programme@yourdomain.com
MAIL_PASSWORD=...                        # the mailbox password
MAIL_ENCRYPTION=ssl                      # or tls on port 587
MAIL_FROM_ADDRESS="programme@yourdomain.com"
MAIL_FROM_NAME="BMP Digital Platform"

NOTIFICATIONS_CHANNEL=mail               # 'none' switches BMP notifications off
```

Nothing about a provider is compiled in. `MailChannelDispatcher` hands the
message to Laravel's Mail layer, so any transport Laravel supports works —
GoDaddy's own SMTP, or SES, Postmark, Mailgun, Brevo. An external provider is
worth preferring: shared-hosting SMTP carries low sending limits and a shared
reputation.

Ports and encryption vary by provider — GoDaddy commonly uses 465/SSL or
587/TLS. Confirm the values in cPanel rather than assuming them.

> **`config/mail.php` defaults to `MAIL_MAILER=log`.** Leave it unset and mail is
> written into `storage/logs/laravel.log` instead of being sent — including
> password-reset tokens. In production the notification dispatcher refuses to
> run on a non-delivering mailer (`log`, `array`, `null`) rather than record a
> send that did not happen, so notifications fail loudly instead of silently.
> Password reset has no such guard: it would quietly log. **Set `MAIL_MAILER`.**

### Password reset

Uses Laravel's own `Notifiable` / `ResetPassword` path. Independent of the BMP
channel: it keeps working with `NOTIFICATIONS_CHANNEL=none`, and a failing BMP
transport does not affect it. Without it a locked-out administrator has no
self-service recovery.

### BMP notifications — the nine SOW triggers

Delivered by `MailChannelDispatcher` through `DispatchNotificationJob`:

```
trigger → candidate → dedupe → notification_dispatches row (pending)
        → queued job → Mail → transport
        → sent (with the transport's Message-ID) or failed (with the reason)
```

- **Email only.** WhatsApp, SMS and push are out of scope; a dispatch for a
  channel with no driver is a recorded failure, never a quiet success.
- **Sent is the transport's word.** The row is marked sent only after Mail has
  handed the message over, and it stores that transport's own Message-ID.
- **Failures retry** per `config/notifications.php`
  (`NOTIFICATIONS_MAX_ATTEMPTS`, default 3, backoff 60/300/900s), stay `pending`
  while attempts remain, then settle at `failed` with the reason.
- **The address is the snapshot.** Mail goes to `address_used` as recorded when
  the dispatch was created, never a fresh lookup — so the row says where the
  message actually went.
- **The email carries no business data.** It says something needs attention and
  names the business it concerns. No figure, score, balance, attendance mark or
  assignment title is put in an email: an inbox is not somewhere the platform
  controls, and a message that carries no business data cannot carry the wrong
  business's. Staff recipients get a link to the platform; customer contacts do
  not, because participants have no account.

### Switching notifications off

`NOTIFICATIONS_CHANNEL=none` binds the dispatcher that refuses. Every dispatch is
then recorded as `failed` with the reason. That is deliberate: a no-op reporting
success would put sends that never happened into the one table that answers "did
we actually contact this business?".

### Verifying it on the server

```bash
php artisan tinker --execute="Mail::raw('BMP smtp check', fn(\$m) => \$m->to('you@yourdomain.com')->subject('BMP smtp check'));"
```

If that arrives, notifications will send. Then watch the Notifications screen, or:

```sql
SELECT status, COUNT(*) FROM notification_dispatches GROUP BY status;
```

## 10. Backups

**Nothing is configured. This is the operator's to set up before go-live.**

Minimum:

| What | Why | Suggested |
|---|---|---|
| MySQL database | everything except uploaded files | `mysqldump --single-transaction --routines` nightly, retained 30 days, plus binlogs if point-in-time recovery is wanted |
| `storage/app/private` | uploaded documents — **the only copy** | nightly file-level backup, retained 30 days |
| `.env` (and `APP_KEY`) | without the key, encrypted data is unreadable | stored in a secrets manager, **not** alongside the database dump |

Keep at least one copy off the application host. A backup on the server that
died is not a backup.

**Restore procedure**

```bash
php artisan down                                  # stop traffic
mysql bmp < backup.sql                            # 1. database
rsync -a backup/private/ storage/app/private/     # 2. documents
# 3. restore .env (APP_KEY must be the one that encrypted the data)
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan migrate --force                       # 4. any newer migrations
php artisan queue:restart
php artisan up
```

Then run the smoke test in section 12. **Rehearse a restore before go-live** — an
untested backup is a hypothesis.

## 11. Rollback

```bash
php artisan down
git checkout <previous tag>
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
php artisan up
```

**Migrations do not roll back cleanly and should not be assumed to.** If the bad
release added a migration, prefer rolling forward with a fix. If you must go
back, restore the database from the pre-deploy backup rather than running
`migrate:rollback` against production data.

Take a database backup **immediately before every deploy** that carries a
migration.

### Rolling back the Cloudflare cutover specifically

The cutover (ADR-025) added **no migration**, so there is nothing to undo in the
database and nothing to restore. Assessments, report versions, approvals and
approved artifacts are untouched by rolling either direction.

To go back to the previous release:

```bash
php artisan down
git checkout <tag before the cutover>
composer install --no-dev --optimize-autoloader
# Put the OpenAI lines back in .env:
#   AI_VISITOR_REPORT_PROVIDER=openai
#   OPENAI_API_KEY=<a key with quota>
#   OPENAI_MODEL=gpt-6.3-astra
php artisan config:cache
php artisan queue:restart
php artisan up
```

Two things to know before you do:

- **The old code cannot read the new settings.** It has no `cloudflare` driver,
  so `AI_VISITOR_REPORT_PROVIDER=cloudflare` resolves to an unknown provider and
  every draft fails. The `.env` lines must go back with the code.
- **Reports drafted by Cloudflare stay exactly as they are** — text, `cloudflare`
  attribution, approvals and both files. They were approved by a person and are
  still downloadable on the old release. Rolling back changes what the *next*
  draft calls, nothing already written.

If you only want to **stop** visitor drafting without rolling back the code, set
`AI_VISITOR_REPORT_PROVIDER=null`, `config:cache` and `queue:restart`. New
submissions then settle as *Draft failed* with a readable reason; the public
form, the leads screens and every existing download keep working.

## 12. Smoke test

After any deploy or restore, signed in as an Admin:

1. `/login` — sign in; `/dashboard` renders with figures.
2. `/customers` → open a customer → each workspace tab loads: Enrolments, Forms,
   Sessions, Assignments, Attendance, Day Plan, Time Grid, MMD, Fund Plan,
   Action Plan, HR & Systems, Documents, Notes, Reports, AI.
3. `/batches`, `/sessions`, `/assignments`, `/attendance`, `/reports`,
   `/notifications`, `/ai/generations` all load.
4. Upload a small document, then download it back.
5. Export a report, then download it.
6. Issue an access grant and open `/external/forms/{token}` **in a private
   window**: the form renders, submits, shows the confirmation, and the same link
   then returns 404.
7. The submission appears in the internal app against the right business.
8. Sign in as Staff: `/users` returns 403.
9. `storage/logs/laravel.log` has no new errors; the browser console is clean.

Then confirm the background side:

```bash
php artisan queue:work --queue=ai,default --once --stop-when-empty  # a worker claims a job
php artisan schedule:list                          # both commands, sane next-run times
php artisan about                                  # env=production, debug=false, caches on
```

## 13. Super Admin accounts

**Provision at least two Super Admins before go-live.**

A Super Admin cannot demote, deactivate or delete themselves, and the last
Super Admin cannot be demoted or deactivated by anyone (ADR-012). With exactly
one Super Admin account, losing access to it means losing the ability to
administer roles at all — the guard that protects you becomes the thing that
locks you out.

```bash
php artisan bmp:promote-super-admin <email>
```

Do not weaken or bypass the guard to work around a single-account situation;
create the second account instead.

## 14. Logs and monitoring

- Application: `storage/logs/laravel.log` (`stack` → `single`). Set
  `LOG_LEVEL=warning` in production; rotate with logrotate.
- Queue worker: wherever supervisor writes it (above).
- Administrative and security actions are in the `audit_logs` table, not the log
  file — including every access-grant issue, use and refusal.
- `/up` is a health-check endpoint suitable for a load balancer.

Nothing is wired to an alerting system. At minimum, alert on: the worker process
dying, `failed_jobs` growing, and 5xx rate.

# Deployment & Operations (Laravel Cloud)

Production runs on [Laravel Cloud](https://laravel.com/cloud/docs/intro).
This guide records the settings observed on **20 December 2026**. Section 4
describes the expected configuration because Cloud masks the live values.

## 1. At a glance

| Property | Value |
|---|---|
| Platform | Laravel Cloud (Starter plan) |
| Region | EU West (London) - `eu-west-2` |
| App URL | `https://<your-app>.laravel.cloud` |
| Application | One Flex instance, 1 vCPU, 512 MiB, sleeps after 3 minutes idle |
| Database | MySQL 8.4, Flex 1 vCPU, 512 MiB, 5 GiB storage, sleeps after 3 minutes idle |
| Backups | Daily, 14 days of retention |
| Object storage | Private Laravel Object Storage bucket, EU jurisdiction, default disk `s3` |
| Queue | Standard managed queue `default`, Flex 256 MiB, 0–3 workers |
| Email | No application email |
| Auth | Fortify with optional 2FA, public registration and password reset disabled |
| Deploy trigger | Push to `main` after a PR merges |
| Repository access | Read-only during deployments |
| Startup check | Custom HTTP endpoint `/up` |
| Budget | $15 monthly organization limit with compute shutdown (section 11) |

The app uses Laravel 13, PHP 8.5, Livewire, Volt, Flux UI, Blade, Tailwind,
Vite, MySQL and Fortify.

---

## 2. How it works (architecture)

### 2.1 The core production constraint

In production, the web container (which handles an HTTP upload) and the
queue worker (which parses the CSV in the background) run on separate
machines with separate, ephemeral local disks. A file written to the web
machine's local disk is simply not there on the worker.

The web app and worker share a private bucket for statement imports.

1. The web app stores the CSV at `statements/{importId}.csv` on the `s3` disk
   and dispatches `ParseBankStatementJob`.
2. The worker claims the import, streams the CSV to a local temporary file for
   `SplFileObject`, then removes the temporary copy in a `finally` block.
3. The worker saves parsed rows to MySQL and marks the import `parsed` for review.
4. Once the user commits the import, [StatementImportCommitter](../app/Support/StatementImportCommitter.php)
   schedules deletion of the bucket copy after the database transaction commits.
   Cleanup failures are logged. Cancelling an uncommitted import also
   removes its CSV.

The [statement disk configuration](../config/filesystems.php) defaults to
`local`. Production requires `STATEMENTS_DISK=s3` so the worker can read uploads.

### 2.2 Request flow

```text
Browser → HTTPS → Laravel Cloud edge → web app → MySQL
                                          ├──→ private bucket (CSV upload)
                                          └──→ managed queue → worker → MySQL
                                                                 ↑
                                                 reads CSV from bucket
```

[bootstrap/app.php](../bootstrap/app.php) trusts forwarded headers from
Cloud's load balancer so Laravel sees the client IP and HTTPS scheme.

### 2.3 Why these driver choices

Cookie sessions and database caching avoid the cost of a dedicated cache.
The managed queue provides the `cloud` connection. The expected logging
channel sends application logs to Laravel Cloud's log viewer.

---

## 3. Infrastructure components

### 3.1 Application

- The production environment tracks `yoni-haber/finance-tracker` on `main`.
  It uses PHP 8.5 and Node 24 in EU West (London).
- The app runs on one Flex instance. Autoscaling, scheduled wake-ups and the
  Laravel scheduler are off. An incoming request wakes the sleeping app.
- The Cloud domain, DDoS protection, CDN and edge caching are enabled.

### 3.2 Database

The app connects privately to database `main` in the same region. The public
endpoint and automatic storage upsizing are off. Monitor disk usage against
the 5 GiB allocation. Cloud supplies the database connection settings.

The database has its own three-minute idle timer. A database connection wakes
it independently of the web app. See section 11 for backups and costs.

### 3.3 Object storage bucket (CSV statements)

The private EU bucket is attached as the default `s3` disk. The web app needs
write and delete access, and the queue worker needs read access. The S3
adapter is provided by `league/flysystem-aws-s3-v3`. Keep the bucket private
and treat uploaded files as temporary working copies.

### 3.4 Queue (managed)

The `default` queue runs `php artisan queue:work cloud` on Flex workers.
It scales from zero to three workers at 256 MiB each. Laravel Cloud
[manages polling, visibility and shutdown](https://laravel.com/cloud/docs/queues)
automatically for this queue generation.

[ParseBankStatementJob](../app/Jobs/ParseBankStatementJob.php) uses three
attempts and a 60-second timeout from [BankStatementConfig](../app/Support/BankStatementConfig.php).
The [processor](../app/Support/BankStatement/BankStatementImportProcessor.php)
claims the import before parsing and checks ownership before saving results.

---

## 4. Environment variables

These are expected settings for the application. The dashboard review checked
variable names only. Cloud supplies the database connection, bucket configuration
and managed queue connection when the resources are attached. Keep application
keys, credentials and connection strings in Cloud.

| Purpose | Expected configuration |
|---|---|
| Runtime | `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` set to the HTTPS origin |
| Session | `SESSION_DRIVER=database`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` |
| Private ChatGPT connection | Keep `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` and `FINANCE_MCP_CLIENT_ID` in Cloud for enabled environments only |
| Cache | `CACHE_STORE=database`, `SCHEDULE_CACHE_DRIVER=database` |
| Database | `DB_CONNECTION=mysql` with the attached database |
| Storage | `FILESYSTEM_DISK=s3` and the injected `LARAVEL_CLOUD_DISK_CONFIG` |
| Statements | `STATEMENTS_DISK=s3` selects the shared disk independently of the default disk |
| Queue | `QUEUE_CONNECTION=cloud` selects the managed queue |
| Logging | `LOG_CHANNEL=laravel-cloud-socket`, `LOG_LEVEL=warning` |

When recreating the environment, preserve the existing `APP_KEY` securely.
Check the custom settings for statement storage, secure cookies and log level.
Without a queue connection, [config/queue.php](../config/queue.php) falls back
to `database`, which the managed `cloud` worker does not consume.

---

## 5. Build & deploy pipeline

Push to deploy is enabled on `main`. The separate deploy hook URL is disabled.
**Read-only repository access** is enabled under **Settings → General → Git**.
Cloud can clone the repository for each deployment. The build cannot push
changes back to GitHub with those credentials.

### Build commands

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci --audit false
npm run build
php artisan optimize
```

Cloud builds the assets and [caches Laravel configuration during the build](https://laravel.com/cloud/docs/environments).
GitHub Actions audits the lockfiles separately.

### Deploy command

```bash
php artisan migrate --force
```

Cloud applies migrations before the new release goes live.

For an existing private ChatGPT connection, keep its OAuth credentials and
[refresh tools after deploying the review update](chatgpt-mcp.md#upgrade-an-existing-private-connection).
The monthly and weekly tasks run in ChatGPT. No Cloud scheduled job is needed.

### Startup health check

Under **Settings → Deployments → Health checks → Configure**, the **Startup
check** uses **Custom endpoint** with the path `/up`. Cloud requests the
[Laravel health route](../bootstrap/app.php) to check that the application
boots before routing traffic to the new release. This check does not test
database connectivity, queue processing or statement imports.
See [Laravel Cloud health checks](https://laravel.com/cloud/docs/health-checks).

---

## 6. Authentication & user management

This is a closed app for the owner plus a few trusted users. There are no public
sign-ups and no email.

- Registration is disabled - `/register` returns 404 (route removed from
  `routes/auth.php`, view deleted).
- Password reset is disabled - `/forgot-password` and `/reset-password/{token}`
  return 404. The app sends no email, so the self-service flow could never deliver
  a link. The login page's "Forgot your password?" link auto-hides (guarded by
  `@if (Route::has('password.request'))`).
- 2FA is available via Fortify (authenticator app + recovery codes) - enable it
  on each account under Settings.
- Accounts created via the command are pre-verified (email verification is
  skipped), so users can log in immediately.

### 6.1 Create a user

The `app:create-user` Artisan command accepts `--name`, `--email` and
`--password`. It prompts for missing values in an interactive terminal.

### 6.2 Reset a user's password

The `app:reset-password` Artisan command accepts `--email` and `--password`.
It replaces the stored hash. The original password cannot be recovered.

The Cloud Commands tab is non-interactive. Prefer a secure interactive session
for password entry where available. Avoid storing passwords in command history,
logs, screenshots or support tickets.

---

## 7. Production-readiness code changes (history)

- [PR #147](https://github.com/yoni-haber/finance-tracker/pull/147) added
  configurable statement storage, trusted proxies and the user creation
  command. It also disabled registration.
- [PR #148](https://github.com/yoni-haber/finance-tracker/pull/148) added
  the Flysystem S3 adapter.
- [PR #149](https://github.com/yoni-haber/finance-tracker/pull/149) replaced
  public password reset with an administrative command.
- [PR #212](https://github.com/yoni-haber/finance-tracker/pull/212) hardened
  statement processing and schedules CSV cleanup after the transaction commits.

---

## 8. Day-to-day operations

| Task | Where to look |
|---|---|
| Deploy a change | Merge a PR into `main`, then check **Deployments** for the release status |
| Manage users | See section 6 for the Artisan commands |
| Review resource use | **Monitoring → Metrics** for app, queue, database and bucket |
| Check queue activity | **Monitoring → Queues** |
| Recover a stuck import | [Recovering a stuck import](bank-statement-upload.md#recovering-a-stuck-import) |
| Check backup history | Database card → **⋯ → View details → Backups** |
| Check spend | Organization → **Usage**, then compare database and app compute hours |

---

## 9. Connecting to the database from a GUI

The production database has its public endpoint disabled. The application
connects over Cloud's private network. A local GUI cannot use this private
address directly.

If external access is necessary, follow Laravel Cloud's
[MySQL public endpoint instructions](https://laravel.com/cloud/docs/resources/databases/laravel-mysql#mysql-public-endpoints).
Use a client that verifies the TLS certificate and hostname. Disable the
public endpoint promptly after use and confirm that it is off. Never paste
connection strings or credentials into this guide or a ticket.

---

## 10. Monitoring & logs

Use **Monitoring → Metrics** to check app activity, queue workers, MySQL
storage and bucket errors. For import failures, check queue status before
reviewing application errors in **Monitoring → Logs**. Keep raw logs private.

A successful import moves through `uploaded → parsing → parsed`, then
`committed` after the user confirms it. A `parsed` import is waiting for user
review. See section 13 if an import stops earlier.

---

## 11. Backups, spending limit & safety

### Backup retention

Laravel Cloud takes automatic daily MySQL backups and retains them for
**14 days**. On the production **Database** card, select **⋯ → View details**.
Under **Backups**, check the oldest and newest available snapshots before
planning a restore. Open **Settings → Backups** to verify retention.
Increasing retention preserves future backups but cannot recover expired ones.

### Recovery

MySQL holds the durable application data. The app deletes the shared CSV after
a successful import. Even an original bank statement cannot recreate manual
transactions, budgets or categorisation decisions.

1. Identify the last known good backup from before the incident.
2. Use **⋯ → Restore** on that backup. Laravel Cloud restores it into a
   **new cluster**, leaving the original cluster intact.
3. Validate the restored data and schema against the intended application
   release. Account for writes since the backup before deciding whether to
   recover selected records or switch the production attachment.
4. After recovery, verify login, transaction totals and imports. A restored
   uncommitted import may need a fresh CSV if the bucket copy has been deleted.

See [Laravel MySQL backups and restores](https://laravel.com/cloud/docs/resources/databases/laravel-mysql#backup-retention-period).

### Spending limit

The organization has a **$15 monthly limit** with **Stop compute at the limit**
selected. Reaching the limit can interrupt production. Storage continues to
accrue charges and in-flight work can finish, so the final bill can exceed $15.
See [Laravel Cloud spending limits](https://laravel.com/cloud/docs/spending-limits).

Compare billed MySQL hours with app hours in **Usage**. The two resources sleep
independently. Backups can briefly wake MySQL, and frequent connections can
keep it awake while the web app sleeps.

---

## 12. Security posture

- Keep the database endpoint disabled and the statement bucket private.
- Use HTTPS, disable debug output and require secure session cookies.
  Section 4 lists the expected values.
- Public registration and password resets are disabled. Enable Fortify 2FA
  for each user.
- Keep keys and credentials out of Git and preserve the application key when
  recovering the environment.

---

## 13. Troubleshooting

| Symptom | Cause & fix |
|---|---|
| `In Interactivity.php line 32: Required.` running a command | The Commands tab cannot prompt for missing options. See section 6 for handling user credentials. |
| GUI reports "No route to host" | The private address is unreachable from a local client. See section 9. |
| Import stuck on `uploaded` or `parsing` | Check queue activity, retries and the managed connection. Follow the recovery guide in section 8. |
| Import goes to `failed` | Check the error privately. For file access errors, verify the bucket attachment and `STATEMENTS_DISK=s3`. |
| Login/session errors after deploy | Check the HTTPS origin, session settings and continuity of the original app key. Do not regenerate the key as a troubleshooting step. |

---

## 14. Quality gates (CI)

The active GitHub ruleset requires a pull request and three passing checks
against an up-to-date `main` before a squash merge.

| Required check | Coverage |
|---|---|
| `verify` | Build, Pint, PHPStan level 8, Rector dry run, migrations, PHPUnit, changed-line coverage on PRs and browser tests |
| `infection` | Mutation testing for changed application PHP. The job skips mutation work when no relevant PHP files change. |
| `dependency-audit` | Composer and npm lockfile audits, also scheduled weekly |

The merge triggers Laravel Cloud and the push workflows independently. Cloud
does not wait for the post-merge CI run. The required PR checks are the
pre-deployment gate.

# Setup & Developer Reference

## Prerequisites

- [Docker Desktop](https://www.docker.com/products/docker-desktop/) installed and running
- Git and Make

No host PHP, Composer, or Node installation is required. Everything runs inside Docker via [Laravel Sail](https://laravel.com/docs/sail).

## First-Time Setup

```bash
git clone <repo-url>
cd finance-tracker
make setup
```

On first run, `make setup` creates `.env` with your user and group IDs and
installs the locked PHP packages in a temporary Composer container. This
provides the Sail Dockerfile before the app image exists. Setup then builds
the image, checks PHP requirements and runs Composer scripts inside Sail,
installs the locked Node packages with `npm ci` and builds the assets.

Setup starts MySQL before applying pending migrations, creates the storage
link if needed, and starts the app, queue and Mailpit. It only generates an
application key when `APP_KEY` is empty. Rerunning setup preserves the
existing key and database volume.

If you are moving from the previous custom image, run `make down` and then
`make setup` with your existing `.env`. Keep the same `COMPOSE_PROJECT_NAME`
to reuse the MySQL volume. Do not run `make reset` for an upgrade.

Allow extra time for the first build. Sail includes browser libraries and
database clients, and Docker caches the image for subsequent starts.

Public registration is disabled, so create your account from the CLI:

```bash
make artisan cmd="app:create-user"
```

This prompts for a name, email, and password and creates a **pre-verified**
account (email verification is skipped). You can also pass them non-interactively:
`make artisan cmd="app:create-user --name='You' --email=you@example.com --password=secret123"`.

Public password reset is also disabled (the app sends no email). Reset a
password from the CLI instead:

```bash
make artisan cmd="app:reset-password --email=you@example.com"
```

It prompts for the new password (or pass `--password=...`).

Visit `http://localhost:8080` (or the port set in `APP_PORT`) and log in.

## Daily Workflow

```bash
make up        # start containers
make down      # stop containers
make restart   # restart without rebuilding (e.g. after .env change)
make shell     # open a bash shell inside the app container
```

## Makefile Commands

Run `make help` for the full list with descriptions.

| Command | Description |
|---|---|
| **Setup & Infrastructure** | |
| `make setup` | Install dependencies, migrate and start the services |
| `make rebuild` | Refresh the base image and rebuild Sail using Docker’s layer cache |
| `make rebuild-clean` | Rebuild Sail without cached layers |
| `make reset` | ⚠️ Destroy everything (DB data included), re-run full setup |
| **Containers** | |
| `make up` | Start all containers |
| `make down` | Stop all containers |
| `make restart` | Quick restart without rebuilding |
| `make shell` | Bash shell inside the app container |
| **Code Quality** | Pass `f=<path>` to target a specific file or directory |
| `make test` | Run PHPUnit tests |
| `make browser` | Install the matching Chromium browser and run Pest browser tests |
| `make lint` | Check style (Pint dry-run) + static analysis (PHPStan) |
| `make pint` | Auto-fix code style with Laravel Pint |
| `make phpstan` | Run PHPStan static analysis |
| `make rector` | Apply automated refactoring with Rector |
| `make infection` | Mutation testing (runs full suite first for coverage) |
| **Database** | |
| `make migrate` | Run pending migrations |
| `make fresh` | ⚠️ Drop all tables, re-run migrations + seeders |
| **Laravel** | |
| `make artisan cmd="..."` | Run any Artisan command |
| `make composer cmd="..."` | Run any Composer command |
| `make logs` | Tail live application logs via Pail |
| **Frontend** | |
| `make npm-dev` | Start Vite dev server with hot-reload |
| `make npm-build` | Build frontend assets for production |

## Database

```bash
make migrate                                    # run pending migrations
make fresh                                      # drop all tables, re-migrate + seed
make artisan cmd="db:seed"                      # add or refresh the local demo data
make artisan cmd="migrate:rollback"             # roll back last batch
make artisan cmd="migrate:rollback --step=2"    # roll back N batches
make artisan cmd="migrate:status"               # show migration status
```

Tests use a separate `finance_tracker_testing` database on the same MySQL container, created automatically by `docker/mysql/create-testing-db.sql`.

The seeders create a local demo account (`alex@example.com`, password `password`) with six months of transactions, monthly budgets, and net worth snapshots through the current month. The sample includes recurring transactions, skipped occurrences, savings and investment activity, a committed bank import, and a parsed import ready for review. Upcoming Payments has three independent plans: £650 yearly car insurance due in six weeks, a £180 quarterly water bill due on the 15th of next month, and a £240 one-off car service due on the 25th of next month. They are not transactions and do not affect reports or budgets. Run `db:seed` only on a development database; reseeding does not duplicate existing plans or reset their completion counts.

## Queue

The `queue` service starts automatically and runs `php artisan queue:listen`
against MySQL. It shares the app image and project directory so it can read
uploaded statements and pick up PHP changes between jobs. Use
`docker compose logs -f queue` to follow jobs or `docker compose restart queue`
to restart just the listener.

```bash
# Inspect failed jobs
make artisan cmd="queue:failed"

# Retry a specific failed job
make artisan cmd="queue:retry <id>"

# Retry all failed jobs
make artisan cmd="queue:retry all"

# Clear all failed jobs
make artisan cmd="queue:flush"

# Monitor queue sizes
make artisan cmd="queue:monitor database:10"
```

## Cache & Config

```bash
make artisan cmd="optimize:clear"     # clear all caches
make artisan cmd="optimize"           # re-cache config and routes
```

## Tinker

```bash
make artisan cmd="tinker"

# One-liners
App\Models\Transaction::where('user_id', 1)->count();
App\Models\BankStatementImport::with('importedTransactions')->find($id);
```

## Code Quality

All code quality commands accept `f=<path>` to target a specific file or directory.

```bash
make pint                              # auto-fix code style
make pint f=app/Models/User.php        # fix one file
make lint                              # Pint dry-run + PHPStan
make phpstan                           # static analysis only
make rector                            # automated refactoring
make infection                         # mutation testing
make infection f=UserService.php       # mutate one source file
```

## Testing

### Structure

Tests live in `tests/` and are split into two PHPUnit suites:

- **`tests/Feature/`:** End-to-end tests that boot the full application, hit Livewire components, and verify behaviour through the HTTP layer. Examples: `TransactionManagerTest`, `DashboardTest`, `StatementImportReviewTest`, auth flows.
- **`tests/Unit/`:** Isolated tests for models, support classes, and domain logic. Examples: `MoneyTest`, `TransactionReportTest`, `DuplicateDetectorTest`, model relationship and scope tests.

### Running Tests

```bash
make test                                     # run full suite
make test f=tests/Feature/DashboardTest.php   # run a single file
```

Tests run against the `finance_tracker_testing` MySQL database. `RefreshDatabase` wraps each test in a transaction that rolls back after completion so there is no manual clean-up needed.

### Conventions

- Feature tests extend `Tests\TestCase` and use `RefreshDatabase`.
- Create test data with model factories (`Category::factory()`, `Transaction::factory()`, etc.).
- Livewire components are tested via `Livewire::test(ComponentClass::class)`.
- All user-scoped data must be tested for isolation - `MultiUserIsolationTest` verifies that users cannot access each other's data.

### Mutation Testing

[Infection](https://infection.github.io/) is configured to verify that tests detect logic changes:

```bash
make infection                         # full suite
make infection f=Money.php             # target one source file
```

## Logs

```bash
make logs                                                 # tail all logs
./vendor/bin/sail artisan pail --level=error              # filter by level
./vendor/bin/sail artisan pail --filter="bank statement"  # filter by keyword
```

## Environment Variables

Sail-specific variables in `.env`:

| Variable | Default | Purpose |
|---|---|---|
| `APP_PORT` | `8080` | Host port mapped to the app container |
| `APP_SERVICE` | `app` | Main service name in `compose.yaml` |
| `COMPOSE_PROJECT_NAME` | `finance-tracker` | Docker container name prefix |
| `VITE_PORT` | `5173` | Vite dev server port |
| `WWWUSER` / `WWWGROUP` | Host user and group IDs on first setup | Maps the Sail user to the owner of the project files |
| `SAIL_XDEBUG_MODE` | `off` | Set to `develop,debug` for step-debugging |
| `SAIL_XDEBUG_CONFIG` | `client_host=host.docker.internal` | Xdebug IDE connection target |
| `FORWARD_MAILPIT_DASHBOARD_PORT` | `8025` | Mailpit web UI port |

## Docker Configuration

The app and queue share Laravel Sail’s PHP 8.5 runtime from the locked
`laravel/sail` package. Compose selects Node.js 26 and mounts
`docker/8.5/php.ini` to set a 512 MB memory limit and scope PCOV coverage
to `app/`. Sail supplies the web server, PHP extensions and upload limits.

All four services use the default Compose network and restart unless
manually stopped. The queue has no published ports. MySQL keeps its data
in `sail-mysql` under the Compose project name.

### Hot-Reloading

**PHP / Blade / Livewire:** Changes are visible immediately on browser refresh - the project folder is bind-mounted into the container.

**CSS / JavaScript:** Run `make npm-dev` in a second terminal to start the Vite dev server for live injection. Without it, the one-off build from `make setup` is used.

## Mailpit

Mailpit catches all outgoing emails during development. View them at `http://localhost:8025`.

## Troubleshooting

**Port 8080 already in use:** Change `APP_PORT` in `.env`, then `make down && make up`.

**Container exits immediately:** Ensure `.env` exists and `APP_KEY` is set. Run `make artisan cmd="key:generate"` if needed.

**MySQL stays unhealthy:** Another process may be using port 3306 — change `FORWARD_DB_PORT` in `.env`. Check `docker compose logs mysql` before changing the database volume.

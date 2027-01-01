# Architecture

## Directory Structure

| Directory | Purpose |
|---|---|
| `app/Livewire/` | Screen-level Livewire components — `Dashboard`, `TransactionManager`, `CategoryManager`, `BudgetManager`, `NetWorthTracker`, `ReportsHub`, and statement import components |
| `app/Models/` | Eloquent models with relationships, scopes, and domain logic |
| `app/Support/` | Domain helpers — `TransactionReport` (month projection), `Money` (decimal arithmetic), bank statement processing classes |
| `routes/web.php` | All routes map directly to Livewire classes or Volt pages — no controllers |
| `resources/views/` | Blade + Livewire templates; Volt single-file components for settings pages |
| `database/migrations/` | Schema definitions using the Laravel schema builder |
| `database/factories/` | Model factories for test data |
| `docker/` | PHP overrides for Sail, MySQL test database setup and the browser test runner |
| `tests/` | PHPUnit Feature and Unit tests |

## Data Model

All user-owned data is scoped via `user_id`. The schema is strictly hierarchical.

```
User
 ├── Category (type: income|expense, self-referencing parent/child)
 │    ├── Transaction
 │    └── Budget
 ├── Transaction (one-off or recurring)
 │    └── TransactionException (skipped dates for recurring transactions)
 ├── Budget (monthly spending limit or investment goal per expense category)
 ├── NetWorthEntry
 │    └── NetWorthLineItem (individual asset/liability)
 ├── BankProfile (CSV column mapping for a bank/provider)
 │    └── BankStatementImport
 │         └── ImportedTransaction (staged rows before commit)
 └── BankStatementImport (also directly on User)
```

### Key Relationships

| Model | Relationship | Target | Notes                                                                                                                        |
|---|---|---|------------------------------------------------------------------------------------------------------------------------------|
| **Category** | `parent()` / `children()` | `Category` | One level of nesting. Parent has `parent_id = null`; subcategory points to a parent of the same user and type.               |
| **Transaction** | `category()` | `Category` | Category type must match transaction type (`income` or `expense`).                                                           |
| **Transaction** | `occurrenceExceptions()` | `TransactionException` | Dates to skip when projecting recurring occurrences.                                                                         |
| **Budget** | `category()` | `Category` | Must be an expense parent category.                                                                                          |
| **Budget** | `transactions()` | `Transaction` | Non-standard `HasMany` joining on `category_id` + `user_id` + `month` + `year` - a computed relationship for budget actuals. |
| **NetWorthEntry** | `lineItems()` | `NetWorthLineItem` | Itemised assets and liabilities that roll up into totals.                                                                    |
| **BankStatementImport** | `importedTransactions()` | `ImportedTransaction` | Staged CSV rows; committed rows become real `Transaction` records.                                                           |

### Monetary Values

All amounts are stored as `decimal:2` strings. `Money::normalize()` parses them with
`brick/math`, rounds half-up at the penny boundary, and returns an integer number
of pennies. Arithmetic is performed only on those integers; `Money::fromPennies()`
converts the result back to a database-safe decimal string and `Money::format()`
handles display formatting. Never use raw float arithmetic for financial totals.

Net-worth snapshots follow the same boundary: Livewire keeps amount inputs as
decimal strings, totals them in pennies, then persists decimal strings. History is
paginated in groups of 25 with line items eager-loaded for the visible page.
New snapshots always insert a row. A date conflict offers a way to open the
existing snapshot explicitly. Saving includes completed inline rows and rejects
incomplete rows and empty snapshots.

The optional `net_worth_entries.ledger_confirmed` flag records the owner's
confirmation that transactions are complete through that snapshot's date.
Existing snapshots default to false. Changing the date clears the flag and
copying line items never transfers it. This flag has no effect on balances.
The [read-only MCP reviews](chatgpt-mcp.md#month-end-routine) use only the
owner's dated confirmations through the report cutoff. They never infer
reconciliation from a snapshot value or from a projected recurrence.

Composite indexes support the period-based budget lookup and the line-item type
lookup used by the paginated net-worth screen.

## Request Flow

1. Authenticated routes in `routes/web.php` map directly to Livewire classes (e.g. `/transactions` → `TransactionManager`). No controllers.
2. Livewire handles the request/response cycle server-side and re-renders Blade fragments as state changes.
3. `save()`, `edit()`, and `delete()` methods validate input, enforce user scoping via `Auth::id()`, and persist with Eloquent.

## Livewire Component Conventions

Every screen-level component follows this pattern:

- `#[Layout('components.layouts.app')]` and `#[Title('...')]` attributes on the class.
- Public properties hold form state; `mount()` sets defaults.
- Validation rules in `protected function rules(): array`, called via `$this->validate($this->rules())` inside `save()`.
- CRUD lives directly in component methods - no service classes.
- Modal state driven by Livewire events: `openModal()` resets the form, `save()` dispatches `close-*-modal`.

### Action feedback and dialog layout

`resources/js/ui-feedback.js` brings completed-action errors and success messages
into view and focuses them for keyboard and screen-reader users. Page banners
use `data-action-feedback` with `role="status"`; errors use `data-action-error`
with `role="alert"`. Flux input errors are also recognised. An open dialog keeps
focus inside it and scrolls to its first error. After closing or redirecting,
the page message is revealed instead. Field updates and background polling do
not interrupt the user's focus or scroll position.
Opening a different edit form clears validation left over from the previous form.

Transaction confirmations survive the dialog closing. Changing the search,
filters, month or page clears the confirmation and its saved-entry link.
**View saved entry** dismisses the banner and focuses the matching row by ID
and date. If showing that entry changes the view, **Back to previous results**
restores the filters, period, search and pagination and focuses the result count.
On Upcoming Payments, opening a form clears the confirmation. The last dated
**Mark done** action stays reversible until a new change is saved or the page
is left. Undo checks the last completed date under a row lock in case another
tab has already changed the schedule.

Flux dialogs grow with dynamic fields, validation and added rows until they
reach the viewport limit. Longer forms scroll inside the dialog with a sticky
action row. Stable scrollbar gutters prevent horizontal shifts in both themes.

For changing totals, `data-figure` identifies the same value across Livewire
renders. Use `data-figure-value` for the signed amount when a label supplies the
sign, as with a shortfall. With reduced motion enabled, updated totals appear
immediately and controls retain their colour feedback.

Run `make browser` after installing Node dependencies, building assets and
starting MySQL. The runner installs Chromium, then exercises
sign-in and navigation, transaction validation and saving, historical
recurring-occurrence search and filters, statement review selection and import
scope, and report chart rendering. Statement review, transaction search and
reports are exercised at desktop and mobile widths. CI runs this Pest suite
separately from the PHPUnit unit and feature suites.

Playwright uses the 1.65 patch line because the 1.66 server exits when Pest
Browser 5.3 closes its standard input. Run the browser suite before widening
the version range in `package.json`.

### Volt Pages (Settings)

Settings pages use [Volt](https://livewire.laravel.com/docs/volt) single-file components in `resources/views/livewire/settings/`. Key differences from class-based components: no `#[Layout]`/`#[Title]` attributes (layout applied by `Volt::route()`), inline `$this->validate([...])`, and events via `$this->dispatch()`.

## Global Selected Period

Dashboard, Transactions, Budgets and Reports share the selected month and year.
Reports uses that month as the end of its chart range.

- **Storage:** persisted on the `users` table via `selected_month` /
  `selected_year` (nullable). `User::selectedPeriod()` returns a
  `App\Support\SelectedPeriod` value object, falling back to the current month
  when unset; `User::setSelectedPeriod($month, $year)` persists a change. Both
  read and write **clamp** to the supported bounds (month 1–12, year
  `SelectedPeriod::MIN_YEAR`–`MAX_YEAR`) via `SelectedPeriod::clamp()`.
- **Boundaries:** previous/next navigation stops at January 2000 and December
  2100. The corresponding control is disabled at each limit, and the component
  neither persists nor broadcasts an out-of-range period.
- **Picker** — The shared `x-page-header` keeps the title on the left and the
  primary action on the right. On Dashboard, Transactions, Budgets and Reports,
  `App\Livewire\PeriodSelector` starts a second row directly below the title.
  On change it persists the global period to the user and dispatches a
  `period-changed` event carrying `{ month, year }`.
- **Consumers:** screen components `use` the
  `App\Livewire\Concerns\InteractsWithSelectedPeriod` trait, which exposes public
  `periodMonth` / `periodYear`, initialises them from the user on mount
  (`mountInteractsWithSelectedPeriod()`), and listens for `period-changed` to
  refresh in-place when the period changes without a navigation. Because
  `period-changed` payloads are client-controlled, the listener clamps them.
- **Form defaults:** the selected period also seeds create forms — a new
  transaction's date defaults to today (current month) or the 1st of the selected
  month. History and all-dates views default to today. A budget defaults to the selected period.

Note: `SelectedPeriod` is month + year only. A component's own `mount()` runs
**before** trait mount hooks, so resolve the period via `selectedPeriod()`, which
is safe to call pre-mount (it falls back to the persisted user period when
`periodMonth`/`periodYear` aren't set yet) rather than reading the not-yet-set
properties directly.

## User Scoping

Every query touching user data **must** be scoped to the authenticated user:

```php
Transaction::forUser(Auth::id())->findOrFail($id);   // correct
Transaction::find($id);                              // never — unscoped
```

Always set `$data['user_id'] = Auth::id()` before creating records.

## Recurring Transactions

`Transaction::projectOccurrencesForRange()` expands recurring rules (weekly /
monthly / quarterly / yearly) into in-memory clones via `replicateForDate()`;
`projectOccurrencesForMonth()` is its single-month convenience wrapper. Clones
carry a `projected` attribute. Skipped dates are stored as
`TransactionException` rows.

Monthly and yearly rules retain the original date as their anchor. An occurrence
is clamped to the final day of a shorter month or non-leap February, then returns
to the original day when the calendar allows it (for example, January 31 becomes
February 28/29 and then March 31; February 29 becomes February 28 in non-leap
years and February 29 in leap years). Projection jumps directly to the first
possible occurrence in the requested range instead of iterating through the
entire history.

For monthly screens and multi-month reports, access projected data through
`TransactionReport`. Use
`projectedForMonth()` for a screen month and `projectedForRange()` when consuming
several months. The range API loads candidate transactions and relationships
once, then expands and groups them in memory; reports must not issue one
transaction query per month.

### Transaction Views and Search

The selected-month view includes scheduled recurring occurrences for that month.
One-off entries dated after today show **Upcoming** and switch to **Recorded**
on their date. Generated entries show **Scheduled occurrence** before their
date and **Recurring occurrence** from that date onward.
With an empty search, **All recorded dates** instead lists saved entries across
all dates, showing each recurring series once without expanding its schedule.

A non-empty search matches descriptions, category names (including parents) or
an exact amount. A minus sign restricts amount matches to expenses and a plus
sign restricts them to income. Search defaults to the displayed month, including
scheduled entries through month-end. **History to today** (within=history)
expands earlier occurrences through today. This is the default search in
**All recorded dates**. Moving the month picker resumes monthly search while
preserving the query, category, direction and import filters. **View saved
entry** clears filters and opens the saved month.
`TransactionSearch` uses `occurrenceDatesForRange()` to respect skipped
dates, end dates and anchored calendar rules. It sorts by date and ID, then
replicates only the 20 visible results, newest first.

Dated edits default to **This occurrence only**. The original schedule skips
that date and an independent entry replaces it. Later edits to the series or
deletion of the series leave the replacement intact. **This and future dates**
ends the earlier series, starts a new one and moves later exceptions in one
database transaction. A split on a shortened month retains the original day
unless the user changes the date or frequency. **Entire series** edits the
original schedule. **Delete occurrence** skips only the displayed date. In **All recorded dates**,
**Delete series** removes the whole series. Clearing search returns to the
previously chosen view scope. Switching the search to the selected month
also restores the monthly ledger, keeping the query and filters. A new entry
defaults to today in history or the current month and the first of the month
in other monthly views. Filtered totals show savings transfers separately
so that the ledger reconciles without counting transfers as spending.

The shared `x-create-action` in the page header registers the **N** shortcut.
The shortcut opens a new transaction on Dashboard and Transactions, and starts
a budget, category, snapshot, payment plan or bank profile on its own page.
It ignores typing, modifier keys, menus and open dialogs. A new transaction
inherits compatible category and direction filters. The form offers up to
three categories from the user's saved transactions of the same direction.
Matching descriptions (ignoring case and surrounding spaces) take priority
over frequency. Choosing a suggestion is optional.

## Charts and Accessible Data

Chart.js is installed as an exact npm dependency and bundled through Vite; no
runtime CDN is required. `resources/js/charts.js` owns chart creation and cleanup
across Livewire navigation. Every chart has a text label and an equivalent data
table, while an explicit empty state replaces canvases with no meaningful data.

Reports show separate assets, liabilities and net-worth charts from snapshots
in the selected range, with a shared data table. Summary cards show spending,
investing and savings as rounded whole percentages of total income for the
selected range and transaction mode. When income is zero or negative, the cards
show "No income for a rate" instead of a percentage.

### Financial colours

The views and charts share the finance colours in `resources/css/app.css`.
Use `data-finance` with `income`, `spending`, `invested` or `savings` to
match the chart series. The ledger and recent activity use the category's
effective treatment, so a child of an investment category stays blue. A
savings transfer stays lavender even though cash flow excludes it. Both
projected and actual savings use lavender, with coral for a shortfall.

For comparisons, green means a change improved the balance and coral means
it reduced the balance. A decrease in liabilities keeps its minus sign and
appears green. Changes in investment contributions use blue in both the
monthly summary and the comparison table because a decrease does not imply
a loss. Unchanged amounts stay grey. Each comparison row uses its
series colour. Category changes use signed amounts without background bars.

## Model Query Scopes

### Transaction

| Scope | Purpose |
|---|---|
| `forUser($userId)` | Scope to authenticated user |
| `forMonthYear($month, $year)` | Filter by calendar month |
| `forCategory($categoryId)` | Filter by category (accepts int, array, or null) |
| `income()` / `expense()` | Filter by type |

### Category

| Scope | Purpose |
|---|---|
| `forUser($userId)` | Scope to authenticated user |
| `income()` / `expense()` | Filter by type |
| `parents()` | Top-level categories (`parent_id IS NULL`) |
| `subcategories()` | Child categories (`parent_id IS NOT NULL`) |

## Category Hierarchy

Categories support one level of nesting with type enforcement:

- **Parent categories** have `parent_id = null`.
- **Subcategories** point to a parent of the same user and same type.
- A subcategory cannot have children.

Key constraints:
- Category names are unique for each user, type, and parent scope. A generated
  `parent_lookup_id` converts a top-level category's `NULL` parent to `0`, so the
  database can enforce top-level uniqueness as well as subcategory uniqueness.
- Parent links are constrained to the same user and type. Model validation also
  rejects self-parenting, cycles, and a third hierarchy level.
- A category may always be renamed, but its type or parent cannot change after it
  has subcategories, transactions, or budgets.
- Budget categories must be expense parents.
- Transactions can use a parent directly or one of its subcategories. The
  category type must match the transaction's type.
- Deleting a parent is blocked when any category in its subtree has transactions or budgets.

The category-integrity migration assumes existing category names, hierarchy,
transaction links, and budget links already satisfy these rules. It does not
rewrite existing records; incompatible data must be corrected before migration.

### Dashboard Rollup

`Dashboard::categoryTotals()` maps every transaction to its parent category before grouping, so subcategory totals appear under their parent in charts and budget comparisons.

`MonthlyFlow::totals()` calculates savings as income minus spending and investing.
Saving-category transfers remain in activity history without reducing the remainder.

The dashboard projects six months once and reuses the latest month for its
summaries. Budget progress accumulates expenses once by parent category.
The dashboard and budgets compare two cutoffs for the current month. **Actual to
date** counts one-off transactions and recurring occurrences dated through today.
**Projected month-end** adds the remaining scheduled occurrences and future-dated
one-offs in the month. Both respect skipped dates and recurrence end dates. Past
months show final totals, and future months show projections and scheduled activity.
Independent payment plans are excluded from both calculations.

The dashboard leads with savings or a shortfall for the selected month.
**New transaction** opens the existing transaction form with its usual date
default. **Needs attention** counts uncategorised transactions from the same
monthly list as the ledger, including scheduled occurrences. The category filter
uses `Transaction::FILTER_UNCATEGORISED` for entries with a null category.
Pending statement imports are independent of the month. Parsed statements
link directly to review. Processing links select the user's pending import,
falling back to their latest pending upload if the requested file is unavailable.

`BudgetProgress::forPeriod()` keeps progress bars and actual status tied to the
first cutoff. The dashboard ranks spending overruns ahead of projected overruns,
then limits at or above 80% usage. Missed investment goals appear only after
month-end. Budget totals cover budgeted categories only.

## Report comparisons

`ReportsHub` loads the selected month and the previous twelve calendar months in one
range request through `TransactionReport`. The selected range limits the chart,
range totals and budget performance. The monthly summary, comparison table,
category changes and rolling averages use the longer history.

- Projected month-end includes scheduled occurrences through month-end.
- Actual to date is available for the current month and includes occurrences through today. `ReportComparison` limits
  the previous month or the same month last year to the matching day, clamped
  to month-end. Historical chart points and completed months stay intact.
- Recorded entries only includes saved rows for each month without expanding
  recurrence rules.

Year-on-year comparison is available when the matching period has entries.
The 3, 6 and 12 month spending averages use completed calendar months with
entries. A month containing income alone contributes zero spending. An empty
month leaves a gap in the chart and is excluded from the average.

Cash flow chart points and table amounts open the same read-only breakdown.
Category amounts use the comparison dates and group children under their
parent. Each breakdown reloads the selected month for the authenticated user
in the active mode. `MonthlyFlow` classifies entries for both totals and
breakdowns. Savings equal income less spending and investments, so transfers
to savings are excluded.

`NetWorthSummary` compares the latest snapshot through today with the last
snapshot in the preceding calendar month. If that month has no entry, it
uses the previous available snapshot, even outside the chart range. Both
pages show the actual comparison date. Assets, liabilities and net worth
each show a signed amount and a percentage when their own baseline is
positive. A zero or negative baseline shows only the amount.

## Upcoming Payments

`PlannedPayment` stores a user-owned name, optional note, positive expected amount,
original due date, one-off/quarterly/yearly repeat choice and completion count. The next
outstanding date is calculated from the original anchor and completion count;
month ends and leap years clamp for each occurrence without drifting. The list
shows every future occurrence within the next 12 months, plus each plan's
earliest overdue or later date. Only the earliest outstanding occurrence can
be marked done. Edit and Delete are available from every occurrence, and both
apply to the whole plan. A completed one-off leaves the list and can be undone
from the completion banner; a repeating plan advances exactly one cycle and
can undo its last completion from that banner. Deletion requires confirmation.

`PlannedPayments::outstanding()` sorts all outstanding plans by due date, including
overdue plans. Upcoming Payments has a compact desktop table, mobile list and an add/edit modal on the
same page. Editing a name, note or amount preserves the schedule; changing the next
due date or repeat choice starts a new schedule. The dashboard shows the next
three occurrences just below the monthly summary, regardless of the selected
reporting period. **Mark done** only advances a plan. **More → Record transaction**
asks for an amount, payment date and optional category. The confirmed action
locks the plan, checks the expected due date, records one expense and advances
the plan together. Only **Mark done** offers Undo.

The Transactions editor continues to support quarterly recurring recorded
transactions, including optional end dates and generated occurrence previews.
Generated occurrences remain in memory and are never persisted as additional transactions.

Quarterly schedules advance by three months from the original date and preserve
the same short-month clamping and anchor restoration as monthly schedules. Apply
the quarterly-frequency migration before saving them. Its rollback refuses while
quarterly rows exist: convert or remove these schedules before rollback.

The coverage requirement for new/changed executable application PHP is 100%.
Pull requests check executable lines in the PHPUnit Clover report against
the application diff.
CI runs the complete PHPUnit suite with coverage; local checks target the affected
tests. Infection's configuration requires a 100% mutation score with no escaped
mutants or timeouts. During feature work,
run only relevant PHPUnit files/methods and changed-file static checks locally;
leave full-suite and Infection runs to CI.

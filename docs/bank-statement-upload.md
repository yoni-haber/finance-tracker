# Bank Statement Upload

Users upload CSV files exported from their bank or credit card provider. The system parses them asynchronously, stages the transactions for review, deduplicates against existing data, and commits them to the transaction history only after explicit user confirmation.

## Import Lifecycle

```
uploaded → parsing → parsed → committed
                  ↘ failed
```

| Status | Meaning |
|---|---|
| `uploaded` | File stored, job queued |
| `parsing` | Worker is processing the CSV |
| `parsed` | Staged transactions ready for review |
| `failed` | Processing failed (retriable or non-retriable error) |
| `committed` | User confirmed; real transactions created |

## Data Model

### `bank_profiles`
User-owned configuration that tells the parser how to read a specific bank's CSV format.

- `config` (JSON) — 0-based column indices for `date`, `description`, and either `amount` or `debit`/`credit`; also stores `date_format` and `has_header`
- `statement_type` — `bank` (positive = income) or `credit_card` (positive = expense)

> The UI presents 1-based column numbers; the model converts to 0-based on save.

### `bank_statement_imports`
Tracks one upload operation end-to-end. A worker owns a parse attempt through a unique `parse_token`. The `rejected_rows` JSON field stores only source record numbers and rejection reasons.

- `status` — current lifecycle state
- `bank_profile_id` — which profile to parse with
- `statement_type` — copied from the profile at upload time

### `imported_transactions`
Staging table. Records live here until the user commits the import, then real `Transaction` rows are created.

Key columns: `hash`, `original_hash`, `is_duplicate`, `is_committed`, `category_id` (nullable, no FK) and `provisional_duplicate`. Staged amounts use the same DECIMAL(12, 2) column type as the ledger and normalised descriptions may contain up to 500 characters.

- **`hash`** — updated if the user edits a transaction's description/amount/date on the review page
- **`original_hash`** — set at parse time from the raw CSV data; never changed. Used as `Transaction.hash` on commit so re-uploading the same file is always detected as a duplicate.

## Key Classes

| Class | Responsibility |
|---|---|
| `BankProfileManager` | Livewire CRUD for bank profiles |
| `StatementImportManager` | File upload, job dispatch, status polling |
| `StatementImportReview` | Review UI: edit, categorise, bulk-categorise, commit, bulk/single delete |
| `ParseBankStatementJob` | Queue job — 3 retries, 60s timeout |
| `BankStatementImportProcessor` | Orchestrates parse → stage pipeline |
| `CsvFileReader` | Reads raw CSV rows via `SplFileObject` |
| `TransactionRowParser` | Maps a CSV row to a transaction array using the bank profile |
| `DuplicateDetector` | Generates hashes and checks for duplicates |
| `StatementImportCommitter` | Creates `Transaction` records and marks the import committed |

## File Storage

Uploaded CSVs are stored on the **statements disk**, configured by the
`STATEMENTS_DISK` env var (`config/filesystems.php` → `statements_disk`,
default `local`). The web request writes the file and a separate queue worker
reads it back, so in production these must share a disk. On Laravel Cloud the
web and worker run on **separate machines with non-shared, ephemeral local
disks**, so set `STATEMENTS_DISK=s3` (an attached bucket). The processor copies
the file from this disk to a local temp file for `SplFileObject`, then deletes
the temp file. Helpers: `BankStatementConfig::statementsDisk()` and
`BankStatementConfig::statementPath($importId)`.

## Queue Processing

### ParseBankStatementJob

| Property | Value |
|---|---|
| Max attempts | 3 (`JOB_MAX_TRIES`) |
| Timeout | 60 s (`JOB_TIMEOUT_SECONDS`) |
| Queue | `default` |

**Dispatch:** `StatementImportManager::uploadStatement()` calls `ParseBankStatementJob::dispatch($import->id)` immediately after storing the CSV and creating the import record.

**Claim mechanism** — A single conditional update claims an uploaded or failed import. Active attempts hold a unique token for the 60-second job timeout. A retry can reclaim an expired attempt after a worker crash. The worker checks its token under a lock before replacing staged rows. Configure the queue visibility timeout or retry interval longer than the job timeout.

**Retriable vs non-retriable failures:**
- **Non-retriable** (missing CSV file, missing bank profile): the processor catches these, marks the import `failed`, and returns `false` without throwing. The job completes without triggering a retry.
- **Retriable** (unexpected exceptions): the processor releases its own claim back to `uploaded` before rethrowing. Laravel retries the job up to 3 times. Once all attempts are exhausted, the job's `failed()` callback marks the import `failed`.

**Atomicity:** Row inserts and the `parsed` status update happen inside a single database transaction. Existing staged rows are deleted first, so re-processing a `failed` import is safe and idempotent.

### Recovering a Stuck Import

When an import stays in `parsing` beyond the lease and the queue has no pending retry, re-dispatch it - see [setup.md](setup.md#queue) for queue commands and Tinker snippets.

### UI polling
`StatementImportManager` uses a Livewire polling action (`checkImportStatus`) that fires every 2 seconds (`wire:poll.2s`). Polling stops when the statement is ready to review or has failed. If it transitions to `failed`, a red "Failed" badge is shown alongside a Delete Import button - there is no automatic retry; the user must delete the import and re-upload.



## End-to-End Flow

1. User selects a CSV and a bank profile on `/statements/import`.
2. `StatementImportManager::uploadStatement()` stores the file as `statements/{import_id}.csv`, creates a `BankStatementImport` record, and dispatches `ParseBankStatementJob`.
3. The job atomically claims the import (`uploaded` or `failed` → `parsing`) - an unexpired claim is skipped to prevent concurrent processing. The job then delegates to `BankStatementImportProcessor`.
4. The processor reads the CSV, parses each row via `TransactionRowParser`, runs `DuplicateDetector::detectDuplicates()`, and bulk-inserts results into `imported_transactions`. Both `hash` and `original_hash` are set to the same value at this point. Import status → `parsed`.
5. The UI polls for status and offers a link to `/statements/review/{importId}` on completion.
6. The user can edit transaction details, assign categories, and correct income/expense type. Edits regenerate `hash`; `original_hash` is never touched. **Bulk actions** are available when ≥1 non-duplicate rows are selected: bulk category assignment (all selected must share the same type; chosen category type must match) and bulk delete (requires confirmation). Both clear the selection on success.
7. On commit, `StatementImportCommitter` creates a `Transaction` for each non-duplicate, non-committed staged row, sets `Transaction.hash = original_hash`, marks staged rows `is_committed = true`, updates import status → `committed`, and deletes the CSV file after the transaction commits. Cleanup runs independently for up to three attempts and logs a warning if the file remains.

## Reviewing and Selecting Rows

The review shows up to 25 transactions per page in stable date order. Select visible applies only to the current page. Selections survive page navigation and reset when the filter changes. Summary counts, ledger decisions and the import confirmation cover the whole statement. The rejected rows disclosure identifies skipped CSV records by number, counting the header and blank records. It never displays raw rejected data.

Dates must be valid calendar dates. The configured date format wins when ambiguous. Amounts use a decimal point with at most two decimal places and optional comma thousands groups. A blank debit or credit is allowed when the other side supplies a valid amount. Invalid amounts, zero net amounts and out-of-range values are rejected. The parser works in pennies before producing signed decimal strings.

The review page offers **All**, **Needs a category**, **Categorised**,
**Possible matches**, and **Skipped duplicates** filters. On mobile a single
dropdown shows the same filters and counts. The compact summary shows the
file name, transaction counts and net amount. Expand **Statement details**
to see the bank profile and statement type. Categories are optional
and can be assigned after importing. Money-in and money-out amounts display
explicit signs; the statement's net amount excludes skipped duplicates.

Checkboxes control bulk actions only. On smaller screens, tap **Bulk actions**
in the footer to jump to the selection controls. **Import all** includes new
transactions across every filter. **Select visible** selects the visible
non-duplicate rows; **Deselect visible** removes those rows from the selection.
Changing the review filter clears the selection. Bulk category assignment is
available only when the selected rows share the same direction (money in or
money out); mixed selections can still be removed together. Deleted rows, and
rows edited into duplicates, are removed from the selection.

Save or cancel an inline edit before changing filters, using bulk actions,
leaving the review, or importing. The import confirmation covers **all remaining
new transactions**, regardless of the current filter or checkbox selection.
It lists skipped duplicates, uncategorised entries and possible matches.
Matching rows within the same statement remain included unless you remove
extra entries. Saving an unchanged row preserves that decision.

A match against an existing ledger entry or generated occurrence uses the date,
signed amount in pennies and description with case and whitespace normalised.
Skipped occurrences are excluded. Decide whether to **Skip this row** or
**Import separately** for each ledger match. Choices apply to the current
review session. The commit checks matches again before writing any records.
If a match has changed, review it again.

## Deduplication

Hash input: `userId|date|amount|description` (SHA-1).

A transaction is flagged as a duplicate if its hash (or `original_hash`) matches either:
- a `Transaction.hash` in the user's permanent history, or
- a current or original hash on a non-skipped row from another non-failed import belonging to the same user.

Hash lookups are batched. A skipped row alone cannot cause further skips. On opening an import and again at commit, the app rechecks automatic skips. If an earlier import was cancelled, the row returns to review. A change discovered at commit requires another confirmation.

Duplicates are stored and shown in the review UI but excluded from the commit.

## Error Handling

| Scenario | Behaviour |
|---|---|
| Malformed CSV row | Row skipped, warning logged, processing continues |
| Missing bank profile | Import marked `failed` immediately (non-retriable) |
| Job exception | Retried up to 3 times; `failed()` callback marks import `failed` |
| Re-upload of same file | All transactions flagged duplicate; commit creates no new records |
| Profile deletion conflict | Blocked if profile is used by any import |

## Routes

| Route | Component |
|---|---|
| `/statements/import` | `StatementImportManager` |
| `/statements/bank-profiles` | `BankProfileManager` |
| `/statements/review/{importId}` | `StatementImportReview` |

## Tests

Feature tests: `BankProfileManagerTest`, `StatementImportManagerTest`, `StatementImportReviewTest`, `ParseBankStatementJobTest`

Unit tests: `BankProfileTest`, `BankStatementImportTest`, `ImportedTransactionTest`, `Support/BankStatementImportProcessorTest`, `Support/DuplicateDetectorTest`, `Support/StatementImportCommitterTest`

```bash
make test f=tests/Feature/StatementImportReviewTest.php
```

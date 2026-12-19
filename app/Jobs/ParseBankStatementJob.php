<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\BankStatementImport;
use App\Support\BankStatement\BankStatementImportProcessor;
use App\Support\BankStatementConfig;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ParseBankStatementJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = BankStatementConfig::JOB_MAX_TRIES;

    public int $timeout = BankStatementConfig::JOB_TIMEOUT_SECONDS;

    public function __construct(public int $importId) {}

    /**
     * Execute the job.
     *
     * The guard skips only terminal success states (parsed/committed). Failed imports
     * remain retryable — the processor's atomic claim (uploaded → parsing) ensures
     * only one worker runs at a time. Non-retriable failures (missing file, missing
     * profile) are handled inside the processor, which sets status to failed and
     * returns false without throwing.
     */
    public function handle(): void
    {
        $import = BankStatementImport::find($this->importId);

        if (!$import) {
            throw new ModelNotFoundException('Bank statement import not found');
        }

        if ($import->isParsed() || $import->isCommitted()) {
            logger()->info('Import already processed, skipping', [
                'import_id' => $this->importId,
                'status' => $import->status,
            ]);

            return;
        }

        $bankStatementImportProcessor = new BankStatementImportProcessor($import);
        $success = $bankStatementImportProcessor->process();

        if ($success) {
            logger()->info('Bank statement parsed successfully', ['import_id' => $this->importId]);
        } else {
            logger()->error('Bank statement parsing failed (non-retriable)', ['import_id' => $this->importId]);
        }
    }

    /**
     * Handle a job failure after all retries are exhausted.
     */
    public function failed(Throwable $throwable): void
    {
        BankStatementImport::whereKey($this->importId)
            ->where(fn ($query) => $query->where('status', BankStatementConfig::STATUS_UPLOADED)
                ->orWhere(fn ($query) => $query->where('status', BankStatementConfig::STATUS_PARSING)
                    ->where('updated_at', '<=', now()->subSeconds(BankStatementConfig::JOB_TIMEOUT_SECONDS))))
            ->update(['status' => BankStatementConfig::STATUS_FAILED, 'parse_token' => null]);

        logger()->error('Bank statement parsing job failed permanently', [
            'import_id' => $this->importId,
            'error' => $throwable->getMessage(),
        ]);
    }
}

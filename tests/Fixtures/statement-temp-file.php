<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

// Only loaded in isolated tests so other imports always use PHP's tempnam().
function tempnam(string $directory, string $prefix): string|false
{
    return defined('STATEMENT_TEMP_PATH') ? STATEMENT_TEMP_PATH : false;
}

function file_exists(string $path): bool
{
    // Simulate a read failure while leaving the real temporary file available for cleanup.
    if (defined('FAIL_STATEMENT_READ') && $path === FAIL_STATEMENT_READ) {
        return false;
    }

    return \file_exists($path);
}

function file_put_contents(string $path, mixed $data): int|false
{
    if (defined('FAIL_STATEMENT_COPY')) {
        \file_put_contents($path, 'partial');

        return false;
    }

    return \file_put_contents($path, $data);
}

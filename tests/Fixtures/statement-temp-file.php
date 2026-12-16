<?php

declare(strict_types=1);

namespace App\Support\BankStatement;

// Only loaded in isolated tests so other imports always use PHP's tempnam().
function tempnam(string $directory, string $prefix): string|false
{
    return defined('STATEMENT_TEMP_PATH') ? STATEMENT_TEMP_PATH : false;
}

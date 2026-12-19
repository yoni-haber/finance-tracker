<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table): void {
            $table->uuid('parse_token')->nullable();
            $table->json('rejected_rows')->nullable();
        });

        Schema::table('imported_transactions', function (Blueprint $table): void {
            $table->string('description', 500)->change();
            $table->decimal('amount', 12, 2)->change();
            $table->boolean('provisional_duplicate')->default(false);
        });

        // Only open reviews can contain provisional skips. Never reopen a committed decision.
        DB::table('imported_transactions')->where('is_duplicate', true)
            ->whereIn('import_id', DB::table('bank_statement_imports')->select('id')->where('status', 'parsed'))
            ->update(['provisional_duplicate' => true]);
    }

    public function down(): void
    {
        if (DB::table('imported_transactions')->whereRaw('CHAR_LENGTH(description) > 255 OR ABS(amount) > 99999999.99')->exists()) {
            throw new RuntimeException('Staged rows exceed the previous statement column limits.');
        }

        Schema::table('imported_transactions', function (Blueprint $table): void {
            $table->dropColumn('provisional_duplicate');
            $table->string('description')->change();
            $table->decimal('amount', 10, 2)->change();
        });
        Schema::table('bank_statement_imports', function (Blueprint $table): void {
            $table->dropColumn(['parse_token', 'rejected_rows']);
        });
    }
};

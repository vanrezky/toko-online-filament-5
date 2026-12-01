<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('transactions')->exists()) {
            throw new RuntimeException('Transaction payment normalization requires an empty transactions table.');
        }

        DB::statement('ALTER TABLE transactions MODIFY payment_type VARCHAR(64) NULL DEFAULT NULL');
    }

    public function down(): void
    {
        if (DB::table('transactions')->exists()) {
            throw new RuntimeException('Restore the pre-migration backup to roll back populated payment data.');
        }

        DB::statement("ALTER TABLE transactions MODIFY payment_type ENUM('full', 'installment', 'balance') NOT NULL DEFAULT 'full'");
    }
};

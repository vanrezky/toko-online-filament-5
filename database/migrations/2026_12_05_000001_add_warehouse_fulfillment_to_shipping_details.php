<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_shipping_details', function (Blueprint $table): void {
            $table->unique(['transaction_id', 'warehouse_id'], 'shipping_details_transaction_warehouse_unique');
            $table->string('receipt_code')->nullable();
            $table->string('status')->default('packed');
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
        });

        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('receipt_code'));
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->string('receipt_code')->nullable());

        Schema::table('transaction_shipping_details', function (Blueprint $table): void {
            $table->dropUnique('shipping_details_transaction_warehouse_unique');
            $table->dropColumn(['receipt_code', 'status', 'ready_at', 'dispatched_at', 'fulfilled_at']);
        });
    }
};

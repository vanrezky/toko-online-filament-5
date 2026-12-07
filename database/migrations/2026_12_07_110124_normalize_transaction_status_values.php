<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE transactions SET status = CASE status
            WHEN 'unpaid' THEN 'packed'
            WHEN 'rejected' THEN 'cancelled'
            WHEN 'picked_up' THEN 'delivered'
            WHEN 'in_transit' THEN CASE
                WHEN EXISTS (
                    SELECT 1
                    FROM transaction_shipping_details AS shipment
                    WHERE shipment.transaction_id = transactions.id
                        AND LOWER(shipment.courier_code) <> 'pickup'
                        AND shipment.status NOT IN ('in_transit', 'delivered', 'cancelled')
                ) THEN 'packed'
                ELSE 'shipped'
            END
            ELSE status
        END");

        DB::statement("ALTER TABLE transactions MODIFY COLUMN status ENUM('packed','shipped','delivered','cancelled','completed') NOT NULL DEFAULT 'packed'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE transactions MODIFY COLUMN status ENUM('unpaid','packed','in_transit','shipped','delivered','picked_up','rejected','cancelled','completed') NOT NULL DEFAULT 'unpaid'");
    }
};

<?php

namespace Tests\Feature;

use Tests\TestCase;

class TransactionReceiptFilamentTest extends TestCase
{
    public function test_transaction_detail_has_invoice_and_shipment_actions(): void
    {
        $source = file_get_contents(getcwd().'/app/Filament/Resources/Transactions/Pages/ViewTransaction.php');

        $this->assertStringContainsString('getInvoiceActions', $source);
        $this->assertStringContainsString('printInvoice', $source);
        $this->assertStringContainsString('printShipmentLabel', $source);
        $this->assertStringContainsString('TransactionShipmentDocumentService::class', $source);
    }

    public function test_shipping_actions_manage_tracking_per_warehouse(): void
    {
        $source = file_get_contents(getcwd().'/app/Filament/Resources/Transactions/Pages/ViewTransaction.php');

        $this->assertStringContainsString('saveTracking', $source);
        $this->assertStringContainsString('WarehouseShipmentService::class', $source);
        $this->assertStringContainsString("'receipt_code'", $source);
    }

    public function test_transaction_list_has_a_shipment_label_batch_action(): void
    {
        $source = file_get_contents(getcwd().'/app/Filament/Resources/Transactions/TransactionResource.php');

        $this->assertStringContainsString("BulkAction::make('print_shipment_labels')", $source);
        $this->assertStringContainsString('TransactionShipmentDocumentService::class', $source);
        $this->assertStringContainsString('createDeliveryArchive($records)', $source);
    }
}

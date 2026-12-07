<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\TransactionProduct;
use App\Models\TransactionShippingDetail;
use App\Models\Warehouse;
use App\Modules\TransactionReceipt\Services\TransactionShipmentDocumentService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class TransactionShipmentDocumentServiceTest extends TestCase
{
    public function test_label_is_scoped_to_a_warehouse_and_changes_when_tracking_changes(): void
    {
        Storage::fake('public');
        config(['filesystems.upload_disk' => 'public']);
        [$transaction, $shipment] = $this->shipment('JNE', 'WH-1');
        $service = new TransactionShipmentDocumentService;

        $firstPath = $service->ensureLabel($transaction, $shipment);
        $shipment->receipt_code = 'RESI-2';
        $secondPath = $service->ensureLabel($transaction, $shipment);

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertExists($firstPath);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_delivery_archive_excludes_pickup_packages(): void
    {
        Storage::fake('public');
        config(['filesystems.upload_disk' => 'public']);
        [$transaction, $delivery] = $this->shipment('JNE', 'WH-1');
        [, $pickup] = $this->shipment('pickup', 'WH-2');
        $transaction->setRelation('shippingDetails', new Collection([$delivery, $pickup]));

        $archivePath = (new TransactionShipmentDocumentService)->createDeliveryArchive(new Collection([$transaction]));

        $this->assertNotNull($archivePath);
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($archivePath) === true);
        $this->assertSame(1, $archive->numFiles);
        $this->assertStringContainsString('wh-1', $archive->getNameIndex(0));
        $archive->close();
        unlink($archivePath);
    }

    /** @return array{0: Transaction, 1: TransactionShippingDetail} */
    private function shipment(string $courier, string $warehouseName): array
    {
        $warehouse = new Warehouse;
        $warehouse->forceFill(['id' => random_int(1, 9999), 'name' => $warehouseName, 'address' => 'Warehouse address']);

        $product = new TransactionProduct;
        $product->forceFill([
            'warehouse_id' => $warehouse->getKey(),
            'product_name' => 'Demo product',
            'product_code' => 'DEMO',
            'quantity' => 1,
            'price' => 1000,
            'discount' => 0,
            'line_subtotal' => 1000,
        ]);

        $shipment = new TransactionShippingDetail;
        $shipment->forceFill([
            'id' => random_int(1, 9999),
            'warehouse_id' => $warehouse->getKey(),
            'courier_code' => $courier,
            'courier_name' => $courier,
            'price' => 0,
            'weight' => 100,
            'status' => 'packed',
        ]);
        $shipment->setRelation('warehouse', $warehouse);

        $transaction = new Transaction;
        $transaction->forceFill(['id' => random_int(1, 9999), 'uuid' => fake()->uuid(), 'code' => 'TRX-DOC']);
        $transaction->setRelation('customer', null);
        $transaction->setRelation('address', null);
        $transaction->setRelation('products', new Collection([$product]));
        $transaction->setRelation('shippingDetails', new Collection([$shipment]));

        $shipment->transaction_id = $transaction->getKey();

        return [$transaction, $shipment];
    }
}

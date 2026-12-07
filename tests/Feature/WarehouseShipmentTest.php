<?php

namespace Tests\Feature;

use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Http\Resources\OrderResource;
use App\Jobs\ExpireTransaction;
use App\Jobs\SendOrderExpiryNotification;
use App\Jobs\SendOrderStatusChangedNotification;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Transaction;
use App\Models\TransactionShippingDetail;
use App\Models\Warehouse;
use App\Repositories\OrderRepository;
use App\Services\PaymentGatewayService;
use App\Services\TransactionCancellationService;
use App\Services\WarehouseShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WarehouseShipmentTest extends TestCase
{
    use RefreshDatabase;

    private ?CustomerAddress $fixtureAddress = null;

    public function test_delivery_and_pickup_progress_independently(): void
    {
        Queue::fake();
        $order = $this->order();
        $external = $this->package($order, 'jne');
        $pickup = $this->package($order, 'pickup');
        $shipment = app(WarehouseShipmentService::class);

        $this->assertInvalidOperation(fn () => $shipment->transition($order, $external->id, 'in_transit'));

        $shipment->saveTracking($order, $external->id, ' JNE-123 ');
        $this->assertSame('JNE-123', $external->fresh()->receipt_code);
        $this->assertSame('packed', $external->fresh()->status);

        $shipment->transition($order, $pickup->id, 'ready_for_pickup');
        $readyAt = $pickup->fresh()->ready_at;
        $this->travel(1)->minutes();
        $shipment->transition($order, $pickup->id, 'ready_for_pickup');
        $this->assertTrue($readyAt->equalTo($pickup->fresh()->ready_at));
        Queue::assertPushed(SendOrderStatusChangedNotification::class, 1);
        $this->travelBack();
        $this->assertSame(TransactionStatus::packed, $order->fresh()->status);

        $shipment->transition($order, $external->id, 'in_transit');
        $this->assertSame(TransactionStatus::shipped, $order->fresh()->status);
        $this->assertInvalidOperation(fn () => $shipment->saveTracking($order, $external->id, null));
        $shipment->transition($order, $external->id, 'delivered');
        $this->assertInvalidOperation(fn () => $shipment->complete($order));
        $this->assertFalse(app(TransactionCancellationService::class)->cancel($order));

        $shipment->transition($order, $pickup->id, 'picked_up');
        $this->assertSame(TransactionStatus::delivered, $order->fresh()->status);
        $shipment->complete($order);
        $this->assertSame(TransactionStatus::completed, $order->fresh()->status);
    }

    public function test_picked_up_package_blocks_cancellation_even_when_order_is_packed(): void
    {
        Queue::fake();
        $order = $this->order();
        $pickup = $this->package($order, 'pickup');
        $storeCourier = $this->package($order, 'kurirtoko');
        $shipment = app(WarehouseShipmentService::class);

        $shipment->transition($order, $pickup->id, 'ready_for_pickup');
        $shipment->transition($order, $pickup->id, 'picked_up');

        $this->assertSame(TransactionStatus::packed, $order->fresh()->status);
        $this->assertFalse(app(TransactionCancellationService::class)->cancel($order));
        $order->update([
            'billing_status' => TransactionBillingStatus::pending,
            'timelimit' => now()->subMinute(),
        ]);
        $gateway = \Mockery::mock(PaymentGatewayService::class);
        $gateway->shouldNotReceive('getPaymentStatus');
        (new ExpireTransaction($order->uuid))->handle($gateway, app(TransactionCancellationService::class));
        Queue::assertNotPushed(SendOrderExpiryNotification::class);
        $this->assertSame(TransactionStatus::packed, $order->fresh()->status);

        $shipment->transition($order, $storeCourier->id, 'in_transit');
        $this->assertNull($storeCourier->fresh()->receipt_code);
    }

    public function test_customer_filters_follow_progress_before_pagination(): void
    {
        Queue::fake();
        $order = $this->order();
        $first = $this->package($order, 'jne');
        $second = $this->package($order, 'kurirtoko');
        $pickup = $this->package($order, 'pickup');
        $shipments = app(WarehouseShipmentService::class);
        $orders = app(OrderRepository::class);
        $customer = $order->customer;
        $list = fn (string $status) => $orders->paginateForCustomer($customer, $status, 1);
        $displayStatus = fn (string $status) => (new OrderResource($list($status)->items()[0]))->resolve()['status'];

        $shipments->saveTracking($order, $first->id, 'JNE-123');
        $shipments->transition($order, $first->id, 'in_transit');

        $this->assertSame('partial', $displayStatus('in_transit'));
        $this->assertSame(0, $list('shipped')->total());

        $shipments->transition($order, $second->id, 'in_transit');

        $this->assertSame('shipped', $displayStatus('shipped'));
        $this->assertSame(0, $list('in_transit')->total());

        $shipments->transition($order, $first->id, 'delivered');
        $shipments->transition($order, $second->id, 'delivered');

        $this->assertSame('awaiting_pickup', $displayStatus('in_transit'));
        $this->assertSame(0, $list('shipped')->total());
        $shipments->transition($order, $pickup->id, 'ready_for_pickup');
        $shipments->transition($order, $pickup->id, 'picked_up');
        $this->assertSame('delivered', $displayStatus('delivered'));
    }

    public function test_detail_of_another_order_cannot_be_edited(): void
    {
        $order = $this->order();
        $external = $this->package($this->order(), 'jne');

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(WarehouseShipmentService::class)->saveTracking($order, $external->id, 'invalid');
    }

    private function assertInvalidOperation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected shipment validation to reject the operation.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function order(): Transaction
    {
        $customer = Customer::query()->create([
            'email' => 'customer-'.Str::uuid().'@example.test',
            'first_name' => 'Warehouse',
            'last_name' => 'Customer',
            'password' => bcrypt('password'),
        ]);
        $address = $this->createAddress($customer);

        return Transaction::query()->create([
            'customer_id' => $customer->id,
            'customer_address_id' => $address->id,
            'payment_method' => 'midtrans',
            'payment_type' => null,
            'billing_status' => TransactionBillingStatus::paid,
            'status' => TransactionStatus::packed,
        ]);
    }

    private function package(Transaction $order, string $courier): TransactionShippingDetail
    {
        return $order->shippingDetails()->create([
            'warehouse_id' => Warehouse::query()->create([
                'name' => 'Warehouse '.$courier,
                'sub_district_id' => $order->address->sub_district_id,
                'address' => 'Warehouse address',
                'contact_name' => 'Warehouse contact',
                'contact_phone' => '081111111111',
                'description' => '',
            ])->getKey(),
            'courier_code' => $courier,
            'courier_name' => $courier,
            'price' => 0,
            'weight' => 100,
        ]);
    }

    private function createAddress(Customer $customer): CustomerAddress
    {
        $countryId = DB::table('countries')->where('iso', 'ID')->value('id') ?? DB::table('countries')->insertGetId(['iso' => 'ID', 'iso3' => 'IDN', 'name' => 'Indonesia', 'created_at' => now(), 'updated_at' => now()]);
        if ($this->fixtureAddress) {
            $address = $this->fixtureAddress->replicate();
            $address->customer_id = $customer->id;
            $address->save();

            return $address;
        }

        $provinceCode = '31';
        $districtCode = $provinceCode.'01';
        $subdistrictCode = $districtCode.'010';
        $villageCode = $subdistrictCode.'001';
        $apiCode = $villageCode;

        $provinceId = DB::table('provinces')->insertGetId(['country_id' => $countryId, 'name' => 'DKI Jakarta', 'rajaongkir' => $provinceCode, 'created_at' => now(), 'updated_at' => now()]);
        $districtId = DB::table('districts')->insertGetId(['province_id' => $provinceId, 'type' => 'Kota', 'name' => 'Jakarta Selatan', 'rajaongkir' => $districtCode, 'postal_code' => '12110', 'created_at' => now(), 'updated_at' => now()]);
        $subDistrictId = DB::table('sub_districts')->insertGetId(['district_id' => $districtId, 'name' => 'Kebayoran Baru', 'rajaongkir' => $subdistrictCode, 'postal_code' => '12110', 'created_at' => now(), 'updated_at' => now()]);
        $villageId = DB::table('villages')->insertGetId(['sub_district_id' => $subDistrictId, 'name' => 'Senayan', 'postal_code' => '12110', 'rajaongkir' => $villageCode, 'apicoid_code' => $apiCode, 'created_at' => now(), 'updated_at' => now()]);

        return $this->fixtureAddress = CustomerAddress::query()->create([
            'customer_id' => $customer->id,
            'province_id' => $provinceId,
            'district_id' => $districtId,
            'sub_district_id' => $subDistrictId,
            'village_id' => $villageId,
            'name' => 'Rumah',
            'phone' => '081111111111',
            'address' => 'Jl. Rumah No. 2',
            'postal_code' => '12110',
            'is_active' => true,
            'is_featured' => true,
        ]);
    }
}

<?php

namespace Tests\Feature\Platform\Integration;

use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Filament\Resources\IntegrationLogs\IntegrationLogResource;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Platform\Integration\Models\IntegrationLog;
use App\Modules\Platform\Support\Correlation;
use App\Services\Gateways\DTOs\PaymentStatus;
use App\Services\Gateways\DTOs\WebhookResult;
use App\Services\Gateways\MidtransGateway;
use App\Services\PaymentGatewayService;
use App\Settings\PaymentGatewaySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MidtransGatewayIntegrationLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_create_payment_success_records_sanitized_outbound_log_with_subject(): void
    {
        $transaction = $this->createTransaction();
        $this->mockSnapToken('snap-token-123');
        $settings = $this->mockSettings();

        $gateway = new MidtransGateway($settings);
        $response = $gateway->createPayment($transaction);

        $this->assertTrue($response->success);
        $this->assertSame('snap-token-123', $response->metadata['snap_token']);

        $log = IntegrationLog::query()->sole();
        $this->assertSame(IntegrationLog::DIRECTION_OUTBOUND, $log->direction);
        $this->assertSame('midtrans', $log->provider);
        $this->assertSame(IntegrationLog::TYPE_API, $log->type);
        $this->assertSame('POST', $log->method);
        $this->assertSame('Snap::getSnapToken', $log->endpoint);
        $this->assertSame(IntegrationLog::STATUS_SUCCESS, $log->status);
        $this->assertSame(['order_id' => $transaction->uuid], $log->response_body);
        $this->assertSame($transaction->uuid, $log->request_body['transaction_details']['order_id']);
        $this->assertSame(route('frontend.orders.payment-return', $transaction->uuid), $log->request_body['callbacks']['finish']);
        $this->assertSame(Transaction::class, $log->subject_type);
        $this->assertSame($transaction->id, $log->subject_id);
    }

    public function test_payment_return_reconciles_verified_status_before_redirecting(): void
    {
        $transaction = $this->createTransaction();
        $gateway = Mockery::mock(PaymentGatewayService::class);
        $gateway->shouldReceive('isGatewayAvailable')->once()->with('midtrans')->andReturnTrue();
        $gateway->shouldReceive('getPaymentStatus')->once()->with($transaction->uuid)->andReturn(new PaymentStatus(
            status: 'success',
            transactionId: $transaction->uuid,
            amount: (float) $transaction->total_amount,
            currency: 'IDR',
            errorMessage: null,
            metadata: [
                'payment_channel' => 'qris',
                'payment_response' => [
                    'payment_type' => 'qris',
                    'transaction_id' => 'midtrans-transaction-123',
                ],
            ],
        ));
        $this->app->instance(PaymentGatewayService::class, $gateway);

        $response = $this->actingAs($transaction->customer, 'customer')
            ->get(route('frontend.orders.payment-return', $transaction->uuid));

        $response->assertRedirect(route('frontend.orders.show', $transaction->uuid));
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'billing_status' => TransactionBillingStatus::paid->value,
        ]);
        $paymentResponse = $transaction->fresh()->paymentResponses()->where('source', 'status')->sole();
        $this->assertSame('midtrans', $paymentResponse->provider);
        $this->assertSame('qris', $paymentResponse->payment_channel);
        $this->assertSame('qris', $paymentResponse->response['payment_type']);
    }

    public function test_payment_return_does_not_reconcile_a_mismatched_amount(): void
    {
        $transaction = $this->createTransaction();
        $gateway = Mockery::mock(PaymentGatewayService::class);
        $gateway->shouldReceive('isGatewayAvailable')->once()->with('midtrans')->andReturnTrue();
        $gateway->shouldReceive('getPaymentStatus')->once()->with($transaction->uuid)->andReturn(new PaymentStatus(
            status: 'success',
            transactionId: $transaction->uuid,
            amount: (float) $transaction->total_amount + 1,
            currency: 'IDR',
            errorMessage: null,
        ));
        $this->app->instance(PaymentGatewayService::class, $gateway);

        $response = $this->actingAs($transaction->customer, 'customer')
            ->get(route('frontend.orders.payment-return', $transaction->uuid));

        $response->assertRedirect(route('frontend.orders.show', $transaction->uuid));
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'billing_status' => TransactionBillingStatus::pending->value,
        ]);
    }

    public function test_create_payment_exception_returns_failed_response_and_logs_failed(): void
    {
        $transaction = $this->createTransaction();
        $this->mockSnapToken()->shouldReceive('getSnapToken')->andThrow(new \Exception('Midtrans API error', 500));
        $settings = $this->mockSettings();

        $response = (new MidtransGateway($settings))->createPayment($transaction);

        $this->assertFalse($response->success);
        $this->assertSame('Midtrans API error', $response->errorMessage);

        $log = IntegrationLog::query()->sole();
        $this->assertSame(IntegrationLog::STATUS_FAILED, $log->status);
        $this->assertSame(\Exception::class, $log->error_class);
        $this->assertSame('Midtrans API error', $log->error_message);
    }

    public function test_get_payment_status_success_records_sdk_result_and_links_subject(): void
    {
        $transaction = $this->createTransaction(withProduct: false);
        $result = (object) [
            'order_id' => $transaction->uuid,
            'transaction_status' => 'settlement',
            'gross_amount' => 100000,
            'currency' => 'IDR',
            'payment_type' => 'qris',
        ];
        $this->mockTransactionStatus()->shouldReceive('status')->once()->with($transaction->uuid)->andReturn($result);
        $settings = $this->mockSettings();

        $status = (new MidtransGateway($settings))->getPaymentStatus($transaction->uuid);

        $this->assertSame('success', $status->status);
        $this->assertSame('qris', $status->metadata['payment_channel']);
        $this->assertSame('qris', $status->metadata['payment_response']['payment_type']);

        $log = IntegrationLog::query()->sole();
        $this->assertSame(IntegrationLog::DIRECTION_OUTBOUND, $log->direction);
        $this->assertSame('midtrans', $log->provider);
        $this->assertSame('GET', $log->method);
        $this->assertSame('Transaction::status', $log->endpoint);
        $this->assertSame(IntegrationLog::STATUS_SUCCESS, $log->status);
        $this->assertSame('settlement', $log->response_body['transaction_status']);
        $this->assertSame(Transaction::class, $log->subject_type);
        $this->assertSame($transaction->id, $log->subject_id);
    }

    public function test_verified_qris_webhook_persists_channel_and_response_in_dedicated_table(): void
    {
        $transaction = $this->createTransaction();
        $gateway = Mockery::mock(PaymentGatewayService::class);
        $gateway->shouldReceive('isGatewayAvailable')->once()->with('midtrans')->andReturnTrue();
        $gateway->shouldReceive('handleWebhook')->once()->andReturn(new WebhookResult(
            success: true,
            action: WebhookResult::ACTION_PROCESS,
            transactionId: $transaction->uuid,
            status: 'success',
            metadata: [
                'gross_amount' => (int) round($transaction->total_amount),
                'payment_channel' => 'qris',
                'payment_response' => [
                    'payment_type' => 'qris',
                    'transaction_id' => 'midtrans-transaction-456',
                ],
            ],
        ));
        $this->app->instance(PaymentGatewayService::class, $gateway);

        $response = $this->postJson(route('frontend.webhooks.payment', 'midtrans'), [
            'order_id' => $transaction->uuid,
        ]);

        $response->assertOk()->assertExactJson(['status' => 'success']);
        $paymentResponse = $transaction->fresh()->paymentResponses()->where('source', 'webhook')->sole();
        $this->assertSame('midtrans', $paymentResponse->provider);
        $this->assertSame('qris', $paymentResponse->payment_channel);
        $this->assertSame('midtrans-transaction-456', $paymentResponse->response['transaction_id']);
    }

    public function test_rejected_webhook_does_not_persist_payment_response(): void
    {
        $transaction = $this->createTransaction();
        $gateway = Mockery::mock(PaymentGatewayService::class);
        $gateway->shouldReceive('isGatewayAvailable')->once()->with('midtrans')->andReturnTrue();
        $gateway->shouldReceive('handleWebhook')->once()->andReturn(new WebhookResult(
            success: false,
            action: WebhookResult::ACTION_REJECT,
            message: 'Invalid signature',
            transactionId: $transaction->uuid,
            metadata: [
                'payment_channel' => 'qris',
                'payment_response' => ['payment_type' => 'qris'],
            ],
        ));
        $this->app->instance(PaymentGatewayService::class, $gateway);

        $response = $this->postJson(route('frontend.webhooks.payment', 'midtrans'), [
            'order_id' => $transaction->uuid,
        ]);

        $response->assertStatus(400);
        $this->assertDatabaseMissing('transaction_payment_responses', [
            'transaction_id' => $transaction->id,
        ]);
        $this->assertSame(IntegrationLog::STATUS_FAILED, IntegrationLog::query()->sole()->status);
    }

    public function test_midtrans_webhook_metadata_contains_qris_without_signature(): void
    {
        $transaction = $this->createTransaction();
        $settings = $this->mockSettings();
        $payload = [
            'order_id' => $transaction->uuid,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => (string) (int) round($transaction->total_amount),
            'signature_key' => hash('sha512', $transaction->uuid.'200'.(int) round($transaction->total_amount).'SB-Mid-server-test-key'),
            'payment_type' => 'qris',
            'transaction_id' => 'midtrans-transaction-789',
        ];

        $result = (new MidtransGateway($settings))->handleWebhook($payload);

        $this->assertTrue($result->success);
        $this->assertSame('qris', $result->metadata['payment_channel']);
        $this->assertSame('qris', $result->metadata['payment_response']['payment_type']);
        $this->assertArrayNotHasKey('signature_key', $result->metadata['payment_response']);
    }

    public function test_get_payment_status_exception_returns_failure_and_logs_failed(): void
    {
        $this->mockTransactionStatus()->shouldReceive('status')->andThrow(new \Exception('Order not found', 404));
        $settings = $this->mockSettings();

        $status = (new MidtransGateway($settings))->getPaymentStatus('missing-uuid');

        $this->assertSame('not_found', $status->status);
        $this->assertSame('Order not found', $status->errorMessage);

        $log = IntegrationLog::query()->sole();
        $this->assertSame(IntegrationLog::STATUS_FAILED, $log->status);
        $this->assertSame(404, $log->status_code);
        $this->assertSame(\Exception::class, $log->error_class);
        $this->assertNull($log->subject_type);
    }

    public function test_payment_logs_inherit_the_active_correlation_id(): void
    {
        Correlation::set('abc-123-def');
        $transaction = $this->createTransaction();
        $this->mockSnapToken('snap-token-456');
        $settings = $this->mockSettings();

        (new MidtransGateway($settings))->createPayment($transaction);

        $this->assertSame('abc-123-def', IntegrationLog::query()->sole()->correlation_id);
    }

    public function test_resume_cancels_unstarted_snap_and_logs_new_order_id(): void
    {
        $transaction = $this->createTransaction();
        $transaction->update(['payment_type' => 'qris']);
        $attempt = $transaction->midtransPaymentAttempts()->create([
            'order_id' => $transaction->uuid,
            'mode' => 'sandbox',
            'snap_token' => 'old-token',
        ]);
        $this->mockTransactionStatus()->shouldReceive('status')->with($attempt->order_id)
            ->andThrow(new \Exception('Not found', 404));
        Http::fake(['https://app.sandbox.midtrans.com/snap/v1/transactions/old-token/cancel' => Http::response([
            'canceled_at' => now()->toIso8601String(),
        ])]);
        $this->mockSnapToken()->shouldReceive('getSnapToken')->once()->withArgs(
            fn (array $payload): bool => $payload['transaction_details']['order_id'] !== $transaction->uuid,
        )->andReturn('replacement-token');
        $this->useMidtransGateway();

        $this->actingAs($transaction->customer, 'customer')
            ->postJson(route('frontend.orders.pay', $transaction->uuid))
            ->assertOk()->assertJsonPath('payment.snap_token', 'replacement-token');

        $replacement = $transaction->midtransPaymentAttempts()->latest('id')->firstOrFail();
        $this->assertNotSame($transaction->uuid, $replacement->order_id);
        $this->assertNotNull($attempt->fresh()->closed_at);
        $this->assertNull($transaction->fresh()->payment_type);
        $this->assertSame('replacement-token', $replacement->snap_token);
        $this->assertNotSame('replacement-token', $replacement->getRawOriginal('snap_token'));
        $log = IntegrationLog::query()->where('endpoint', 'Snap::getSnapToken')->sole();
        $this->assertSame($replacement->order_id, $log->request_body['transaction_details']['order_id']);
        $this->assertSame($transaction->id, $log->subject_id);
    }

    public function test_resume_expires_pending_payment_and_keeps_failed_replacement_traceable(): void
    {
        $transaction = $this->createTransaction();
        $previous = $transaction->midtransPaymentAttempts()->create([
            'order_id' => $transaction->uuid,
            'mode' => 'sandbox',
        ]);
        $status = $this->mockTransactionStatus();
        $status->shouldReceive('status')->with($transaction->uuid)->andReturn(
            (object) ['order_id' => $transaction->uuid, 'transaction_status' => 'pending', 'gross_amount' => $transaction->total_amount],
            (object) ['order_id' => $transaction->uuid, 'transaction_status' => 'pending', 'gross_amount' => $transaction->total_amount],
            (object) ['order_id' => $transaction->uuid, 'transaction_status' => 'expire', 'gross_amount' => $transaction->total_amount],
        );
        $status->shouldReceive('expire')->once()->with($transaction->uuid)->andReturn((object) ['status_code' => '200']);
        $this->mockSnapToken()->shouldReceive('getSnapToken')->once()->andThrow(new \Exception('Timed out'));
        $this->useMidtransGateway();

        $this->actingAs($transaction->customer, 'customer')
            ->postJson(route('frontend.orders.pay', $transaction->uuid))
            ->assertBadRequest()->assertJsonPath('error', __('messages.error.midtrans_resume_unavailable'));

        $replacement = $transaction->midtransPaymentAttempts()->latest('id')->firstOrFail();
        $this->assertNotSame($transaction->uuid, $replacement->order_id);
        $this->assertNotNull($previous->fresh()->closed_at);
        $this->assertNull($replacement->closed_at);
        $this->assertNull($replacement->snap_token);
        $log = IntegrationLog::query()->where('endpoint', 'Snap::getSnapToken')->sole();
        $this->assertSame($replacement->order_id, $log->request_body['transaction_details']['order_id']);
        $this->assertSame(IntegrationLog::STATUS_FAILED, $log->status);

        $status->shouldReceive('status')->with($replacement->order_id)->andThrow(new \Exception('Not found', 404));
        $this->postJson(route('frontend.orders.pay', $transaction->uuid))->assertBadRequest();
        $this->assertCount(2, $transaction->midtransPaymentAttempts);
    }

    public function test_resume_reconciles_a_successful_payment_without_rotating(): void
    {
        $transaction = $this->createTransaction();
        $this->mockTransactionStatus()->shouldReceive('status')->once()->with($transaction->uuid)->andReturn((object) [
            'order_id' => $transaction->uuid,
            'transaction_status' => 'settlement',
            'gross_amount' => $transaction->total_amount,
        ]);
        $this->mockSnapToken()->shouldNotReceive('getSnapToken');
        $this->useMidtransGateway();

        $this->actingAs($transaction->customer, 'customer')
            ->postJson(route('frontend.orders.pay', $transaction->uuid))
            ->assertBadRequest();

        $this->assertSame(TransactionBillingStatus::paid, $transaction->fresh()->billing_status);
        $this->assertSame($transaction->uuid, $transaction->midtransPaymentAttempts()->sole()->order_id);
    }

    public function test_resume_recovers_a_legacy_token_from_the_matching_integration_log(): void
    {
        $transaction = $this->createTransaction();
        $snap = $this->mockSnapToken();
        $snap->shouldReceive('getSnapToken')->once()->andReturn('legacy-token');
        $snap->shouldReceive('getSnapToken')->once()->andReturn('new-token');
        $this->useMidtransGateway();
        $gateway = $this->app->make(PaymentGatewayService::class);
        $this->assertTrue($gateway->createPayment($transaction)->success);
        IntegrationLog::query()->where('endpoint', 'Snap::getSnapToken')->sole()
            ->update(['response_body' => ['snap_token' => 'legacy-token']]);
        $transaction->midtransPaymentAttempts()->delete();

        $this->mockTransactionStatus()->shouldReceive('status')->with($transaction->uuid)
            ->andThrow(new \Exception('Not found', 404));
        Http::fake(['https://app.sandbox.midtrans.com/snap/v1/transactions/legacy-token/cancel' => Http::response([
            'canceled_at' => now()->toIso8601String(),
        ])]);

        $this->actingAs($transaction->customer, 'customer')
            ->postJson(route('frontend.orders.pay', $transaction->uuid))->assertOk();

        $this->assertNotNull($transaction->midtransPaymentAttempts()->where('order_id', $transaction->uuid)->firstOrFail()->closed_at);
        $this->assertNotSame($transaction->uuid, $transaction->midtransOrderId());
    }

    public function test_resume_without_proof_of_closure_does_not_create_another_attempt(): void
    {
        $transaction = $this->createTransaction();
        $this->mockTransactionStatus()->shouldReceive('status')->with($transaction->uuid)
            ->andThrow(new \Exception('Not found', 404));
        $this->mockSnapToken()->shouldNotReceive('getSnapToken');
        Http::fake();
        $this->useMidtransGateway();

        $this->actingAs($transaction->customer, 'customer')
            ->postJson(route('frontend.orders.pay', $transaction->uuid))
            ->assertBadRequest()->assertJsonPath('error', __('messages.error.midtrans_resume_unavailable'));

        $this->assertSame($transaction->uuid, $transaction->midtransPaymentAttempts()->sole()->order_id);
        Http::assertNothingSent();
    }

    public function test_held_resume_lock_prevents_a_second_attempt(): void
    {
        $transaction = $this->createTransaction();
        $this->useMidtransGateway();
        $this->mockSnapToken()->shouldNotReceive('getSnapToken');
        $lock = Cache::store('redis')->lock('midtrans-resume:'.$transaction->uuid, 10);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($transaction->customer, 'customer')
                ->postJson(route('frontend.orders.pay', $transaction->uuid))
                ->assertBadRequest();
        } finally {
            $lock->release();
        }

        $this->assertCount(0, $transaction->midtransPaymentAttempts);
    }

    public function test_old_expiry_webhook_does_not_cancel_order_with_a_replacement(): void
    {
        $transaction = $this->createTransaction();
        $replacement = $transaction->midtransPaymentAttempts()->create([
            'order_id' => (string) Str::uuid(),
            'mode' => 'sandbox',
        ]);
        $this->useMidtransGateway();

        foreach ([$transaction->uuid => 'expire', $replacement->order_id => 'settlement'] as $orderId => $status) {
            $amount = (string) $transaction->total_amount;
            $this->postJson(route('frontend.webhooks.payment', 'midtrans'), [
                'order_id' => $orderId,
                'status_code' => '200',
                'gross_amount' => $amount,
                'transaction_status' => $status,
                'signature_key' => hash('sha512', $orderId.'200'.$amount.'SB-Mid-server-test-key'),
            ])->assertOk();

            $expected = $status === 'expire' ? TransactionBillingStatus::pending : TransactionBillingStatus::paid;
            $this->assertSame($expected, $transaction->fresh()->billing_status);
        }

        $this->assertSame(
            $transaction->id,
            IntegrationLog::query()->where('request_body->order_id', $replacement->order_id)->sole()->subject_id,
        );
    }

    public function test_filament_shows_the_current_and_historical_midtrans_order_ids(): void
    {
        $transaction = $this->createTransaction();
        $transaction->midtransPaymentAttempts()->create([
            'order_id' => $transaction->uuid,
            'mode' => 'sandbox',
        ]);
        $replacement = $transaction->midtransPaymentAttempts()->create([
            'order_id' => (string) Str::uuid(),
            'mode' => 'sandbox',
            'snap_token' => 'admin-must-not-see-this-token',
        ]);
        $olderLog = $this->createMidtransLog($transaction, ['order_id' => $replacement->order_id]);
        $replacementLog = $this->createMidtransLog($transaction, [
            'transaction_details' => ['order_id' => $replacement->order_id],
        ]);
        $originalLog = $this->createMidtransLog($transaction, ['order_id' => $transaction->uuid]);
        $otherTransaction = (new Transaction)->forceFill(['id' => $transaction->id + 1]);
        $unrelatedLogs = [
            $this->createMidtransLog($transaction, ['order_id' => $replacement->order_id], 'other'),
            $this->createMidtransLog($otherTransaction, ['order_id' => $replacement->order_id]),
            $this->createMidtransLog($transaction, ['order_id' => $replacement->order_id.'-other']),
        ];

        $this->actingAs(User::factory()->create(['is_super_user' => true]));

        $page = Livewire::test(ViewTransaction::class, ['record' => $transaction->getRouteKey()])
            ->assertSeeInOrder([
                __('admin/transaction-resource.entries.order_status'),
                __('admin/transaction-resource.sections.payment_summary'),
                __('admin/transaction-resource.entries.billing_status'),
                __('admin/transaction-resource.sections.products'),
                __('admin/transaction-resource.sections.midtrans_history'),
                $replacement->order_id,
                $transaction->uuid,
            ])
            ->assertSeeInOrder([
                __('admin/transaction-resource.sections.shipping_information'),
                __('admin/transaction-resource.entries.shipping_address'),
                'Jl. Rumah No. 2',
                __('admin/transaction-resource.entries.recipient_name'),
                $transaction->address->name,
                __('admin/transaction-resource.entries.recipient_phone'),
                $transaction->address->phone,
            ])
            ->assertDontSee('admin-must-not-see-this-token');

        foreach ([$replacementLog, $originalLog] as $log) {
            $page->assertSee('href="'.IntegrationLogResource::getUrl('view', ['record' => $log]).'"', escape: false);
        }

        foreach ([$olderLog, ...$unrelatedLogs] as $log) {
            $page->assertDontSee('href="'.IntegrationLogResource::getUrl('view', ['record' => $log]).'"', escape: false);
        }
    }

    public function test_filament_shows_missing_logs_for_legacy_midtrans_orders_only(): void
    {
        $transaction = $this->createTransaction(false);
        $this->actingAs(User::factory()->create(['is_super_user' => true]));

        Livewire::test(ViewTransaction::class, ['record' => $transaction->getRouteKey()])
            ->assertSeeInOrder([
                __('admin/transaction-resource.sections.midtrans_history'),
                $transaction->uuid,
                __('admin/transaction-resource.midtrans_history.log_unavailable'),
            ]);

        $transaction->update(['payment_method' => 'balance']);

        Livewire::test(ViewTransaction::class, ['record' => $transaction->getRouteKey()])
            ->assertDontSee(__('admin/transaction-resource.sections.midtrans_history'));
    }

    public function test_filament_shows_midtrans_id_without_exposing_log_links_to_unauthorized_users(): void
    {
        $transaction = $this->createTransaction(false);
        $log = $this->createMidtransLog($transaction, ['order_id' => $transaction->uuid]);
        $user = User::factory()->create(['is_super_user' => false]);
        $user->givePermissionTo(Permission::findOrCreate('View:Transaction', 'web'));
        $this->actingAs($user);

        Livewire::test(ViewTransaction::class, ['record' => $transaction->getRouteKey()])
            ->assertSee($transaction->uuid)
            ->assertSee(__('admin/transaction-resource.midtrans_history.log_denied'))
            ->assertDontSee(IntegrationLogResource::getUrl('view', ['record' => $log]));

        $user->givePermissionTo(Permission::findOrCreate('View:IntegrationLogs', 'web'));

        Livewire::test(ViewTransaction::class, ['record' => $transaction->getRouteKey()])
            ->assertSee(IntegrationLogResource::getUrl('view', ['record' => $log]))
            ->assertDontSee(__('admin/transaction-resource.midtrans_history.log_denied'));
    }

    private function createMidtransLog(Transaction $transaction, array $body, string $provider = 'midtrans'): IntegrationLog
    {
        return IntegrationLog::query()->create([
            'direction' => IntegrationLog::DIRECTION_OUTBOUND,
            'provider' => $provider,
            'type' => IntegrationLog::TYPE_API,
            'endpoint' => 'test-payment',
            'started_at' => now(),
            'status' => IntegrationLog::STATUS_SUCCESS,
            'correlation_id' => (string) Str::uuid(),
            'request_body' => $body,
            'subject_type' => $transaction->getMorphClass(),
            'subject_id' => $transaction->getKey(),
        ]);
    }

    public function test_verified_midtrans_bank_transfer_persists_bank_specific_payment_type(): void
    {
        $transaction = $this->createTransaction();
        $amount = (string) $transaction->total_amount;
        $this->useMidtransGateway();

        $this->postJson(route('frontend.webhooks.payment', 'midtrans'), [
            'order_id' => $transaction->uuid,
            'status_code' => '201',
            'gross_amount' => $amount,
            'payment_type' => 'bank_transfer',
            'va_numbers' => [['bank' => 'bca', 'va_number' => '1234567890']],
            'transaction_status' => 'pending',
            'signature_key' => hash('sha512', $transaction->uuid.'201'.$amount.'SB-Mid-server-test-key'),
        ])->assertOk();

        $this->assertSame('bca_va', $transaction->fresh()->payment_type);
        $this->assertSame('bca_va', $transaction->paymentResponses()->sole()->payment_channel);
    }

    private function useMidtransGateway(): void
    {
        $settings = $this->mockSettings();
        $settings->active_gateway = 'midtrans';
        $settings->shouldReceive('isActiveAndConfigured')->with('midtrans')->andReturn(true);
        $this->app->instance(PaymentGatewaySettings::class, $settings);
    }

    private function mockSnapToken(?string $token = null): Mockery\LegacyMockInterface
    {
        $mock = Mockery::mock('overload:Midtrans\Snap');

        if ($token !== null) {
            $mock->shouldReceive('getSnapToken')->andReturn($token);
        }

        return $mock;
    }

    private function mockTransactionStatus(): Mockery\LegacyMockInterface
    {
        return Mockery::mock('overload:Midtrans\Transaction');
    }

    private function mockSettings(): PaymentGatewaySettings
    {
        $settings = Mockery::mock(PaymentGatewaySettings::class);
        $settings->shouldReceive('getActiveGatewayCredentials')->andReturn([
            'server_key' => 'SB-Mid-server-test-key',
            'client_key' => 'SB-Mid-client-test-key',
            'merchant_id' => 'G-test',
            'mode' => 'sandbox',
            'supported_currencies' => ['IDR'],
            'channels' => [],
        ]);
        $settings->shouldReceive('getSupportedCurrencies')->andReturn(['IDR']);
        $settings->shouldReceive('isConfigured')->andReturn(true);

        return $settings;
    }

    private function createTransaction(bool $withProduct = true): Transaction
    {
        $customer = Customer::query()->create([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'customer-'.Str::uuid().'@example.test',
            'password' => bcrypt('password'),
            'credit_limit' => 1_000_000,
            'is_active' => 'active',
        ]);
        $address = $this->createAddress($customer);

        $warehouse = null;
        $product = null;
        if ($withProduct) {
            $warehouse = Warehouse::query()->create([
                'name' => 'Gudang Utama',
                'sub_district_id' => $address->sub_district_id,
                'province_id' => null,
                'district_id' => null,
                'village_id' => null,
                'address' => 'Jl. Gudang No. 1',
                'contact_name' => 'Admin',
                'contact_phone' => '081111111111',
                'postal_code' => '12110',
                'courier' => 'JNE,TIKI,POS',
                'description' => 'Warehouse utama untuk pengujian',
                'is_active' => true,
            ]);
            $product = Product::factory()->create([
                'price' => 100_000,
                'sale_price' => null,
                'warehouse_id' => $warehouse->id,
            ]);
        }

        $transaction = Transaction::query()->create([
            'customer_id' => $customer->id,
            'customer_address_id' => $address->id,
            'weight' => 500,
            'shipping_cost' => 0,
            'cod' => false,
            'cod_fee' => 0,
            'payment_method' => 'midtrans',
            'payment_type' => null,
            'billing_status' => TransactionBillingStatus::pending,
            'status' => TransactionStatus::packed,
            'timelimit' => now()->addDay(),
        ]);

        if ($withProduct) {
            $transaction->products()->create([
                'customer_id' => $customer->id,
                'is_digital' => false,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'quantity' => 1,
                'price' => 100_000,
                'discount' => 0,
                'line_subtotal' => 100_000,
                'description' => null,
            ]);
        }

        return $transaction;
    }

    private function createAddress(Customer $customer): CustomerAddress
    {
        $countryId = DB::table('countries')->insertGetId(['iso' => 'ID', 'iso3' => 'IDN', 'name' => 'Indonesia', 'created_at' => now(), 'updated_at' => now()]);
        $provinceId = DB::table('provinces')->insertGetId(['country_id' => $countryId, 'name' => 'DKI Jakarta', 'rajaongkir' => '31', 'created_at' => now(), 'updated_at' => now()]);
        $districtId = DB::table('districts')->insertGetId(['province_id' => $provinceId, 'type' => 'Kota', 'name' => 'Jakarta Selatan', 'rajaongkir' => '3174', 'postal_code' => '12110', 'created_at' => now(), 'updated_at' => now()]);
        $subDistrictId = DB::table('sub_districts')->insertGetId(['district_id' => $districtId, 'name' => 'Kebayoran Baru', 'rajaongkir' => '3174010', 'postal_code' => '12110', 'created_at' => now(), 'updated_at' => now()]);
        $villageId = DB::table('villages')->insertGetId(['sub_district_id' => $subDistrictId, 'name' => 'Senayan', 'postal_code' => '12110', 'rajaongkir' => '3174010001', 'apicoid_code' => 'V001', 'created_at' => now(), 'updated_at' => now()]);

        return CustomerAddress::query()->create([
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

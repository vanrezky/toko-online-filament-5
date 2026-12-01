<?php

namespace App\Services\Gateways;

use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Models\MidtransPaymentAttempt;
use App\Models\Transaction;
use App\Modules\Platform\Integration\Models\IntegrationLog;
use App\Modules\Platform\Integration\Services\IntegrationLogService;
use App\Modules\Platform\Integration\Support\IntegrationLogSanitizer;
use App\Services\Gateways\Contracts\PaymentGatewayInterface;
use App\Services\Gateways\DTOs\PaymentResponse;
use App\Services\Gateways\DTOs\PaymentStatus;
use App\Services\Gateways\DTOs\WebhookResult;
use App\Settings\PaymentGatewaySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction as MidtransTransaction;

class MidtransGateway implements PaymentGatewayInterface
{
    protected array $config = [];

    public function __construct(protected PaymentGatewaySettings $settings)
    {
        $this->loadConfig();
    }

    protected function loadConfig(): void
    {
        $creds = $this->settings->getActiveGatewayCredentials();

        if (! $creds) {
            Log::warning('Midtrans: No active gateway credentials found');

            return;
        }

        $serverKey = $creds['server_key'] ?? null;
        $clientKey = $creds['client_key'] ?? null;

        if (! $serverKey || ! $clientKey) {
            Log::warning('Midtrans: Server key or client key is empty', [
                'has_server_key' => ! empty($serverKey),
                'has_client_key' => ! empty($clientKey),
                'mode' => $creds['mode'] ?? 'sandbox',
            ]);
        }

        Config::$serverKey = $serverKey;
        Config::$clientKey = $clientKey;
        Config::$isProduction = ($creds['mode'] ?? 'sandbox') === 'production';
        Config::$isSanitized = true;
        Config::$is3ds = true;
        Config::$curlOptions[CURLOPT_HTTPHEADER] ??= [];
        Config::$curlOptions[CURLOPT_CONNECTTIMEOUT] = 5;
        Config::$curlOptions[CURLOPT_TIMEOUT] = 10;

        $this->config = $creds;
    }

    public function getAlias(): string
    {
        return 'midtrans';
    }

    public function getName(): string
    {
        return 'Midtrans';
    }

    public function isConfigured(): bool
    {
        $creds = $this->settings->getActiveGatewayCredentials();

        if (! $creds) {
            return false;
        }

        return ! empty($creds['server_key']) && ! empty($creds['client_key']);
    }

    public function getSupportedCurrencies(): array
    {
        return $this->settings->getSupportedCurrencies('midtrans');
    }

    public function mode(): string
    {
        return Config::$isProduction ? 'production' : 'sandbox';
    }

    public function createPayment(Transaction $transaction, array $params = []): PaymentResponse
    {
        if (! $this->isConfigured()) {
            return new PaymentResponse(
                success: false,
                transactionId: null,
                paymentUrl: null,
                errorMessage: 'Midtrans is not configured properly'
            );
        }

        $logger = app(IntegrationLogService::class);
        $integrationLog = null;

        try {
            // Ensure products and their related product info are loaded
            $transaction->loadMissing(['products.product', 'customer', 'vouchers']);

            $timelimit = $transaction->timelimit?->utc();

            $remainingMinutes = $timelimit
                ? (int) ceil(max(0, Carbon::now('UTC')->diffInSeconds($timelimit, false)) / 60)
                : 0;

            if ($remainingMinutes < 5) {
                throw new \RuntimeException('Midtrans payment cannot be started because the transaction time limit is less than five minutes away.');
            }

            $itemDetails = [];
            $totalAmount = 0;
            $remainingProductDiscount = (float) $transaction->vouchers
                ->where('voucher_type', 'product')
                ->sum('discount_amount');

            foreach ($transaction->products as $item) {
                $price = (int) $item->price;
                $discount = (int) $item->discount;
                $netPrice = $price - $discount;
                $quantity = (int) $item->quantity;

                // Split quantities so a rounded fixed voucher discount stays exact.
                for ($unit = 1; $unit <= $quantity; $unit++) {
                    $unitDiscount = min($remainingProductDiscount, $netPrice);
                    $unitPrice = (int) round($netPrice - $unitDiscount, 0, PHP_ROUND_HALF_UP);
                    $remainingProductDiscount -= $unitDiscount;
                    $itemDetails[] = [
                        'id' => ($item->product?->uuid ?? $item->id).'-'.$unit,
                        'price' => $unitPrice,
                        'quantity' => 1,
                        'name' => Str::substr(
                            $item->product_name ?? $item->product?->name ?? ('Product #'.$item->product_id),
                            0,
                            50,
                        ),
                    ];
                    $totalAmount += $unitPrice;
                }
            }

            if ($transaction->shipping_cost > 0) {
                $shippingDiscount = (float) $transaction->vouchers
                    ->where('voucher_type', 'shipping')
                    ->sum('discount_amount');
                $shippingPrice = max(0, (int) $transaction->shipping_cost - (int) $shippingDiscount);
                $itemDetails[] = [
                    'id' => 'shipping',
                    'price' => $shippingPrice,
                    'quantity' => 1,
                    'name' => 'Shipping Cost',
                ];
                $totalAmount += $shippingPrice;
            }

            if ($transaction->cod_fee > 0) {
                $itemDetails[] = [
                    'id' => 'cod_fee',
                    'price' => (int) $transaction->cod_fee,
                    'quantity' => 1,
                    'name' => 'COD Fee',
                ];
                $totalAmount += $transaction->cod_fee;
            }

            $grossAmount = (int) $totalAmount;
            $orderId = $params['midtrans_order_id'] ?? $transaction->uuid;
            $transactionDetails = [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ];

            $customerDetails = [];
            $customer = $transaction->customer;
            if ($customer) {
                $customerDetails = [
                    'first_name' => $customer->name ?? 'Customer',
                    'email' => $customer->email ?? '',
                    'phone' => $customer->phone ?? '',
                ];
            }

            $payload = [
                'transaction_details' => $transactionDetails,
                'item_details' => $itemDetails,
                'customer_details' => $customerDetails,
            ];

            $payload['expiry'] = [
                'start_time' => Carbon::now('Asia/Jakarta')->format('Y-m-d H:i:s O'),
                'unit' => 'minute',
                'duration' => $remainingMinutes,
            ];
            $payload['page_expiry'] = [
                'unit' => 'minute',
                'duration' => $remainingMinutes,
            ];

            $expectedTotal = (int) round($transaction->total_amount);
            if ($grossAmount !== $expectedTotal || $grossAmount <= 0) {
                throw new \RuntimeException('Midtrans payment total does not match the transaction total.');
            }

            if (! empty($this->config['channels'])) {
                $payload['enabled_payments'] = array_values($this->config['channels']);
            }

            if (isset($params['callback_url'])) {
                $payload['gopay'] = [
                    'callback_url' => $params['callback_url'],
                ];
            }

            $paymentReturnUrl = route('frontend.orders.payment-return', [
                'transaction' => $transaction->uuid,
            ]);
            $payload['callbacks'] = [
                'finish' => $paymentReturnUrl,
                'unfinish' => $paymentReturnUrl,
                'error' => $paymentReturnUrl,
            ];

            Log::info('Midtrans: Creating Snap token', [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
                'mode' => Config::$isProduction ? 'production' : 'sandbox',
                'has_server_key' => ! empty(Config::$serverKey),
            ]);

            $attempt = DB::transaction(function () use ($transaction, $orderId): MidtransPaymentAttempt {
                $locked = Transaction::query()->lockForUpdate()->findOrFail($transaction->id);
                if ($orderId !== $locked->uuid && ($locked->billing_status !== TransactionBillingStatus::pending
                    || $locked->status !== TransactionStatus::packed)) {
                    throw new \RuntimeException('The order is no longer eligible for payment.');
                }

                $attempt = $locked->midtransPaymentAttempts()->firstOrCreate(
                    ['order_id' => $orderId],
                    ['mode' => $this->mode()],
                );

                if ($orderId !== $locked->uuid && $attempt->wasRecentlyCreated && $locked->payment_type !== null) {
                    $locked->update(['payment_type' => null]);
                }

                return $attempt;
            });

            $integrationLog = $logger->start([
                'direction' => IntegrationLog::DIRECTION_OUTBOUND,
                'provider' => 'midtrans',
                'type' => IntegrationLog::TYPE_API,
                'method' => 'POST',
                'url' => $this->snapBaseUrl().'/snap/v1/transactions',
                'endpoint' => 'Snap::getSnapToken',
                'request_body' => $payload,
                'subject' => $transaction,
            ]);

            $snapToken = Snap::getSnapToken($payload);
            $attempt->update(['snap_token' => $snapToken]);

            $logger->finish($integrationLog, [
                'status' => IntegrationLog::STATUS_SUCCESS,
                'status_code' => 200,
                'response_body' => ['order_id' => $orderId],
            ]);

            $paymentUrl = Config::$isProduction
                ? "https://app.midtrans.com/snap/v2/vtweb/{$snapToken}"
                : "https://app.sandbox.midtrans.com/snap/v2/vtweb/{$snapToken}";

            return new PaymentResponse(
                success: true,
                transactionId: $orderId,
                paymentUrl: $paymentUrl,
                errorMessage: null,
                metadata: [
                    'snap_token' => $snapToken,
                    'client_key' => Config::$clientKey,
                    'mode' => Config::$isProduction ? 'production' : 'sandbox',
                ]
            );
        } catch (\Exception $e) {
            $logger->fail($integrationLog, $e);

            Log::error('Midtrans payment creation failed', [
                'transaction_id' => $transaction->uuid,
                'error' => $e->getMessage(),
                'mode' => Config::$isProduction ? 'production' : 'sandbox',
                'has_server_key' => ! empty(Config::$serverKey),
            ]);

            return new PaymentResponse(
                success: false,
                transactionId: null,
                paymentUrl: null,
                errorMessage: $e->getMessage()
            );
        }
    }

    public function closeAttempt(Transaction $transaction, MidtransPaymentAttempt $attempt): bool
    {
        if ($attempt->mode !== $this->mode()) {
            return false;
        }

        $status = $this->getPaymentStatus($attempt->order_id);
        if ($status->transactionId !== $attempt->order_id) {
            return false;
        }

        if (in_array($status->status, ['expired', 'cancelled'], true)) {
            return true;
        }

        if (! in_array($status->status, ['pending', 'not_found', 'failed'], true)) {
            return false;
        }

        $expirePayment = $status->status === 'pending';
        if (! $expirePayment && ! $attempt->snap_token) {
            return false;
        }

        $logger = app(IntegrationLogService::class);
        $snapEndpoint = '/snap/v1/transactions/{token}/cancel';
        $coreEndpoint = '/v2/'.rawurlencode($attempt->order_id).'/expire';
        $log = $logger->start([
            'direction' => IntegrationLog::DIRECTION_OUTBOUND,
            'provider' => 'midtrans',
            'type' => IntegrationLog::TYPE_API,
            'method' => 'POST',
            'url' => $expirePayment ? $this->apiBaseUrl().$coreEndpoint : $this->snapBaseUrl().$snapEndpoint,
            'endpoint' => $expirePayment ? $coreEndpoint : $snapEndpoint,
            'request_body' => ['order_id' => $attempt->order_id],
            'subject' => $transaction,
        ]);

        try {
            if ($expirePayment) {
                MidtransTransaction::expire($attempt->order_id);
                $confirmed = $this->getPaymentStatus($attempt->order_id);
                $closed = $confirmed->transactionId === $attempt->order_id
                    && in_array($confirmed->status, ['expired', 'cancelled'], true);
                $statusCode = 200;
            } else {
                $response = Http::withBasicAuth(Config::$serverKey, '')
                    ->acceptJson()
                    ->timeout(10)
                    ->send('POST', $this->snapBaseUrl().str_replace('{token}', rawurlencode($attempt->snap_token), $snapEndpoint));
                $statusCode = $response->status();
                $closed = ($response->successful() && filled($response->json('canceled_at')))
                    || in_array('token already canceled', (array) $response->json('error_messages'), true);
            }

            $logger->finish($log, [
                'status' => $closed ? IntegrationLog::STATUS_SUCCESS : IntegrationLog::STATUS_FAILED,
                'status_code' => $statusCode,
                'response_body' => ['closed' => $closed],
            ]);

            return $closed;
        } catch (\Exception $exception) {
            $logger->fail($log, $exception);

            return false;
        }
    }

    public function getPaymentStatus(string $transactionId): PaymentStatus
    {
        $logger = app(IntegrationLogService::class);
        $integrationLog = $logger->start([
            'direction' => IntegrationLog::DIRECTION_OUTBOUND,
            'provider' => 'midtrans',
            'type' => IntegrationLog::TYPE_API,
            'method' => 'GET',
            'url' => $this->apiBaseUrl().'/v2/'.$transactionId.'/status',
            'endpoint' => 'Transaction::status',
            'request_body' => ['order_id' => $transactionId],
            'subject' => Transaction::forMidtransOrderId($transactionId)->first(),
        ]);

        try {
            $result = MidtransTransaction::status($transactionId);
            $response = $this->sanitizePaymentResponse($this->resultToArray($result));

            $logger->finish($integrationLog, [
                'status' => IntegrationLog::STATUS_SUCCESS,
                'status_code' => 200,
                'response_body' => $response,
            ]);

            $status = $this->mapStatus($result->transaction_status ?? 'unknown');
            if ($status === 'success' && ! in_array($result->fraud_status ?? 'accept', ['accept', ''], true)) {
                $status = 'unknown';
            }

            return new PaymentStatus(
                status: $status,
                transactionId: $result->order_id ?? $transactionId,
                amount: (float) ($result->gross_amount ?? 0),
                currency: $result->currency ?? 'IDR',
                errorMessage: null,
                metadata: [
                    'payment_channel' => $this->paymentChannel($response),
                    'payment_response' => $response,
                ],
            );
        } catch (\Exception $e) {
            $status = (int) $e->getCode() === 404 ? 'not_found' : 'unknown';

            $logger->fail($integrationLog, $e, $status === 'not_found' ? 404 : null);

            Log::{$status === 'not_found' ? 'warning' : 'error'}('Midtrans status check failed', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
                'status' => $status,
            ]);

            return new PaymentStatus(
                status: $status,
                transactionId: $transactionId,
                amount: null,
                currency: null,
                errorMessage: $e->getMessage()
            );
        }
    }

    public function handleWebhook(array $payload): WebhookResult
    {
        try {
            $transactionId = $payload['order_id'] ?? null;
            $status = $payload['transaction_status'] ?? null;
            $statusCode = $payload['status_code'] ?? null;
            $grossAmount = $payload['gross_amount'] ?? null;
            $signatureKey = $payload['signature_key'] ?? null;

            if (! $transactionId || ! $status) {
                return new WebhookResult(
                    success: false,
                    action: WebhookResult::ACTION_IGNORE,
                    message: 'Invalid webhook payload'
                );
            }

            $creds = $this->settings->getActiveGatewayCredentials();
            $serverKey = $creds['server_key'] ?? '';

            // Midtrans signature: SHA512(order_id + status_code + gross_amount + server_key)
            $signature = hash('sha512', $transactionId.$statusCode.$grossAmount.$serverKey);

            if (! $signatureKey || ! hash_equals($signature, (string) $signatureKey)) {
                Log::warning('Midtrans webhook signature mismatch', [
                    'transaction_id' => $transactionId,
                ]);

                return new WebhookResult(
                    success: false,
                    action: WebhookResult::ACTION_REJECT,
                    message: 'Invalid signature'
                );
            }

            $response = $this->sanitizePaymentResponse($payload);

            return new WebhookResult(
                success: true,
                action: WebhookResult::ACTION_PROCESS,
                message: 'Webhook processed successfully',
                transactionId: $transactionId,
                status: $this->mapStatus($status),
                metadata: [
                    'gross_amount' => (int) round((float) $grossAmount),
                    'status_code' => (string) $statusCode,
                    'fraud_status' => strtolower((string) ($payload['fraud_status'] ?? 'accept')),
                    'payment_channel' => $this->paymentChannel($response),
                    'payment_response' => $response,
                ]
            );
        } catch (\Exception $e) {
            Log::error('Midtrans webhook handling failed', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);

            return new WebhookResult(
                success: false,
                action: WebhookResult::ACTION_IGNORE,
                message: $e->getMessage()
            );
        }
    }

    protected function mapStatus(string $midtransStatus): string
    {
        return match ($midtransStatus) {
            'capture', 'settlement' => 'success',
            'pending' => 'pending',
            'deny', 'reject' => 'failed',
            'expire' => 'expired',
            'cancel' => 'cancelled',
            default => 'unknown',
        };
    }

    private function snapBaseUrl(): string
    {
        return Config::$isProduction
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';
    }

    private function apiBaseUrl(): string
    {
        return Config::$isProduction
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }

    private function resultToArray(mixed $result): array
    {
        if (is_array($result)) {
            return $result;
        }

        return json_decode((string) json_encode($result), true) ?: [];
    }

    private function paymentChannel(array $response): ?string
    {
        $channel = strtolower((string) ($response['payment_type'] ?? ''));
        if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $channel)) {
            return null;
        }

        if ($channel !== 'bank_transfer') {
            return $channel;
        }

        $bank = strtolower((string) ($response['va_numbers'][0]['bank'] ?? $response['bank'] ?? ''));
        if ($bank === '' && filled($response['permata_va_number'] ?? null)) {
            $bank = 'permata';
        }

        return preg_match('/^[a-z][a-z0-9_]{0,60}$/D', $bank) ? $bank.'_va' : $channel;
    }

    private function sanitizePaymentResponse(array $response): array
    {
        unset($response['signature_key']);

        return app(IntegrationLogSanitizer::class)->captureBody($response)['value'] ?? [];
    }
}

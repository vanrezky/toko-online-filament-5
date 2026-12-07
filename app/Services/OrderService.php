<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Models\Customer;
use App\Models\Transaction;
use App\Modules\Platform\Integration\Models\IntegrationLog;
use App\Repositories\OrderRepository;
use App\Services\Gateways\DTOs\PaymentResponse;
use App\Services\Gateways\DTOs\PaymentStatus;
use App\Services\Gateways\MidtransGateway;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OrderService
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly CartService $cartService,
        private readonly PaymentGatewayService $paymentGatewayService,
        private readonly TransactionCancellationService $transactionCancellationService,
    ) {}

    public function paginate(Customer $customer, string $status, int $perPage): LengthAwarePaginator
    {
        return $this->orderRepository->paginateForCustomer($customer, $status, $perPage);
    }

    public function prepareForShow(Transaction $transaction): Transaction
    {
        return $this->orderRepository->loadForShow($transaction);
    }

    public function initiatePayment(Transaction $transaction): PaymentResponse
    {
        $unavailable = new PaymentResponse(false, null, null, __('messages.error.midtrans_resume_unavailable'));
        $gateway = $this->paymentGatewayService->getActiveGateway();
        if (! $gateway instanceof MidtransGateway || ! $gateway->isConfigured()) {
            return $unavailable;
        }

        $observedOrderId = $transaction->midtransOrderId();
        $lock = Cache::store('redis')->lock('midtrans-resume:'.$transaction->uuid, 90);
        if (! $lock->get()) {
            return $unavailable;
        }

        try {
            $transaction->refresh();
            if (! $this->canResumeMidtrans($transaction) || $observedOrderId !== $transaction->midtransOrderId()) {
                return $unavailable;
            }

            $attempt = $transaction->midtransPaymentAttempts()->latest('id')->first()
                ?? $transaction->midtransPaymentAttempts()->create([
                    'order_id' => $transaction->uuid,
                    'mode' => $gateway->mode(),
                ]);

            if ($attempt->mode !== $gateway->mode()) {
                return $unavailable;
            }

            $attempt->update(['replacement_requested_at' => now()]);
            $status = $this->synchronizePaymentStatus($transaction, resuming: true);
            if ($status?->isSuccess()) {
                return $transaction->refresh()->billing_status === TransactionBillingStatus::paid
                    ? new PaymentResponse(false, null, null, __('messages.error.order_already_paid'))
                    : $unavailable;
            }

            if (! $attempt->snap_token) {
                $host = $gateway->mode() === 'production' ? 'app.midtrans.com' : 'app.sandbox.midtrans.com';
                $log = IntegrationLog::query()
                    ->whereMorphedTo('subject', $transaction)
                    ->where('provider', 'midtrans')
                    ->where('endpoint', 'Snap::getSnapToken')
                    ->where('url', 'https://'.$host.'/snap/v1/transactions')
                    ->where('status', IntegrationLog::STATUS_SUCCESS)
                    ->where('request_body->transaction_details->order_id', $attempt->order_id)
                    ->latest('id')->first();
                $token = $log?->response_body['snap_token'] ?? null;
                if (is_string($token) && filled($token) && $token !== '********') {
                    $attempt->update(['snap_token' => $token]);
                }
            }

            if (! $attempt->closed_at && ! $gateway->closeAttempt($transaction, $attempt)) {
                $this->synchronizePaymentStatus($transaction, resuming: true);

                return $unavailable;
            }

            $attempt->update(['closed_at' => now()]);
            if (! $this->canResumeMidtrans($transaction->refresh())) {
                return $unavailable;
            }

            $response = $gateway->createPayment($transaction, ['midtrans_order_id' => (string) Str::uuid()]);

            return $response->success ? $response : $unavailable;
        } finally {
            $lock->release();
        }
    }

    private function canResumeMidtrans(Transaction $transaction): bool
    {
        return $transaction->payment_method === 'midtrans'
            && $transaction->billing_status === TransactionBillingStatus::pending
            && $transaction->status === TransactionStatus::packed
            && $transaction->timelimit?->utc()->gt(now('UTC')->addMinutes(5));
    }

    public function synchronizePaymentStatus(Transaction $transaction, bool $resuming = false): ?PaymentStatus
    {
        $billingStatus = $transaction->billing_status?->value ?? (string) $transaction->billing_status;
        $transactionStatus = $transaction->status?->value ?? (string) $transaction->status;

        if ($transaction->payment_method !== 'midtrans'
            || ! $this->paymentGatewayService->isGatewayAvailable('midtrans')
            || in_array($billingStatus, [TransactionBillingStatus::paid->value, TransactionBillingStatus::cancelled->value], true)
            || $transactionStatus === TransactionStatus::cancelled->value) {
            return null;
        }

        $orderId = $transaction->midtransOrderId();
        $paymentStatus = $this->paymentGatewayService->getPaymentStatus($orderId);

        if ($paymentStatus->transactionId !== $orderId
            || $paymentStatus->amount === null
            || (int) round($paymentStatus->amount) !== (int) round((float) $transaction->total_amount)) {
            return $paymentStatus;
        }

        DB::transaction(function () use ($transaction, $paymentStatus, $resuming, $orderId): void {
            $lockedTransaction = Transaction::query()
                ->lockForUpdate()
                ->find($transaction->getKey());

            if (! $lockedTransaction) {
                return;
            }

            $billingStatus = $lockedTransaction->billing_status?->value ?? (string) $lockedTransaction->billing_status;
            $transactionStatus = $lockedTransaction->status?->value ?? (string) $lockedTransaction->status;

            if (in_array($billingStatus, [TransactionBillingStatus::paid->value, TransactionBillingStatus::cancelled->value], true)
                || $transactionStatus === TransactionStatus::cancelled->value) {
                return;
            }

            if (! $paymentStatus->isSuccess() && $lockedTransaction->ignoresMidtransAttemptFailure($orderId) && ! $resuming) {
                return;
            }

            $paymentResponse = $paymentStatus->metadata['payment_response'] ?? null;
            if (is_array($paymentResponse)) {
                $lockedTransaction->recordPaymentGatewayResponse(
                    'status',
                    $paymentStatus->metadata['payment_channel'] ?? null,
                    $paymentResponse,
                );
            }

            if (in_array($paymentStatus->status, ['success', 'pending', 'failed'], true)
                && ($paymentStatus->isSuccess() || ! $lockedTransaction->ignoresMidtransAttemptFailure($orderId))) {
                $lockedTransaction->recordMidtransChannel($paymentStatus->metadata['payment_channel'] ?? null);
            }

            if ($paymentStatus->status === 'success') {
                $lockedTransaction->update([
                    'billing_status' => TransactionBillingStatus::paid->value,
                ]);
            } elseif ($resuming) {
                return;
            } elseif ($paymentStatus->status === 'pending') {
                $lockedTransaction->update([
                    'billing_status' => TransactionBillingStatus::pending->value,
                ]);
            } elseif ($paymentStatus->status === 'failed') {
                $lockedTransaction->update([
                    'billing_status' => TransactionBillingStatus::failed->value,
                ]);
            } elseif (in_array($paymentStatus->status, ['expired', 'cancelled'], true)) {
                $this->transactionCancellationService->cancel($lockedTransaction);
            }
        });

        return $paymentStatus;
    }

    public function activeGatewayAlias(): ?string
    {
        return $this->paymentGatewayService->getActiveGatewayAlias();
    }

    public function cancel(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction): void {
            if (! $this->transactionCancellationService->cancel($transaction)) {
                throw ValidationException::withMessages(['order' => __('Pesanan ini tidak dapat dibatalkan.')]);
            }

            $this->orderRepository->cancelInstallment($transaction);
        });
    }

    /** @return array{added: int, skipped: int} */
    public function reorder(Customer $customer, Transaction $transaction): array
    {
        $transaction->load(['products.product', 'products.productVariant']);
        $added = 0;
        $skipped = 0;

        foreach ($transaction->products as $item) {
            $product = $item->product;
            $variant = $item->productVariant;
            $wasVariant = $item->product_variant_id !== null
                || filled($item->display_variant_name)
                || filled($item->variant_sku);

            if (! $product?->is_active || ($wasVariant && ! $variant)) {
                $skipped++;
                continue;
            }

            try {
                $this->cartService->addItem(
                    $customer,
                    (string) $product->uuid,
                    $variant?->uuid,
                    max(1, (int) $item->quantity),
                );
                $added++;
            } catch (ModelNotFoundException | ValidationException) {
                $skipped++;
            }
        }

        return compact('added', 'skipped');
    }
}

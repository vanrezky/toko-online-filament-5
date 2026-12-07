<?php

namespace App\Services;

use App\Enums\CourierCode;
use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Jobs\SendOrderStatusChangedNotification;
use App\Models\Transaction;
use App\Models\TransactionShippingDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WarehouseShipmentService
{
    public function saveTracking(Transaction $order, int $detailId, ?string $code): void
    {
        DB::transaction(function () use ($order, $detailId, $code): void {
            $order = $this->lock($order);
            $detail = $order->shippingDetails()->findOrFail($detailId);
            $code = trim((string) $code);

            if ($detail->isPickup() || $order->status === TransactionStatus::cancelled || $detail->dispatched_at) {
                throw ValidationException::withMessages(['receipt_code' => __('Resi tidak dapat diubah untuk paket ini.')]);
            }

            if (mb_strlen($code) > 255) {
                throw ValidationException::withMessages(['receipt_code' => __('Masukkan nomor resi yang valid, maksimal 255 karakter.')]);
            }

            $detail->update(['receipt_code' => $code === '' ? null : $code]);
        }, 3);
    }

    public function transition(Transaction $order, int $detailId, string $target): void
    {
        DB::transaction(function () use ($order, $detailId, $target): void {
            $order = $this->lock($order);
            $detail = $order->shippingDetails()->findOrFail($detailId);

            if ($target === 'in_transit' && $order->billing_status !== TransactionBillingStatus::paid) {
                throw ValidationException::withMessages(['billing_status' => __('Paket belum dapat diberangkatkan sebelum pembayaran atau tagihan lunas.')]);
            }

            if ($detail->status === $target) {
                return;
            }

            $next = match ($detail->status) {
                'packed' => $detail->isPickup() ? 'ready_for_pickup' : 'in_transit',
                'ready_for_pickup' => 'picked_up',
                'in_transit' => 'delivered',
                default => null,
            };

            if ($target !== $next || ! in_array($order->status, [TransactionStatus::packed, TransactionStatus::shipped], true)) {
                throw ValidationException::withMessages(['status' => __('Perubahan status paket tidak tersedia.')]);
            }

            if ($target === 'in_transit' && $this->requiresTracking($detail) && blank($detail->receipt_code)) {
                throw ValidationException::withMessages(['receipt_code' => __('Isi nomor resi sebelum mengirim paket.')]);
            }

            $timestamp = match ($target) {
                'ready_for_pickup' => 'ready_at',
                'in_transit' => 'dispatched_at',
                default => 'fulfilled_at',
            };
            $detail->update(['status' => $target, $timestamp => now()]);

            $details = $order->shippingDetails()->get();
            $delivery = $details->reject(fn (TransactionShippingDetail $shipment): bool => $shipment->isPickup());
            $fulfilled = $details->every(fn (TransactionShippingDetail $shipment): bool => $shipment->fulfilled_at !== null);

            if ($fulfilled) {
                $order->update([
                    'status' => TransactionStatus::delivered,
                    'delivery_date' => $order->delivery_date ?? now(),
                ]);
            } elseif ($delivery->contains(fn (TransactionShippingDetail $shipment): bool => $shipment->dispatched_at !== null)) {
                $order->update([
                    'status' => $order->status === TransactionStatus::shipped
                        || $delivery->every(fn (TransactionShippingDetail $shipment): bool => $shipment->dispatched_at !== null)
                        ? TransactionStatus::shipped
                        : TransactionStatus::packed,
                    'delivery_date' => $order->delivery_date ?? now(),
                ]);
            }

            if ($target === 'ready_for_pickup') {
                SendOrderStatusChangedNotification::dispatch($order, 'packed', 'ready_for_pickup', $detail->getKey())->afterCommit();
            }
        }, 3);
    }

    public function complete(Transaction $order): void
    {
        DB::transaction(function () use ($order): void {
            $order = $this->lock($order);

            if ($order->status === TransactionStatus::completed) {
                return;
            }

            if ($order->status !== TransactionStatus::delivered
                || $order->shippingDetails()->whereNull('fulfilled_at')->exists()
                || ! $order->shippingDetails()->exists()) {
                throw ValidationException::withMessages(['status' => __('Selesaikan semua paket sebelum menyelesaikan pesanan.')]);
            }

            $order->update(['status' => TransactionStatus::completed, 'complete_date' => now()]);
        }, 3);
    }

    private function lock(Transaction $order): Transaction
    {
        return Transaction::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    private function requiresTracking(TransactionShippingDetail $detail): bool
    {
        return strtolower($detail->courier_code) !== CourierCode::KURIR_TOKO->value;
    }
}

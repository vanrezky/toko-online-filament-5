<?php

namespace App\Services;

use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Modules\Platform\Audit\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

class TransactionCancellationService
{
    public function __construct(
        private FlashsaleReservationService $flashsaleReservationService,
        private ProductInventoryService $productInventoryService,
        private BalanceService $balanceService,
        private AuditLogService $auditLogService,
    ) {}

    public function cancel(Transaction $transaction): bool
    {
        return DB::transaction(function () use ($transaction): bool {
            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->getKey());

            if (! $transaction->canCancelWholeOrder()) {
                return false;
            }

            $oldValues = $transaction->only(['status', 'billing_status']);
            $transaction->disableLogging()->update([
                'status' => TransactionStatus::cancelled->value,
                'billing_status' => $transaction->payment_method === 'midtrans' || $transaction->isFullCreditPayment()
                    ? TransactionBillingStatus::cancelled->value
                    : TransactionBillingStatus::not_applicable->value,
            ]);

            $this->auditLogService->logBusinessAction(
                'transaction cancelled',
                $transaction,
                $oldValues,
                $transaction->only(['status', 'billing_status']),
            );

            $this->flashsaleReservationService->release($transaction);
            $this->productInventoryService->release($transaction);

            if ($transaction->payment_method === 'saldo') {
                $this->balanceService->refund($transaction);
            }
            return true;
        });
    }
}

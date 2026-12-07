<?php

namespace App\Jobs;

use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Services\EmailTemplateService;
use App\Settings\GeneralSettings;
use App\Enums\EmailTemplateCode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendOrderStatusChangedNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public Transaction $transaction,
        public string $oldStatus,
        public string $newStatus,
        public ?int $shippingDetailId = null,
    ) {}

    public function handle(EmailTemplateService $emailService): void
    {
        $transaction = $this->transaction;
        $customer = $transaction->customer;

        if (! $customer?->email) {
            return;
        }

        $details = $transaction->shippingDetails()->with('warehouse')->orderBy('id')->get();
        $readied = $details->firstWhere('id', $this->shippingDetailId);

        if ($this->shippingDetailId !== null && ($readied === null || $transaction->status === TransactionStatus::cancelled)) {
            return;
        }

        $details = $readied ? collect([$readied]) : $details;
        $tracking = $details->filter(fn ($detail) => filled($detail->receipt_code))
            ->map(fn ($detail) => ($detail->warehouse?->name ?? $detail->warehouse_id).': '.$detail->receipt_code)
            ->implode(', ');

        $generalSettings = app(GeneralSettings::class);
        $websiteName = $generalSettings?->site_name ?? config('app.name');
        $logoUrl = $generalSettings?->getLogo() ?? asset('images/logo.png');

        $placeholders = [
            'customer_name' => $customer->full_name ?? trim($customer->first_name.' '.$customer->last_name),
            'order_id' => $transaction->code ?? $transaction->uuid,
            'old_status' => TransactionStatus::tryFrom($this->oldStatus)?->getLabel() ?? $this->oldStatus,
            'new_status' => $readied ? __('Siap Diambil').' · '.$readied->warehouse?->name : (TransactionStatus::tryFrom($this->newStatus)?->getLabel() ?? $this->newStatus),
            'tracking_number' => $tracking,
            'courier_name' => $details->pluck('courier_name')->filter()->unique()->implode(', '),
            'website_name' => $websiteName,
            'logo_url' => $logoUrl,
            'order_url' => route('frontend.orders.show', $transaction),
        ];

        $emailService->send(
            EmailTemplateCode::ORDER_STATUS_CHANGED->value,
            $customer->email,
            array_map(fn (string $value): string => e($value), $placeholders),
            referenceModel: $transaction,
        );
    }
}

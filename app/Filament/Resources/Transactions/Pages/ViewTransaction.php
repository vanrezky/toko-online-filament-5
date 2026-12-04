<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Enums\CourierCode;
use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Filament\Resources\IntegrationLogs\IntegrationLogResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use App\Modules\Platform\Integration\Models\IntegrationLog;
use App\Modules\TransactionReceipt\Services\TransactionReceiptService;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Throwable;

class ViewTransaction extends ViewRecord
{
    protected static string $resource = TransactionResource::class;

    public function getTitle(): string
    {
        return __('admin/transaction-resource.pages.view.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ...$this->getStatusActions(),
            ...$this->getBillingActions(),
            ...$this->getReceiptActions(),
        ];
    }

    protected function getReceiptActions(): array
    {
        $record = $this->getRecord();
        $receiptService = app(TransactionReceiptService::class);

        if (! $receiptService->isEligible($record)) {
            return [];
        }

        return [
            Action::make('printReceipt')
                ->label(__('admin/transaction-resource.actions.print_receipt'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->action(function () use ($receiptService, $record): mixed {
                    try {
                        return $receiptService->download($record);
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title(__('admin/transaction-resource.notifications.receipt_failed'))
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return null;
                    }
                }),
        ];
    }

    protected function getStatusActions(): array
    {
        $record = $this->getRecord();
        $actions = [];
        $isPickupOrder = $this->isPickupOrder($record);

        switch ($record->status) {
            case TransactionStatus::packed:
                if ($isPickupOrder) {
                    $actions[] = Action::make('markPickedUp')
                        ->label(__('admin/transaction-resource.actions.mark_as_picked_up'))
                        ->icon('heroicon-o-hand-raised')
                        ->color('info')
                        ->requiresConfirmation()
                        ->action(fn () => $this->updateStatus('picked_up'));
                } else {
                    $actions[] = Action::make('markInTransit')
                        ->label(__('admin/transaction-resource.actions.mark_as_shipped'))
                        ->icon('heroicon-o-truck')
                        ->color('primary')
                        ->requiresConfirmation()
                        ->action(fn () => $this->updateStatus('in_transit'));
                }
                break;

            case TransactionStatus::in_transit:
            case TransactionStatus::shipped:
                $actions[] = Action::make('markDelivered')
                    ->label(__('admin/transaction-resource.actions.mark_as_delivered'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn () => $this->updateStatus('delivered'));
                break;

            case TransactionStatus::picked_up:
                $actions[] = Action::make('markCompletedFromPickup')
                    ->label(__('admin/transaction-resource.actions.mark_as_completed'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn () => $this->updateStatus('completed'));
                break;

            case TransactionStatus::delivered:
                $actions[] = Action::make('markCompleted')
                    ->label(__('admin/transaction-resource.actions.mark_as_completed'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn () => $this->updateStatus('completed'));
                break;
        }

        return $actions;
    }

    protected function updateStatus(string $status): void
    {
        $record = $this->getRecord();

        if ($status === 'in_transit' && blank($record->receipt_code)) {
            Notification::make()
                ->title(__('admin/transaction-resource.notifications.receipt_required'))
                ->body(__('admin/transaction-resource.notifications.receipt_required_body'))
                ->warning()
                ->send();

            return;
        }

        $updateData = ['status' => $status];

        if (in_array($status, ['in_transit', 'picked_up'], true)) {
            $updateData['delivery_date'] = now();
        } elseif ($status === 'completed') {
            $updateData['complete_date'] = now();
        }

        DB::beginTransaction();
        try {
            $record->update($updateData);
            DB::commit();

            Notification::make()
                ->title(__('admin/transaction-resource.notifications.status_updated'))
                ->body(__('admin/transaction-resource.notifications.status_changed_to').' '.__("admin/transaction-resource.status.{$status}"))
                ->success()
                ->send();

            $this->refreshCurrentRecordView();
        } catch (Exception $e) {
            DB::rollBack();

            Notification::make()
                ->title(__('admin/transaction-resource.notifications.update_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function getBillingActions(): array
    {
        $record = $this->getRecord();

        if (! $record->isFullCreditPayment()) {
            return [];
        }

        $actions = [];

        if ($record->billing_status === 'pending' || $record->billing_status === 'failed') {
            $actions[] = Action::make('markBillingSubmitted')
                ->label('Tandai Tagihan Diajukan')
                ->icon('heroicon-o-paper-airplane')
                ->color('warning')
                ->requiresConfirmation()
                ->action(fn () => $this->updateBillingStatus('submitted'));
        }

        if ($record->billing_status === 'submitted') {
            $actions[] = Action::make('markBillingPaid')
                ->label('Tandai Tagihan Lunas')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->action(fn () => $this->updateBillingStatus('paid'));

            $actions[] = Action::make('markBillingFailed')
                ->label('Tandai Tagihan Gagal')
                ->icon('heroicon-o-exclamation-triangle')
                ->color('danger')
                ->requiresConfirmation()
                ->action(fn () => $this->updateBillingStatus('failed'));
        }

        return $actions;
    }

    protected function updateBillingStatus(string $status): void
    {
        $record = $this->getRecord();

        DB::beginTransaction();
        try {
            $record->update([
                'billing_status' => $status,
            ]);

            DB::commit();

            Notification::make()
                ->title('Status tagihan berhasil diperbarui')
                ->body('Status tagihan sekarang: '.$status)
                ->success()
                ->send();

            $this->refreshCurrentRecordView();
        } catch (Exception $e) {
            DB::rollBack();

            Notification::make()
                ->title(__('admin/transaction-resource.notifications.update_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function refreshCurrentRecordView(): void
    {
        $this->redirect(
            static::getResource()::getUrl('view', ['record' => $this->getRecord()]),
            navigate: true,
        );
    }

    protected function isPickupOrder(Transaction $record): bool
    {
        $record->loadMissing('shippingDetails');

        if ($record->shippingDetails->isEmpty()) {
            return false;
        }

        return $record->shippingDetails->every(
            fn ($detail) => strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value
        );
    }

    /** @return list<array{order_id: string, attempted_at: ?string, log_url: ?string, log_status: string}> */
    private function midtransHistory(Transaction $record): array
    {
        $attemptTimes = $record->midtransPaymentAttempts()
            ->latest('id')
            ->get(['order_id', 'created_at'])
            ->pluck('created_at', 'order_id');
        $orderIds = $attemptTimes->keys()->all() ?: [$record->uuid];
        $canViewLogs = IntegrationLogResource::canViewAny();
        $logsByOrderId = [];

        if ($canViewLogs) {
            $logs = IntegrationLog::query()
                ->where('provider', 'midtrans')
                ->whereMorphedTo('subject', $record)
                ->where(fn ($query) => $query
                    ->whereIn('request_body->transaction_details->order_id', $orderIds)
                    ->orWhereIn('request_body->order_id', $orderIds))
                ->latest()
                ->orderByDesc('id')
                ->get(['id', 'request_body']);

            foreach ($logs as $log) {
                $body = $log->request_body;
                foreach ([$body['transaction_details']['order_id'] ?? null, $body['order_id'] ?? null] as $orderId) {
                    if (is_string($orderId)) {
                        $logsByOrderId[$orderId] ??= $log;
                    }
                }
            }
        }

        return array_map(function (string $orderId) use ($attemptTimes, $canViewLogs, $logsByOrderId): array {
            $log = $logsByOrderId[$orderId] ?? null;
            $canOpenLog = $log && IntegrationLogResource::canView($log);

            return [
                'order_id' => $orderId,
                'attempted_at' => $attemptTimes->get($orderId)?->translatedFormat('d M Y, H:i'),
                'log_url' => $canOpenLog ? IntegrationLogResource::getUrl('view', ['record' => $log]) : null,
                'log_status' => ! $canViewLogs || ($log && ! $canOpenLog) ? 'log_denied' : 'log_unavailable',
            ];
        }, $orderIds);
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Grid::make(['lg' => 2])
                    ->schema([
                        Section::make(__('admin/transaction-resource.sections.order_information'))
                            ->extraAttributes(['class' => 'transaction-detail-summary'])
                            ->icon('heroicon-o-shopping-bag')
                            ->schema([
                                TextEntry::make('uuid')
                                    ->label(__('admin/transaction-resource.entries.order_id').':')
                                    ->getStateUsing(fn (Transaction $record): string => $record->code ?? '-')
                                    ->copyable()
                                    ->copyMessage(__('admin/transaction-resource.copy.copied'))
                                    ->copyMessageDuration(1500)
                                    ->weight('bold')
                                    ->size('xl'),
                                TextEntry::make('status')
                                    ->label(__('admin/transaction-resource.entries.order_status').':')
                                    ->badge()
                                    ->formatStateUsing(function (TransactionStatus|string|null $state): string {
                                        if ($state instanceof TransactionStatus) {
                                            return (string) $state->getLabel();
                                        }

                                        if (is_string($state) && $state !== '') {
                                            return ucfirst(__("admin/transaction-resource.status.{$state}"));
                                        }

                                        return '-';
                                    }),
                                TextEntry::make('created_at')
                                    ->label(__('admin/transaction-resource.entries.order_date').':')
                                    ->dateTime('d M Y, H:i'),
                                TextEntry::make('delivery_date')
                                    ->label(__('admin/transaction-resource.entries.delivery_date').':')
                                    ->dateTime('d M Y, H:i')
                                    ->placeholder(__('admin/transaction-resource.entries.not_delivered_yet')),
                                TextEntry::make('complete_date')
                                    ->label(__('admin/transaction-resource.entries.completed_date').':')
                                    ->dateTime('d M Y, H:i')
                                    ->placeholder(__('admin/transaction-resource.entries.not_completed_yet')),
                                TextEntry::make('notes')
                                    ->label(__('admin/transaction-resource.entries.notes').':')
                                    ->placeholder(__('admin/transaction-resource.entries.no_notes')),
                            ])->inlineLabel(),

                        Section::make(__('admin/transaction-resource.sections.payment_summary'))
                            ->extraAttributes(['class' => 'transaction-detail-summary'])
                            ->icon('heroicon-o-currency-dollar')
                            ->schema([
                                TextEntry::make('total_amount')
                                    ->label(__('admin/transaction-resource.entries.total_amount').':')
                                    ->money('IDR')
                                    ->weight('bold')
                                    ->size('xl')
                                    ->color('primary'),
                                TextEntry::make('billing_status')
                                    ->label(__('admin/transaction-resource.entries.billing_status').':')
                                    ->badge()
                                    ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment() || $record->payment_method === 'midtrans')
                                    ->color(function (TransactionBillingStatus|string|null $state): string {
                                        if ($state instanceof TransactionBillingStatus) {
                                            return is_array($state->getColor()) ? 'gray' : (string) ($state->getColor() ?? 'gray');
                                        }

                                        if (! is_string($state) || $state === '') {
                                            return 'gray';
                                        }

                                        return match ($state) {
                                            'pending' => 'warning',
                                            'submitted' => 'info',
                                            'paid' => 'success',
                                            'failed', 'cancelled' => 'danger',
                                            default => 'gray',
                                        };
                                    })
                                    ->formatStateUsing(function (TransactionBillingStatus|string|null $state): string {
                                        if ($state instanceof TransactionBillingStatus) {
                                            return (string) $state->getLabel();
                                        }

                                        if (is_string($state) && $state !== '') {
                                            return ucfirst(__("admin/transaction-resource.billing_status.{$state}"));
                                        }

                                        return '-';
                                    }),
                                TextEntry::make('subtotal')
                                    ->label(__('admin/transaction-resource.entries.subtotal').':')
                                    ->money('IDR'),
                                TextEntry::make('total_discount')
                                    ->label(__('admin/transaction-resource.entries.total_discount').':')
                                    ->money('IDR'),
                                TextEntry::make('shipping_cost')
                                    ->label(__('admin/transaction-resource.entries.shipping_cost').':')
                                    ->money('IDR'),
                                TextEntry::make('cod_fee')
                                    ->label(__('admin/transaction-resource.entries.cod_fee').':')
                                    ->money('IDR')
                                    ->visible(fn (Transaction $record) => $record->cod),
                                TextEntry::make('payment_method')
                                    ->label(__('admin/transaction-resource.fields.payment_method').':')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => $state ? ucfirst(str_replace('_', ' ', $state)) : '-'),
                                TextEntry::make('payment_type')
                                    ->label(__('admin/transaction-resource.fields.payment_type').':')
                                    ->placeholder(__('messages.midtrans_channel_pending'))
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => filled($state)
                                        ? (trans()->has("admin/transaction-resource.payment_types.{$state}")
                                            ? __("admin/transaction-resource.payment_types.{$state}")
                                            : ucfirst(str_replace('_', ' ', $state)))
                                        : '-'),
                                TextEntry::make('billing_due_date')
                                    ->label('Jatuh Tempo Tagihan')
                                    ->date('d M Y')
                                    ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment())
                                    ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                TextEntry::make('timelimit')
                                    ->label(__('admin/transaction-resource.entries.payment_deadline').':')
                                    ->dateTime('d M Y, H:i')
                                    ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                                    ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                TextEntry::make('request_cancellation')
                                    ->label(__('admin/transaction-resource.entries.cancellation_request').':')
                                    ->formatStateUsing(fn (bool $state) => $state ? __('admin/transaction-resource.entries.yes') : __('admin/transaction-resource.entries.no'))
                                    ->color(fn (bool $state) => $state ? 'danger' : 'gray'),
                                ViewEntry::make('midtrans_history_link')
                                    ->hiddenLabel()
                                    ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                                    ->state(true)
                                    ->view('filament.transactions.midtrans-history-link'),
                            ])->inlineLabel(),
                    ]),

                Grid::make(['lg' => 2])->schema([
                    Section::make(__('admin/transaction-resource.sections.products'))
                        ->icon('heroicon-o-shopping-cart')
                        ->schema([
                            RepeatableEntry::make('products')
                                ->hiddenLabel()
                                ->extraAttributes(['class' => 'transaction-product-list'])
                                ->table([
                                    TableColumn::make(__('admin/transaction-resource.entries.product')),
                                    TableColumn::make('Variant'),
                                    TableColumn::make('Qty'),
                                    TableColumn::make(__('admin/transaction-resource.entries.price')),
                                ])
                                ->schema([
                                    Flex::make([
                                        ImageEntry::make('product_snapshot.featured_image_url')
                                            ->hiddenLabel()
                                            ->defaultImageUrl(asset('images/placeholders/product-snapshot.svg'))
                                            ->width(40)
                                            ->height(40)
                                            ->extraImgAttributes([
                                                'alt' => '',
                                                'loading' => 'lazy',
                                                'class' => 'rounded object-cover',
                                            ])
                                            ->grow(false),
                                        TextEntry::make('display_product_name')
                                            ->label(__('admin/transaction-resource.entries.product'))
                                            ->hiddenLabel()
                                            ->wrap(),
                                    ])->dense()->verticalAlignment('center'),
                                    TextEntry::make('display_variant_name')
                                        ->label('Variant')
                                        ->placeholder('-'),
                                    TextEntry::make('quantity')
                                        ->label('Qty'),
                                    TextEntry::make('price')
                                        ->label(__('admin/transaction-resource.entries.price'))
                                        ->money('IDR'),
                                ]),
                        ]),

                    Section::make(__('admin/transaction-resource.sections.customer_information'))
                        ->icon('heroicon-o-user')
                        ->schema([
                            TextEntry::make('customer.full_name')
                                ->label(__('admin/transaction-resource.entries.name').':')
                                ->icon('heroicon-o-user')
                                ->iconColor('primary'),
                            TextEntry::make('customer.email')
                                ->label(__('admin/transaction-resource.entries.email').':')
                                ->icon('heroicon-o-envelope')
                                ->iconColor('primary'),
                            TextEntry::make('customer.phone')
                                ->label(__('admin/transaction-resource.entries.phone').':')
                                ->icon('heroicon-o-phone')
                                ->iconColor('primary'),
                        ])->inlineLabel(),
                ]),

                Section::make(__('admin/transaction-resource.sections.shipping_information'))
                    ->icon('heroicon-o-truck')
                    ->schema([
                        Grid::make(['lg' => 3])
                            ->schema([
                                TextEntry::make('address.full_address')
                                    ->label(fn (Transaction $record): string => $this->isPickupOrder($record)
                                        ? __('admin/transaction-resource.entries.fulfillment_method')
                                        : __('admin/transaction-resource.entries.shipping_address'))
                                    ->icon(fn (Transaction $record): string => $this->isPickupOrder($record)
                                        ? 'heroicon-o-building-storefront'
                                        : 'heroicon-o-map-pin')
                                    ->iconColor('primary')
                                    ->weight('medium')
                                    ->wrap()
                                    ->listWithLineBreaks()
                                    ->columnSpan(['lg' => 2])
                                    ->placeholder(__('admin/transaction-resource.entries.shipping_address_missing'))
                                    ->getStateUsing(function (Transaction $record): array {
                                        if ($this->isPickupOrder($record)) {
                                            return [__('admin/transaction-resource.entries.pickup_at_warehouse')];
                                        }

                                        $address = $record->address;

                                        if (! $address) {
                                            return [];
                                        }

                                        return array_values(array_filter([
                                            $address->address,
                                            implode(', ', array_filter([
                                                $address->village?->name,
                                                $address->subDistrict?->name,
                                                $address->district?->name,
                                                $address->province?->name,
                                                $address->postal_code,
                                            ])),
                                        ]));
                                    }),
                                Group::make([
                                    TextEntry::make('address.name')
                                        ->label(__('admin/transaction-resource.entries.recipient_name'))
                                        ->icon('heroicon-o-user')
                                        ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                    TextEntry::make('address.phone')
                                        ->label(__('admin/transaction-resource.entries.recipient_phone'))
                                        ->icon('heroicon-o-phone')
                                        ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                ])->visible(fn (Transaction $record): bool => ! $this->isPickupOrder($record)),
                            ]),
                        Grid::make(['sm' => 2])
                            ->schema([
                                TextEntry::make('receipt_code')
                                    ->label(__('admin/transaction-resource.entries.receipt_code'))
                                    ->icon('heroicon-o-truck')
                                    ->copyable()
                                    ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                TextEntry::make('weight')
                                    ->label(__('admin/transaction-resource.entries.weight'))
                                    ->suffix(' gram'),
                            ]),
                        RepeatableEntry::make('warehouse_shipments')
                            ->hiddenLabel()
                            ->state(function (Transaction $record): array {
                                $productsByWarehouse = $record->products->groupBy('warehouse_id');

                                return $record->shippingDetails
                                    ->groupBy('warehouse_id')
                                    ->map(fn ($shipments, $warehouseId): array => [
                                        'warehouse' => $shipments->first()->warehouse?->name,
                                        'shipments' => $shipments->values()->all(),
                                        'products' => $productsByWarehouse->get($warehouseId)?->values()->all() ?? [],
                                    ])
                                    ->values()
                                    ->all();
                            })
                            ->placeholder(__('admin/transaction-resource.entries.not_set'))
                            ->schema([
                                TextEntry::make('warehouse')
                                    ->label(__('admin/transaction-resource.entries.warehouse'))
                                    ->weight('bold')
                                    ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                RepeatableEntry::make('shipments')
                                    ->hiddenLabel()
                                    ->schema([
                                        TextEntry::make('courier_name')
                                            ->label(__('admin/transaction-resource.entries.courier')),
                                        TextEntry::make('courier_code')
                                            ->label(__('admin/transaction-resource.entries.code'))
                                            ->badge(),
                                        TextEntry::make('price')
                                            ->label(__('admin/transaction-resource.entries.shipping_cost'))
                                            ->money('IDR'),
                                        TextEntry::make('weight')
                                            ->label(__('admin/transaction-resource.entries.weight'))
                                            ->suffix(' gram'),
                                        TextEntry::make('estimation')
                                            ->label(__('admin/transaction-resource.entries.estimation'))
                                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                    ])
                                    ->columns(['sm' => 2, 'lg' => 5])
                                    ->contained(false),
                                RepeatableEntry::make('products')
                                    ->hidden()
                                    ->label(__('admin/transaction-resource.sections.products'))
                                    ->placeholder(__('admin/transaction-resource.entries.not_set'))
                                    ->table([
                                        TableColumn::make(__('admin/transaction-resource.entries.product')),
                                        TableColumn::make('Variant'),
                                        TableColumn::make('Qty'),
                                    ])
                                    ->schema([
                                        TextEntry::make('display_product_name')
                                            ->label(__('admin/transaction-resource.entries.product'))
                                            ->wrap(),
                                        TextEntry::make('display_variant_name')
                                            ->label('Variant')
                                            ->placeholder('-'),
                                        TextEntry::make('quantity')
                                            ->label('Qty'),
                                    ]),
                            ])
                            ->columnSpanFull(),
                    ]),

                Section::make(__('admin/transaction-resource.sections.vouchers_applied'))
                    ->icon('heroicon-o-ticket')
                    ->visible(fn (Transaction $record) => $record->vouchers->count() > 0)
                    ->schema([
                        RepeatableEntry::make('vouchers')
                            ->schema([
                                TextEntry::make('voucher_name')
                                    ->label(__('admin/transaction-resource.entries.voucher')),
                                TextEntry::make('voucher_type')
                                    ->label(__('admin/transaction-resource.entries.type'))
                                    ->badge()
                                    ->formatStateUsing(fn (string $state) => ucfirst($state)),
                                TextEntry::make('formatted_discount')
                                    ->label(__('admin/transaction-resource.entries.discount')),
                            ])->columns(3),
                    ]),

                Section::make(__('admin/transaction-resource.sections.digital_products'))
                    ->icon('heroicon-o-cloud-arrow-down')
                    ->visible(fn (Transaction $record) => $record->hasDigitalProducts())
                    ->schema([
                        TextEntry::make('digital_products_count')
                            ->label(__('admin/transaction-resource.entries.this_order_contains_digital_products'))
                            ->weight('bold')
                            ->color('info'),
                    ]),

                Section::make('Informasi Cicilan')
                    ->icon('heroicon-o-credit-card')
                    ->visible(fn (Transaction $record): bool => $record->payment_type === 'installment' && $record->installment()->exists())
                    ->schema([
                        TextEntry::make('installment.monthly_amount')->label('Angsuran per Bulan')->money('IDR'),
                        TextEntry::make('installment.tenor')->label('Tenor')->suffix(' bulan'),
                        TextEntry::make('installment.total_amount')->label('Total Cicilan')->money('IDR'),
                        TextEntry::make('installment.paid_installments')
                            ->label('Angsuran Terbayar')
                            ->formatStateUsing(fn (Transaction $record): string => sprintf('%d / %d', $record->installment?->paid_installments ?? 0, $record->installment?->tenor ?? 0)),
                        TextEntry::make('installment.status')
                            ->label('Status Cicilan')->badge()
                            ->color(fn (?string $state): string => match ($state) {
                                'completed' => 'success', 'overdue' => 'danger', 'defaulted' => 'gray', default => 'warning'
                            })
                            ->formatStateUsing(fn (?string $state): string => $state ? __('admin/installment-resource.status_options.'.$state) : '-'),
                        TextEntry::make('installment.start_date')->label('Mulai Cicilan')->date('d M Y'),
                        TextEntry::make('installment.expected_end_date')->label('Estimasi Selesai')->date('d M Y'),
                        TextEntry::make('installment.code')
                            ->label('Detail Jadwal Cicilan')
                            ->url(fn (Transaction $record): ?string => $record->installment ? InstallmentResource::getUrl('view', ['record' => $record->installment]) : null)
                            ->color('primary')->icon('heroicon-o-arrow-top-right-on-square'),
                    ])->columns(4),

                Section::make(__('admin/transaction-resource.sections.midtrans_history'))
                    ->id('midtrans-history')
                    ->extraAttributes(['class' => 'scroll-mt-24'])
                    ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                    ->schema([
                        ViewEntry::make('midtrans_history')
                            ->hiddenLabel()
                            ->state(fn (Transaction $record): array => $this->midtransHistory($record))
                            ->view('filament.transactions.midtrans-history'),
                    ]),
            ])->columns(1);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->record->load([
            'customer',
            'address.province',
            'address.district',
            'address.subDistrict',
            'address.village',
            'products',
            'vouchers',
            'shippingDetails.warehouse',
            'installment',
        ]);

        return $data;
    }
}

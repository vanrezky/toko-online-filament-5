<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Enums\CourierCode;
use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Filament\Resources\Installments\InstallmentResource;
use App\Filament\Resources\IntegrationLogs\IntegrationLogResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use App\Modules\TransactionReceipt\Services\TransactionInvoiceService;
use App\Modules\TransactionReceipt\Services\TransactionShipmentDocumentService;
use App\Services\WarehouseShipmentService;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Throwable;

class ViewTransaction extends ViewRecord
{
    protected static string $resource = TransactionResource::class;

    public function getTitle(): string
    {
        return __('admin/transaction-resource.pages.view.title');
    }

    public function getHeading(): string
    {
        $record = $this->getRecord();

        return 'Detail Transaksi #'.($record->code ?: $record->uuid);
    }

    public function getBreadcrumbs(): array
    {
        return [
            TransactionResource::getUrl('index') => 'Transaksi',
            'Lihat',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            ActionGroup::make($this->getShipmentActions())
                ->label('Ubah status')
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('primary'),
            ...$this->getBillingActions(),
            ...$this->getInvoiceActions(),
            Action::make('backToTransactions')
                ->label('Kembali')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(TransactionResource::getUrl('index')),
        ];
    }

    protected function getInvoiceActions(): array
    {
        $record = $this->getRecord();
        $invoiceService = app(TransactionInvoiceService::class);

        return [
            Action::make('printInvoice')
                ->label('Cetak invoice')
                ->icon('heroicon-o-document-text')
                ->color('gray')
                ->action(fn () => $invoiceService->download($record)),
        ];
    }

    protected function getShipmentActions(): array
    {
        $record = $this->getRecord();
        $record->loadMissing('shippingDetails.warehouse');
        $service = app(WarehouseShipmentService::class);
        $actions = [];

        if ($record->status === TransactionStatus::cancelled) {
            return [];
        }

        foreach ($record->shippingDetails as $detail) {
            $label = (string) ($detail->warehouse?->name ?: 'Gudang #'.$detail->warehouse_id);
            $id = (int) $detail->getKey();

            $isPickup = strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value;
            if ($isPickup && $detail->status === 'packed') {
                $actions[] = Action::make('readyForPickup'.$id)
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                    ->label('Siap diambil · '.$label)
                    ->icon('heroicon-o-bell-alert')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->action(fn () => $this->transitionShipment($service, $record, $id, 'ready_for_pickup'));
            }
            if ($isPickup && $detail->status === 'ready_for_pickup') {
                $actions[] = Action::make('pickedUp'.$id)
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                    ->label('Konfirmasi diambil · '.$label)
                    ->icon('heroicon-o-hand-raised')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn () => $this->transitionShipment($service, $record, $id, 'picked_up'));
            }
            if (! $isPickup && $detail->status === 'packed') {
                $actions[] = Action::make('dispatch'.$id)
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                    ->label('Berangkatkan · '.$label)
                    ->icon('heroicon-o-truck')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->action(fn () => $this->transitionShipment($service, $record, $id, 'in_transit'));
            }
            if (! $isPickup && $detail->status === 'in_transit') {
                $actions[] = Action::make('delivered'.$id)
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                    ->label('Tandai terkirim · '.$label)
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->action(fn () => $this->transitionShipment($service, $record, $id, 'delivered'));
            }

        }

        if (in_array($record->status, [TransactionStatus::delivered, TransactionStatus::picked_up], true)) {
            $actions[] = Action::make('completeOrder')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                ->label('Tandai pesanan selesai')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->action(function () use ($service, $record): void {
                    try {
                        $service->complete($record);
                        Notification::make()->title('Pesanan berhasil diselesaikan')->success()->send();
                        $this->refreshCurrentRecordView();
                    } catch (Throwable $exception) {
                        Notification::make()->title('Pesanan belum dapat diselesaikan')->body($exception->getMessage())->danger()->send();
                    }
                });
        }

        return $actions;
    }

    protected function transitionShipment(WarehouseShipmentService $service, Transaction $record, int $detailId, string $target): void
    {
        try {
            $service->transition($record, $detailId, $target);
            Notification::make()->title('Status paket berhasil diperbarui')->success()->send();
            $this->refreshCurrentRecordView();
        } catch (Throwable $exception) {
            Notification::make()->title('Status paket gagal diperbarui')->body($exception->getMessage())->danger()->send();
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
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                ->label('Tandai Tagihan Diajukan')
                ->icon('heroicon-o-paper-airplane')
                ->color('warning')
                ->requiresConfirmation()
                ->action(fn () => $this->updateBillingStatus('submitted'));
        }

        if ($record->billing_status === 'submitted') {
            $actions[] = Action::make('markBillingPaid')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                ->label('Tandai Tagihan Lunas')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->action(fn () => $this->updateBillingStatus('paid'));

            $actions[] = Action::make('markBillingFailed')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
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

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Grid::make(2)
                    ->schema([
                        Section::make(__('admin/transaction-resource.sections.order_information'))
                            ->icon('heroicon-o-shopping-bag')
                            ->schema([
                                TextEntry::make('uuid')
                                    ->label(__('admin/transaction-resource.entries.order_id'))
                                    ->getStateUsing(fn (Transaction $record): string => $record->code ?? '-')
                                    ->copyable()
                                    ->copyMessage(__('admin/transaction-resource.copy.copied'))
                                    ->copyMessageDuration(1500)
                                    ->weight('bold')
                                    ->size('xl')
                                    ->columnSpanFull(),
                                TextEntry::make('status')
                                    ->label(__('admin/transaction-resource.entries.status'))
                                    ->badge()
                                    ->suffix(fn (Transaction $record): string => $record->shippingDetails->count() > 1 ? ' · Multi-Gudang' : '')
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
                                    ->label(__('admin/transaction-resource.entries.order_date'))
                                    ->dateTime('d M Y, H:i'),
                                TextEntry::make('delivery_date')
                                    ->label(__('admin/transaction-resource.entries.delivery_date'))
                                    ->dateTime('d M Y, H:i')
                                    ->placeholder(__('admin/transaction-resource.entries.not_delivered_yet')),
                                TextEntry::make('complete_date')
                                    ->label(__('admin/transaction-resource.entries.completed_date'))
                                    ->dateTime('d M Y, H:i')
                                    ->placeholder(__('admin/transaction-resource.entries.not_completed_yet')),
                                TextEntry::make('notes')
                                    ->label(__('admin/transaction-resource.entries.notes'))
                                    ->placeholder(__('admin/transaction-resource.entries.no_notes'))
                                    ->columnSpanFull(),
                            ])->columns(2),

                        Section::make(__('admin/transaction-resource.sections.order_summary'))
                            ->icon('heroicon-o-currency-dollar')
                            ->schema([
                                TextEntry::make('subtotal')
                                    ->label(__('admin/transaction-resource.entries.subtotal'))
                                    ->money('IDR'),
                                TextEntry::make('total_discount')
                                    ->label(__('admin/transaction-resource.entries.total_discount'))
                                    ->money('IDR')
                                    ->color('danger'),
                                TextEntry::make('shipping_cost')
                                    ->label(__('admin/transaction-resource.entries.shipping_cost'))
                                    ->money('IDR'),
                                TextEntry::make('cod_fee')
                                    ->label(__('admin/transaction-resource.entries.cod_fee'))
                                    ->money('IDR')
                                    ->visible(fn (Transaction $record) => $record->cod),
                                TextEntry::make('total_amount')
                                    ->label(__('admin/transaction-resource.entries.total_amount'))
                                    ->money('IDR')
                                    ->weight('bold')
                                    ->size('lg')
                                    ->color('primary'),
                                TextEntry::make('billing_status')
                                    ->label('Status Tagihan')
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
                                TextEntry::make('midtrans_history_link')
                                    ->label('Riwayat pembayaran')
                                    ->state('Lihat riwayat Midtrans')
                                    ->url('#midtrans-history')
                                    ->openUrlInNewTab(false)
                                    ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                                    ->color('primary')
                                    ->icon('heroicon-o-arrow-down'),
                            ])->columns(2),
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
                            TextEntry::make('address.full_address')
                                ->label(__('admin/transaction-resource.entries.shipping_address').':')
                                ->icon('heroicon-o-map-pin')
                                ->iconColor('primary')
                                ->visible(function (Transaction $record): bool {
                                    $details = $record->shippingDetails;

                                    if ($details->isEmpty()) {
                                        return false;
                                    }

                                    return ! $details->every(
                                        fn ($detail) => strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value
                                    );
                                })
                                ->getStateUsing(function (Transaction $record): string {
                                    $details = $record->shippingDetails;

                                    if ($details->isNotEmpty() && $details->every(fn ($detail) => strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value)) {
                                        return __('admin/transaction-resource.columns.pickup_no_address');
                                    }

                                    if (! $record->address) {
                                        return __('admin/transaction-resource.entries.not_set');
                                    }

                                    return implode(', ', array_filter([
                                        $record->address->address,
                                        $record->address->village?->name,
                                        $record->address->subDistrict?->name,
                                        $record->address->district?->name,
                                        $record->address->province?->name,
                                        $record->address->postal_code,
                                    ]));
                                }),
                        ])->inlineLabel(),
                ]),

                Section::make(__('admin/transaction-resource.sections.shipping_information'))
                    ->icon('heroicon-o-truck')
                    ->schema([
                        TextEntry::make('weight')
                            ->label(__('admin/transaction-resource.entries.weight'))
                            ->suffix(' gram'),
                        RepeatableEntry::make('warehouse_shipments')
                            ->hiddenLabel()
                            ->state(function (Transaction $record): array {
                                $productsByWarehouse = $record->products->groupBy('warehouse_id');

                                return $record->shippingDetails
                                    ->groupBy('warehouse_id')
                                    ->map(fn ($shipments, $warehouseId): array => [
                                        'warehouse' => $shipments->first()->warehouse?->name,
                                        'detail_id' => $shipments->first()->getKey(),
                                        'shipment_status' => $shipments->first()->status,
                                        'shipment_courier_code' => $shipments->first()->courier_code,
                                        'shipment_receipt_code' => $shipments->first()->receipt_code,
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
                                Actions::make(function (Actions $component, Transaction $record): array {
                                    $shipment = $component->getContainer()->getConstantState();
                                    $detailId = (int) data_get($shipment, 'detail_id');

                                    if ($detailId === 0 || $record->status === TransactionStatus::cancelled) {
                                        return [];
                                    }

                                    $status = (string) (data_get($shipment, 'shipment_status') ?? 'packed');
                                    $isPickup = strtolower((string) data_get($shipment, 'shipment_courier_code')) === CourierCode::PICKUP->value;
                                    $service = app(WarehouseShipmentService::class);
                                    $documentService = app(TransactionShipmentDocumentService::class);
                                    $actions = [];

                                    if (! $isPickup) {
                                        $actions[] = Action::make('saveTracking')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                                            ->label('Simpan resi')
                                            ->icon('heroicon-o-pencil-square')
                                            ->color('gray')
                                            ->form([
                                                TextInput::make('receipt_code')
                                                    ->label('Nomor resi')
                                                    ->maxLength(255)
                                                    ->nullable(),
                                            ])
                                            ->fillForm(['receipt_code' => data_get($shipment, 'shipment_receipt_code')])
                                            ->action(function (array $data) use ($service, $record, $detailId): void {
                                                $service->saveTracking($record, $detailId, $data['receipt_code'] ?? null);
                                                Notification::make()->title('Resi berhasil disimpan')->success()->send();
                                                $this->refreshCurrentRecordView();
                                            });
                                    }

                                    if ($isPickup && $status === 'packed') {
                                        $actions[] = Action::make('readyForPickup')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                                            ->label('Konfirmasi siap diambil')
                                            ->color('warning')
                                            ->requiresConfirmation()
                                            ->action(fn () => $this->transitionShipment($service, $record, $detailId, 'ready_for_pickup'));
                                    }

                                    if ($isPickup && $status === 'ready_for_pickup') {
                                        $actions[] = Action::make('pickedUp')
                    ->authorize(fn (): bool => TransactionResource::canEdit($record))
                                            ->label('Konfirmasi sudah diambil')
                                            ->color('success')
                                            ->requiresConfirmation()
                                            ->action(fn () => $this->transitionShipment($service, $record, $detailId, 'picked_up'));
                                    }

                                    if (! $isPickup && $status === 'packed') {
                                        $actions[] = Action::make('dispatchShipment')
                                            ->label('Berangkatkan paket')
                                            ->color('primary')
                                            ->requiresConfirmation()
                                            ->action(fn () => $this->transitionShipment($service, $record, $detailId, 'in_transit'));
                                    }

                                    if (! $isPickup && $status === 'in_transit') {
                                        $actions[] = Action::make('markDelivered')
                                            ->label('Tandai terkirim')
                                            ->color('success')
                                            ->requiresConfirmation()
                                            ->action(fn () => $this->transitionShipment($service, $record, $detailId, 'delivered'));
                                    }

                                    if ($isPickup && in_array($status, ['ready_for_pickup', 'picked_up'], true)) {
                                        $actions[] = Action::make('printPickupSlip')
                                            ->label('Cetak bukti pickup')
                                            ->icon('heroicon-o-printer')
                                            ->color('gray')
                                            ->action(function () use ($documentService, $record, $detailId): mixed {
                                                $detail = $record->shippingDetails()->findOrFail($detailId);

                                                return $documentService->downloadPickupSlip($record, $detail);
                                            });
                                    }

                                    if (! $isPickup) {
                                        $actions[] = Action::make('printShipmentLabel')
                                            ->label('Cetak label pengiriman')
                                            ->icon('heroicon-o-printer')
                                            ->color('gray')
                                            ->action(function () use ($documentService, $record, $detailId): mixed {
                                                $detail = $record->shippingDetails()->findOrFail($detailId);

                                                return $documentService->downloadLabel($record, $detail);
                                            });
                                    }

                                    return $actions;
                                })
                                    ->alignment('end')
                                    ->columnSpanFull(),
                                RepeatableEntry::make('shipments')
                                    ->hiddenLabel()
                                    ->schema([
                                        TextEntry::make('courier_name')
                                            ->label(__('admin/transaction-resource.entries.courier')),
                                        TextEntry::make('courier_code')
                                            ->label(__('admin/transaction-resource.entries.code'))
                                            ->badge(),
                                        TextEntry::make('receipt_code')
                                            ->label('Nomor resi')
                                            ->copyable()
                                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                        TextEntry::make('status')
                                            ->label('Status paket')
                                            ->badge(),
                                        TextEntry::make('ready_at')
                                            ->label('Siap sejak')
                                            ->dateTime('d M Y, H:i')
                                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                        TextEntry::make('dispatched_at')
                                            ->label('Dikirim sejak')
                                            ->dateTime('d M Y, H:i')
                                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                                        TextEntry::make('fulfilled_at')
                                            ->label('Selesai sejak')
                                            ->dateTime('d M Y, H:i')
                                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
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
                                    ->label(__('admin/transaction-resource.sections.products'))
                                    ->placeholder(__('admin/transaction-resource.entries.not_set'))
                                    ->table([
                                        TableColumn::make(__('admin/transaction-resource.entries.product')),
                                        TableColumn::make('Variant'),
                                        TableColumn::make('Qty'),
                                        TableColumn::make(__('admin/transaction-resource.entries.price')),
                                        TableColumn::make(__('admin/transaction-resource.entries.total_amount')),
                                    ])
                                    ->schema([
                                        Flex::make([
                                            ImageEntry::make('product_snapshot.featured_image_url')
                                                ->hiddenLabel()
                                                ->defaultImageUrl(asset('images/placeholders/product-snapshot.svg'))
                                                ->width(36)
                                                ->height(36)
                                                ->extraImgAttributes(['alt' => '', 'loading' => 'lazy', 'class' => 'rounded object-cover'])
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
                                        TextEntry::make('line_subtotal')
                                            ->label(__('admin/transaction-resource.entries.total_amount'))
                                            ->money('IDR')
                                            ->formatStateUsing(fn ($state, $record): float => (float) ($record->line_subtotal ?? $record->subtotal)),
                                    ]),
                            ])
                            ->columnSpanFull(),
                    ])->columns(2),

                Grid::make(['lg' => 2])
                    ->schema([
                        Section::make(__('messages.midtrans_order_ids'))
                            ->extraAttributes(['id' => 'midtrans-history'])
                            ->icon('heroicon-o-credit-card')
                            ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                            ->schema([
                                RepeatableEntry::make('midtransPaymentAttempts')
                                    ->hiddenLabel()
                                    ->state(fn (Transaction $record): array => $record->midtransPaymentAttempts
                                        ->sortByDesc('id')
                                        ->map(fn ($attempt): array => [
                                            'order_id' => $attempt->order_id,
                                            'mode' => $attempt->mode,
                                            'created_at' => $attempt->created_at,
                                            'latest' => $attempt->id === $record->midtransPaymentAttempts->max('id'),
                                        ])->values()->all())
                                    ->schema([
                                        TextEntry::make('order_id')
                                            ->label('ID transaksi')
                                            ->copyable(),
                                        TextEntry::make('latest')
                                            ->label('Status')
                                            ->formatStateUsing(fn (bool $state): string => $state ? 'Terbaru' : 'Riwayat')
                                            ->badge()
                                            ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                                        TextEntry::make('mode')
                                            ->label('Mode')
                                            ->placeholder('-'),
                                        TextEntry::make('created_at')
                                            ->label('Waktu')
                                            ->dateTime('d M Y, H:i'),
                                    ])
                                    ->columns(2)
                                    ->placeholder('Belum ada riwayat ID Midtrans.'),
                                Actions::make([
                                Action::make('viewMidtransIntegrationLog')
                                    ->label('Lihat Log Integrasi')
                                    ->authorize(fn (): bool => IntegrationLogResource::canViewAny())
                                    ->visible(fn (Transaction $record): bool => $record->paymentResponses->where('provider', 'midtrans')->isNotEmpty())
                                    ->modalHeading('Log Integrasi Midtrans')
                                    ->modalContent(function (Transaction $record): HtmlString {
                                        $payload = $record->paymentResponses->where('provider', 'midtrans')
                                            ->map->only(['source', 'payment_channel', 'response'])->values();

                                        return new HtmlString('<pre class="overflow-auto whitespace-pre-wrap">'.e(
                                            $payload->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                        ).'</pre>');
                                    })
                                    ->modalSubmitAction(false)
                                    ->modalCancelActionLabel(__('Tutup')),
                            ]),
                            ]),
                        Section::make('Alamat Pengiriman Tujuan')
                            ->icon('heroicon-o-map-pin')
                            ->schema([
                                TextEntry::make('address.name')->label('Nama penerima')->placeholder('-'),
                                TextEntry::make('address.phone')->label('Telepon')->placeholder('-'),
                                TextEntry::make('address.full_address')->label('Alamat lengkap')->placeholder('-')->columnSpanFull(),
                                TextEntry::make('address.postal_code')->label('Kode pos')->placeholder('-'),
                            ])
                            ->columns(2),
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

                Section::make(__('admin/transaction-resource.sections.additional_information'))
                    ->icon('heroicon-o-information-circle')
                    ->schema([
                        TextEntry::make('payment_method')
                            ->label(__('admin/transaction-resource.fields.payment_method'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state ? ucfirst(str_replace('_', ' ', $state)) : '-'),
                        TextEntry::make('payment_type')
                            ->label(__('admin/transaction-resource.fields.payment_type'))
                            ->placeholder(__('messages.midtrans_channel_pending'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state ? ucfirst(str_replace('_', ' ', $state)) : '-'),
                        TextEntry::make('billing_due_date')
                            ->label('Jatuh Tempo Tagihan')
                            ->date('d M Y')
                            ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment())
                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                        TextEntry::make('timelimit')
                            ->label(__('admin/transaction-resource.entries.payment_deadline'))
                            ->dateTime('d M Y, H:i')
                            ->visible(fn (Transaction $record): bool => $record->payment_method === 'midtrans')
                            ->placeholder(__('admin/transaction-resource.entries.not_set')),
                        TextEntry::make('request_cancellation')
                            ->label(__('admin/transaction-resource.entries.cancellation_request'))
                            ->formatStateUsing(fn (bool $state) => $state ? __('Yes') : __('No'))
                            ->color(fn (bool $state) => $state ? 'danger' : 'gray'),

                    ])->columns(2),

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
            'midtransPaymentAttempts',
            'paymentResponses',
            'installment',
        ]);

        return $data;
    }
}

<?php

namespace App\Filament\Resources\Transactions;

use App\Enums\CourierCode;
use App\Enums\TransactionBillingStatus;
use App\Enums\TransactionStatus;
use App\Exports\SelectedTransactionsExport;
use App\Filament\Resources\Transactions\Pages\EditTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\Transaction;
use App\Modules\TransactionReceipt\Services\TransactionShipmentDocumentService;
use App\Services\NavigationBadgeCache;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

class TransactionResource extends Resource
{
    protected static ?string $model = Transaction::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('admin/transaction-resource.navigation_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin/transaction-resource.navigation_group');
    }

    public static function getModelLabel(): string
    {
        return __('admin/transaction-resource.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin/transaction-resource.plural_model_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin/transaction-resource.fields.order_information'))
                    ->schema([
                        TextInput::make('uuid')
                            ->label(__('admin/transaction-resource.fields.order_id'))
                            ->disabled(),
                        TextInput::make('payment_type')
                            ->label(__('admin/transaction-resource.fields.payment_type'))
                            ->formatStateUsing(fn (?string $state, ?Transaction $record): string => self::getPaymentTypeLabel($state, $record?->payment_method))
                            ->disabled()
                            ->dehydrated(false),
                        DateTimePicker::make('timelimit')
                            ->label(__('admin/transaction-resource.fields.timelimit')),
                    ])->columns(2),

                Section::make(__('admin/transaction-resource.fields.customer_notes'))
                    ->schema([
                        Textarea::make('notes')
                            ->label(__('admin/transaction-resource.fields.notes'))
                            ->rows(3),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('uuid')
                    ->label(__('admin/transaction-resource.columns.order'))
                    ->getStateUsing(fn (Transaction $record): string => $record->code ?? '-')
                    ->searchable()
                    ->description(fn (Transaction $record) => $record->created_at->format('d M Y, H:i'))
                    ->tooltip(fn (Transaction $record) => $record->uuid),

                TextColumn::make('customer.full_name')
                    ->label(__('admin/transaction-resource.columns.customer'))
                    ->description(fn (Transaction $record) => $record->customer?->email)
                    ->searchable(),

                TextColumn::make('total_amount')
                    ->label(__('admin/transaction-resource.columns.total'))
                    ->money('IDR')
                    ->sortable(),

                TextColumn::make('total_items')
                    ->label(__('admin/transaction-resource.columns.items'))
                    ->suffix(' items'),

                TextColumn::make('shipping_method')
                    ->label(__('admin/transaction-resource.columns.shipping_method'))
                    ->getStateUsing(function (Transaction $record): string {
                        $details = $record->shippingDetails;

                        if ($details->isEmpty()) {
                            return '-';
                        }

                        $allPickup = $details->every(fn ($detail) => strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value);
                        if ($allPickup) {
                            return __('admin/transaction-resource.columns.pickup_only');
                        }

                        return $details
                            ->pluck('courier_name')
                            ->filter()
                            ->unique()
                            ->implode(', ');
                    })
                    ->toggleable(),

                TextColumn::make('shipping_address')
                    ->label(__('admin/transaction-resource.columns.shipping_address'))
                    ->getStateUsing(function (Transaction $record): string {
                        $details = $record->shippingDetails;

                        if ($details->isNotEmpty() && $details->every(fn ($detail) => strtolower((string) $detail->courier_code) === CourierCode::PICKUP->value)) {
                            return __('admin/transaction-resource.columns.pickup_no_address');
                        }

                        $address = $record->address;
                        if (! $address) {
                            return '-';
                        }

                        return implode(', ', array_filter([
                            $address->address,
                            $address->village?->name,
                            $address->subDistrict?->name,
                            $address->district?->name,
                            $address->province?->name,
                            $address->postal_code,
                        ]));
                    })
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                TextColumn::make('billing_status')
                    ->label('Billing')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),

                // Tables\Columns\IconColumn::make('cod')
                //     ->boolean()
                //     ->label(__('admin/transaction-resource.columns.cod'))
                //     ->trueIcon('heroicon-m-check')
                //     ->falseIcon('heroicon-m-x-mark'),

                TextColumn::make('created_at')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->dateTime('d M Y, H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'customer',
                'address.province',
                'address.district',
                'address.subDistrict',
                'address.village',
                'shippingDetails',
            ]))
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin/transaction-resource.fields.status'))
                    ->options(TransactionStatus::class)
                    ->multiple()
                    ->preload(),

                SelectFilter::make('billing_status')
                    ->label(__('admin/transaction-resource.filters.billing_status'))
                    ->options(TransactionBillingStatus::class)
                    ->multiple()
                    ->preload(),

                Filter::make('created_at')
                    ->label(__('admin/transaction-resource.filters.created_at'))
                    ->schema([
                        DatePicker::make('created_from')
                            ->label(__('admin/transaction-resource.filters.created_from')),
                        DatePicker::make('created_until')
                            ->label(__('admin/transaction-resource.filters.created_until')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['created_from'],
                                fn (Builder $query): Builder => $query->whereDate(
                                    'created_at',
                                    '>=',
                                    $data['created_from']
                                )
                            )
                            ->when(
                                $data['created_until'],
                                fn (Builder $query): Builder => $query->whereDate(
                                    'created_at',
                                    '<=',
                                    $data['created_until']
                                )
                            );
                    })
                    ->columns(2),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),

                    Action::make('row_billing_submitted')
                        ->label('Tandai Tagihan Diajukan')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment() && in_array($record->billing_status, [TransactionBillingStatus::pending, TransactionBillingStatus::failed], true))
                        ->action(function (Transaction $record): void {
                            $record->update(['billing_status' => TransactionBillingStatus::submitted->value]);

                            Notification::make()
                                ->title('Billing status updated')
                                ->success()
                                ->send();
                        }),

                    Action::make('row_billing_paid')
                        ->label('Tandai Tagihan Lunas')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment() && $record->billing_status === TransactionBillingStatus::submitted)
                        ->action(function (Transaction $record): void {
                            $record->update(['billing_status' => TransactionBillingStatus::paid->value]);

                            Notification::make()
                                ->title('Billing status updated')
                                ->success()
                                ->send();
                        }),

                    Action::make('row_billing_failed')
                        ->label('Tandai Tagihan Gagal')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (Transaction $record): bool => $record->isFullCreditPayment() && $record->billing_status === TransactionBillingStatus::submitted)
                        ->action(function (Transaction $record): void {
                            $record->update(['billing_status' => TransactionBillingStatus::failed->value]);

                            Notification::make()
                                ->title('Billing status updated')
                                ->success()
                                ->send();
                        }),
                ])
                    ->label('Actions')
                    ->icon('heroicon-o-ellipsis-horizontal')
                    ->color('gray'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('download_selected')
                        ->label('Download transaksi terpilih')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('gray')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            return Excel::download(
                                new SelectedTransactionsExport($records->values()),
                                'transaksi-terpilih-'.now()->format('Ymd-His').'.xlsx'
                            );
                        }),

                    BulkAction::make('print_shipment_labels')
                        ->label('Cetak label pengiriman')
                        ->icon('heroicon-o-truck')
                        ->color('gray')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): mixed {
                            try {
                                $archivePath = app(TransactionShipmentDocumentService::class)->createDeliveryArchive($records);

                                if ($archivePath === null) {
                                    Notification::make()
                                        ->title('Tidak ada paket delivery yang dapat dicetak')
                                        ->warning()
                                        ->send();

                                    return null;
                                }

                                return response()
                                    ->download($archivePath, 'labels-'.now()->format('Ymd-His').'.zip', ['Content-Type' => 'application/zip'])
                                    ->deleteFileAfterSend(true);
                            } catch (\Throwable $exception) {
                                Notification::make()
                                    ->title('Label pengiriman gagal dibuat')
                                    ->body($exception->getMessage())
                                    ->danger()
                                    ->send();

                                return null;
                            }
                        }),

                    BulkAction::make('billing_submitted')
                        ->label('Tandai Tagihan Diajukan')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if (
                                    ! $record->isFullCreditPayment()
                                    || ! in_array($record->billing_status, [TransactionBillingStatus::pending, TransactionBillingStatus::failed], true)
                                ) {
                                    $skipped++;

                                    continue;
                                }

                                $record->update(['billing_status' => TransactionBillingStatus::submitted->value]);
                                $updated++;
                            }

                            Notification::make()
                                ->title('Billing status updated')
                                ->body("Updated: {$updated}, skipped: {$skipped}")
                                ->success()
                                ->send();
                        }),

                    BulkAction::make('billing_paid')
                        ->label('Tandai Tagihan Lunas')
                        ->icon('heroicon-o-check-badge')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if (! $record->isFullCreditPayment() || $record->billing_status !== TransactionBillingStatus::submitted) {
                                    $skipped++;

                                    continue;
                                }

                                $record->update(['billing_status' => TransactionBillingStatus::paid->value]);
                                $updated++;
                            }

                            Notification::make()
                                ->title('Billing status updated')
                                ->body("Updated: {$updated}, skipped: {$skipped}")
                                ->success()
                                ->send();
                        }),

                    BulkAction::make('billing_failed')
                        ->label('Tandai Tagihan Gagal')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            $updated = 0;
                            $skipped = 0;

                            foreach ($records as $record) {
                                if (! $record->isFullCreditPayment() || $record->billing_status !== TransactionBillingStatus::submitted) {
                                    $skipped++;

                                    continue;
                                }

                                $record->update(['billing_status' => TransactionBillingStatus::failed->value]);
                                $updated++;
                            }

                            Notification::make()
                                ->title('Billing status updated')
                                ->body("Updated: {$updated}, skipped: {$skipped}")
                                ->success()
                                ->send();
                        }),

                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransactions::route('/'),
            'view' => ViewTransaction::route('/{record}'),
            'edit' => EditTransaction::route('/{record}/edit'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) NavigationBadgeCache::getTransactionCountByStatus(TransactionStatus::packed);
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getPaymentTypeLabel(?string $paymentType, ?string $paymentMethod = null): string
    {
        return match ($paymentType) {
            'installment' => __('admin/transaction-resource.payment_types.installment'),
            'full' => $paymentMethod === 'saldo'
                ? __('admin/transaction-resource.payment_types.balance')
                : __('admin/transaction-resource.payment_types.full'),
            null => __('messages.midtrans_channel_pending'),
            default => strtoupper(str_replace('_', ' ', $paymentType)),
        };
    }
}

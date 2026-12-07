<?php

namespace App\Modules\TransactionReceipt\Services;

use App\Enums\CourierCode;
use App\Enums\TransactionStatus;
use App\Models\Transaction;
use App\Models\TransactionShippingDetail;
use App\Modules\TransactionReceipt\Data\ShipmentDocumentData;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

final class TransactionShipmentDocumentService
{
    private const STORAGE_DIRECTORY = 'receipts/shipments';

    public function storageDisk(): string
    {
        return (string) config('filesystems.upload_disk', 'public');
    }

    public function ensureLabel(Transaction $transaction, TransactionShippingDetail $shipment): string
    {
        return $this->ensure($transaction, $shipment, 'label');
    }

    public function ensurePickupSlip(Transaction $transaction, TransactionShippingDetail $shipment): string
    {
        return $this->ensure($transaction, $shipment, 'pickup');
    }

    public function downloadLabel(Transaction $transaction, TransactionShippingDetail $shipment): StreamedResponse|Response
    {
        $path = $this->ensureLabel($transaction, $shipment);

        return $this->download($path, 'label-'.$this->filename($transaction, $shipment).'.pdf');
    }

    public function downloadPickupSlip(Transaction $transaction, TransactionShippingDetail $shipment): StreamedResponse|Response
    {
        $path = $this->ensurePickupSlip($transaction, $shipment);

        return $this->download($path, 'pickup-'.$this->filename($transaction, $shipment).'.pdf');
    }

    /**
     * @param  Collection<int, Transaction>  $records
     */
    public function createDeliveryArchive(Collection $records): ?string
    {
        $transactions = $records
            ->filter(fn ($record): bool => $record instanceof Transaction && $record->status !== TransactionStatus::cancelled)
            ->values();
        $transactions = new \Illuminate\Database\Eloquent\Collection($transactions->all());
        $transactions->loadMissing([
            'shippingDetails.warehouse.village',
            'shippingDetails.warehouse.district',
            'shippingDetails.warehouse.province',
            'customer',
            'address.village',
            'address.subDistrict',
            'address.district',
            'address.province',
            'products',
        ]);

        $shipments = $transactions
            ->flatMap(fn (Transaction $transaction): Collection => $transaction->shippingDetails
                ->reject(fn (TransactionShippingDetail $shipment): bool => $this->isPickup($shipment))
                ->map(fn (TransactionShippingDetail $shipment): array => [$transaction, $shipment]))
            ->values();

        if ($shipments->isEmpty()) {
            return null;
        }

        $archivePath = tempnam(sys_get_temp_dir(), 'shipment-labels-');

        if ($archivePath === false) {
            throw new \RuntimeException('Unable to allocate a temporary shipment archive.');
        }

        $archive = new ZipArchive;

        try {
            if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('Unable to create a shipment archive.');
            }

            $disk = Storage::disk($this->storageDisk());
            foreach ($shipments as [$transaction, $shipment]) {
                $path = $this->ensureLabel($transaction, $shipment);
                $contents = $disk->get($path);

                if ($contents === null) {
                    throw new \RuntimeException('Unable to read a generated shipment label.');
                }

                $archive->addFromString('label-'.$this->filename($transaction, $shipment).'.pdf', $contents);
            }

            $archive->close();

            return $archivePath;
        } catch (Throwable $exception) {
            $archive->close();
            @unlink($archivePath);

            throw $exception;
        }
    }

    private function ensure(Transaction $transaction, TransactionShippingDetail $shipment, string $type): string
    {
        abort_unless((int) $shipment->transaction_id === (int) $transaction->getKey(), 404);
        abort_if($transaction->status === TransactionStatus::cancelled, 422, __('Pesanan dibatalkan.'));
        abort_if($type === 'label' && $shipment->isPickup(), 422, __('Paket pickup tidak menggunakan label pengiriman.'));
        abort_if($type === 'pickup' && (! $shipment->isPickup() || ! in_array($shipment->status, ['ready_for_pickup', 'picked_up'], true)), 422, __('Paket belum siap diambil.'));

        $data = $this->map($transaction, $shipment, $type);
        $path = self::STORAGE_DIRECTORY.'/'.$type.'/'.$this->filename($transaction, $shipment, $data).'.pdf';
        $disk = Storage::disk($this->storageDisk());

        if ($disk->exists($path)) {
            return $path;
        }

        $contents = $this->render($data);
        if ($contents === '' || ! $disk->put($path, $contents)) {
            throw new \RuntimeException('Shipment document could not be saved to storage.');
        }

        return $path;
    }

    private function download(string $path, string $filename): StreamedResponse|Response
    {
        return Storage::disk($this->storageDisk())->download($path, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    private function map(Transaction $transaction, TransactionShippingDetail $shipment, string $type): ShipmentDocumentData
    {
        $transaction->loadMissing([
            'customer',
            'address.province',
            'address.district',
            'address.subDistrict',
            'address.village',
            'products',
            'shippingDetails.warehouse',
        ]);

        $warehouse = $shipment->warehouse;
        $warehouseId = (string) $shipment->warehouse_id;
        $products = $transaction->products
            ->filter(fn ($product): bool => (string) $product->warehouse_id === $warehouseId)
            ->map(fn ($product): array => [
                'name' => (string) $product->display_product_name,
                'code' => (string) ($product->product_code ?: data_get($product->product_snapshot, 'product_code', '-')),
                'variation' => (string) ($product->display_variant_name ?: '-'),
                'sku' => (string) ($product->variant_sku ?: $product->product_code ?: '-'),
                'quantity' => (string) $product->quantity,
                'amount' => $this->money($product->subtotal),
            ])->values()->all();

        $orderCode = (string) ($transaction->code ?: $transaction->uuid ?: $transaction->getKey());
        $trackingCode = $this->nullableText($shipment->receipt_code ?? null);
        $barcodeValue = $trackingCode ?: $orderCode.'-WH'.$warehouseId.'-'.$shipment->getKey();

        return new ShipmentDocumentData(
            documentTitle: $type === 'pickup' ? 'Bukti Pengambilan' : 'Label Pengiriman',
            storeName: (string) (app(\App\Settings\GeneralSettings::class)->site_name ?: config('app.name')),
            storeLogo: null,
            storeAddress: $this->nullableText(app(\App\Settings\GeneralSettings::class)->address),
            storePhone: $this->nullableText(app(\App\Settings\GeneralSettings::class)->phone ?: app(\App\Settings\GeneralSettings::class)->wa_phone),
            storeEmail: $this->nullableText(app(\App\Settings\GeneralSettings::class)->email),
            receiverName: (string) ($transaction->customer?->full_name ?: '-'),
            receiverPhone: $this->nullableText($transaction->address?->phone ?: $transaction->customer?->phone),
            receiverAddress: $this->address($transaction),
            orderCode: $orderCode,
            trackingCode: $trackingCode,
            orderDate: optional($transaction->created_at)->format('d M Y H:i') ?: '-',
            courierName: (string) ($shipment->courier_name ?: $shipment->courier_code ?: 'Pickup'),
            warehouseName: (string) ($warehouse?->name ?: '-'),
            warehouseAddress: $this->warehouseAddress($warehouse),
            weight: number_format((float) ($shipment->weight ?: 0), 0, ',', '.').' gram',
            delivery: (string) ($shipment->estimation ?: '-'),
            status: (string) ($shipment->status ?? 'packed'),
            buyerNote: $this->nullableText($transaction->notes) ?: '-',
            products: $products,
            barcodeValue: $barcodeValue,
            barcodeImage: null,
            qrImage: null,
        );
    }

    private function render(ShipmentDocumentData $document): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('transaction-receipt.shipment', compact('document'))->render(), 'UTF-8');
        $dompdf->setPaper('a6', 'landscape');
        $dompdf->render();

        return $dompdf->output();
    }

    private function filename(Transaction $transaction, TransactionShippingDetail $shipment, ?ShipmentDocumentData $data = null): string
    {
        $code = Str::slug((string) ($transaction->code ?: $transaction->uuid), '-');
        $warehouse = Str::slug((string) ($shipment->warehouse?->name ?: $shipment->warehouse_id), '-');
        $version = $data ? substr(sha1(json_encode([
            $shipment->receipt_code ?? null,
            $shipment->status ?? null,
            $shipment->updated_at?->getTimestamp(),
            $shipment->dispatched_at ?? null,
            $shipment->fulfilled_at ?? null,
            $shipment->ready_at ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 12) : 'current';

        return $code.'-shipment-'.$shipment->getKey().'-'.$warehouse.'-'.$version;
    }

    private function isPickup(TransactionShippingDetail $shipment): bool
    {
        return strtolower((string) $shipment->courier_code) === CourierCode::PICKUP->value;
    }

    private function address(Transaction $transaction): string
    {
        $address = $transaction->address;

        return $address ? implode(', ', array_filter([
            $address->address,
            $address->village?->name,
            $address->subDistrict?->name,
            $address->district?->name,
            $address->province?->name,
            $address->postal_code,
        ])) : '-';
    }

    private function warehouseAddress(mixed $warehouse): string
    {
        return $warehouse ? implode(', ', array_filter([
            $warehouse->address,
            $warehouse->village?->name,
            $warehouse->district?->name,
            $warehouse->province?->name,
            $warehouse->postal_code,
        ])) : '-';
    }

    private function money(float|int|string|null $amount): string
    {
        return 'Rp '.number_format((float) $amount, 0, ',', '.');
    }

    private function nullableText(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

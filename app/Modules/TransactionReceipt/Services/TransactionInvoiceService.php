<?php

namespace App\Modules\TransactionReceipt\Services;

use App\Models\Transaction;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class TransactionInvoiceService
{
    private const STORAGE_DIRECTORY = 'receipts/invoices';

    public function storageDisk(): string
    {
        return (string) config('filesystems.upload_disk', 'public');
    }

    public function ensure(Transaction $transaction): string
    {
        $transaction->loadMissing(['customer', 'address', 'products']);
        $identity = Str::slug((string) ($transaction->code ?: $transaction->uuid ?: $transaction->getKey()), '-');
        $version = substr(sha1((string) ($transaction->updated_at?->getTimestamp() ?: 'current')), 0, 12);
        $path = self::STORAGE_DIRECTORY.'/'.$identity.'-'.$version.'.pdf';
        $disk = Storage::disk($this->storageDisk());

        if ($disk->exists($path)) {
            return $path;
        }

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('transaction-receipt.invoice', compact('transaction'))->render(), 'UTF-8');
        $dompdf->setPaper('a4', 'portrait');
        $dompdf->render();

        if (! $disk->put($path, $dompdf->output())) {
            throw new \RuntimeException('Invoice could not be saved to storage.');
        }

        return $path;
    }

    public function download(Transaction $transaction): StreamedResponse|Response
    {
        $path = $this->ensure($transaction);

        return Storage::disk($this->storageDisk())->download($path, 'invoice-'.Str::slug((string) ($transaction->code ?: $transaction->uuid), '-').'.pdf', [
            'Content-Type' => 'application/pdf',
        ]);
    }
}

<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 3mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 7pt; }
        .label { border: 1px solid #222; padding: 3mm; }
        h1 { margin: 0; font-size: 12pt; }
        .muted { color: #555; }
        .wide { width: 100%; border-collapse: collapse; }
        .wide td { vertical-align: top; padding: 1mm 0; }
        .right { text-align: right; }
        .chip { border: 1px solid #222; padding: 1.5mm; text-align: center; font-weight: bold; }
        .items { width: 100%; border-collapse: collapse; margin-top: 2mm; }
        .items th, .items td { border-bottom: 1px solid #555; padding: 1mm; text-align: left; }
        .items .number { text-align: right; }
        .barcode { margin-top: 2mm; text-align: center; font-size: 9pt; letter-spacing: .5pt; }
    </style>
</head>
<body>
<div class="label">
    <table class="wide"><tr><td><h1>{{ $document->documentTitle }}</h1><strong>{{ $document->storeName }}</strong><br><span class="muted">{{ $document->storeAddress ?: '-' }}</span></td><td class="right"><strong>{{ $document->orderCode }}</strong><br>{{ $document->orderDate }}</td></tr></table>
    <table class="wide" style="margin-top: 2mm"><tr><td style="width: 58%"><strong>Penerima</strong><br>{{ $document->receiverName }}<br>{{ $document->receiverPhone ?: '-' }}<br>{{ $document->receiverAddress }}</td><td><strong>Asal Gudang</strong><br>{{ $document->warehouseName }}<br>{{ $document->warehouseAddress }}</td></tr></table>
    <table class="wide" style="margin-top: 2mm"><tr><td class="chip">{{ $document->courierName }}</td><td class="chip">{{ $document->status }}</td><td class="chip">{{ $document->weight }}</td><td class="chip">{{ $document->trackingCode ?: 'Tanpa resi' }}</td></tr></table>
    <div class="barcode">{{ $document->barcodeValue }}</div>
    <table class="items"><thead><tr><th>Produk</th><th>Variant</th><th class="number">Qty</th><th class="number">Total</th></tr></thead><tbody>
    @foreach ($document->products as $product)<tr><td>{{ $product['name'] }}</td><td>{{ $product['variation'] }}</td><td class="number">{{ $product['quantity'] }}</td><td class="number">{{ $product['amount'] }}</td></tr>@endforeach
    </tbody></table>
    <p class="muted">Catatan: {{ $document->buyerNote }}</p>
</div>
</body>
</html>

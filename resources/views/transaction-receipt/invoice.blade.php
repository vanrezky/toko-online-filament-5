<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 18mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 10pt; }
        h1 { margin: 0; font-size: 20pt; }
        .muted { color: #555; }
        .header, .meta, .totals { width: 100%; border-collapse: collapse; }
        .header td, .meta td { vertical-align: top; }
        .header .right, .totals .right { text-align: right; }
        .rule { border-bottom: 1px solid #222; margin: 8mm 0; }
        .meta td { padding: 2mm 0; }
        .items { width: 100%; border-collapse: collapse; margin-top: 10mm; }
        .items th, .items td { border-bottom: 1px solid #bbb; padding: 3mm 2mm; text-align: left; }
        .items th { background: #f3f3f3; }
        .items .number { text-align: right; }
        .totals { margin-top: 8mm; }
        .totals td { padding: 2mm; }
        .total { font-size: 13pt; font-weight: bold; border-top: 2px solid #111; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                <h1>Invoice</h1>
                <div class="muted">{{ config('app.name') }}</div>
            </td>
            <td class="right">
                <strong>{{ $transaction->code ?: $transaction->uuid }}</strong><br>
                <span class="muted">{{ optional($transaction->created_at)->format('d M Y H:i') ?: '-' }}</span>
            </td>
        </tr>
    </table>
    <div class="rule"></div>
    <table class="meta">
        <tr>
            <td style="width: 50%;"><strong>Customer</strong><br>{{ $transaction->customer?->full_name ?: '-' }}<br>{{ $transaction->customer?->email ?: '-' }}<br>{{ $transaction->customer?->phone ?: '-' }}</td>
            <td><strong>Address</strong><br>{{ $transaction->address?->address ?: '-' }}<br>{{ $transaction->address?->postal_code ?: '' }}</td>
        </tr>
    </table>
    <table class="items">
        <thead><tr><th>Product</th><th>Variant</th><th class="number">Qty</th><th class="number">Price</th><th class="number">Total</th></tr></thead>
        <tbody>
            @foreach ($transaction->products as $product)
                <tr>
                    <td>{{ $product->display_product_name }}</td>
                    <td>{{ $product->display_variant_name ?: '-' }}</td>
                    <td class="number">{{ $product->quantity }}</td>
                    <td class="number">Rp {{ number_format((float) $product->price, 0, ',', '.') }}</td>
                    <td class="number">Rp {{ number_format((float) $product->subtotal, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <table class="totals">
        <tr><td>Subtotal</td><td class="right">Rp {{ number_format((float) $transaction->subtotal, 0, ',', '.') }}</td></tr>
        <tr><td>Shipping</td><td class="right">Rp {{ number_format((float) $transaction->shipping_cost, 0, ',', '.') }}</td></tr>
        <tr class="total"><td>Total</td><td class="right">Rp {{ number_format((float) $transaction->total_amount, 0, ',', '.') }}</td></tr>
    </table>
</body>
</html>

<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
        <table class="w-full min-w-full divide-y divide-gray-200 whitespace-nowrap text-sm dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-800">
                <tr>
                    <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">Produk</th>
                    <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">Variant</th>
                    <th scope="col" class="px-4 py-3 text-right font-medium text-gray-500 dark:text-gray-400">Qty</th>
                    <th scope="col" class="px-4 py-3 text-right font-medium text-gray-500 dark:text-gray-400">Harga</th>
                    <th scope="col" class="px-4 py-3 text-right font-medium text-gray-500 dark:text-gray-400">Total Bayar</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
                @foreach ($getState() ?? [] as $product)
                    @php
                        $name = data_get($product, 'display_product_name', data_get($product, 'product_name', 'Produk'));
                        $image = data_get($product, 'product_snapshot.featured_image_url') ?: asset('images/placeholders/product-snapshot.svg');
                        $total = data_get($product, 'line_subtotal') ?? data_get($product, 'subtotal', 0);
                    @endphp
                    <tr>
                        <td class="px-4 py-3 text-gray-950 dark:text-white">
                            <div class="flex items-center gap-3">
                                <img src="{{ $image }}" alt="{{ $name }}" class="h-10 w-10 shrink-0 rounded object-cover" style="width: 40px; height: 40px; object-fit: cover" loading="lazy">
                                <span class="whitespace-normal font-medium">{{ $name }}</span>
                            </div>
                        </td>
                        <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ data_get($product, 'display_variant_name') ?: '-' }}</td>
                        <td class="px-4 py-3 text-right text-gray-700 dark:text-gray-300">{{ data_get($product, 'quantity', 0) }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap text-gray-700 dark:text-gray-300">Rp {{ number_format((float) data_get($product, 'price', 0), 2, ',', '.') }}</td>
                        <td class="px-4 py-3 text-right whitespace-nowrap font-medium text-gray-950 dark:text-white">Rp {{ number_format((float) $total, 2, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-dynamic-component>

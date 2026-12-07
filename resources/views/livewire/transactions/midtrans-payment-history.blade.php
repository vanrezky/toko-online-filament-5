<div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
    <table class="w-full min-w-full divide-y divide-gray-200 whitespace-nowrap text-sm dark:divide-gray-700">
        <thead class="bg-gray-50 dark:bg-gray-800">
            <tr>
                <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">ID transaksi</th>
                <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">Status</th>
                <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">Mode</th>
                <th scope="col" class="px-4 py-3 text-left font-medium text-gray-500 dark:text-gray-400">Waktu</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
            @forelse ($paymentAttempts as $attempt)
                <tr>
                    <td class="px-4 py-3 font-mono text-gray-950 dark:text-white">
                        <div class="flex items-center gap-2">
                            {{ $attempt->order_id }}
                            <button
                                type="button"
                                class="font-sans text-primary-600 hover:underline dark:text-primary-400"
                                x-on:click="navigator.clipboard.writeText($event.currentTarget.dataset.copy)"
                                data-copy="{{ $attempt->order_id }}"
                            >
                                Salin
                            </button>
                        </div>
                    </td>
                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                        {{ $loop->first ? 'Terbaru' : 'Riwayat' }}
                    </td>
                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $attempt->mode ?: '-' }}</td>
                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                        {{ $attempt->created_at?->format('d M Y, H:i') ?: '-' }}
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">
                        Belum ada riwayat ID Midtrans.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

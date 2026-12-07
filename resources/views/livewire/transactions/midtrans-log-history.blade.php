<div class="space-y-6">
    <section class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">Riwayat ID Pesanan Midtrans</h2>

        @forelse ($paymentAttempts as $attempt)
            <div class="grid gap-4 rounded-lg border border-gray-200 p-4 text-sm dark:border-gray-700 sm:grid-cols-2">
                <div>
                    <p class="text-gray-500 dark:text-gray-400">ID transaksi</p>
                    <div class="mt-1 flex items-start gap-2">
                        <code class="break-all text-gray-950 dark:text-white">{{ $attempt->order_id }}</code>
                        <button
                            type="button"
                            class="shrink-0 text-primary-600 hover:underline dark:text-primary-400"
                            x-on:click="navigator.clipboard.writeText($event.currentTarget.dataset.copy)"
                            data-copy="{{ $attempt->order_id }}"
                        >
                            Salin
                        </button>
                    </div>
                </div>
                <div>
                    <p class="text-gray-500 dark:text-gray-400">Status</p>
                    <p class="mt-1">
                        <span @class([
                            'inline-flex rounded-full px-2 py-1 text-xs font-medium',
                            'bg-success-50 text-success-700 dark:bg-success-400/10 dark:text-success-400' => $loop->first,
                            'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300' => ! $loop->first,
                        ])>
                            {{ $loop->first ? 'Terbaru' : 'Riwayat' }}
                        </span>
                    </p>
                </div>
                <div>
                    <p class="text-gray-500 dark:text-gray-400">Mode</p>
                    <p class="mt-1 text-gray-950 dark:text-white">{{ $attempt->mode ?: '-' }}</p>
                </div>
                <div>
                    <p class="text-gray-500 dark:text-gray-400">Waktu</p>
                    <p class="mt-1 text-gray-950 dark:text-white">{{ $attempt->created_at?->format('d M Y, H:i') ?: '-' }}</p>
                </div>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada riwayat ID Midtrans.</p>
        @endforelse
    </section>

    <section class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">Log Integrasi Midtrans</h2>

        @if (! $canViewIntegrationLogs)
            <p class="text-sm text-gray-500 dark:text-gray-400">Anda tidak memiliki izin untuk melihat log integrasi.</p>
        @else
            @forelse ($integrationResponses as $response)
                <details class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                    <summary class="cursor-pointer text-sm font-medium text-gray-950 dark:text-white">
                        {{ $response->source ?: 'Midtrans' }}
                        · {{ $response->payment_channel ?: 'Kanal pembayaran tidak diketahui' }}
                        · {{ $response->created_at?->format('d M Y, H:i') ?: '-' }}
                    </summary>
                    <pre class="mt-4 overflow-auto rounded-lg bg-gray-50 p-3 text-xs text-gray-800 dark:bg-gray-950 dark:text-gray-200">{{ json_encode($response->response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                </details>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada log integrasi Midtrans.</p>
            @endforelse
        @endif
    </section>
</div>

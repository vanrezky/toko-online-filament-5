<ul class="divide-y divide-gray-200 dark:divide-white/10">
    @foreach ($getState() as $attempt)
        <li
            class="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0"
            x-data="{ feedback: '' }"
        >
            <div class="flex w-full min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                <span class="min-w-0 font-medium" style="overflow-wrap: anywhere">{{ $attempt['order_id'] }}</span>
                @if ($loop->first)
                    <x-filament::badge color="gray">{{ __('admin/transaction-resource.midtrans_history.latest') }}</x-filament::badge>
                @endif
                @if ($attempt['attempted_at'])
                    <span class="text-sm text-gray-600 dark:text-gray-300">{{ $attempt['attempted_at'] }}</span>
                @endif
            </div>

            <x-filament::button
                type="button"
                size="sm"
                class="max-sm:min-h-11 max-sm:min-w-11"
                color="gray"
                :aria-label="__('admin/transaction-resource.midtrans_history.copy_id', ['id' => $attempt['order_id']])"
                x-on:click="
                    feedback = '';
                    try {
                        await navigator.clipboard.writeText(@js($attempt['order_id']));
                        feedback = @js(__('admin/transaction-resource.copy.copied'));
                    } catch {
                        feedback = @js(__('admin/transaction-resource.midtrans_history.copy_failed'));
                    }
                "
            >
                {{ __('admin/transaction-resource.midtrans_history.copy') }}
            </x-filament::button>

            @if ($attempt['log_url'])
                <x-filament::link :href="$attempt['log_url']" size="sm" class="max-sm:min-h-11 max-sm:min-w-11">
                    {{ __('admin/transaction-resource.midtrans_history.view_log') }}
                </x-filament::link>
            @else
                <span class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('admin/transaction-resource.midtrans_history.' . $attempt['log_status']) }}
                </span>
            @endif

            <span role="status" x-text="feedback" class="text-sm"></span>
        </li>
    @endforeach
</ul>

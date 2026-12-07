<script setup>
import { nextTick, ref, useId, watch } from "vue";
import { useI18n } from "vue-i18n";
import { X } from "lucide-vue-next";
import Button from "@frontend/components/UI/Button.vue";
import { toast } from "vue-sonner";
import { formatDate } from "../../lib/utils";
import { getOrderStatusColor, getOrderStatusLabel } from "../../lib/order-status";

defineProps({ groups: { type: Array, required: true }, dateFormat: { type: Object, required: true } });
const open = defineModel({ type: Boolean, required: true });
const dialog = ref(null);
const titleId = useId();
const { t } = useI18n();

watch(open, async (value) => {
    await nextTick();
    if (value && !dialog.value.open) dialog.value.showModal();
    if (!value && dialog.value.open) dialog.value.close();
});

const copyTracking = async (tracking) => {
    if (!tracking || !navigator.clipboard) return;
    try {
        await navigator.clipboard.writeText(tracking);
        toast.success(t("labels.order.tracking_copied"));
    } catch {
        toast.error(t("labels.order.copy_tracking_failed"));
    }
};
</script>

<template>
    <dialog ref="dialog" :aria-labelledby="titleId" class="fixed inset-x-0 bottom-0 m-0 max-h-[90vh] w-full max-w-none overflow-y-auto rounded-t-2xl bg-background p-6 text-foreground backdrop:bg-foreground/50 sm:inset-0 sm:m-auto sm:max-w-2xl sm:rounded-2xl md:p-8" @close="open = false" @click.self="dialog.close()">
                <div class="flex items-start justify-between gap-4 border-b border-border pb-4">
                    <div>
                        <h2 :id="titleId" class="text-lg font-bold text-foreground">{{ t('labels.order.tracking_title') }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">{{ t('labels.order.tracking_description') }}</p>
                    </div>
                    <Button type="button" @click="dialog.close()" :aria-label="t('labels.order.close_tracking')" class="rounded-lg p-2 text-muted-foreground hover:bg-secondary"><X class="h-5 w-5" /></Button>
                </div>
                <div class="mt-5 space-y-4">
                    <article v-for="group in groups" :key="group.id || group.warehouse_id" class="rounded-xl border border-border bg-secondary p-4">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-bold text-foreground">{{ group.warehouse_name }}</h3>
                                <p class="mt-1 text-xs text-muted-foreground">{{ group.courier_name || group.courier_code }}</p>
                            </div>
                            <span class="rounded-full border px-2 py-1 text-[11px] font-semibold" :class="getOrderStatusColor(group.status)">{{ getOrderStatusLabel(group.status, t) }}</span>
                        </div>
                        <div class="mt-3 grid gap-2 text-xs text-muted-foreground sm:grid-cols-2">
                            <p v-if="group.receipt_code" class="sm:col-span-2"><span class="font-semibold text-foreground">{{ t('labels.order.tracking_number') }}:</span> {{ group.receipt_code }} <Button type="button" class="ml-2 rounded border border-border px-2 py-1" @click="copyTracking(group.receipt_code)">{{ t('labels.order.copy_tracking') }}</Button></p>
                            <p v-if="group.is_pickup && group.warehouse_address" class="sm:col-span-2">{{ group.warehouse_address }}</p>
                            <p v-if="group.ready_at"><span class="font-semibold text-foreground">{{ t('labels.order.ready_at') }}:</span> {{ formatDate(group.ready_at, dateFormat) }}</p>
                            <p v-if="group.dispatched_at"><span class="font-semibold text-foreground">{{ t('labels.order.dispatched_at') }}:</span> {{ formatDate(group.dispatched_at, dateFormat) }}</p>
                            <p v-if="group.fulfilled_at"><span class="font-semibold text-foreground">{{ t('labels.order.fulfilled_at') }}:</span> {{ formatDate(group.fulfilled_at, dateFormat) }}</p>
                        </div>
                    </article>
                </div>
    </dialog>
</template>

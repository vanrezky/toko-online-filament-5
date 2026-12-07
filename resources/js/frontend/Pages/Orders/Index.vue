<script setup>
import ShipmentTrackingDialog from "./ShipmentTrackingDialog.vue";
import Button from "@frontend/components/UI/Button.vue";
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { Link, router } from "@inertiajs/vue3";
import TemplateWrapper from "../../components/TemplateWrapper.vue";
import AccountShell from "../../components/Account/AccountShell.vue";
import { useI18n } from "vue-i18n";
import { Package, Eye, Truck, RotateCcw, MessageCircle, XCircle } from "lucide-vue-next";
import { formatCurrency, formatDate } from "../../lib/utils";
import Card from "../../components/UI/Card.vue";
import { ORDER_STATUS_FILTERS, getOrderStatusColor, getOrderStatusLabel } from "../../lib/order-status";

const props = defineProps({ orders: Object, activeStatus: String });
const { t } = useI18n();
const activeTab = ref(props.activeStatus || "all");
const items = ref([]);
const isLoadingMore = ref(false);
const tabs = ORDER_STATUS_FILTERS;
const nextPageUrl = computed(() => props.orders?.links?.next || null);
const currentPage = computed(() => props.orders?.meta?.current_page || 1);

const syncItemsFromProps = () => {
    const newItems = props.orders?.data || [];
    if (currentPage.value <= 1) {
        items.value = newItems;
        return;
    }
    const existingIds = new Set(items.value.map((order) => order.id));
    for (const order of newItems) {
        if (!existingIds.has(order.id)) items.value.push(order);
    }
};

watch(() => props.activeStatus, (status) => { activeTab.value = status || "all"; });
watch(() => props.orders, syncItemsFromProps, { deep: true, immediate: true });

const switchTab = (tab) => {
    if (isLoadingMore.value || (activeTab.value === tab && currentPage.value === 1)) return;
    activeTab.value = tab;
    router.get(route("frontend.orders"), { status: tab, per_page: 10 }, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
        only: ["orders", "activeStatus"],
    });
};

const loadMore = () => {
    if (isLoadingMore.value || !nextPageUrl.value) return;
    isLoadingMore.value = true;
    router.get(nextPageUrl.value, {}, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
        only: ["orders"],
        onFinish: () => { isLoadingMore.value = false; },
    });
};

const onScroll = () => {
    const distanceFromBottom = document.documentElement.scrollHeight - (window.scrollY + window.innerHeight);
    if (distanceFromBottom < 200) loadMore();
};

onMounted(() => window.addEventListener("scroll", onScroll, { passive: true }));
onBeforeUnmount(() => window.removeEventListener("scroll", onScroll));

const dateFormat = { year: "numeric", month: "short", day: "numeric" };
const isMultiWarehouse = (order) => (order.shipping_groups || []).length > 1;
const isTrackable = (order) => ["partial", "in_transit", "shipped"].includes(order.status);
const canReorder = (order) => ["completed", "cancelled"].includes(order.status);
const trackingOpen = ref(false);
const trackedGroups = ref([]);
const trackingDateFormat = { ...dateFormat, hour: "2-digit", minute: "2-digit" };
const trackOrder = (order) => {
    trackedGroups.value = order.shipping_groups || [];
    trackingOpen.value = true;
};
const hasPendingPayment = (order) => order.status === "packed" && order.payment_method === "midtrans" && order.billing_status === "pending";
</script>

<template>
    <TemplateWrapper :title="t('meta.orders.title')">
        <div class="container mx-auto px-4 md:px-8">
            <AccountShell active-destination="orders">
                <div class="mx-auto space-y-8">
                    <div class="space-y-2">
                        <h1 class="text-2xl font-bold text-[#2d1b0e]">{{ t("labels.orders.heading") }}</h1>
                        <p class="text-muted-foreground text-sm">{{ t("labels.orders.description") }}</p>
                    </div>

                    <div class="scrollbar-hidden -mx-4 touch-pan-x overflow-x-auto overscroll-x-contain px-4 md:mx-0 md:px-0">
                        <div class="flex w-max items-center gap-1 pb-1 sm:gap-2">
                            <Button v-for="tab in tabs" :key="tab" type="button" class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-xs font-semibold whitespace-nowrap transition-all" :class="activeTab === tab ? 'border-[#fa8456] bg-[#fff5f0] text-[#fa8456]' : 'border-[#e8e6ef] bg-white text-[#6b5a4d] hover:bg-[#f5f3fc]'" :aria-pressed="activeTab === tab" @click="switchTab(tab)">
                                {{ getOrderStatusLabel(tab, t) }}
                            </Button>
                        </div>
                    </div>

                    <div v-if="items.length" class="space-y-5">
                        <article v-for="order in items" :key="order.id" class="space-y-5 rounded-xl border border-[#e8e6ef] bg-white p-5 shadow-sm transition-all hover:shadow-md">
                            <div class="flex flex-wrap items-center justify-between gap-4">
                                <Link :href="route('frontend.orders.show', order.id)" class="group flex min-w-0 items-center gap-2 sm:gap-4">
                                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-[#fff5f0]"><XCircle v-if="order.status === 'cancelled'" class="h-5 w-5 text-destructive" /><Package v-else class="h-5 w-5 text-[#fa8456]" /></div>
                                    <div class="min-w-0">
                                        <h3 class="truncate text-sm font-bold text-[#2d1b0e]">{{ t("labels.order.order_number", { id: order.code }) }}</h3>
                                        <p class="mt-0.5 text-xs text-[#6b5a4d]">{{ formatDate(order.created_at, dateFormat) }}</p>
                                    </div>
                                </Link>
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    <span class="rounded-full px-3 py-1.5 text-xs font-semibold" :class="getOrderStatusColor(order.status, 'bg-[#f5f3fc] text-[#6b5a4d]')">{{ getOrderStatusLabel(order.status, t) }}</span>
                                    <span v-if="order.status === 'packed' && order.shipping_groups?.length === 1 && !order.shipping_groups[0].is_pickup && order.shipping_groups[0].estimation" class="text-xs text-muted-foreground">{{ t('labels.checkout.estimation', { estimation: order.shipping_groups[0].estimation }) }}</span>
                                </div>
                            </div>

                            <Link :href="route('frontend.orders.show', order.id)" class="flex items-center gap-3 overflow-x-auto border-t border-[#f0eef5] pt-5">
                                <div v-for="item in order.products?.slice(0, 5)" :key="item.id || item.uuid" class="relative flex-shrink-0">
                                    <div class="h-16 w-16 overflow-hidden rounded-lg bg-[#f5f3fc] sm:h-20 sm:w-20"><img :src="item.product_thumbnail || item.product?.thumbnail" :alt="item.product_name || item.product?.name || t('labels.product.no_image')" class="h-full w-full object-cover" /></div>
                                    <span class="absolute -top-1.5 -right-1.5 flex h-5 w-5 items-center justify-center rounded-full border-2 border-white bg-[#fa8456] text-[10px] font-bold text-white">{{ item.quantity }}</span>
                                </div>
                                <span v-if="isMultiWarehouse(order)" class="ml-auto whitespace-nowrap text-xs font-semibold text-[#6b5a4d]">{{ t('labels.order.multi_warehouse') }}</span>
                                <div class="ml-auto shrink-0 text-right"><p class="text-[11px] text-[#6b5a4d]">{{ t('labels.order.total') }}</p><p class="text-sm font-bold text-[#fa8456]">{{ formatCurrency(order.total) }}</p></div>
                            </Link>

                            <div class="flex flex-wrap justify-end gap-2 border-t border-[#f0eef5] pt-4">
                                <Link v-if="hasPendingPayment(order)" :href="route('frontend.orders.show', order.id)" class="inline-flex items-center gap-2 rounded-lg bg-[#3568d4] px-4 py-2 text-xs font-semibold text-white hover:bg-[#2d59b9]">{{ t('labels.order.actions.pay_now') }}</Link>
                                <Button v-if="isTrackable(order)" type="button" @click="trackOrder(order)" class="inline-flex items-center gap-2 rounded-lg bg-[#3568d4] px-4 py-2 text-xs font-semibold text-white hover:bg-[#2d59b9]"><Truck class="h-4 w-4" />{{ t('labels.order.actions.track_package') }}</Button>
                                <Link v-if="!canReorder(order)" :href="route('frontend.orders.show', order.id)" class="inline-flex items-center gap-2 rounded-lg border border-[#e8e6ef] px-4 py-2 text-xs font-semibold text-[#6b5a4d] hover:bg-[#f5f3fc]"><Eye class="h-4 w-4" />{{ t('labels.order.actions.details') }}</Link>
                                <a v-if="order.status === 'packed' && order.store_contact_phone" :href="`https://wa.me/${order.store_contact_phone}`" class="inline-flex items-center gap-2 rounded-lg border border-[#e8e6ef] px-4 py-2 text-xs font-semibold text-[#6b5a4d] hover:bg-[#f5f3fc]"><MessageCircle class="h-4 w-4" />{{ t('labels.order.actions.contact_seller') }}</a>
                                <Link v-if="canReorder(order)" :href="route('frontend.orders.reorder', order.id)" method="post" as="button" class="inline-flex items-center gap-2 rounded-lg bg-[#fa8456] px-4 py-2 text-xs font-semibold text-white hover:bg-[#e56f42]"><RotateCcw class="h-4 w-4" />{{ t('labels.order.actions.buy_again') }}</Link>
                                <Link v-if="order.status === 'completed' && order.products?.some(product => !product.reviewed)" :href="route('frontend.orders.show', { transaction: order.id, review: 1 })" class="inline-flex items-center gap-2 rounded-lg border border-border px-4 py-2 text-xs font-semibold">{{ t('labels.order.review.rate') }}</Link>
                            </div>
                        </article>
                        <div v-if="isLoadingMore" class="py-4 text-center text-sm text-[#6b5a4d]">{{ t("labels.actions.loading") }}</div>
                    </div>

                    <Card v-else data-test="orders-empty-state" class="border-border bg-background space-y-8 rounded-2xl border py-20 text-center shadow-sm">
                        <div class="bg-secondary mx-auto flex h-24 w-24 items-center justify-center rounded-full"><Package class="text-muted-foreground h-10 w-10" /></div>
                        <div class="space-y-3"><h2 class="text-foreground text-2xl font-bold">{{ t("labels.orders.none") }}</h2><p class="text-muted-foreground mx-auto max-w-sm text-sm">{{ t("labels.orders.empty_description") }}</p></div>
                    </Card>
                </div>
            </AccountShell>
        </div>
        <ShipmentTrackingDialog v-model="trackingOpen" :groups="trackedGroups" :date-format="trackingDateFormat" />
    </TemplateWrapper>
</template>

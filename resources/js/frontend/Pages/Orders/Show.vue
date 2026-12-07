<script setup>
import ShipmentTrackingDialog from "./ShipmentTrackingDialog.vue";
import Button from "@frontend/components/UI/Button.vue";
import { computed, getCurrentInstance, onMounted, onUnmounted, reactive, ref } from "vue";
import { Link, router } from "@inertiajs/vue3";
import axios from "axios";
import TemplateWrapper from "../../components/TemplateWrapper.vue";
import PageShell from "../../components/PageShell.vue";
import FormCheckbox from "../../components/UI/FormCheckbox.vue";
import FormFile from "../../components/UI/FormFile.vue";
import FormTextarea from "../../components/UI/FormTextarea.vue";
import Card from "../../components/UI/Card.vue";
import { formatCurrency, formatDate, formatPhone } from "../../lib/utils";
import { getOrderStatusColor, getOrderStatusLabel } from "../../lib/order-status";
import { getOrderBillingStatusColor, getOrderBillingStatusLabel, getOrderPaymentLabel } from "../../lib/order-payment";
import { useI18n } from "vue-i18n";
import { Package, ChevronLeft, MapPin, Truck, CreditCard, Store, Star, X, ArrowRight } from "lucide-vue-next";
import { toast } from "vue-sonner";

const props = defineProps({
    order: Object,
});
const { t, locale } = useI18n();
const { proxy } = getCurrentInstance();
const reviewForms = reactive({});
const reviewDialogOpen = ref(false);
const trackingDialogOpen = ref(false);
const isStartingPayment = ref(false);
const now = ref(Date.now());
let countdownTimer;

const reviewForm = (item) => {
    if (!reviewForms[item.id]) {
        reviewForms[item.id] = { rating: 5, review: '', is_anonymous: false, images: [] };
    }
    return reviewForms[item.id];
};

const reviewableProducts = computed(() => (props.order.products || []).filter((item) => !item.reviewed));

const openReviewDialog = () => {
    reviewableProducts.value.forEach(reviewForm);
    reviewDialogOpen.value = true;
};

const submitReviews = () => {
    router.post(route('frontend.orders.reviews.store', props.order.id), {
        reviews: reviewableProducts.value.map((item) => ({
            transaction_product_id: item.id,
            ...reviewForm(item),
        })),
    }, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => {
            reviewableProducts.value.forEach((item) => { item.reviewed = true; });
            reviewDialogOpen.value = false;
        },
    });
};

const cancelOrder = () => {
    proxy.$confirm({
        title: "Batalkan Pesanan",
        message: "Apakah Anda yakin ingin membatalkan pesanan ini?",
        button: {
            no: "Tidak",
            yes: "Ya, Batalkan",
        },
        callback: (confirm) => {
            if (confirm) {
                router.post(route("frontend.orders.cancel", props.order.id), {}, {
                    preserveScroll: true,
                });
            }
        },
    });
};

const dateTimeFormat = { year: "numeric", month: "long", day: "numeric", hour: "2-digit", minute: "2-digit" };

const getStatusDateLabel = (status) => {
    if (status === "cancelled") return t("labels.order.status_dates.cancelled");
    if (status === "completed") return t("labels.order.status_dates.completed");
    return t("labels.order.status_dates.shipped");
};

const subtotal = computed(() => {
    return props.order.products?.reduce((acc, p) => acc + p.price * p.quantity, 0) || 0;
});

const hasPickup = computed(() => {
    return props.order.shipping_groups?.some(group => group.is_pickup);
});

const hasDelivery = computed(() => {
    return props.order.shipping_groups?.some(group => !group.is_pickup);
});

const pickupGroups = computed(() => {
    return (props.order.shipping_groups || []).filter(group => group.is_pickup);
});

const deliveryGroups = computed(() => {
    return (props.order.shipping_groups || []).filter(group => !group.is_pickup);
});

const deliveryCouriers = computed(() => {
    const groups = props.order.shipping_groups || [];

    return groups
        .filter(group => !group.is_pickup)
        .map(group => group.courier_name)
        .filter(Boolean)
        .filter((value, index, self) => self.indexOf(value) === index)
        .join(', ');
});

const trackingGroups = computed(() => props.order.shipping_groups || []);

const copyTracking = async (tracking) => {
    if (!tracking || !navigator.clipboard) return;
    await navigator.clipboard.writeText(tracking);
    toast.success(t('labels.order.tracking_copied'));
};

const canCancelOrder = computed(() => props.order.status === 'packed' && !props.order.fulfillment_started);

const getPaymentLabel = () => {
    return getOrderPaymentLabel(props.order, t);
};

const isPaymentExpired = computed(() => props.order.timelimit && new Date(props.order.timelimit).getTime() <= now.value);
const canResumeMidtransPayment = computed(() => (
    props.order.status === "packed"
    && props.order.payment_method === "midtrans"
    && props.order.billing_status === "pending"
    && !isPaymentExpired.value
));

const paymentDeadline = computed(() => {
    if (!props.order.timelimit) return null;
    return new Intl.DateTimeFormat(locale.value, { dateStyle: "medium", timeStyle: "short", timeZone: props.order.customer_timezone || undefined }).format(new Date(props.order.timelimit));
});
const paymentCountdown = computed(() => {
    const remaining = Math.max(0, new Date(props.order.timelimit || 0).getTime() - now.value);
    const minutes = Math.floor(remaining / 60000);
    const seconds = Math.floor((remaining % 60000) / 1000);
    return `${minutes}:${String(seconds).padStart(2, "0")}`;
});

onMounted(() => {
    if (new URLSearchParams(window.location.search).get("review") === "1" && props.order.status === "completed" && reviewableProducts.value.length) openReviewDialog();
    countdownTimer = window.setInterval(() => {
        now.value = Date.now();
        if (isPaymentExpired.value) {
            window.clearInterval(countdownTimer);
            router.reload({ preserveScroll: true });
        }
    }, 1000);
});
onUnmounted(() => window.clearInterval(countdownTimer));

const loadMidtransSnap = (payment) => new Promise((resolve, reject) => {
    if (window.snap) {
        resolve();
        return;
    }

    const isProduction = payment.mode === "production";
    const script = document.createElement("script");
    script.id = "midtrans-script";
    script.src = isProduction ? "https://app.midtrans.com/snap/snap.js" : "https://app.sandbox.midtrans.com/snap/snap.js";
    script.setAttribute("data-client-key", payment.client_key);
    script.onload = resolve;
    script.onerror = reject;
    document.head.appendChild(script);
});

const resumeMidtransPayment = async () => {
    if (isStartingPayment.value) return;

    isStartingPayment.value = true;

    try {
        const response = await axios.post(route("frontend.orders.pay", props.order.id));
        const payment = response.data?.payment;

        if (payment?.provider !== "midtrans" || !payment.snap_token || !payment.client_key) {
            throw new Error("Missing Midtrans payment metadata.");
        }

        await loadMidtransSnap(payment);

        if (!window.snap) {
            throw new Error("Midtrans Snap is unavailable.");
        }

        window.snap.pay(payment.snap_token, {
            onSuccess: () => window.location.href = route("frontend.orders.payment-return", props.order.id),
            onPending: () => window.location.href = route("frontend.orders.payment-return", props.order.id),
            onError: () => window.location.href = route("frontend.orders.show", props.order.id),
            onClose: () => window.location.href = route("frontend.orders.show", props.order.id),
        });
    } catch (error) {
        toast.error(error.response?.data?.error || t("labels.order.payment_actions.initiation_failed"));
    } finally {
        isStartingPayment.value = false;
    }
};

const getGroupedProducts = () => {
    if (!props.order.shipping_groups || props.order.shipping_groups.length === 0) {
        return [{ is_pickup: false, products: props.order.products || [] }];
    }

    return props.order.shipping_groups.map(group => ({
        ...group,
        products: props.order.products?.filter(p => p.warehouse_id == group.warehouse_id) || [],
    }));
};

const statusDates = computed(() => {
    const items = [];

    if (props.order.delivery_date) {
        items.push({ key: "shipped", date: props.order.delivery_date });
    }
    if (props.order.complete_date) {
        items.push({ key: "completed", date: props.order.complete_date });
    }
    if (props.order.cancelled_at) {
        items.push({ key: "cancelled", date: props.order.cancelled_at });
    }

    return items;
});
</script>

<template>
    <TemplateWrapper :shell="false" :title="t('meta.order_detail.title')">
        <PageShell>
            <div class="container mx-auto px-4 md:px-8">
                <div class="mx-auto max-w-5xl space-y-8">
                    <!-- Header -->
                    <div class="flex flex-col gap-6 border-b border-border pb-8 md:flex-row md:items-center md:justify-between">
                        <div class="space-y-2">
                            <Link
                                :href="route('frontend.orders')"
                                class="group flex items-center gap-2 text-sm text-muted-foreground transition-colors hover:text-primary"
                            >
                                <ChevronLeft class="h-4 w-4" />
                                <span>{{ t("labels.actions.back_to_orders") }}</span>
                            </Link>
                            <h1 class="text-2xl font-bold text-foreground">{{ t("labels.order.order_number", { id: order.code }) }}</h1>
                            <p class="text-sm text-muted-foreground">{{ formatDate(order.created_at, dateTimeFormat) }}</p>
                        </div>
                        <div class="flex flex-wrap items-center justify-end gap-3">
                            <Button v-if="trackingGroups.length" type="button" class="rounded-lg border border-primary/30 bg-primary/10 px-4 py-2 text-sm font-semibold text-primary" @click="trackingDialogOpen = true">
                                {{ t('labels.order.actions.track_package') }}
                            </Button>
                            <span class="rounded-full border px-6 py-2 text-sm font-semibold" :class="getOrderStatusColor(order.status)">
                                {{ getOrderStatusLabel(order.status, t) }}
                            </span>
                        </div>
                    </div>



                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:grid-rows-[auto_1fr] lg:gap-x-8">
                        <!-- Payment Section -->
                        <section class="min-w-0 space-y-5 rounded-xl border border-border bg-background p-6 shadow-sm md:p-8 lg:col-span-4 lg:col-start-9 lg:row-start-1">
                            <div class="flex items-center gap-3 border-b border-border pb-4 text-primary">
                                <CreditCard class="h-5 w-5" />
                                <h2 class="text-sm font-bold text-foreground">{{ t("labels.order.payment") }}</h2>
                            </div>
                            <div class="space-y-3 text-sm text-muted-foreground">
                                <div class="flex justify-between">
                                    <span>{{ t('labels.order.payment_method') }}</span>
                                    <span class="font-semibold text-foreground">{{ getPaymentLabel() }}</span>
                                </div>
                                <div
                                        v-if="order.billing_status && !['saldo', 'limit_kredit', 'bayar_penuh', 'cicilan'].includes(order.payment_method)"
                                        class="flex flex-wrap items-center justify-between gap-2"
                                    >
                                    <span>{{ t('labels.order.billing_status_label') }}</span>
                                    <span
                                        class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                        :class="getOrderBillingStatusColor(order.billing_status)"
                                    >
                                        {{ getOrderBillingStatusLabel(order.billing_status, t) }}
                                    </span>
                                </div>
                                <div
                                    v-if="order.payment_method === 'midtrans' && order.billing_status === 'pending' && paymentDeadline"
                                    class="space-y-1 rounded-lg border p-3 text-foreground"
                                    :class="isPaymentExpired ? 'border-destructive/30 bg-destructive/10' : 'border-primary/25 bg-primary/10'"
                                >
                                    <p class="font-semibold">{{ t('labels.order.payment_deadline') }}</p>
                                    <time :datetime="order.timelimit">{{ paymentDeadline }}</time>
                                    <p class="font-bold tabular-nums" :class="{ 'text-destructive': isPaymentExpired }">
                                        {{ isPaymentExpired
                                            ? t('labels.order.payment_deadline_passed')
                                            : t('labels.order.payment_countdown', { time: paymentCountdown }) }}
                                    </p>
                                </div>
                                <div v-if="order.installment_plan" class="flex justify-between">
                                    <span>{{ t('labels.order.monthly_amount') }}</span>
                                    <span class="font-semibold text-foreground">{{ formatCurrency(order.installment_plan.monthly_amount) }}</span>
                                </div>
                            </div>
                            <div v-if="order.status === 'packed'" class="space-y-5 border-t border-border pt-5">
                                <Button
                                    v-if="canResumeMidtransPayment"
                                    type="button"
                                    variant="primary"
                                    size="lg"
                                    block
                                    :icon="ArrowRight"
                                    icon-position="right"
                                    :loading="isStartingPayment"
                                    @click="resumeMidtransPayment"
                                >
                                    {{ t('labels.order.payment_actions.resume') }}
                                </Button>
                                <Button
                                    v-if="canCancelOrder"
                                    @click="cancelOrder"
                                    class="w-full rounded-xl border border-destructive/30 bg-destructive/10 py-3 text-sm font-semibold text-destructive transition-all hover:bg-destructive/15 hover:text-destructive active:scale-[0.98]"
                                >
                                    {{ t('labels.order.cancel') }}
                                </Button>
                            </div>
                        </section>

                        <!-- Items & Shipping -->
                        <div class="min-w-0 space-y-6 lg:col-span-8 lg:col-start-1 lg:row-span-2 lg:row-start-1">
                            <!-- Delivery (Kurir Toko) -->
                            <Card as="section" v-if="hasDelivery" class="rounded-xl bg-background p-6 text-foreground md:p-8">
                                <h2 class="mb-6 flex items-center gap-2 border-b border-border pb-4 text-base font-bold text-foreground">
                                    <Truck class="h-5 w-5 text-primary" aria-hidden="true" />
                                    {{ t("labels.order.shipping_details") }}
                                </h2>

                                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                                    <div class="space-y-2">
                                        <div class="flex items-center gap-2 text-sm font-semibold text-foreground">
                                            <MapPin class="h-4 w-4 text-primary" />
                                            <span>{{ t("labels.order.shipping_address") }}</span>
                                        </div>
                                        <div class="space-y-1 text-sm leading-relaxed text-muted-foreground">
                                            <p class="font-semibold text-foreground">{{ order.address?.name || "Alamat Pengiriman" }}</p>
                                            <p>{{ order.address?.phone || "" }}</p>
                                            <p>{{ order.address?.full_address }}</p>
                                            <p>{{ order.address?.village }}, {{ order.address?.sub_district }}, {{ order.address?.district }}</p>
                                            <p>{{ order.address?.province }} {{ order.address?.postal_code }}</p>
                                        </div>
                                    </div>

                                    <div class="space-y-2">
                                        <div class="flex items-center gap-2 text-sm font-semibold text-foreground">
                                            <Package class="h-4 w-4 text-primary" />
                                            <span>{{ t("labels.order.shipping_method") }}</span>
                                        </div>

                                    <div class="space-y-3">
                                            <div v-if="deliveryCouriers" class="text-sm text-muted-foreground">
                                                <span class="font-semibold text-foreground">{{ t('labels.order.shipping_method') }}:</span>
                                                {{ deliveryCouriers }}
                                            </div>

                                            <div v-for="group in deliveryGroups" :key="group.warehouse_id" class="rounded-lg border border-border bg-secondary p-4">
                                                <div class="flex items-start justify-between gap-3">
                                                    <div class="min-w-0">
                                                        <p class="truncate text-sm font-bold text-foreground">{{ group.warehouse_name }}</p>
                                                        <p class="mt-1 text-xs text-muted-foreground">
                                                            {{ group.courier_name || group.courier_code }}
                                                            <span v-if="group.estimation">• {{ group.estimation }}</span>
                                                        </p>
                                                        <p v-if="group.warehouse_contact_phone || group.warehouse_contact_name" class="mt-2 text-xs text-muted-foreground">
                                                            <span class="font-semibold text-foreground">{{ t('labels.order.warehouse_contact') }}:</span>
                                                            <span v-if="group.warehouse_contact_name">{{ group.warehouse_contact_name }}</span>
                                                            <span v-if="group.warehouse_contact_name && group.warehouse_contact_phone"> • </span>
                                                            <span v-if="group.warehouse_contact_phone">{{ formatPhone(group.warehouse_contact_phone) }}</span>
                                                        </p>
                                                    </div>
                                                    <div class="flex shrink-0 flex-col items-end gap-2">
                                                        <span class="rounded-full border px-2 py-1 text-[11px] font-semibold" :class="getOrderStatusColor(group.status)">{{ getOrderStatusLabel(group.status, t) }}</span>
                                                        <p class="text-sm font-bold text-primary">{{ formatCurrency(group.price || 0) }}</p>
                                                    </div>
                                                </div>
                                                <div v-if="group.receipt_code" class="mt-3 flex items-center justify-between gap-3 border-t border-border/60 pt-3 text-xs text-muted-foreground">
                                                    <span><span class="font-semibold text-foreground">{{ t('labels.order.tracking_number') }}:</span> {{ group.receipt_code }}</span>
                                                    <Button type="button" class="rounded-md border border-border px-2 py-1 text-xs" @click="copyTracking(group.receipt_code)">{{ t('labels.order.copy_tracking') }}</Button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div v-if="order.notes" class="rounded-lg bg-primary/10 p-4 text-sm text-muted-foreground">
                                    <p class="font-semibold text-foreground">{{ t('labels.order.order_notes') }}</p>
                                    <p class="mt-1 whitespace-pre-line">{{ order.notes }}</p>
                                </div>

                                <div v-if="statusDates.length" class="rounded-lg border border-border bg-background p-4">
                                    <p class="text-sm font-bold text-foreground">{{ t('labels.order.status_dates.title') }}</p>
                                    <div class="mt-3 space-y-2 text-sm text-muted-foreground">
                                        <div v-for="item in statusDates" :key="item.key" class="flex justify-between gap-4">
                                            <span class="font-medium text-foreground">{{ getStatusDateLabel(item.key) }}</span>
                                            <span>{{ formatDate(item.date, dateTimeFormat) }}</span>
                                        </div>
                                    </div>
                                </div>
                            </Card>

                            <!-- Pickup Locations (if has pickup) -->
                            <section v-if="hasPickup" class="rounded-xl border border-border bg-background p-6 shadow-sm md:p-8">
                                <h2 class="mb-6 border-b border-border pb-4 text-base font-bold text-foreground flex items-center gap-2">
                                    <Store class="h-5 w-5 text-primary" />
                                    {{ t('labels.order.pickup_address') }}
                                </h2>
                                <div class="space-y-4">
                                    <div
                                        v-for="group in pickupGroups"
                                        :key="group.warehouse_id"
                                        class="rounded-lg bg-primary/10 p-4"
                                    >
                                        <div class="mb-2 flex items-center justify-between gap-3 text-sm font-semibold text-primary">
                                            <span>📍 {{ group.warehouse_name }}</span>
                                            <span class="rounded-full border border-primary/20 px-2 py-1 text-[11px]" :class="getOrderStatusColor(group.status)">{{ getOrderStatusLabel(group.status, t) }}</span>
                                        </div>
                                        <div class="text-sm text-muted-foreground">{{ group.warehouse_address }}</div>
                                        <div v-if="group.courier_name || group.courier_code" class="mt-2 text-xs text-muted-foreground">
                                            <span class="font-semibold text-foreground">{{ t('labels.order.pickup_method') }}:</span>
                                            {{ group.courier_name || group.courier_code }}
                                        </div>
                                        <div v-if="group.warehouse_contact_phone || group.warehouse_contact_name" class="mt-2 text-xs text-muted-foreground">
                                            <span class="font-semibold text-foreground">{{ t('labels.order.warehouse_contact') }}:</span>
                                            <span v-if="group.warehouse_contact_name">{{ group.warehouse_contact_name }}</span>
                                            <span v-if="group.warehouse_contact_name && group.warehouse_contact_phone"> • </span>
                                            <span v-if="group.warehouse_contact_phone">{{ formatPhone(group.warehouse_contact_phone) }}</span>
                                        </div>
                                    </div>
                                </div>
                            </section>

                            <!-- Items Section -->
                            <Card as="section" class="rounded-xl bg-background p-6 text-foreground md:p-8">
                                <h2 class="mb-6 border-b border-border pb-4 text-base font-bold text-foreground">{{ t("labels.order.items_title") }}</h2>
                                <div class="space-y-6">
                                    <div v-for="group in getGroupedProducts()" :key="group.warehouse_id" class="space-y-4">
                                        <!-- Warehouse Label -->
                                        <div v-if="order.shipping_groups?.length > 1" class="flex items-center gap-2 text-xs font-semibold text-muted-foreground">
                                            <span>{{ group.is_pickup ? '📦' : '🚚' }}</span>
                                            <span>{{ group.warehouse_name }}</span>
                                        </div>
                                        <!-- Products -->
                                        <div v-for="item in group.products" :key="item.id" class="flex gap-4 sm:gap-5">
                                            <div class="h-24 w-20 flex-shrink-0 overflow-hidden rounded-xl bg-secondary">
                                                <img
                                                    :src="item.product_thumbnail || item.product?.thumbnail"
                                                    :alt="item.product_name || item.product?.name || 'Produk'"
                                                    class="h-full w-full object-cover"
                                                />
                                            </div>
                                            <div class="min-w-0 flex flex-1 flex-col py-1">
                                                <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                                    <div class="min-w-0 flex-1">
                                                        <h4 class="text-sm font-bold text-foreground">{{ item.product_name || item.product?.name }}</h4>
                                                        <p v-if="item.variant_name || item.description" class="mt-1 text-xs text-muted-foreground">
                                                            {{ item.variant_name || item.description }}
                                                        </p>
                                                    </div>
                                                    <div class="flex shrink-0 items-center gap-2 sm:pl-4">
                                                        <p class="text-sm font-bold text-primary">{{ formatCurrency(item.final_price || item.price) }}</p>
                                                        <p v-if="item.price > (item.final_price || item.price)" class="text-xs text-muted-foreground line-through">
                                                            {{ formatCurrency(item.price) }}
                                                        </p>
                                                    </div>
                                                </div>
                                                <div class="mt-auto flex items-center justify-between text-sm text-muted-foreground">
                                                    <span>{{ t("labels.order.quantity", { qty: item.quantity }) }}</span>
                                                    <span class="font-semibold text-foreground"
                                                        >{{ t("labels.order.line_total", { amount: formatCurrency(item.total) }) }}</span
                                                    >
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <Button
                                    v-if="order.status === 'completed' && reviewableProducts.length"
                                    type="button"
                                    @click="openReviewDialog"
                                    class="mt-8 w-full rounded-xl bg-primary py-3 text-sm font-semibold text-primary-foreground transition hover:bg-primary/90 active:scale-[0.99]"
                                >
                                    {{ t('labels.order.review.rate') }}
                                </Button>
                                <p v-else-if="order.status === 'completed'" class="mt-8 text-center text-sm font-medium text-primary">
                                    {{ t('labels.order.review.all_submitted') }}
                                </p>
                            </Card>
                        </div>

                        <!-- Totals & Vouchers -->
                        <div class="min-w-0 space-y-6 lg:col-span-4 lg:col-start-9 lg:row-start-2">
                            <!-- Totals Section -->
                            <section class="space-y-5 rounded-xl bg-foreground p-6 text-primary-foreground shadow-lg md:p-8">
                                <h2 class="border-b border-primary-foreground/10 pb-4 text-sm font-bold text-primary-foreground/70">{{ t("labels.order.summary_title") }}</h2>
                                <div class="space-y-3">
                                    <div class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">{{ t("labels.order.subtotal") }}</span>
                                        <span class="font-semibold">{{ formatCurrency(order.subtotal) }}</span>
                                    </div>
                                    <div v-if="order.product_discount > 0" class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">{{ t("labels.order.product_discount") }}</span>
                                        <span class="font-semibold text-primary">-{{ formatCurrency(order.product_discount) }}</span>
                                    </div>
                                    <div v-if="order.voucher_discount > 0" class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">{{ t("labels.order.voucher_discount") }}</span>
                                        <span class="font-semibold text-primary">-{{ formatCurrency(order.voucher_discount) }}</span>
                                    </div>
                                    <div v-if="order.total_discount > 0" class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">{{ t("labels.order.total_discount") }}</span>
                                        <span class="font-semibold text-primary">-{{ formatCurrency(order.total_discount) }}</span>
                                    </div>
                                    <div class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">{{ t("labels.order.shipping") }}</span>
                                        <span class="font-semibold">{{ formatCurrency(order.shipping_cost) }}</span>
                                    </div>
                                    <div v-if="order.cod_fee > 0" class="flex justify-between text-sm">
                                        <span class="text-primary-foreground/70">COD Fee</span>
                                        <span class="font-semibold">{{ formatCurrency(order.cod_fee) }}</span>
                                    </div>
                                    <div class="flex justify-between border-t border-primary-foreground/20 pt-4">
                                        <span class="text-sm font-bold">{{ t("labels.order.total") }}</span>
                                        <span class="text-xl font-bold text-primary">{{ formatCurrency(order.total) }}</span>
                                    </div>
                                </div>
                            </section>

                            <section v-if="order.vouchers?.length" class="space-y-4 rounded-xl border border-border bg-background p-6 shadow-sm md:p-8">
                                <h2 class="text-sm font-bold text-foreground">{{ t('labels.order.vouchers_title') }}</h2>
                                <div class="space-y-3">
                                    <div v-for="voucher in order.vouchers" :key="voucher.voucher_code" class="rounded-lg border border-border bg-secondary p-4">
                                        <div class="flex items-start justify-between gap-4">
                                            <div class="min-w-0">
                                                <p class="truncate text-sm font-semibold text-foreground">{{ voucher.voucher_name }}</p>
                                                <p class="mt-1 text-xs text-muted-foreground">{{ voucher.voucher_code }}</p>
                                            </div>
                                            <p class="text-sm font-bold text-primary">-{{ formatCurrency(voucher.discount_amount || 0) }}</p>
                                        </div>
                                    </div>
                                </div>
                            </section>
                        </div>
                    </div>
                </div>
            </div>
        </PageShell>

        <ShipmentTrackingDialog v-model="trackingDialogOpen" :groups="trackingGroups" :date-format="dateTimeFormat" />

        <div v-if="reviewDialogOpen" class="fixed inset-0 z-50 flex items-end bg-foreground/50 p-0 sm:items-center sm:p-6" @click.self="reviewDialogOpen = false">
            <form @submit.prevent="submitReviews" class="max-h-[90vh] w-full overflow-y-auto rounded-t-2xl bg-background p-6 shadow-2xl sm:mx-auto sm:max-w-2xl sm:rounded-2xl md:p-8">
                <div class="flex items-start justify-between gap-4 border-b border-border pb-4">
                    <div>
                        <h2 class="text-lg font-bold text-foreground">{{ t('labels.order.review.title') }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">{{ t('labels.order.review.description') }}</p>
                    </div>
                    <Button type="button" @click="reviewDialogOpen = false" :aria-label="t('labels.order.review.close')" class="rounded-lg p-2 text-muted-foreground hover:bg-secondary">
                        <X class="h-5 w-5" />
                    </Button>
                </div>

                <div class="divide-y divide-border">
                    <section v-for="item in reviewableProducts" :key="item.id" class="space-y-4 py-6">
                        <div class="flex items-center gap-4">
                            <img :src="item.product_thumbnail || item.product?.thumbnail" :alt="item.product_name || item.product?.name" class="h-16 w-16 rounded-lg bg-secondary object-cover" />
                            <div class="min-w-0">
                                <h3 class="truncate text-sm font-bold text-foreground">{{ item.product_name || item.product?.name }}</h3>
                                <p v-if="item.variant_name || item.description" class="mt-1 text-xs text-muted-foreground">{{ item.variant_name || item.description }}</p>
                            </div>
                        </div>

                        <div>
                            <p class="mb-2 text-sm font-semibold text-foreground">{{ t('labels.order.review.product_rating') }}</p>
                            <div class="flex items-center gap-1">
                                <Button v-for="star in 5" :key="star" type="button" @click="reviewForm(item).rating = star" class="p-0.5" :aria-label="t('labels.product.stars', { rating: star })">
                                    <Star class="h-7 w-7" :class="star <= reviewForm(item).rating ? 'fill-accent text-accent' : 'text-muted-foreground/50'" />
                                </Button>
                            </div>
                        </div>

                        <label class="block">
                            <span class="mb-2 block text-sm font-semibold text-foreground">{{ t('labels.order.review.upload_photo') }}</span>
                            <FormFile accept="image/*" multiple @change="reviewForm(item).images = Array.from($event.target.files).slice(0, 3)" class="text-xs text-muted-foreground" />
                        </label>
                        <label class="block">
                            <span class="mb-2 block text-sm font-semibold text-foreground">{{ t('labels.order.review.experience') }}</span>
                            <FormTextarea v-model="reviewForm(item).review" maxlength="7000" rows="3" :placeholder="t('labels.order.review.experience_placeholder')" class="border-primary px-3 py-2 leading-relaxed placeholder:text-muted-foreground" />
                        </label>
                        <label class="flex items-center gap-2 text-sm text-muted-foreground"><FormCheckbox v-model="reviewForm(item).is_anonymous" class="border-border text-primary" /> {{ t('labels.order.review.anonymous') }}</label>
                    </section>
                </div>

                <Button type="submit" class="mt-2 w-full rounded-xl bg-primary py-3 text-sm font-semibold text-primary-foreground transition hover:bg-primary/90 active:scale-[0.99]">
                    {{ t('labels.order.review.submit') }}
                </Button>
            </form>
        </div>

    </TemplateWrapper>
</template>

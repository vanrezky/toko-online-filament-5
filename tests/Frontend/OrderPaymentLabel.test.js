import { describe, expect, it } from "vitest";
import {
    getOrderBillingStatusColor,
    getOrderBillingStatusLabel,
    getOrderPaymentLabel,
} from "../../resources/js/frontend/lib/order-payment";

const t = (key, params = {}) => {
    const labels = {
        'labels.payment.channel_pending': 'Awaiting payment selection',
        'labels.payment.store_balance': 'Store Balance',
        'labels.payment.full': 'Pay in full from credit limit',
        'labels.payment.installment': 'Pay in installments from credit limit',
        'labels.payment.installment_tenor': `Installment ${params.tenor}x`,
        'labels.order.billing_status.paid': 'Paid',
        'labels.order.billing_status.pending': 'Pending Payment',
    };

    return labels[key];
};

describe('order payment labels', () => {
    it('shows the selected Midtrans channel or pending selection', () => {
        expect(getOrderPaymentLabel({ payment_method: 'midtrans', payment_type: 'bca_va' }, t)).toBe('Midtrans · BCA VA');
        expect(getOrderPaymentLabel({ payment_method: 'midtrans', payment_type: null }, t)).toBe('Midtrans · Awaiting payment selection');
    });

    it('shows store balance for the persisted saldo payment method', () => {
        expect(getOrderPaymentLabel({ payment_method: 'saldo' }, t)).toBe('Store Balance');
    });

    it('prioritizes a recognized payment type over a conflicting payment method', () => {
        expect(getOrderPaymentLabel({ payment_type: 'full', payment_method: 'saldo' }, t)).toBe('Store Balance');
    });

    it('keeps an installment label with its tenor', () => {
        expect(getOrderPaymentLabel({ payment_type: 'installment', installment_plan: { tenor: 6 } }, t)).toBe('Installment 6x');
    });

    it('falls back to the full credit-limit label for other payment representations', () => {
        expect(getOrderPaymentLabel({ payment_type: 'full' }, t)).toBe('Pay in full from credit limit');
    });

    it('maps billing status labels and colors', () => {
        expect(getOrderBillingStatusLabel('paid', t)).toBe('Paid');
        expect(getOrderBillingStatusLabel('pending', t)).toBe('Pending Payment');
        expect(getOrderBillingStatusColor('paid')).toContain('text-emerald-800');
    });
});

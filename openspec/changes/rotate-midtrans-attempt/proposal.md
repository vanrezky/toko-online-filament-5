## Why

[Issue #21](https://github.com/vanrezky/toko-online-filament-5/issues/21) tracks duplicate Midtrans IDs on payment resume. This change extends the [existing Snap resume flow](../integrate-midtrans-snap-checkout/specs/midtrans-snap-checkout-payment/spec.md).

## What Changes

- Rotate the provider order ID after safely closing the previous payment.
- Retain attempt mappings and expose copyable IDs in Filament.

## Capabilities

### New Capabilities

- `midtrans-attempts`: Safe payment retries and provider ID tracking.

### Modified Capabilities

## Impact

Adds a payment attempt table and updates Snap, reconciliation, webhook, and admin tracking.

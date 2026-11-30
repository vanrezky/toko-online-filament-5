## Why

[Issue #19](https://github.com/vanrezky/toko-online-filament-5/issues/19) reduces the space taken by saved addresses in checkout.

## What Changes

- Show the active shipping address and move the full list, add, and edit actions into a single dialog.
- Supersede the inline expand/collapse requirement in the earlier `checkout-address-modal-flow` change. Preserve its address edit and shipping requirements.

## Capabilities

### New Capabilities

- `checkout-address-picker`: Select and manage checkout addresses in a dialog.

## Impact

Checkout UI, Indonesian and English labels, and frontend tests. The dialog uses the existing address and shipping contracts.

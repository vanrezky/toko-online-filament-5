## Why

GitHub issue #29. Checkout already groups products by warehouse, but a single order-level tracking number and label cannot describe independent fulfillment.

## What Changes

- Record and progress one shipment per warehouse including pickup, store courier and external delivery.
- Redesign admin transaction detail and storefront order index/detail; provide invoices, delivery labels, batch ZIP and pickup slips.
- Replace the order-level tracking field in the development database. Preserve financial records and payment behavior.

## Capabilities

### New Capabilities

- `warehouse-shipment-tracking`: Warehouse fulfillment, customer progress and package documents.

### Modified Capabilities

- `transaction-receipt-printing`: Explicit order invoice and warehouse document scopes replace the old one-label-per-order workflow.

## Impact

Checkout, transaction fulfillment and cancellation, Filament, storefront Inertia props and receipt rendering. Requires a database migration. Excludes COD, multiple parcels per warehouse, carrier synchronization and historical tracking inference.

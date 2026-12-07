## Context

Products and shipping methods already have a warehouse at order creation. The shipping detail becomes the fulfillment record.

## Goals / Non-Goals

Support warehouse progress, aggregate order display and four print outputs. Keep warehouse allocation, payment and stock accounting on existing paths. Carrier integration and tracking backfill are excluded.

## Decisions

- Use a unique transaction and warehouse pair and package status, receipt code and timestamps. Drop the legacy tracking column. Preserve other transaction data.
- Serialize fulfillment and cancellation with the parent order row lock. Partial fulfillment blocks whole-order reversal. Use the existing order lifecycle with derived presentation status and allow completion only once all packages are fulfilled.
- The warehouse service exposes guarded saveTracking, transition and complete operations. All storefront components consume the order resource's shipping_groups.
- Use native Filament controls and existing Vue shells. Generate shipping labels per detail, an invoice per order, and a pickup slip per confirmed pickup. ZIP uses unique package filenames.
- Notify pickup readiness after commit. Use actual package tracking data in order notices.

## Risks / Trade-offs

Old tracking cannot identify a warehouse and is deliberately discarded in the development rewrite. Existing database rows with duplicate warehouse details must be resolved before applying the unique constraint. Payment, fulfillment and expiry paths require shared locking.

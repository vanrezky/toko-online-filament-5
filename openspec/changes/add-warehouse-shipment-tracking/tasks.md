- [ ] Limit transaction aggregate status to packed, shipped, delivered, cancelled, and completed; keep in_transit and picked_up on warehouse shipments only.
## 1. Warehouse fulfillment
- [ ] Prevent delivery dispatch until transaction billing status is paid.

- [ ] Migrate data model and centralize transitions, aggregate status, notifications and reversal guards.
- [ ] Expose warehouse tracking and progress in authenticated order props.

## 2. Interfaces and printing

- [ ] Implement Filament layout and per-warehouse actions.
- [ ] Implement order index/detail, tracking and contextual actions.
- [ ] Implement invoice, warehouse delivery labels, ZIP and pickup slips.

## 3. Verification

- [ ] Verify shipment, cancellation, customer contract and printing through Sail tests.
- [ ] Verify desktop and mobile flows and production build.
- [ ] Trace issue criteria in the PR and synchronize OpenSpec after verification and review.

## 1. Implementation

- [x] 1.1 Persist and serialize payment attempts and safely rotate IDs.
- [x] 1.2 Resolve provider IDs in webhook, reconciliation, and expiry processing.
- [x] 1.3 Display the current and historical provider IDs in Filament.

## 2. Verification

- [x] 2.1 Verify payment, logging, webhook, and Filament rendering regressions through Sail.
- [x] 2.2 Verify Snap cancellation before channel selection and Core expiry of a pending virtual account against Midtrans sandbox.
- [ ] 2.3 Verify the complete storefront and Filament flows in a browser with the branch deployed locally.

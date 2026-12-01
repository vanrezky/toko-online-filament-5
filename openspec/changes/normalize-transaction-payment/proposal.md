## Why
[Issue #23](https://github.com/vanrezky/toko-online-filament-5/issues/23) defines payment method and channel independently for reporting and reconciliation.
## What Changes
Normalize persisted values and update checkout, reconciliation, credit workflows, and their consumers.
## Capabilities
### New Capabilities
- `transaction-payment`: Canonical payment method and channel classification.
### Modified Capabilities
## Impact
Changes transaction output values and widens the payment type column. Existing local transaction records are reset separately.

## Why

Admins need to scan order and billing status and trace individual Midtrans payment attempts from the transaction detail. GitHub Issue #27.

## What Changes

- Prioritize order identity, status, and payment total.
- Surface copyable Midtrans IDs with links to matching logs and clear availability states.

## Capabilities

### New Capabilities

- `admin-transaction-detail`: Order and payment summaries and authorized Midtrans log navigation.

## Impact

Filament transaction detail and translations. Existing payment processing, log authorization, and data schema remain intact.

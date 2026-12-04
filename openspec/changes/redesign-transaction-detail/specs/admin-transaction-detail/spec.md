## ADDED Requirements

### Requirement: Readable transaction summaries

The transaction detail SHALL prioritize order identity, order status, payment total, and applicable billing status above supporting details.

#### Scenario: Admin views order and payment summaries

- **WHEN** an admin opens a transaction
- **THEN** Informasi Pesanan shows Status Pesanan and Ringkasan Pembayaran shows the total and applicable Status Tagihan
- **AND** the summaries stack in reading order on narrow screens

### Requirement: Trace Midtrans attempts

The transaction detail SHALL show copyable Midtrans attempts newest first at the bottom of the page and fall back to the transaction UUID for legacy Midtrans transactions.

#### Scenario: Admin inspects a Midtrans ID

- **WHEN** an admin views a Midtrans payment attempt
- **THEN** the row provides a copy control
- **AND** it links to the newest accessible log matching the provider, transaction and exact ID, or explains missing log or denied access

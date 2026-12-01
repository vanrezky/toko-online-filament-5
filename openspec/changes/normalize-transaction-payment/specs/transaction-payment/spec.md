## ADDED Requirements

### Requirement: Canonical transaction payment values
The system SHALL persist saldo/full, limit_kredit/full, limit_kredit/installment, or midtrans with the verified channel or null while unknown.

#### Scenario: Record a Midtrans channel
- **WHEN** the active Midtrans attempt reports a verified payment channel
- **THEN** the system records that channel and preserves transaction billing rules

#### Scenario: Replace a Midtrans attempt
- **WHEN** a replacement attempt succeeds
- **THEN** the transaction channel is unknown until the replacement reports one and obsolete attempts cannot overwrite it unless they settle the order

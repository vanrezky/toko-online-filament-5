## ADDED Requirements

### Requirement: Safely rotate the Midtrans order ID

An eligible payment resume SHALL issue a new Midtrans order ID for the same local order after the previous attempt cannot be paid.

#### Scenario: Customer leaves the Snap page

- **WHEN** the customer resumes payment and Midtrans confirms closure of the old attempt
- **THEN** the system opens a new Snap session with a unique provider order ID

#### Scenario: Previous attempt may still be paid

- **WHEN** the previous attempt is paid or its outcome remains uncertain
- **THEN** the system reconciles a confirmed payment or reports the unresolved attempt without creating a new one

### Requirement: Track provider attempts

The system SHALL retain provider order IDs, log outbound attempts and their outcomes, and show copyable IDs in the admin transaction detail.

#### Scenario: Historical notification arrives

- **WHEN** a verified webhook reports a previous attempt after replacement
- **THEN** the system resolves its original order and does not cancel the order on an obsolete expiry event

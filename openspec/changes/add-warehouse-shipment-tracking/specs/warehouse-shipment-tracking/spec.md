## ADDED Requirements

### Requirement: Warehouse fulfillment

The system SHALL record and progress one package per transaction and warehouse.

#### Scenario: Mixed fulfillment

- **WHEN** one delivery is dispatched while another is prepared or pickup remains outstanding
- **THEN** package states remain independent and the order cannot be completed or cancelled as a whole after handover

#### Scenario: Tracking rules

- **WHEN** an admin changes tracking or progresses a package
- **THEN** external dispatch requires tracking, store dispatch permits no tracking, pickup has no tracking and editing tracking alone leaves status unchanged

#### Scenario: Pickup readiness

- **WHEN** the admin first confirms readiness
- **THEN** the customer is notified and handover remains a separate action

### Requirement: Admin and storefront views

The system SHALL show package progress and items in the transaction detail, and an aggregate status with package tracking in the storefront.

#### Scenario: Customer sees a split order

- **WHEN** the customer views their order history
- **THEN** one aggregate badge, snapshot images, total, status filters and contextual actions are available, and tracking shows warehouse details

#### Scenario: Admin manages a package

- **WHEN** an authorized admin opens a transaction
- **THEN** the page groups items and actions by warehouse and shows order, customer, payment, destination and available Midtrans information

### Requirement: Print fulfillment documents

The system SHALL distinguish order invoices, delivery labels and collection slips.

#### Scenario: Multi-warehouse printing

- **WHEN** an admin prints a delivery label or bulk ZIP
- **THEN** each eligible file contains only its package's current tracking, warehouse, courier and items

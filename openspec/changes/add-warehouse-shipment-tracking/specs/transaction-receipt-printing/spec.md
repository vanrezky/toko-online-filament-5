## ADDED Requirements

### Requirement: Printing by document scope

The system SHALL print an invoice with order-level totals, a label per delivery warehouse, and a pickup slip per ready or collected pickup warehouse.

#### Scenario: Batch contains mixed methods

- **WHEN** an admin prints labels for one or more transactions
- **THEN** the ZIP includes one label per eligible delivery package and excludes cancelled orders and pickup packages

#### Scenario: A tracking number is updated

- **WHEN** an admin edits a tracking number and prints its package label again
- **THEN** the PDF displays the new tracking number and includes only items assigned to that warehouse

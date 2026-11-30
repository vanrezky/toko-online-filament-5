# checkout-address-picker Specification

## Purpose
TBD - created by archiving change checkout-address-picker. Update Purpose after archive.

## Requirements

### Requirement: Checkout shows one active shipping address

Checkout SHALL show only the active address for delivery and initially select the default address, falling back to the first saved address.

#### Scenario: Choose a saved address

- **WHEN** the customer opens the address picker
- **THEN** the dialog SHALL show all saved addresses and identify the active and default addresses
- **WHEN** the customer activates an address using the pointer or keyboard
- **THEN** checkout SHALL close the picker, display that address, and update shipping for a changed choice

#### Scenario: Empty list or pickup-only checkout

- **WHEN** delivery checkout has no saved addresses
- **THEN** checkout SHALL show an empty state and the picker SHALL offer address creation
- **WHEN** checkout is pickup-only
- **THEN** checkout SHALL retain its no-address-required message

### Requirement: Customers manage permitted addresses in the picker

Checkout SHALL offer address creation and editing of customer-manageable addresses within the picker.

#### Scenario: Save or cancel the address form

- **WHEN** the customer saves a new address
- **THEN** checkout SHALL select it and close the picker
- **WHEN** the customer saves an edit to the active address
- **THEN** checkout SHALL refresh the address and its shipping quote
- **WHEN** the customer saves an edit to another address or cancels the form
- **THEN** checkout SHALL return to the list and preserve the current selection
- **WHEN** validation fails
- **THEN** the form SHALL remain visible with its validation errors

#### Scenario: Dismiss an open picker

- **WHEN** the customer closes the picker or presses Escape
- **THEN** checkout SHALL return focus to the picker trigger

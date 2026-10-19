# Spec Delta

## Purpose

Defines durable, truthful cart action outcomes for conversational ordering so retries never add too much or silently omit requested lines.

## ADDED Requirements

### Requirement: Cart actions have line-scoped idempotency
The system MUST replay an already committed cart action without mutation while allowing distinct requested lines from the same inbound message to commit independently.

#### Scenario: Distinct sibling lines
- **WHEN** one inbound message requests two different available items
- **THEN** each grounded line is persisted exactly once in the canonical cart

#### Scenario: Exact action retry
- **WHEN** a worker retries the same committed cart action identity
- **THEN** the existing cart result is returned without increasing quantity or creating another line

### Requirement: Cart outcomes are truthful
The system MUST expose committed, unresolved, and rejected cart lines distinctly and MUST NOT report an item as added unless its canonical cart mutation committed.

#### Scenario: Partially resolvable batch
- **WHEN** a multi-line request contains an unavailable or ambiguous line
- **THEN** the result identifies that line and preserves the documented committed state of every other line

### Requirement: Diagnostic turns are read only
The system MUST not mutate cart, order, customer, conversation session, or pending-proposal state for a diagnostic read-only turn.

#### Scenario: Diagnostic proposal or reset
- **WHEN** a diagnostic turn invokes proposal or reset behavior
- **THEN** the canonical business and conversation records remain unchanged

### Requirement: Mixed menu requests preserve transaction intent
The system MUST not replace a customer cart request with a browse-only response merely because it includes a menu keyword.

#### Scenario: Menu and add request
- **WHEN** a customer asks to add a grounded item from the menu
- **THEN** the system processes the cart action or returns a precise clarification rather than silently sending only a flyer

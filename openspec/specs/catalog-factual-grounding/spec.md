# catalog-factual-grounding Specification

## Purpose
Enforces factual grounding for WhatsApp bot menu availability and pricing assertions against authoritative tenant database catalog evidence while handling mixed inquiries and preserving non-catalog operational topics.

## Requirements

### Requirement: Canonical Catalog Factual Grounding
The system SHALL verify menu availability claims against authoritative tenant database catalog evidence and executed tool traces. The system SHALL NOT require a catalog tool call when authoritative database evidence is available. The system SHALL distinguish an absent catalog item from an unavailable or failed lookup, and SHALL NOT claim an item does not exist merely because a tool was not executed.

#### Scenario: Unknown dish availability assertion with authoritative database evidence
- **WHEN** user asks about or assistant asserts availability of an uncataloged item such as "Chicken Tikka Cheese Pizza" and authoritative tenant catalog evidence exists
- **THEN** the system identifies the item as absent from the catalog and replaces the claim with a safe non-availability response

#### Scenario: Supported catalog item with database evidence without tool execution
- **WHEN** user asks about a menu item present in tenant database evidence and the assistant answers correctly without a tool having been executed
- **THEN** the system validates the response as factual based on authoritative database evidence and preserves the reply

#### Scenario: Lookup failure vs absent item distinction
- **WHEN** a catalog tool execution returns a system or database error during lookup
- **THEN** the system treats the turn as a retrieval failure rather than claiming the queried item does not exist on the menu

#### Scenario: Legitimate negative response preserved
- **WHEN** user inquires about an item not in the catalog and the assistant accurately replies stating that the item is unavailable
- **THEN** the system validates the response as factual and does not trigger false hallucination repairs

### Requirement: Mixed Inquiry Grounding and Preservation
The system SHALL enforce catalog factual validation on menu availability and pricing claims even when customer inquiries or assistant replies contain non-catalog operational or amenity topics. Purely non-catalog amenity inquiries SHALL bypass catalog validation, but mixed inquiries containing both amenity and food claims SHALL NOT bypass catalog validation.

#### Scenario: Mixed inquiry containing amenity and dish price
- **WHEN** user asks "Parking hai aur pizza kitne ka hai?"
- **THEN** the system recognizes the turn as menu-relevant, evaluates the pizza pricing claim against catalog evidence, and does not bypass validation due to the parking inquiry

#### Scenario: Pure amenity inquiry bypassed
- **WHEN** user asks "WiFi hai?" or "Parking available hai?" without food keywords or menu claims
- **THEN** the system marks the turn as non-menu relevant and does not treat the amenity as an absent catalog item

#### Scenario: Pure operational inquiry bypassed
- **WHEN** user asks "Delivery charges kitne hain?" or "Timing kya hai?" without food queries
- **THEN** the system marks the turn as non-menu relevant and bypasses catalog validation

#### Scenario: Operational query with candidate reply asserting menu availability
- **WHEN** user asks an operational query but the assistant reply asserts food item availability or quotes a dish price
- **THEN** the system routes the candidate reply through catalog factual validation to ground the asserted food claims

### Requirement: Pricing Integrity and Clarification
The system SHALL verify quoted menu prices against canonical catalog pricing data including item unit prices, variant prices, add-ons, and active deals. Operational monetary amounts such as delivery charges SHALL NOT be classified as menu item prices. The system SHALL NOT calculate quantity totals using base price multiplication when variants exist, and SHALL request clarification when pricing context is ambiguous.

#### Scenario: Quoted price for absent item rejected
- **WHEN** assistant claims "Nihari PKR 500 ki hai" without Nihari present in tenant catalog evidence
- **THEN** the system rejects the ungrounded price claim and replaces it with a safe non-availability response

#### Scenario: Quoted price for verified item variant validated
- **WHEN** assistant quotes the price of a specific item variant matching the canonical variant price override in the database
- **THEN** the system validates the price claim and passes the response

#### Scenario: Operational monetary amounts distinguished from menu prices
- **WHEN** assistant reply states "Delivery fee PKR 150 hai" or mentions payment amounts
- **THEN** the system distinguishes the operational amount from menu prices and does not misclassify it as an unsupported dish price

#### Scenario: Ambiguous multi-quantity or variant inquiry prompts clarification
- **WHEN** user asks a pricing inquiry with ambiguous variant or add-on specifications such that exact canonical total cannot be determined
- **THEN** the system prompts for variant or sizing clarification rather than silently computing an unverified multiple of base price

#### Scenario: Existing backend cart or order pricing snapshot preserved
- **WHEN** an inquiry references an active cart or order checkout total
- **THEN** the system evaluates the total against the backend cart/order snapshot rather than recalculating unit rates independently

### Requirement: Dish Name Extraction and Modifier Normalization
The system SHALL identify candidate food item inquiries including compound dish names up to four words and inquiries with quantity or sizing descriptors. Normalization for catalog matching SHALL preserve quantity, size, variant, and add-on information for pricing verification, while stripping prefixes from the dish name and rejecting amenity tokens.

#### Scenario: Compound multi-word dish inquiry
- **WHEN** user inquires about a four-word dish such as "Chicken Tikka Cheese Pizza"
- **THEN** the system identifies the full phrase as a candidate dish name rather than truncating it or discarding it due to word count limits

#### Scenario: Sized or counted item inquiry normalized while preserving modifiers
- **WHEN** user message contains modifiers such as "2 large Zinger kitne ke hain?"
- **THEN** the system strips "2 large" to extract "Zinger" for catalog matching while retaining quantity "2" and size "large" for pricing verification

#### Scenario: Amenity token excluded from dish extraction
- **WHEN** user asks "WiFi hai?" or mentions "parking"
- **THEN** the system rejects the amenity token from candidate dish evaluation

### Requirement: Tool Trace and Registration Independence
The system SHALL NOT bypass catalog factual validation merely because non-catalog tools are registered in the conversation runtime or executed in tool traces. If a candidate reply asserts food availability or pricing, catalog factual validation SHALL evaluate the claim against authoritative catalog evidence regardless of which other tools were registered or executed in tool traces.

#### Scenario: Operational tool executed in tool trace with food claims in candidate reply
- **WHEN** an operational tool such as Business_Info or Search_Knowledge executes in toolTraces but the candidate reply makes food availability or price claims
- **THEN** the system subjects the reply to catalog factual validation rather than returning bypassed_non_menu

#### Scenario: Non-catalog tools registered in runtime context
- **WHEN** operational tools are registered in the agent runtime prompt but no catalog tools were called
- **THEN** the system validates any candidate food availability or pricing assertions against authoritative catalog evidence

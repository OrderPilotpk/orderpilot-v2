# Design: Enforce Catalog Factual Grounding

## Context

See [proposal.md](proposal.md) for background and motivation.

In the OrderPilot WhatsApp backend architecture:
1. Inbound messages pass through `AgentRuntime` which coordinates model generation with registered function-calling tools.
2. After model text generation, `CatalogFactualValidator::validate()` verifies claims before outbound message delivery.
3. If `CatalogFactualValidator::isMenuRelevant()` returns `false`, validation is bypassed with status `bypassed_non_menu`.
4. `CatalogFactualValidator::buildEvidence()` directly loads tenant `MenuItem` (with `category`, `variants`, and `addOns`) and `MenuDeal` records from the database. This constitutes the canonical source of truth for the tenant catalog.

Currently, this gateway fails when executed `toolTraces` contain only non-catalog tools (e.g. `Search_Knowledge`, `Business_Info`), when queried dishes fall outside a narrow 14-word regex list, or when mixed inquiries (amenities + food) cause early exit. Furthermore, downstream extraction in `validate()` and `isProbableDishName()` fails to recognize compound 4-word dishes, chokes on leading quantities/sizes, and conflates inquiry tokens.

## Goals / Non-Goals

**Goals:**
- Ground all menu item availability and pricing assertions against authoritative tenant database evidence and executed tool traces.
- Treat canonical database evidence as authoritative without requiring a successful catalog tool call when database records exist.
- Distinguish an absent catalog item from an unavailable or failed lookup (database or tool execution error), never falsely claiming an item does not exist due to lookup failure.
- Ensure mixed inquiries (e.g., "Parking hai aur pizza kitne ka hai?") do not cause menu and pricing claims to bypass catalog validation, while preserving purely operational and amenity inquiries as `bypassed_non_menu`.
- Distinguish catalog dish prices from operational monetary amounts (e.g. delivery fees, minimum spend, payment amounts) so operational numbers are never misclassified as menu item prices.
- Preserve quantity, size, variant, and add-on metadata during dish normalization so that authoritative pricing verification has access to modifiers.
- Validate quoted prices against canonical unit prices, variant price overrides, add-ons, and active deals. Do not independently calculate or repair quantity totals using only $N \times \text{base price}$. When pricing context is insufficient or ambiguous, prompt for clarification rather than fabricating or silently substituting a price.
- Preserve all existing transactional guards, order confirmation lifecycle, cart mutations, and legitimate non-catalog conversation behavior.
- Support compound dish names up to 4 words and normalize leading counts and size prefixes.
- Test complete `validate()` output (verifying `status`, `violations`, `reply`, and `evidence_summary`), not merely private classification methods.
- Maintain minimal diff footprint conforming strictly to the Ponytail Principle.

**Non-Goals:**
- Building a general operational knowledge-base factual grounding system (amenity and general operational facts are explicitly non-catalog and deferred).
- Hardcoding exhaustive food dictionaries or importing third-party NLP libraries.
- Modifying cart mutation, order placement transactions, or Baileys gateway serialization.

## Decisions

### 1. Evidence Authority and Lookup Failure Distinction
- **Decision**: In `CatalogFactualValidator`, treat the catalog evidence built by `buildEvidence()` from the tenant database as authoritative. Do not require a successful catalog tool execution when database records are available. Distinguish an absent item from a failed or unavailable lookup:
  - If database evidence is available and the queried item/deal does not exist in `$evidence->items` or `$evidence->deals`, treat it as an absent item.
  - If a tool execution in `toolTraces` returned `error` (e.g., timeout, database error) or if database retrieval failed, treat it as `tool_retrieval_failed` with a temporary service message. Never claim an item is absent merely because a lookup failed or because no tool was executed.
- **Rationale**: The tenant database is the authoritative system of record. Requiring a tool execution creates false negatives for simple conversational inquiries where the LLM answered without tool invocation.
- **Alternatives Considered**: Forcing a tool call on every message. Rejected because it adds latency and fails when the LLM already produces a correct answer supported by database truth.

### 2. Mixed Inquiries and Grounding Gate Refactoring (`isMenuRelevant`)
- **Decision**: Refactor `isMenuRelevant()` so that amenity and operational exclusions only apply when the message is a *pure* non-catalog inquiry.
  - If an inquiry mentions amenities (`wifi|parking|washroom|ac|seating`) or operational topics (`delivery fee|timings|hours`) BUT ALSO contains food keywords, candidate dish phrases (`isProbableDishName`), or price inquiry patterns (`kitne k[aie]|price`), `isMenuRelevant()` returns `true`.
  - Furthermore, if candidate `replyText` contains food availability claims, price assertions (`PKR [amount]`, `Rs [amount]`), or cart references, `isMenuRelevant()` returns `true` regardless of customer inquiry phrasing.
- **Rationale**: Customer queries frequently combine facility questions with menu questions (e.g., "Parking hai aur pizza kitne ka hai?"). Allowing amenity tokens to return `false` early causes the food portion to bypass factual validation completely.
- **Alternatives Considered**: Splitting compound sentences into separate sub-turns. Rejected as over-engineered; checking for food signals in both incoming text and candidate reply cleanly resolves mixed queries.

### 3. Tool Terminology and Trace Isolation
- **Decision**: Clearly separate tools registered for execution in the prompt/runtime context from tools actually executed in `toolTraces`.
  - In `isMenuRelevant()`, remove the tool whitelist check that returned `false` when executed `toolTraces` lacked catalog tools.
  - The presence of non-catalog tools in runtime registration or in executed `toolTraces` (such as `Search_Knowledge` or `Business_Info`) shall never exempt candidate reply menu or price claims from factual validation.
- **Rationale**: An agent that executed `Search_Knowledge` to answer a business hour question can still hallucinate a food item in the same turn. Validation must depend on factual content, not tool presence.
- **Alternatives Considered**: Tracking tool categories in runtime state. Rejected as unnecessary when `isMenuRelevant()` directly inspects content.

### 4. Pricing Correctness, Operational Amount Distinction, Variants, and Clarification
- **Decision**: Validate quoted prices against canonical catalog pricing structures:
  - Distinguish catalog dish prices from operational monetary amounts. Delivery fees, service charges, or payment method notes (`delivery fee PKR 150`, `minimum order Rs 500`) must not be parsed as dish prices.
  - Match candidate prices against canonical item unit price (`MenuItem::$price`), verified variant price overrides (`MenuItemVariant::$price_override`), add-on prices (`MenuItemAddOn::$price`), or deal prices (`MenuDeal::$price`).
  - For items with zero or unconfigured base price where variants exist, if no specific variant is resolved from context, fail safely with pricing clarification required (`pricing_clarification_required:{$entityName}`) rather than passing claimed prices as verified.
  - For multi-quantity orders with selected add-ons, compute authoritative totals as $N \times (\text{unit price} + \text{unit add-on cost})$. Re-use authoritative backend cart/order pricing or verified selection data wherever available. Never infer an add-on merely because the menu offers it; if requested add-on pricing cannot be established, request clarification.
  - Support multiple explicitly selected add-ons via conjunction splitting (`aur`, `and`, `+`, `&`, `,`, `،`), resolving every token against canonical tenant add-on records. If any requested add-on is unconfigured, trigger `pricing_clarification_required`.
  - Enforce tool-result contract compliance: `AddToCartTool` traces provide `added_item.add_ons` as string name arrays without prices. Always resolve names against canonical database records; never trust unverified trace prices.
  - Prevent duplicate counting when both customer text and tool evidence refer to the same add-on (associative deduplication).
  - Prevent cross-item contamination: strictly scope tool trace inspection by `menu_item_id` / normalized name so add-ons from other items (e.g. pizza sauce) never contaminate another item's (e.g. burger) price.
  - Scope Step 3 cart mutation enforcement strictly to replies making active cart mutation claims (`claimsCartAddition`, `claimsCartRemoval`, `claimsCartQuantityUpdate`), allowing informational pricing turns to resolve via Step 6 catalog and trace evidence.
  - Do NOT calculate or repair quantity totals using independent base price multiplication ($N \times \text{base price}$) when variants, add-ons, or custom sizes are involved.
  - When pricing context is ambiguous (e.g., customer asks for a price without specifying which variant or size, or multiple pricing tiers exist), prompt for clarification rather than silently substituting a base unit price.
  - Cart and order totals must be verified against existing backend pricing snapshots (`Calculate_Final_Total` / cart state), preserving financial field integrity.
- **Rationale**: Quoting $2 \times \text{base price}$ for a "Large Zinger with Cheese" when Large has a specific variant price override and cheese is an add-on produces incorrect financial information. Conflating delivery fees with dish prices causes false violations. Items with zero base price must never allow hallucinated prices to pass ungrounded. Unscoped tool trace inspection leads to add-on leakage across disparate items.
- **Alternatives Considered**: Arithmetic multiplication for all quantities. Rejected because variant pricing and add-ons make linear multiplication unreliable.

### 5. Dish Normalization, Modifier Preservation, Word Threshold, and Check B Reordering
- **Decision**:
  1. In `isProbableDishName()`, expand the word limit threshold from 3 to 4 words.
  2. Strip leading counts/multipliers (`/^\s*\d+\s*x?\s+/i`) and standard sizing prefixes (`/^(?:small|medium|large|xl|regular|half|full)\s+/i`) for catalog candidate matching, while extracting and preserving the quantity (`2`) and size/variant (`large`) in the parsed inquiry context.
  3. Disqualify amenity and operational tokens (`wifi|parking|washroom|ac|timing|delivery`) from candidate dish evaluation.
  4. In `validate()` (Check B), reorder inquiry matching so specific price patterns (`(?:kitne|kitna|kitni)\s+(?:k[aie]|price|rate)`) are evaluated before trailing generic particles (`(?:hai|hain)\s*\??$`).
- **Rationale**: Accommodates 4-word menu items (e.g., "Chicken Tikka Cheese Pizza") and cleans modifiers ("2 large Zinger") for lookup while retaining size/count for variant pricing verification.
- **Alternatives Considered**: Strict 3-word limit and discarding prefixes. Rejected because real customer menus contain 4-word dishes and pricing depends on variant modifiers.

### 6. Add-On Availability Enforcement & Parent-Item Scoping
- **Decision**:
  - In `CatalogFactualValidator::buildEvidence()`, load and carry the `is_available` flag for all menu item add-ons (`'is_available' => (bool) $a->is_available`).
  - In `validate()` Step 6:
    - Scope add-on availability and negation checks strictly by parent menu item and claim context (`$entitySpanContext`). Spans explicitly mentioning another catalog item are excluded from the current entity's claim context to prevent cross-item contamination or negation shielding.
    - When an add-on is resolved for an entity, verify its `is_available` status against authoritative database evidence for that specific entity. Distinguish identical add-on names belonging to different items (e.g. Extra Cheese on Burger vs. Extra Cheese on Pizza).
    - If an add-on is unavailable (`is_available = false`), block positive availability claims and add-on-inclusive price quotations (`false_availability:{$aoName}`).
    - When the AI truthfully asserts that a disabled add-on is unavailable, recognize the negation within the entity's claim context so truthful statements pass as `verified` without false violation or unneeded repair.
    - For standalone add-on inquiries lacking an identifiable parent item in both query and reply:
      - If catalog items offering the add-on disagree on availability (e.g. available on Burger, disabled on Pizza), do not infer a universal status; emit `addon_clarification_required:{$aoName}` and prompt the customer to specify which item they want the add-on for.
      - If all offering items agree on availability, validate universally against that consistent status.
    - Preserve historical cart/order financial snapshots; never retroactively alter committed transactions based on current add-on availability.
- **Rationale**: Identical add-on names (e.g. Extra Cheese) exist across distinct menu items with independent availability and pricing. Evaluating add-ons globally or searching the entire reply indiscriminately for negation allows negative statements about one dish to shield false availability claims about another dish, or falsely reject valid claims on another dish. Where standalone queries lack parent context and catalog items disagree, clarification is required rather than guessing.

## Risks / Trade-offs

- **[Risk] Complex Urdu sentence structure with mixed inquiries**  
  *Mitigation*: Food signals in either the customer text or the candidate reply trigger validation, ensuring mixed turns are never bypassed.
- **[Risk] Operational monetary numbers misclassified as dish prices**  
  *Mitigation*: Pre-filter operational patterns (e.g., delivery fee phrases) before extracting candidate item-price tuples.
- **[Risk] Ambiguous variant pricing requests**  
  *Mitigation*: Require clarification when multiple pricing tiers exist instead of guessing or applying unverified multipliers.
- **[Risk] Performance of database evidence loading**  
  *Mitigation*: Reuses existing `CatalogFactualValidator::buildEvidence()` scoped to `business_id` with eager loading of `variants` and `addOns`.

## Migration Plan

- All logic changes reside in `backend/app/Domain/AI/Services/CatalogFactualValidator.php`.
- Zero database migrations, zero external dependency updates.
- Verified against existing test suites (`BotLocalKnowledgeExecutionTest`, `BotCartFactualIntegrityP0Test`) and new regression tests.
- Instant rollback capability via single-file revert if needed.

## Open Questions

None.

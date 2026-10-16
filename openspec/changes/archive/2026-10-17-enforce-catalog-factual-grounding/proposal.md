# Proposal: Enforce Catalog Factual Grounding

## Why

In customer-facing WhatsApp conversations, the AI assistant occasionally fabricates menu item availability or prices for items not present in the tenant's database catalog (e.g., claiming "Chicken Tikka Cheese Pizza hai" or quoting arbitrary rates for "Nihari"). Currently, `CatalogFactualValidator::isMenuRelevant()` returns `false` or short-circuits whenever non-catalog tools are executed in `toolTraces` without catalog tools, or when queried items fall outside a narrow 14-keyword regex whitelist, or when mixed inquiries contain operational or amenity topics alongside food claims.

This allows ungrounded menu availability and pricing claims to bypass post-generation factual validation completely. The validator builds authoritative catalog evidence directly from the tenant database (items, variants, add-ons, categories, and deals). Enforcing factual grounding ensures the assistant never confirms availability or fabricates pricing without authoritative catalog evidence, while distinguishing absent items from failed or unavailable lookups and preserving legitimate non-catalog operational queries.

## What Changes

- **Grounding Gate Overhaul (`isMenuRelevant`)**: Remove premature executed tool trace short-circuiting; inspect customer input and candidate reply text for food availability and price assertions; ensure mixed inquiries (such as amenity questions combined with dish questions) do not bypass validation.
- **Evidence Authority & Lookup Distinction**: Treat tenant database catalog evidence (items, variants, add-ons, deals) as authoritative without requiring a successful catalog tool execution. Distinguish an absent catalog item from an unavailable or failed lookup (such as a database or tool retrieval error), ensuring the assistant never claims an item does not exist merely because a tool was not executed.
- **Mixed Inquiry Handling**: Support mixed inquiries (e.g., "Parking hai aur pizza kitne ka hai?") so that amenity or operational components do not exempt menu and pricing claims in the same turn or candidate reply from catalog factual verification. Purely operational or amenity inquiries continue to bypass catalog validation.
- **Pricing Grounding with Canonical Integrity**: Detect quoted prices in candidate replies; ground prices against canonical unit prices, verified variant prices, add-ons, and active deals. Do not independently calculate or repair quantity totals using only $N \times \text{base price}$. Respect existing backend cart and order pricing snapshots, and prompt for customer clarification when pricing context is ambiguous or insufficient rather than fabricating or silently substituting a price.
- **Dish Name & Inquiry Parsing (`isProbableDishName` & Check B)**: Support compound dish names up to 4 words (e.g., "Chicken Tikka Cheese Pizza"); strip leading count (`2x`, `3`) and size prefixes (`large`, `half`) before length and keyword evaluation; reject amenity and operational tokens; reorder Check B price inquiry patterns ahead of generic trailing inquiry particles.
- **Tool Terminology & Execution Trace Clarity**: Disambiguate tools registered for execution (prompt/runtime tool availability) from tools actually executed in `toolTraces`. Neither registered non-catalog tools nor non-catalog tools present in `toolTraces` shall permit ungrounded food claims to bypass validation.

## Capabilities

### New Capabilities

- `catalog-factual-grounding`: Factual verification and guardrail enforcement of menu item availability and pricing claims against authoritative tenant database evidence and executed tool traces.

### Modified Capabilities

None.

## Impact

- **Affected Code**: `backend/app/Domain/AI/Services/CatalogFactualValidator.php`.
- **Test Suites**:
  - `backend/tests/Feature/BotLocalKnowledgeExecutionTest.php`
  - `backend/tests/Feature/BotCartFactualIntegrityP0Test.php`
  - `backend/tests/Feature/CatalogFactualValidatorRegressionTest.php`
- **Database / Schema**: No schema changes or migrations required.
- **External Dependencies**: Zero new packages, external services, or gateway modifications.
- **Breaking Changes**: None. Backwards compatible with existing valid catalog responses, tenant isolation, and cart mutation flows.

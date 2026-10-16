# Tasks: Enforce Catalog Factual Grounding

## 1. Test Suite Scaffolding & Regression Baseline

- [x] 1.1 Create new regression test suite `backend/tests/Feature/CatalogFactualValidatorRegressionTest.php` testing complete `CatalogFactualValidator::validate()` outputs (`status`, `violations`, `reply`, `evidence_summary`). Add test cases for pure amenity queries (`WiFi hai?`, `Parking available hai?`) asserting `status` is `bypassed_non_menu` and `violations` is empty.
- [x] 1.2 Add regression tests for mixed inquiries (e.g., `Parking hai aur pizza kitne ka hai?`) verifying the turn is NOT bypassed and that the menu/price claim is grounded against tenant catalog evidence.
- [x] 1.3 Add regression tests for compound 4-word dishes (`Chicken Tikka Cheese Pizza hai?`) and modifier prefixes (`2 large Zinger kitne ke hain?`) verifying complete `validate()` output detects missing items or validates present items while preserving modifier metadata for pricing.
- [x] 1.4 Add regression tests verifying database evidence authority without tool execution, and verifying the distinction between an absent item and a failed/unavailable tool lookup (`tool_retrieval_failed`).
- [x] 1.5 Add regression tests for pricing integrity: verify variant prices, add-on rates, and deal prices; verify operational monetary amounts (e.g. delivery fee PKR 150) are not treated as dish prices; verify that ambiguous pricing requests prompt for clarification rather than fabricating an unverified $N \times \text{base price}$ rate; verify cart/order pricing snapshots are preserved.
- [x] 1.6 Add regression test for variant-specific price validation: reject base price when customer requested specific variant (e.g. quoting PKR 550 for Large variant at PKR 750 must fail and repair to 750).
- [x] 1.7 Add regression test for quantity and modifier preservation: validate canonical totals (2 x 750 = 1500) and block single-item price substitution.
- [x] 1.8 Add regression test for pricing clarification when authoritative pricing cannot be established (zero base price, unconfigured variant).
- [x] 1.9 Add regression tests for legitimate compound dish names (seeded 4-word "Chicken and Cheese Pizza" vs unseeded 5-word "Gulab Jamun with Ice Cream").
- [x] 1.10 Add regression test for zero base price with configured variants: when base price is zero and variants exist, ungrounded claimed price must fail safely with clarification rather than pass as verified.
- [x] 1.11 Add regression test for add-on-inclusive totals: 2 Large Zinger Burgers at PKR 750 each plus PKR 100 extra cheese = PKR 1,700, not PKR 1,500; verify under-quoted totals are repaired to 1,700 and unconfigured add-ons trigger clarification.
- [x] 1.12 Add regression test for multiple explicitly selected add-ons: split conjunctions (`aur`, `and`, `+`, `&`, `,`) to resolve all requested add-ons against canonical DB records; verify multi-add-on subtotal (PKR 1,860 for 2 Large Zingers with Cheese and Jalapeno), repair under-quoted totals, and clarify unconfigured add-ons.
- [x] 1.13 Add regression test for tool trace schema compliance: support string array `added_item.add_ons` without price from `AddToCartTool`; resolve names against canonical database records and compute exact line totals.
- [x] 1.14 Add regression test for duplicate evidence deduplication: prevent double-counting when both customer text and tool traces reference the same add-on.
- [x] 1.15 Add regression test for wrong-item add-on contamination prevention: strictly scope tool trace add-on inspection by menu item ID and normalized name so add-ons from other items do not inflate the current item's price.
- [x] 1.16 Add regression test for add-on availability enforcement: ensure disabled add-ons (`is_available = false`) cannot be claimed available or quoted in add-on-inclusive prices via text or tool traces, while preserving truthful negative responses.
- [x] 1.17 Add regression test for scoped add-on availability across items and standalone disagreement: scope add-on availability and negation to parent menu items, prevent cross-item false availability/negation shielding, and request clarification when standalone add-on inquiries encounter catalog disagreement.

## 2. Grounding Gate Refactoring (`isMenuRelevant`)

- [x] 2.1 Remove the executed tool trace whitelist short-circuit in `CatalogFactualValidator::isMenuRelevant()` so that non-catalog tools executed in `toolTraces` (e.g. `Search_Knowledge`, `Business_Info`) do not cause food claims to bypass validation. Verify via regression test.
- [x] 2.2 Refactor amenity and operational query checks in `isMenuRelevant()` so that exclusions only apply to pure non-catalog queries. If food keywords, candidate dish names, or price inquiry patterns are detected in customer input, return `true`. Verify mixed inquiry test passes.
- [x] 2.3 Inspect candidate `replyText` in `isMenuRelevant()` for food availability assertions, quoted prices (`PKR [amount]`, `Rs [amount]`), or cart references. If detected, return `true` regardless of customer input phrasing. Verify candidate food assertion test passes.

## 3. Dish Parsing and Inquiry Normalization

- [x] 3.1 Update `CatalogFactualValidator::isProbableDishName()` to support up to 4-word names and strip leading count (`2x`, `3`) and size prefixes (`large`, `medium`, `half`) for matching while preserving modifiers for pricing context. Verify complete `validate()` output for compound dishes.
- [x] 3.2 Add amenity and operational disqualifier tokens (`wifi`, `parking`, `washroom`, `ac`, `timing`, `delivery`) to `$disqualifyingTokens` in `isProbableDishName()` to prevent amenities from qualifying as candidate food items.
- [x] 3.3 Reorder Check B inquiry patterns in `CatalogFactualValidator::validate()` so price queries (`kitne k[aie]`, `ki price`) are evaluated before trailing generic particles (`hai?`). Verify `Nihari` is cleanly extracted from `Nihari kitne ki hai?`.

## 4. Evidence Authority & Pricing Integrity Implementation

- [x] 4.1 In `CatalogFactualValidator::validate()`, ground availability against authoritative database catalog evidence (`buildEvidence()`) without requiring tool execution. Distinguish an absent item from a failed/unavailable lookup, ensuring lookup errors yield temporary failure messages rather than absent item claims.
- [x] 4.2 In `CatalogFactualValidator::validate()`, inspect candidate reply price assertions against canonical item prices, variant price overrides, add-ons, and deals while ignoring operational monetary amounts (delivery charges, payment notes). For ambiguous multi-quantity or variant inquiries lacking necessary pricing context, prompt for clarification rather than computing arbitrary $N \times \text{base price}$ totals. Preserve existing backend cart/order pricing snapshots.

## 5. Verification & Test Execution

- [x] 5.1 Run `php artisan test tests/Feature/CatalogFactualValidatorRegressionTest.php` and verify 100% of new regression tests pass with full `validate()` assertion coverage.
- [x] 5.2 Run `php artisan test tests/Feature/BotLocalKnowledgeExecutionTest.php` and verify existing local knowledge and factual execution tests pass without regression.
- [x] 5.3 Run `php artisan test tests/Feature/BotCartFactualIntegrityP0Test.php` to confirm cart factual integrity and order confirmation safeguards remain intact.

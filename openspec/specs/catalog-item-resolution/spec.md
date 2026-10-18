# catalog-item-resolution Specification

## Purpose
Provide deterministic, multi-factor scoring and ranking for catalog item resolution, disambiguating customer search queries with stable tie-breaking and proactive clarification triggers.

## Requirements

### Requirement: Deterministic Catalog Search Scoring
Catalog search results MUST be scored deterministically based on exact name match, alias match, variant match, and token coverage. Results MUST be sorted by score descending, with deterministic secondary tie-breaking on availability, item name, and stable ID.

#### Scenario: Exact name match ranks ahead of description match
- Given a menu item "Zinger Burger" and another item "Fries" with description "Goes well with a Zinger Burger"
- When a customer searches for "Zinger Burger"
- Then "Zinger Burger" MUST be ranked first with a higher match score than "Fries"

#### Scenario: Stable tie-breaking on identical match scores
- Given two items "Special Deal A" and "Special Deal B" matching a query with identical scores
- When the search is executed repeatedly
- Then the ordering of results MUST remain 100% deterministic and identical across repeated calls

### Requirement: Ambiguity Detection and Clarification
When a search query matches multiple distinct items within a narrow score margin and lacks an exact full match, the search result MUST indicate ambiguity, list the candidate items, and provide a clarification prompt.

#### Scenario: Broad query matching multiple pizzas triggers ambiguity
- Given available items "Fajita Pizza", "Pepperoni Pizza", and "BBQ Pizza"
- When a customer searches for "Pizza"
- Then the result MUST set `is_ambiguous` to true
- And `ambiguous_candidates` MUST list the matching pizza flavors
- And a clarification prompt MUST be provided

### Requirement: Variant-Aware Item Grounding
Phrase matching against menu items MUST incorporate item variant names so queries specifying a variant are correctly prioritized and grounded.

#### Scenario: Query with variant name prioritizes matching item with that variant
- Given item "Fajita Pizza" with variant "Large"
- When a customer says "1 large fajita pizza"
- Then the item MUST resolve to "Fajita Pizza" with variant-level grounding

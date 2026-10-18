# Design: Deterministic Catalog Item Resolution & Ambiguity Scoring

## Scoring Model in `CatalogSearchService`

Each menu item candidate retrieved for a search query `Q` is scored across deterministic criteria:

| Factor | Condition | Points |
|---|---|---|
| **Exact Full Name** | `lower(name) === lower(Q)` | 110.0 |
| **Name Prefix / Contains** | `lower(name)` contains `lower(Q)` or vice versa | 90.0 |
| **Exact Alias** | `lower(alias) === lower(Q)` | 95.0 |
| **Alias Contains** | `lower(alias)` contains `lower(Q)` | 85.0 |
| **Variant Match** | Item has an available variant whose name matches a word in `Q` (e.g. "large", "regular") | +20.0 |
| **Category Match** | Item's category matches `Q` | +15.0 |
| **Token Overlap** | Percentage of query tokens matching item name/aliases | up to 60.0 |
| **Fuzzy / Typo Match** | Levenshtein distance <= 1 or 2 on expanded typo variations | 15.0 - 25.0 |

### Deterministic Tie-Breaking Order
When multiple items have equal match scores, they are sorted by:
1. `score DESC` (highest match first)
2. `is_available DESC` (available items before unavailable)
3. `name ASC` (alphabetical by item name)
4. `id ASC` (canonical stable UUID tie-breaker)

## Ambiguity Contract

An inquiry is flagged as ambiguous (`is_ambiguous = true`) when:
1. At least 2 available items match with `score >= 45.0`.
2. The score difference between candidate 1 and candidate 2 is `< 15.0`.
3. Neither candidate has an exact name match (`score < 100.0`).

When ambiguous:
```json
{
  "query": "Pizza",
  "count": 3,
  "is_ambiguous": true,
  "ambiguous_candidates": ["Fajita Pizza", "Pepperoni Pizza", "BBQ Pizza"],
  "clarification_prompt": "Multiple items match 'Pizza': Fajita Pizza, Pepperoni Pizza, BBQ Pizza. Please specify which one you would like.",
  "items": [...]
}
```

## Variant-Aware Grounding in `CustomerChoiceGrounder`

In `CustomerChoiceGrounder::matchPhraseToMenuItems`:
- Expand item token matching to include available item variant names (`$item->variants`).
- When a customer says "1 large fajita pizza", "fajita pizza" matches item name and "large" matches an item variant, giving the item full grounding confidence and preventing false ambiguity with items that lack that variant.

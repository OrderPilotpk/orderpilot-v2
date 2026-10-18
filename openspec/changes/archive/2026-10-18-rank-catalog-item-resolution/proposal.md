# Proposal: Rank Catalog Item Resolution Deterministically and Clarify Ambiguities

## Why
Roadmap Stage 2A (audit finding related to F04) requires making catalog item search and resolution scores deterministic and ensuring ambiguous customer choices are surfaced for clarification rather than silently picking arbitrary menu items. Currently, `CatalogSearchService::search()` returns raw SQL matches in arbitrary database order without match-quality scoring or deterministic tie-breaking. Additionally, if multiple items match equally or closely (such as "Pizza" when a restaurant offers "Fajita Pizza", "Pepperoni Pizza", and "BBQ Pizza"), search results do not explicitly signal ambiguity, leading the AI or ordering flow to either pick the first arbitrary item or fabricate facts.

## What Changes
1. **Deterministic Catalog Ranking in `CatalogSearchService`**:
   - Implement structured scoring evaluating exact name matches (100+ pts), exact/partial alias matches (85-95 pts), variant name matches (+20 pts), category matches (+15 pts), and token coverage.
   - Enforce deterministic tie-breaking: `score DESC`, `is_available DESC`, `name ASC`, `id ASC`.
2. **Ambiguity Detection & Clarification Contract**:
   - When query matches multiple available items within a narrow score margin (or general category query without distinct leader), calculate ambiguity and return structured `is_ambiguous: true` with suggested candidate names and clarification prompt.
   - Surface ambiguity in `Search_Catalog` tool output to guide the AI assistant to prompt the user for clarification.
3. **Variant-Aware Grounding in `CustomerChoiceGrounder`**:
   - Factor item variants into phrase scoring so variant keywords (e.g., "Large", "Spicy", "Half") boost the corresponding parent item score.
   - Maintain strict disambiguation thresholds before resolving candidate items.

## Non-Goals
- Changing database schema or adding new external search engine dependencies (like Elasticsearch or MeiliSearch).
- Changing order calculation or checkout transaction logic.

## Impact
- `backend/app/Domain/Restaurant/Services/CatalogSearchService.php`: Adds deterministic scoring, tie-breaking, and ambiguity detection.
- `backend/app/Domain/AI/Tools/SearchCatalogTool.php`: Returns ambiguity signals and candidates.
- `backend/app/Domain/AI/Services/CustomerChoiceGrounder.php`: Incorporates variant keywords into phrase-to-item matching.

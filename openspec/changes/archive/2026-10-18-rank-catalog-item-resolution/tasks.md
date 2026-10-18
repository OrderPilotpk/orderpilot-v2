# Tasks: Rank Catalog Item Resolution Deterministically

- [x] 1. Enhance `CatalogSearchService` in `backend/app/Domain/Restaurant/Services/CatalogSearchService.php`
  - [x] 1.1 Implement structured scoring for name, alias, variant, and token matching
  - [x] 1.2 Implement deterministic multi-level tie-breaking (`score DESC`, `is_available DESC`, `name ASC`, `id ASC`)
  - [x] 1.3 Implement ambiguity detection when multiple items match without a dominant winner
- [x] 2. Update `SearchCatalogTool` in `backend/app/Domain/AI/Tools/SearchCatalogTool.php` to expose ambiguity metadata and clarification prompts
- [x] 3. Enhance `CustomerChoiceGrounder` in `backend/app/Domain/AI/Services/CustomerChoiceGrounder.php`
  - [x] 3.1 Incorporate item variant tokens into `matchPhraseToMenuItems`
- [x] 4. Add regression tests in `backend/tests/Feature/CatalogItemResolutionDeterministicTest.php`
  - [x] 4.1 Test exact name ranking ahead of description/fuzzy matches
  - [x] 4.2 Test deterministic tie-breaking across repeated invocations
  - [x] 4.3 Test ambiguity detection and candidate listing for general queries
  - [x] 4.4 Test variant-aware phrase matching
- [x] 5. Run PHP test suites and verify compatibility
- [x] 6. Strictly validate and archive OpenSpec change

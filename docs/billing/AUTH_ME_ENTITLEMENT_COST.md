# GET /api/v1/auth/me: entitlement cost

`/auth/me` is called by the dashboard on every page load and returns, for each restaurant of the user, the entitlement of every catalog feature (`EntitlementResolver::visibleTo`) plus the access status and the legacy feature flags. The resolver decided each feature independently, so the same lookups (commercial model, subscription, periods, plan version, grants, add-on catalog and purchases, legacy active subscription) were repeated for every feature and for every `hasFeature()` call.

## Measurement
`tests/Feature/MonthlyPhase3/Entitlements/AuthMeCostScenarios.php` builds one restaurant per cohort and measures the real HTTP request (`getJson('/api/v1/auth/me')`, warm-up call first, statements counted with the query log, time = median of 5). The catalog has **13 features** today (the brief assumed about 30; the cost per feature below shows the effect scales with the feature count). Frozen clock, owner member, one restaurant per user.

| Cohort | Statements before | Statements after | Time before SQLite / PG | Time after SQLite / PG |
|---|---|---|---|---|
| PAYG | 59 (PG 61) | 10 | 13.8 ms / 116.6 ms | 4.3 ms / 22.5 ms |
| Legacy weekly | 73 | 6 | 14.0 ms / 131.5 ms | 4.1 ms / 14.9 ms |
| Monthly, active | 71 (PG 78) | 7 | 26.8 ms / 151.6 ms | 4.6 ms / 16.9 ms |
| Monthly, expired | 71 (PG 78) | 7 | 27.1 ms / 180.5 ms | 4.0 ms / 17.2 ms |

(PostgreSQL measured on the disposable container over localhost, so per-statement latency dominates; the SQLite run is in memory. Numbers are indicative; the statement counts are exact and are what the regression test enforces. The PG run lists 12 entitlements instead of 13: one opt-in feature is filtered out of the visible list in that environment (`visibleTo`); it does not change the statement counts.)

Where the statements went before (SQLite, monthly active): `business_subscriptions` 19, `subscription_periods` 19, `business_commercial_models` 13, `subscription_plan_versions` 9, `business_feature_grants` 9, `businesses` 2. After: one each.

## What changed
`EntitlementSnapshot` (`app/Domain/CommercialBilling/Entitlements`): a read snapshot opened only around building the `/auth/me` response (`AuthController::me`). While open it remembers by key: the commercial model (`BillingModeService::modelOrNull`), the subscription and its live periods (`SubscriptionStatusReader`), the entitled plan version (`SubscriptionPlanEntitlementSource`), the monthly context and grants (`EntitlementResolver`), the add-on catalog and a restaurant's active purchases (`AddonCatalogService`, resolver), and the legacy active subscription (`Business`). Outside a snapshot nothing is remembered, so writes, jobs, the WhatsApp bot and every other caller read live data. It is closed in `finally`, state is per PHP process, and it is opened only around code that performs no writes. The purchased-periods lookup was changed from one query per add-on feature to one query per restaurant with the feature matched in memory (same result, same ordering).

Not changed on purpose: PAYG still reads its pricing version, settings and wallet once each for the admission status (two statements each because both the dashboard filter and the status object ask once; small and constant); the per-restaurant cost is constant in the number of features.

## Regression protection
`AuthMeQueryBudgetTest` (SQLite) and `PostgresMonthlyAuthMeCostTest` (PostgreSQL, in the CI filter) assert an explicit statement budget per cohort (payg 12, legacy weekly 8, monthly active 9, monthly expired 9: measured plus headroom), that the cost stays below the feature count (no per-feature lookup), that the snapshot answer equals the un-memoised resolver for every cohort, that nothing is remembered after the response (a cancellation between two calls is seen by the second), and that calls outside a snapshot are live.

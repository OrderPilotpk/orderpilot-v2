# OrderPilot testing strategy and audit (phase 7)

Evidence base: static reading of `backend/tests`, `frontend/src/__tests__`, `webui/src/__tests__`, `.github/workflows/*.yml`, `phpunit*.xml`. Nothing was executed by this audit. Only these executed facts from earlier sessions are quoted: webui 345 tests pass (tsc/eslint/build clean); dashboard 1676 tests pass (tsc/build clean, no ESLint configured); backend PHPUnit on PostgreSQL passes except the known failing list (StorefrontCustomDomainLifecycleTest, BotKnowledgeDeliveryEvaluationPhase4Test, RestaurantTableOrderingTest custom-domain test, CommercialAccountRestrictionTest deterministic_checkout, AiOutputQualityGateTest uuid, CommercialWeeklyStatementTest unique-constraint, EmailVerificationTest concurrent differently-cased signups, PaygMetaAllowanceNoticesTest capture_off, KnowledgeHardeningPhase1Test, SuperAdminRestaurantWalletTest, CommercialAdminReceivablesAndOverviewTest, ten bot/RAG files).

## 1. Inventory

Counts are `function test_` occurrences (PHPUnit) and file counts; they are static counts, not executed results.

| Suite | Location | Files | Tests (static count) | Runs where |
|---|---|---|---|---|
| Backend Feature | `backend/tests/Feature` (13 sub-folders: AgentKernel, AiEvaluation, Notifications, Phase1-Phase10) | 246 | 2768 | PR CI on SQLite `:memory:` |
| Backend Unit | `backend/tests/Unit` | 20 | 175 | PR CI on SQLite |
| PostgreSQL concurrency (real parallel PHP processes, `phpunit.pgsql.xml`) | `backend/tests/PostgresConcurrency` | 21 | 113 | Manual; CI only `PostgresWalletConcurrencyTest` and only on 4 old wallet branches (see 4) |
| PostgreSQL financial cycle | `backend/tests/PostgresFinancialCycle` | 2 | 12 | Manual (one test skipped unless BYOK smoke credential is present) |
| PostgreSQL vector retrieval | `backend/tests/PostgresVectorRetrieval` (+ `PostgresVectorCapability` folder empty) | 1 | 8 | Manual; capability workflow only on 2 feature branches |
| Dashboard (vitest + RTL, jsdom/happy-dom) | `frontend/src/__tests__` | 161 | 1676 (executed baseline) | PR CI (`npm test`) |
| Storefront (vitest + RTL) | `webui/src/__tests__` | 31 | 345 (executed baseline) | NOT in PR CI; `npm test` only in `deploy-webui-aws.yml:120` |
| Browser E2E | `frontend/e2e` (2 Playwright specs), `frontend/cypress/e2e` (1 spec) | 3 | few | Never run by any workflow |
| Seed scripts | `backend/tests/E2E/*.php` | 2 | n/a | Manual |

Backend Feature tests by area (files / tests, static): Commercial* 21/241, Payg* 5/71, Wallet* 4/52, Prepaid* 3/53, Phase1-10 16/177, Restaurant* 18/317, Storefront* 7/143, Meta* 7/74, WhatsApp* 5/42, SuperAdmin* 11/90, Menu* 9/65, Bot* 9/173, Ai* 21/186, AgentKernel 18/188, AiEvaluation 3/24, Knowledge*+Rag* 5/100, Notifications 5/125, Tenant* 2/18.

Dashboard tests concentrate on: SuperAdmin finance and wallet UI, orders/kanban/kitchen, inbox, settings, billing (wallet) UI, verticals config. Storefront tests: menu/checkout/tracking/table hub/payment receipt/online-ordering-paused.

Skipped or disabled tests (searched `markTestSkipped|markTestIncomplete|it.skip|test.skip|describe.skip|it.todo|xit|.only(`): backend has exactly one real conditional skip, `PostgresFinancialCycle/ByokLiveSmokeVerificationTest.php:40` (needs a dedicated credential); `Phase1/BillingContractTargetSpecTest.php:37` mentions `markTestSkipped()` only in a comment (its target specs are now executable). Frontend: none. No `assertTrue(true)` placeholder except `AiModelDiscoveryTest.php:64` (inside a branch). No test was found weakened by static inspection (UNVERIFIED against git history; not examined).

Flaky/slow candidates: `sleep(1)` in `DeterministicPaymentMethodCheckoutTest.php:256` and `PresignedUrlLeakingHardeningTest.php:345` (1-second timestamp resolution); two files `withoutMiddleware(ThrottleRequests)` (acceptable); `StorefrontCustomDomainLifecycleTest.php` (137 KB), `BotTransactionalSafetyPhase1Test.php` (122 KB), `RestaurantTransactionTruthTest.php` (121 KB) are the largest and likely slowest; time-dependent assertions caused a real regression (commit 40c7dfe9 "stop a hard-coded due date from turning not-yet-due into overdue as time passes"); `phpunit.xml` forces `AI_TEST_SEMANTIC_FALLBACK=true`, i.e. AI tests run against deterministic fallbacks, not real models. Tests that run real queue workers or processes (PostgresConcurrency worker scripts) are slow and need PostgreSQL.

## 2. Critical risk to test coverage matrix

Legend: STRONG (behaviour and failure/race paths asserted), ADEQUATE (main path and key refusals), WEAK (a few happy-path tests), NONE (no test found by name/grep).

| Business risk | Tests that cover it (evidence) | Rating | Gap |
|---|---|---|---|
| Tenant isolation (API) | `TenantIsolationRouteAuditTest` (15; attacks every tenant route with an id, checks 403/404, no leaked text, DB fingerprint unchanged, self-checking for new routes), `TenantIsolationTest` (3), `WalletOrderIntegrationTest::test_a_user_of_another_restaurant_cannot_complete_or_cancel...`, `SuperAdminRestaurantWalletSummaryTest` | STRONG | Public storefront, `kds/*`, webhook-driven writes, jobs and console commands are explicitly out of the route audit; tenant scope fail-open path (no context) has no test (TST-009). |
| Order duplication / idempotency | `PostgresLaunchOrderIdempotencyTest` (many processes one key -> one order + one hold), `WalletOrderIntegrationTest::test_a_duplicate_creation_request_reuses_the_order_and_its_hold`, `PaygChannelPolicyTest` race test, `StorefrontWebOrderingTest` (12), `GatewayEventIngestionTest` (duplicate event id and duplicate WhatsApp message id), `MetaWebhookConnectionRoutingTest::test_a_valid_event_is_stored_once_and_a_repeat_is_idempotent` | STRONG on PG, ADEQUATE in CI | The CI-required SQLite run cannot prove row-lock behaviour (SQLite ignores `lockForUpdate`); `PaygChannelPolicyTest` "race" is sequential on SQLite. Dine-in `placeOrder` idempotent retry that re-issues a session token has no test for a key reused by a different client. |
| Wallet and financial invariants | `PrepaidWalletTest` (32), `WalletOrderIntegrationTest` (18), `WalletTopUpTest` (14), `WalletLaunchSafetyTest`, `PrepaidWalletExposureTest`, `PostgresWalletConcurrencyTest`, `PostgresCommissionConcurrencyTest`, `PostgresCommercialAccountingConcurrencyTest`, `PostgresBillingMigrationRollbackTest`, `TrialToPaidReconciliationTest`, `CommercialOrderBillingReconcileRecoveryTest` | STRONG | No test for stale/abandoned hold expiry (no feature), none for anonymous hold abuse, none for `reserved_minor` drift after a payment-rejected web order. Known PG failures sit in this area (`SuperAdminRestaurantWalletTest`, `CommercialAdminReceivablesAndOverviewTest`, `CommercialAccountRestrictionTest`): triage pending (TST-002). `WalletService::verifyIntegrity` is exercised by several tests but is never scheduled, so ledger drift in production would only be found by a SuperAdmin looking. |
| Order state machines | `RestaurantOrdersStatusPolicyTest` (28), `RestaurantOrderLifecycleTest` (9), `OrderStatusUpdateTest`, `PostgresOrderConcurrencyTest` (verify vs reject, cancel vs verify, verify vs verify, reject vs reject), `RestaurantTransactionTruthTest`, dashboard `ordersWorkflowPolicy`/`orderStatus` tests | STRONG | `RestaurantOrderStateMachine::TRANSITIONS` still lists a `pending` state that the order-creation paths seen here never write (they write `new`); no property-style test that every route path honours the table. |
| Webhooks (Meta, Baileys) | `MetaCloudGatewayTest` (verify token, correct/incorrect/missing signature, missing secret fails closed, no secrets in logs, inbound text/audio/image), `MetaWebhookConnectionRoutingTest` (tenant routing per phone number/WABA, cross-tenant ignore, lifecycle events, signature), `GatewayEventIngestionTest` (unauthorised call, create, duplicate event, duplicate message id, reuse), `MetaBillingStatusCaptureTest`, `MetaAssetOwnershipTest`, `MetaTokenInvalid/StabilityTest` | STRONG | Out-of-order delivery and very large payloads untested; synchronous processing time inside the webhook request is untested (ARC-009). `WhatsAppEventWebhookController` only has the one unauthorised test plus happy path. |
| WhatsApp AI -> order | `BotTransactionalSafetyPhase1Test`, `BotMultiItemOrderingPhase2Test`, `BotOrchestrationReliabilityPhase3Test`, `StagingBotConversationP0RegressionTest`, `OrderConfirmationGuard` tests, `AgentKernel/*` (188), `ConversationJobResilienceTest`, `QueuedMessageBlockSafetyTest` | ADEQUATE | Ten bot/RAG files are on the known failing list; pass/fail is not CI-visible; AI tests use deterministic fallbacks (`AI_TEST_SEMANTIC_FALLBACK=true`), so real model behaviour is covered only by the manual `RunAiEvaluation` command. |
| Table settlement | `RestaurantTableSettlementTest` (14: exact bill, blockers per status, idempotent close, change requests, query count, cross-business leak), `RestaurantTableSessionTest` (7), `RestaurantTableVisitFlowTest` (4), `RestaurantTableServiceRequestTest`, `RestaurantOrderChangeRequestTest` | ADEQUATE | NONE for settle-and-close with wallet-held (charged dine-in) orders (settlement tests never mention the wallet; `PaygChannelPolicyTest:356` serves orders one by one) and NONE for two staff closing the same table concurrently or two guests acquiring the same table session simultaneously (no table-session case under `PostgresConcurrency`). (TST-006, TST-007.) |
| Receipts and proofs (payment screenshots, top-up proofs, statement PDFs) | `StorefrontWebPaymentsTest`, `RestaurantOrderReceiptAccessTest`, `MandatoryDigitalReceiptPolicyTest`, `HistoricalReceiptIntakeTest`, `PresignedUrlLeakingHardeningTest`, `UploadExtensionSafetyTest`, `CommercialPaymentProofTest`, `CommercialStatementPdfTest/DownloadTest`, `WalletTopUpTest` | STRONG | Content sniffing (extension allow-list only is visible in `submitPaymentReceipt`: client extension, not MIME sniff) is only partially covered by `UploadExtensionSafetyTest`; antivirus/size bombs untested. |
| Authentication / sessions / SuperAdmin | `AuthTest`, `CookieAuthTokenValidityTest`, `EmailVerificationTest` (one PG failure), `SuperAdminTwoFactorTest`, `SuperAdminTest`, `BusinessSuspensionTest`, `CustomerImpersonationProtectionTest`, `TrustedProxyTest`, `PublicEndpointThrottleTest` | ADEQUATE | CSRF stance for the cookie session (Lax, no token) has no test; concurrent signup race failing on PG (known). |
| RBAC | `RestaurantRbacTest` (18), `RoleLimitLaunchAuditTest`, `ManualOrderAuthorizationTest`, `CapabilityEnforcementTest`, `PremiumFeatureLockTest`, dashboard `inboxRolePermissions` | STRONG | None notable. |
| Billing legacy (weekly) | `Commercial*` weekly tests, `Phase*` | ADEQUATE | One unique-constraint test fails on PG (known). Legacy code being retired still carries 241+ tests: maintenance cost. |
| Storefront UX regression | webui 345 tests | ADEQUATE | Not gated in PR CI (TST-003). |
| Frontend/backend contract | none | NONE | `webui/src/lib/api.ts` types are hand-written; dashboard types likewise; no OpenAPI/contract test (TST-005). |
| Migrations | `PostgresBillingMigrationRollbackTest`, `CommercialStatementMembershipMigrationTest`, `wallet-postgres.yml` runs all migrations on PG 16 | WEAK in CI | Only the wallet workflow runs the full migration set on PostgreSQL, and not on develop/main pushes (TST-001). |
| Scheduler | `AiBillingOperationalSchedulingTest` | WEAK | Only AI-billing schedules asserted; no test that `routes/console.php` lists the commands operations rely on. |
| Performance / load | `RestaurantTableSettlementTest::test_list_uses_a_fixed_number_of_queries...`, `PostgresPrepaidAdminReadCostTest`, `PostgresAiCostMonitorOverheadTest` | WEAK | No load test of public ordering during a lunch peak with `Business::lockForUpdate()` serialisation (`StorefrontController.php:1007`). |

## 3. Critical gaps (ordered)

1. Required CI never runs PostgreSQL (TST-001).
2. Known-failing PG tests in money-adjacent areas are not triaged as "test bug vs product bug" (TST-002; UNVERIFIED cause).
3. Storefront tests not in PR CI (TST-003).
4. No static analysis, lint for backend/dashboard, or dependency audit gate (TST-004).
5. No E2E or contract test across storefront -> API -> dashboard (TST-005).
6. Table settle-and-close with wallet holds; concurrent table closure/session acquisition (TST-006, TST-007).
7. Anonymous reservation of wallet funds / stale holds (TST-008, ARC-005).
8. Tenant scope fail-open and static-context leakage (TST-009).

## 4. What CI actually enforces (read from `.github/workflows`)

| Workflow | Trigger | What runs | Real strength |
|---|---|---|---|
| `ci.yml` job `Backend Laravel Validation` | PR to main/develop/deployment/*; push to main, deployment/* (docs and *.md ignored) | PHP 8.3, `composer install`, `.env.example`, `php artisan test` with `DB_CONNECTION=sqlite` `:memory:` | Runs 2768+175 tests on SQLite, so none of PostgreSQL behaviour (row locks, uuid column type errors like 22P02, JSONB, unique/partial index semantics, concurrency) is checked. Production uses PostgreSQL. No Pint, no static analysis, no `composer audit`, no coverage. |
| `ci.yml` job `Frontend React Validation` | same | Node 20, `npm ci`, `npm test` (vitest), `npm run build` (`tsc && vite build`) | Good: 1676 tests + strict type check. No ESLint (not configured). No Playwright/Cypress. `npm ci` depends on `https://cdn.sheetjs.com` for `xlsx`. |
| `ci.yml` job `WebUI React Validation` | same | `npm ci`, `npm run build` (`tsc -b && vite build`), `npm run lint` | Does NOT run `npm test`, so 345 tests (cart persistence, checkout, tracking, table hub, receipt upload, paused ordering) are ungated on PRs. |
| `deploy-staging.yml` job `validation` / `deploy-backend-aws.yml` | push to develop / manual | `php artisan test` on SQLite again, then migrate + deploy | Same SQLite weakness. Deploy workflow runs `php artisan migrate --force` as a one-off ECS task before updating services (rollback of schema is not automatic). |
| `deploy-webui-aws.yml` | manual | lint, `npm test`, build | Tests do run here, only on production deploy. `deploy-webui-staging.yml` runs lint + build only. |
| `deploy-frontend-aws.yml` | manual | `npm test`, build | OK. `deploy-frontend-staging.yml` builds without tests. |
| `wallet-postgres.yml` | push to `feat/prepaid-wallet-foundation`, `feat/wallet-topups`, `feat/payg-dynamic-pricing`, `feat/wallet-order-integration`; manual | PG 16 service, runs all migrations, `\d` of wallet tables, `PostgresWalletConcurrencyTest` | The only PG gate, and it does not fire on develop/main pushes or PRs. Header says "Merging the wallet into production needs this to be green"; the launch checklist confirms it must be run by hand. |
| `phase2b-pgvector-capability.yml` | push to two feature branches | pgvector capability proof | Not a regression gate. |

Required status checks: the brief states CI has three required jobs. Branch protection settings are not in the repository; UNVERIFIED here.

## 5. Proposed gates (priority order, sized for a 48-hour launch window and the first month)

Before Saturday (manual, no code change): run `php vendor/bin/phpunit -c phpunit.pgsql.xml` (or the equivalent PG suite) on the release commit including the 21 concurrency files, and run `wallet-postgres.yml` via `workflow_dispatch`; record results next to the known failing list and decide per failing test whether it blocks. Re-run the dashboard and webui suites on the release commit.

First sprint after launch:
1. Add a PostgreSQL service job to `ci.yml` (reuse the `wallet-postgres.yml` service block) that runs the PG-safe Feature suite plus `PostgresWalletConcurrencyTest`, `PostgresLaunchOrderIdempotencyTest`, `PostgresOrderConcurrencyTest`, `PostgresCommissionConcurrencyTest`; make it required. Keep SQLite for speed.
2. Add `npm test` to the `WebUI React Validation` job.
3. Add `composer audit`, `npm audit --omit=dev` (report-only first), Dependabot or Renovate, and flip `config.audit.block-insecure` (`composer.json:72`) to true once the Laravel upgrade lands.
4. Add Pint (`--test`) and Larastan level 5 baseline for `app/Domain` and `app/Http`; add ESLint with `typescript-eslint` and `eslint-plugin-react-hooks` to the dashboard (this would catch the hooks-after-return bugs in `router.tsx`).
5. A tenant-scope architecture test: scan `app/Models` for tenant tables missing `BelongsToBusiness`, scan `app/Http/Controllers` for queries on tenant models without a `business_id` predicate, and a unit test that the global scope with no context is documented/guarded.
6. A scheduled (nightly) job on develop that runs the full PG suite and posts the failing list so it cannot grow unseen.
7. Playwright smoke in CI against a seeded stack: web order placement -> dashboard confirm/complete -> wallet debit visible; dine-in order -> serve -> settle; top-up submit -> SuperAdmin verify.
8. Generate an OpenAPI description from routes (or add JSON schema tests for storefront responses) and check `webui/src/lib/api.ts` types against it.

Required tests to add (referenced by findings): settle-and-close with held funds (success, wallet failure rolls back whole close, retry succeeds); parallel settle-and-close and parallel `acquireForOrder` on PG; hold release on payment rejection or abandonment (once implemented); public idempotency-key reuse across clients; tenant-scope fail-open guard; `SetTenantContext` clears the context when the downstream throws.

## 6. Findings (also in `FINDINGS_ARCH_QUALITY_TESTS.md`)

TST-001 .. TST-010 are written in full in the findings file.

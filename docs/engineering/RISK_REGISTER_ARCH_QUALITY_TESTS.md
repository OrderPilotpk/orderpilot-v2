# Risk register: architecture, code quality, testing

Audited tree: develop `49fe704d` (2026-11-26), read-only static audit (nothing was executed by the auditor; the only executed
numbers quoted are the recent baselines: storefront 345 tests, dashboard 1676 tests, backend PHPUnit on PostgreSQL with the known
failures listed in `TESTING_STRATEGY.md`).
Severity: P0 critical security/data-loss/financial integrity; P1 high-impact production reliability; P2 medium; P3 low.
Class: CONFIRMED (traced in code), POTENTIAL (plausible, not reproduced), UNVERIFIED (needs production or runtime evidence).

Totals: 35 findings. P0 0, P1 3, P2 15, P3 17.
No confirmed code defect in this register is a "do not launch" item. Three pre-launch actions need no code change (section 4).

## 1. Architecture

| ID | Sev | Class | Finding | Evidence | Fix / tests |
|---|---|---|---|---|---|
| ARC-001 | P2 | POTENTIAL | Tenant global scope fails open when no tenant is set. Any tenant-model query in a job, command, webhook or public endpoint without an explicit `business_id` returns every tenant's rows. | `app/Domain/MultiTenancy/Traits/BelongsToBusiness.php:25-29`; `CurrentBusinessResolver::set` is called only at `SetTenantContext.php:39` and `AuthenticateKitchenStation.php:41`; 287 `withoutGlobalScope` call sites; controllers add predicates by hand. | Fail-closed mode (throw or empty set when no tenant) or architecture tests. Test: TST-009. |
| ARC-002 | P3 | CONFIRMED | Tenant context is not cleared when the request throws. | `SetTenantContext.php:39-47` has no try/finally (`AuthenticateKitchenStation.php:44-48` has one). A `?business_id=` query fallback exists at `:21`. | Wrap in try/finally. Test: a throwing downstream clears the context. |
| ARC-003 | P3 | POTENTIAL | Two AI stacks (`Domain/AI` and `Domain/Agent`) both create orders from a cart. Which one answers depends on production flags. | `CreateOrderTool.php:334`, `CheckoutService.php:239`. | An ADR plus a freeze on the stack not in use. |
| ARC-004 | P3 | CONFIRMED | `ShouldBroadcast` events with no consumer (no Reverb/Echo, `BROADCAST_CONNECTION=log`, 30 polling sites). | `.env.example:38`. Each `event()` queues a no-op job. | Make the events non-queued or remove `ShouldBroadcast`. |
| ARC-005 | P2 | POTENTIAL | Wallet holds never expire. Only `cancel` releases a hold (`RestaurantOrderActionService.php:323`); `rejectPayment` (`:443-475`) does not; there is no wallet sweep. Anonymous `POST web-orders` (30/min per IP) can reserve a restaurant's wallet funds when web or dine-in is charged. | `RestaurantOrderService.php:410-427`; `StorefrontController.php:1041`; `routes/console.php`. Applies only when web or dine-in is charged (default is WhatsApp only). | Scheduled release of stale `new`/`awaiting_receipt` orders, a cap on open public orders, or CAPTCHA/OTP. Tests: TST-008. Becomes a launch blocker only if web or dine-in commission is switched on for launch. |
| ARC-006 | P3 | CONFIRMED | Weekly billing retired only in the UI: `commercial:generate-statements` and `commercial:process-billing-reminders` still run; restaurant weekly routes (`api.php:292-299`) and SuperAdmin routes (`:196-238`) remain. ADR-066/067 still ACTIVE; no ADR for the PAYG channel policy. | | Remove after launch; add an ADR. |
| ARC-007 | P3 | UNVERIFIED | Queue and worker topology: one worker command, `default` queue only; `.env.example` queue and cache default to database. AI turns of up to 150 s share the queue with billing jobs. | Desired counts and Redis unknown. | See WA-002 in `RISK_REGISTER_INTEGRATION_DEVOPS_PERF.md`. |
| ARC-008 | P2 | UNVERIFIED | `internal/v1/whatsapp/events` (`api.php:557`) is protected only by a shared secret and nginx has no `/internal` block. A forged inbound message could create AI orders if the secret leaked or the gateway were deployed. | The Baileys gateway is not deployed; the endpoint fails closed without `GATEWAY_SECRET`. | Block `/api/internal/` at nginx/ALB from the internet (done in the launch-hardening infra branch); confirm the ALB does not route it. |
| ARC-009 | P3 | POTENTIAL | Meta webhook processing is synchronous (media download and Graph calls inside the request). | `MetaWebhookController.php:323,362,385`. | Persist the raw event, then dispatch a job (see WA-004). |
| ARC-010 | P3 | UNVERIFIED | Production values of launch-critical flags are unknown: `COMMERCIAL_ACCESS_LIFECYCLE_MODE`, `PAYG_NOTIFICATIONS_MODE`, `COMMERCIAL_PAYG_COMMISSION_V2`, `AGENT_ROLLOUT_MODE`, `SUPERADMIN_2FA_REQUIRED`, `TRUSTED_PROXIES`. If the lifecycle mode is off, the grace/pause policy does not apply and only the per-order hold protects the platform. | | Owner reads production secrets and records the values in the launch log. |

## 2. Code quality

| ID | Sev | Class | Finding | Evidence | Fix |
|---|---|---|---|---|---|
| QUA-001 | P2 | CONFIRMED | `StorefrontController` is a 1835-line god class; `placeOrder` is about 470 lines with inline pricing (`:516-690`) duplicated in `priceWebOrderItems`, `RestaurantCartService` and `createManualOrder`. Money is computed in floats (`:560-565`; `RestaurantOrder` casts `float`) while the wallet uses integer minor units. | | One integer-minor-unit `OrderPricingService` used by all channels with a parity test (see BIZ-001). |
| QUA-002 | P2 | CONFIRMED | `SuperAdminController` is 2052 lines, 29 public methods, 27 direct persistence sites; purge, impersonate and plan assignment live together. | | Split by concern after launch. |
| QUA-003 | P2 | CONFIRMED | Domain errors encoded as message strings. `RestaurantOrderController.php:411-422` returns 422 for every code; `StorefrontController.php:743-785` has 17 string comparisons and rethrows unknown strings as HTTP 500; `:454` returns `$e->getMessage()` to a public client. | | Typed exceptions mapped in `bootstrap/app.php`. |
| QUA-004 | P2 | CONFIRMED | Inconsistent error envelope: `CommercialBillingAdminController.php` (many sites), `MetaWebhookController` (5 string-error bodies), `AuthController.php:222,650,694` return message-only bodies. The dashboard compensates in `frontend/src/api/http.ts:105-111`. | Partly fixed for PAYG and wallet top-up in QA rounds 1-3. | Finish the remaining controllers. |
| QUA-005 | P3 | CONFIRMED | Dead and mock code: `ProcessIncomingWhatsAppMessage` (empty `handle()`, never dispatched); about 135 unreferenced duplicate notification lines in `RestaurantOrderController.php:427-560`; unscheduled `CheckSubscriptionExpirationsCommand`; `workspace.api.ts:163-169` mock settings; `mocks/mockData.ts` and `mock/mockAdminData.ts` imported for types; `broadcasts.api.ts` makes no calls. | | Delete after launch. |
| QUA-006 | P3 | CONFIRMED | Duplicate and unused routes: 17 top-level aliases with no frontend caller (`api.php:493-512`), double message-search (`:378-379`) and analytics (`:535-536`) paths, restaurant weekly routes with no caller. | | Remove unused aliases after checking external clients. |
| QUA-007 | P2 | CONFIRMED | Dashboard type safety: 79 `as any` and 249 `any` in `frontend/src` (storefront 0); `noUnused*` off (`tsconfig.json:19-20`); dashboard has no ESLint. | Worst: `catalog.api.ts` (10), `MenuItemForm.tsx` (9). | Introduce ESLint with the React hooks rules first. |
| QUA-008 | P2 | CONFIRMED | Rules-of-hooks violation: hooks run after an early return that depends on a localStorage flag. | `frontend/src/app/router.tsx:218-228,253,278,303,339,352`; same class as ADR-059. | Hooks first, redirect after. Test: flip the flag and assert no throw. (Fixed in the launch-hardening code branch.) |
| QUA-009 | P1 | CONFIRMED | Laravel 11.56.1 is past its upstream security support; `composer.json:70-73` has `block-insecure: false`; no composer/npm audit, Dependabot or CodeQL. Also sanctum 4.3.3, dompdf 3.1.6, aws-sdk 3.398.4, symfony/http-foundation 7.4.23. Applicable advisory count not verified (`composer audit` was not run). | | Run `composer audit` and `npm audit` on the release commit; plan Laravel 12 in the first sprint after launch; flip `block-insecure`; add Dependabot. |
| QUA-010 | P3 | CONFIRMED | Authorisation split across two mechanisms (route `business.role` and the in-service `RestaurantRbacService` matrix); table credential gating in the controller body (`StorefrontController.php:1630-1650`). Correct today. | | Document the rule. |
| QUA-011 | P3 | CONFIRMED | `request_id` is untraceable: `ApiResponse.php:42` generates a throwaway uuid per error that nothing logs. | | A request-id middleware and `X-Request-Id`. |
| QUA-012 | P3 | CONFIRMED | `xlsx` comes from a CDN tarball (`frontend/package.json:37`, integrity pinned in the lock, used by `CSVImportDialog.tsx`); every `npm ci` fetches the CDN. Stack divergence: dashboard React 18/Vite 6/TS 5.7/Tailwind 3 versus storefront React 19/Vite 8/TS 6/Tailwind 4; dashboard carries jsdom and happy-dom, Playwright and Cypress that CI never runs; `backend/package.json` is an unused skeleton. | | Vendor or replace after launch. |
| QUA-013 | P3 | CONFIRMED | Very large frontend files: `SettingsPage.tsx` 2878 lines, `WhatsAppInbox.tsx` 2456, `Business360DetailPage.tsx` 1521, `webui/src/App.tsx` 1456. | | Split after launch. |
| QUA-014 | P3 | CONFIRMED | Signup accepts verticals with no backend (`AuthController.php:91`: salon, ecommerce, clinic, agency, other); the dashboard APIs for them return `[]` or throw. | | Restrict signup to supported verticals. |
| QUA-015 | P3 | CONFIRMED | Convention issues: `SetTokenFromCookie` registered twice (`bootstrap/app.php:31-32`); 16 `env()` calls outside `config/`; two service namespaces; `ConversationService` is 825 lines. | | Tidy after launch. |

## 3. Testing

| ID | Sev | Class | Finding | Evidence | Fix |
|---|---|---|---|---|---|
| TST-001 | P1 | CONFIRMED | The required backend CI runs on SQLite `:memory:` while production is PostgreSQL. The 113 concurrency, 12 financial-cycle and 8 vector tests never run in PR CI; `wallet-postgres.yml` fires only on 4 old feature branches or by hand. SQLite ignores `lockForUpdate`, which the order and wallet paths rely on. Same pattern in `deploy-staging.yml:84` and `deploy-backend-aws.yml:69`. | `ci.yml:57-61`, `phpunit.xml`. | A PostgreSQL service job running the wallet, order, table and commission files. Until then: run `scripts/disposable-pg-test.sh` on the release commit. |
| TST-002 | P1 | UNVERIFIED | The known PostgreSQL failures are not triaged, so it is unknown whether any is a real product bug (`SuperAdminRestaurantWalletTest`, `CommercialAdminReceivablesAndOverviewTest`, `CommercialAccountRestrictionTest ...deterministic_checkout...`, the weekly-statement unique-constraint test, the concurrent-signup test, the uuid failures). | | One-line verdict per failure (test bug, environment, or product bug). A real product bug in wallet, restriction, uniqueness or signup rows blocks launch. |
| TST-003 | P2 | CONFIRMED | The storefront tests are not in PR CI: the WebUI job runs build and lint only; tests run only in `deploy-webui-aws.yml:120`. | | Add `npm test` to the job (done in the launch-hardening infra branch). |
| TST-004 | P2 | CONFIRMED | No static-analysis, format or audit gates: Pint is in `require-dev` but not run; no PHPStan, no dashboard ESLint, no `composer`/`npm audit`, no Dependabot, no CodeQL, no coverage. | | Add incrementally. |
| TST-005 | P2 | CONFIRMED | No E2E or contract tests run in CI (2 Playwright specs and 1 Cypress spec exist; API types are hand-written). | | One smoke E2E on staging after deploy. |
| TST-006 | P2 | CONFIRMED | Table settle-and-close with wallet-held orders has no test; `settleAndClose` completes orders in one transaction, and a wallet failure aborts the whole close. | | Add the test. |
| TST-007 | P2 | CONFIRMED | No table-session or table-closure concurrency tests under `tests/PostgresConcurrency`. | | Add. |
| TST-008 | P2 | POTENTIAL | No tests for stale wallet holds or public hold abuse (follows from ARC-005). | | Add with the sweep. |
| TST-009 | P3 | POTENTIAL | No test of tenant-scope behaviour without a context, or of `SetTenantContext` clearing after an exception. | | Add. |
| TST-010 | P3 | CONFIRMED | Test determinism: `sleep(1)` at `DeterministicPaymentMethodCheckoutTest.php:256` and `PresignedUrlLeakingHardeningTest.php:345`; a time-dependent regression already occurred (commit 40c7dfe9); AI tests run with `AI_TEST_SEMANTIC_FALLBACK=true`, so no real model is exercised. | | Remove sleeps; add a real-model smoke on staging. |

## 4. Pre-launch actions (no code change needed)
1. Run the PostgreSQL suite on the release commit and give each known failure a verdict (TST-001, TST-002). Money-adjacent ones first.
2. Confirm the load balancer does not expose `/api/internal/*` (ARC-008).
3. Run `composer audit` and `npm audit` on the lock files (QUA-009).

## 5. Positive findings
- `TenantIsolationRouteAuditTest` attacks every tenant route that takes an id and is self-checking against new routes.
- `complete()` settles the wallet in the same transaction; a failed settlement leaves the order `ready`.
- The Meta webhook HMAC check is tested, including the fail-closed cases.
- Only one conditional skipped test exists in the backend (`ByokLiveSmokeVerificationTest.php:40`) and none in the frontend.

## 6. Not verified by the auditor
Production env values and flags, ALB routing, ECS desired counts, Redis, RDS settings, branch-protection required checks, backups, which advisories apply to the lock files, the cause of each known PostgreSQL failure, whether any test was weakened in git history, and whether external clients use the 17 alias routes.

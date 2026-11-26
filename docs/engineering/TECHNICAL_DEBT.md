# OrderPilot technical debt register (phases 1 and 7)

Read-only static audit of develop `49fe704d`, 2026-11-26. Finding IDs (ARC/QUA/TST) refer to the findings list returned with this audit. Nothing here was executed.

## 1. The 15 largest backend files (`backend/app`)

| # | File | Lines | KB | Why it matters |
|---|---|---|---|---|
| 1 | `Domain/AI/Services/CustomerChoiceGrounder.php` | 3069 | 125 | Free-text to catalog matching for the AI; one class, regex and heuristics; any change alters what customers get ordered. |
| 2 | `Http/Controllers/Api/V1/StorefrontController.php` | 1835 | 100 | Public ordering path (dine-in 470-line action, web order, receipts) plus owner QR/domain settings; triplicated pricing; float money (QUA-001). |
| 3 | `Http/Controllers/Api/V1/SuperAdminController.php` | 2052 | 92 | Highest-privilege actions (purge, impersonate, approve, plans) in one controller (QUA-002). |
| 4 | `Jobs/ProcessConversationMessage.php` | 1514 | 78 | Every WhatsApp AI turn; locking, fallbacks, incident recording. |
| 5 | `Domain/AI/Services/CatalogFactualValidator.php` | 1298 | 77 | Validates AI replies against the menu. |
| 6 | `Domain/AI/Tools/AddToCartTool.php` | 1029 | 50 | Cart mutation by the AI; second copy of item/variant/add-on rules. |
| 7 | `Domain/Restaurant/Services/RestaurantCartService.php` | 1060 | 47 | Cart pricing used by WhatsApp; duplicates web/QR pricing. |
| 8 | `Domain/Restaurant/Services/RestaurantOrderService.php` | 859 | 45 | Order creation (WhatsApp, manual) and wallet hold. Core money path. |
| 9 | `Domain/AI/Services/OrderConfirmationGuard.php` | 903 | 42 | Server-side confirmation guard; safety critical. |
| 10 | `Http/Controllers/Api/V1/AiBillingController.php` | 625 | 38 | Owner and SuperAdmin AI billing, legacy surface. |
| 11 | `Services/Storefront/StandardCloudFrontDomainProvider.php` | 840 | 37 | Custom domain provisioning against AWS; test on known-failing list. |
| 12 | `Http/Controllers/Api/V1/CommercialBillingAdminController.php` | 677 | 37 | Finance mutations; 19 non-envelope errors (QUA-004). |
| 13 | `Http/Controllers/Api/V1/RestaurantOrderController.php` | 774 | 35 | Order actions; about 135 lines of dead duplicated notification code (QUA-005). |
| 14 | `Services/ConversationService.php` | 825 | 31 | Inbox logic. |
| 15 | `Domain/Restaurant/Services/RestaurantOrderActionService.php` | 684 | 30 | The order state transitions and wallet settlement; small and well-tested but the most financially sensitive file. |

## 2. The 15 largest frontend files (non-test)

| # | File | Lines | KB | Note |
|---|---|---|---|---|
| 1 | `frontend/src/features/settings/SettingsPage.tsx` | 2878 | 149 | Entire settings area in one component. |
| 2 | `frontend/src/features/inbox/WhatsAppInbox.tsx` | 2456 | 108 | Inbox UI + state. |
| 3 | `frontend/src/features/superadmin/pages/Business360DetailPage.tsx` | 1521 | 75 | SuperAdmin per-restaurant page; hooks-order bug ADR-059 happened here. |
| 4 | `webui/src/App.tsx` | 1456 | 62 | Storefront router, state, checkout glue (revenue path). |
| 5 | `webui/src/features/storefront/customer-menu-page.tsx` | 1260 | 58 | Menu and cart. |
| 6 | `frontend/src/mocks/mockData.ts` | 1408 | 53 | Mock data in the production source tree (QUA-005). |
| 7 | `frontend/src/features/catalog/DealsManagementSection.tsx` | 1043 | 51 | 5 `as any`. |
| 8 | `frontend/src/features/superadmin/finance/AccountProtectionSection.tsx` | 1077 | 47 | Finance UI. |
| 9 | `webui/src/features/storefront/customer-checkout-page.tsx` | 756 | 40 | Checkout. |
| 10 | `frontend/src/features/orders/OrdersKanban.tsx` | 1004 | 38 | Live order board. |
| 11 | `frontend/src/features/superadmin/mock/mockAdminData.ts` | 1254 | 38 | Mock file imported by production components for types. |
| 12 | `frontend/src/features/superadmin/finance/ReceivingAccountsSection.tsx` | 906 | 37 | Money account config UI. |
| 13 | `frontend/src/features/superadmin/finance/RestaurantBillingSections.tsx` | 836 | 37 | Finance UI. |
| 14 | `webui/src/features/storefront/customer-table-hub-page.tsx` | 702 | 36 | Dine-in guest screen. |
| 15 | `frontend/src/features/catalog/MenuItemForm.tsx` | 700 | 33 | 9 `as any`. |

## 3. Debt items by theme

Business logic in controllers: `StorefrontController` (placeOrder, placeWebOrder, pricing), `SuperAdminController` (persistence inline), `RestaurantOrderController` (`handleDomainException`, dead notification copy), `CommercialBillingAdminController` (error mapping). Duplicated logic: item/deal/variant/add-on pricing in `StorefrontController::placeOrder` (:516-690), `priceWebOrderItems` (:1153), `RestaurantCartService`, `RestaurantOrderService::createManualOrder`; order notification text in controller and service; duplicate routes (17 aliases, 2 search paths, 2 analytics paths).

Dead or unused: `ProcessIncomingWhatsAppMessage`, `CheckSubscriptionExpirationsCommand`, `workspaceApi.getSettings/updateSettings`, `broadcasts.api.ts`, restaurant-side weekly statement/payment/reminder routes (no frontend caller), `backend/package.json` skeleton, salon/clinic/ecommerce/agency UI shells with stub APIs, broadcast events with no transport (ARC-004). Unused migrations: none found by name; 112 migrations, every one has a `down()`; no squash/pruning has been done (the wallet CI workflow runs them all).

Error handling and envelope: `error.code` envelope is the standard (`ApiResponse`) but 38 controller `response()->json` calls and string-coded `InvalidArgumentException`/`RuntimeException` (QUA-003/004). Validation convention is mixed: `$request->validate()` (rendered by the global handler as `VALIDATION_ERROR` with details) in tenant controllers versus `Validator::make(...)->first()` (message only) in public storefront controllers.

Naming: two service namespaces (`App\Services` vs `App\Domain\*\Services`), `Phase1..Phase10` test folders and "Phase N" in migration, route and config comments mix delivery history with domain naming, "Commercial*" prefix used for both weekly and PAYG logic.

Type safety: dashboard 79 `as any` and 249 `: any`, `noUnused*` off, no ESLint; storefront 0 and ESLint on (QUA-007). Hooks-order violations in router (QUA-008).

Dependencies: Laravel 11.56.1 beyond security support, `block-insecure` false, no audit tooling (QUA-009); xlsx CDN tarball (QUA-012); React 18/Vite 6/TS 5.7 (dashboard) vs React 19/Vite 8/TS 6 (storefront); Playwright + Cypress + vitest with jsdom and happy-dom; unused `backend/package.json`. PHP 8.3 runtime is fine; the PHP `^8.2` constraint allows 8.2 whose security support ends in Dec 2026.

React Compiler / ESLint conventions: storefront has `eslint-plugin-react-hooks` 7 flat recommended (includes the compiler-oriented rules) and passes lint (executed baseline); no `babel-plugin-react-compiler` is installed in either app; dashboard has no lint, so compiler-incompatible patterns (conditional hooks, state set in effects) are unchecked.

Docs drift: `MEMORY/DECISIONS.md` keeps weekly-statement ADRs (066, 067) as ACTIVE, has no ADR for PAYG channel policy (latest ADR-072, 2026-11-11), and `00_README.md`..`04_*` pre-date the PAYG wallet; `docs/billing/*` phase reports are the current source of truth for money.

## 4. Suggested paydown order

Before launch (no code): run PG suite, `composer audit`, confirm `/api/internal/*` not exposed, confirm production flags (TST-001/002, QUA-009, ARC-008, ARC-010). Week 1: PG job and `npm test` in PR CI (TST-001, TST-003), try/finally in `SetTenantContext` (ARC-002), hooks-after-return fix (QUA-008), `request_id` middleware (QUA-011), stale-hold sweep decision (ARC-005). Weeks 2-4: Laravel 12 upgrade, ESLint for dashboard, extract `OrderPricingService` (QUA-001), typed domain exceptions (QUA-003), finance envelope (QUA-004). Later: split SuperAdminController, remove dead code and aliases, retire weekly backend, split giant frontend files.

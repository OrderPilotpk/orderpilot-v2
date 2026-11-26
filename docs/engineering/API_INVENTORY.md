# OrderPilot API inventory (`backend/routes/api.php`, 558 lines, 339 route declarations)

Base path: Laravel prepends `/api`, so every route is `/api/v1/...` or `/api/internal/v1/...`. Every route also passes the global `throttle:api` ceiling (600/min per token, 1200/min per IP; `bootstrap/app.php:22`, `AppServiceProvider.php:114`). "Tenant" = `auth:sanctum` + `tenant` + `business.member` (active membership, business active/approved, trial/access policy). Line numbers refer to `routes/api.php`. Error envelope convention: `{error:{code,message,request_id,details?}}` via `App\Support\ApiResponse`; deviations are flagged.

Legend for protection: P = public (no auth), S = shared secret / signature, U = authenticated user, T = tenant member, R(...) = role list via `business.role`, C(x) = capability middleware, SA = SuperAdmin (`EnsureSuperAdmin`, requires TOTP set-up when configured).

## 1. Public, no user session

| Prefix / path | Lines | Middleware | Controller | Notes |
|---|---|---|---|---|
| `GET whatsapp/meta-webhook` | 59 | throttle 60/min | `MetaWebhookController@verify` | `hub.verify_token` compared with `hash_equals`; fails closed when unset (tested). |
| `POST whatsapp/meta-webhook` | 60 | throttle 1200/min | `MetaWebhookController@handle` | HMAC `X-Hub-Signature-256` over raw body, fail-closed when `META_APP_SECRET` empty (`:91-112`). Processes synchronously. Returns plain `{error:'...'}` (not the envelope) on 403. |
| `auth/*` (signup, login, 2fa/verify, logout, forgot-password, reset-password, email/verify/{id}/{hash}, email/resend) | 63-72 | throttle 10/min per IP | `AuthController` | `logout` is public (clears cookie, revokes token if present). Signup validation allows `business_type` in restaurant, salon, ecommerce, clinic, agency, other (`AuthController.php:91`) although only restaurant has a backend. Email verify is POST with signed id/hash. |
| `kds/pair` | 74 | throttle 10/min | `KdsController@pair` | Exchanges a short pairing code for a station credential. |
| `kds/session, kds/orders, kds/orders/{id}/start-preparing, .../mark-ready` | 75-80 | `kds.station` (hashed credential, not revoked, not expired, active+approved business) | `KdsController` | Sets tenant context with `try/finally`. `{id}` has no `whereUuid`. |
| `media/menu-items/{id}`, `media/menu-deals/{id}`, `media/business-logos/{id}` | 83-86 | throttle 1200/min | `MenuItemImageController`, `MenuDealImageController`, `BusinessLogoController` | Public by design (cached for a year with `?v=`). |
| `storefront/resolve` | 91 | throttle 120/min | `StorefrontController@resolveHost` | Host/slug to tenant. |
| `storefront/{slug}/menu` | 95 | `EnsureStorefrontTrialActive`, throttle 240/min | `StorefrontController@menu` | |
| `storefront/{slug}/table/validate` | 96 | trial gate, 60/min | `validateTableToken` | HMAC table token check. |
| `storefront/{slug}/table/session/resolve` (POST), `.../table/session` (GET), `.../table/session/requests`, `.../table/session/order-requests` | 97-100 | trial gate, 20-60/min | `resolveTableSession`, `tableSessionHub`, `createTableServiceRequest`, `createOrderChangeRequest` | Authorised by per-visit session token header `X-Table-Session-Token`. |
| `storefront/{slug}/orders` (dine-in), `.../web-orders`, `.../delivery-quote` | 101-106 | trial gate, `RejectOversizedPublicOrderRequest`, throttle 30/min | `placeOrder`, `placeWebOrder`, `deliveryQuote` | Validation inline with `Validator::make` and `first()` message only (no per-field details). Idempotency key optional (client-chosen, scoped per business only). |
| `storefront/orders/{orderId}/status` | 108 | `ThrottlePublicOrderTracking` | `orderStatus` | Authorised by tracking token. |
| `storefront/orders/{orderId}/payment-receipt` | 111 | throttle `payment-receipt` + `payment-receipt-ip` | `submitPaymentReceipt` | Authorised by `X-Order-Tracking-Token`; 5 MB; extension allow-list (jpg/jpeg/png/webp/pdf). |
| `internal/v1/health` | 549 | none | closure | Returns status + timestamp. Public if routed. |
| `POST internal/v1/whatsapp/events` | 557 | throttle 1200/min; secret checked in controller (`X-Gateway-Secret`, `hash_equals`) | `Internal\WhatsAppEventWebhookController` | Uses `ApiResponse` on 401 but `response()->json` on success. App has no IP allow-list; nginx has no `/internal` block (`docker/nginx.conf`). Whether the ALB exposes `/api/internal/*` is UNVERIFIED (ARC-008). |

## 2. Authenticated, no tenant (`auth:sanctum`, lines 116-122)

`GET/PATCH auth/me`, `POST auth/2fa/setup`, `POST auth/2fa/enable` -> `AuthController`. No role restriction (any logged-in user), as intended.

## 3. SuperAdmin (`auth:sanctum` + `EnsureSuperAdmin`, prefix `superadmin`, lines 125-268)

| Group | Lines | Controller | Notes |
|---|---|---|---|
| Platform: overview, notifications, businesses CRUD/approve/reject/toggle/purge/restore/impersonate/WhatsApp disconnect-reconnect-QR, system-health, bot-health, business-issues, gateway-sessions, ai-usage, ai-quality-evaluation, activity, features override, users, password-reset, plans, assign-plan, settings | 126-157 | `SuperAdminController` (2052 lines, 29 public methods), `SuperAdminNotificationController`, `BusinessIssueController` | `businesses/{id}` has no `whereUuid` (handled by the global malformed-uuid -> 404 mapper). Destructive: `DELETE businesses/{id}`, `DELETE businesses/{id}/purge`, impersonation. |
| `commercial-billing/setup/*` (policy, receiving-accounts, audit, payg-pricing + impact preview) | 161-169 | `CommercialBillingAdminController` | Money and account details configuration. |
| `commercial-billing/overview, contribution, ai-provider-invoices, whatsapp-usage, whatsapp-rates, entitlements, addon-catalog, prepaid/*, access-lifecycle, finance-incidents` | 170-195 | `CommercialBillingAdminController`, `RestaurantContributionAdminController`, `WhatsAppUsageAdminController`, `EntitlementAdminController`, `PrepaidAdminController`, `CommercialAccessAdminController` | Mutations throttled 30-60/min. |
| `commercial-billing/payments/*` (verify, reject, reverse), `statements`, `businesses/{business}/statements|adjustments|collections|pricing-versions|restriction|account-limit|billing-status` | 196-238 | `CommercialBillingAdminController` | Weekly-statement era endpoints still live (see ARC-006). 19 error responses in this controller use `response()->json(['message'=>...],422)` instead of the envelope (e.g. lines 135, 157, 232-355, 439, 580). Several `{statement}`/`{adjustment}`/`{collection}`/`{business}` params lack `whereUuid`. |
| `commercial-billing/wallet-topups*` (list, show, proof, verify, reject, reverse) | 206-211 | `WalletTopUpAdminController` | Money-crediting actions; verify refuses self-verification. |
| `commercial-billing/businesses/{business}/wallet|wallet/transactions|wallet/summary` | 213-215 | `BusinessWalletAdminController` | |
| `commercial-billing/businesses/{business}/orders/{order}/commission-refund` | 217 | `CommercialBillingAdminController@refundOrderCommission` | throttle 30/min. |
| `ai/*` and `businesses/{business}/ai/*` (models, managed credential, fx, statements, BYOK credential, budget, waive, void) | 242-267 | `AiBillingController` | `settings/managed-fee` is registered for both GET and PATCH on the same method `adminFee`. Credential test throttle 5/min. |

## 4. Tenant (`auth:sanctum` + `tenant` + `business.member`, lines 271-539)

| Group | Lines | Roles / capability | Controller | Notes |
|---|---|---|---|---|
| `billing/*` reads (receiving-accounts, overview, reminders, notifications, orders, whatsapp-usage, access, summary, entitlements, addons, statements, payments) | 274-300 | R(owner,manager) | `CommercialBillingController`, `WhatsAppUsageController`, `CommercialAccessController`, `BillingSummaryController`, `EntitlementController`, `PaygNotificationController` | `statements*`, `payments*`, `reminders` are weekly-billing endpoints with no caller in the restaurant dashboard (grep of `frontend/src`; only `overview`, `orders`, `receiving-accounts` are used by `commercialBillingApi.ts`). `POST payments` / `payments/{payment}/proof` still accept submissions. |
| `POST billing/addons/{sku}/purchase` | 290 | R(owner) + throttle 10/min | `EntitlementController@purchase` | Refused unless `COMMERCIAL_ADDON_PURCHASES_ENABLED`. |
| `billing/wallet` (GET overview, transactions, topups, topups/{id}, proof) and `POST billing/wallet/topups` | 303-310 | read R(owner,manager); POST R(owner)+throttle 20/min | `WalletController` | Multipart with proof. |
| `ai/*` owner reads / owner-only credential writes | 314-328 | R(owner,manager) reads; R(owner) writes | `AiBillingController` | Owner provider/BYOK writes may be disabled by policy (ADR-061). |
| `subscription`, `subscription/plans` | 331-334 | R(owner,manager) | `SubscriptionController` | Read only. |
| `workspace`, `PATCH workspace`, `workspace/logo` | 337-339 | any member read; R(owner,manager) writes | `WorkspaceController` | RBAC matrix distinguishes sensitive vs operational fields inside the controller. |
| `kitchen-stations*` | 341-346 | R(owner,manager) | `KitchenStationController` | pairing code, revoke. |
| `table-ordering/settings|domain` (GET any member), `PUT settings|domain`, `domain/verify`, `tables/{tableNumber}/rotate-token` | 349-354 | writes R(owner,manager) | `StorefrontController` | Tenant-facing methods live in the public storefront controller (QUA-001). `GET table-ordering/settings` is open to every member but only owner/manager/SuperAdmin receive table tokens and QR URLs (`canManageTableCredentials`, `StorefrontController.php:1630-1650`): correct, but enforced in the controller body, not in the route. |
| `whatsapp/connection`, `whatsapp/meta-config` | 358-359 | any member | `WhatsAppConnectionController`, `MetaConnectController` | |
| `whatsapp/connect|connection/qr|reconnect|DELETE connection|meta-connect|switch-baileys` | 362-369 | R(owner) + throttle 15/min | same | Note GET `connection/qr` sits inside the throttled owner group. |
| `conversations*` | 373-403 | C(inbox); destructive subset (block, unblock, clear, bulk-delete) R(owner,manager) | `ConversationController` | `conversations/{id}/messages/search` and `.../search-messages` are duplicates (frontend uses `search-messages`). Many `{id}` params without `whereUuid`. `POST conversations/test` is R(owner,manager). |
| `customers*` | 407-413 | C(customers), any role incl. operator may create and edit (RBAC `customers.manage` includes operator) | `CustomerController` | |
| `restaurant/menu*`, `menu-flyers*` | 416-460 | C(menu); mutations R(owner,manager) | `RestaurantMenuController`, `RestaurantDealController`, `MenuItemImageController`, `MenuDealImageController`, `MenuFlyerController` | Reads open to operator. Route-order dependency noted by a comment (deals before `menu/{id}`). |
| `restaurant/orders*`, `restaurant/kitchen/orders`, `restaurant/table-sessions*`, `table-requests*`, `order-change-requests*`, `delivery-quote` | 463-491 | C(orders); table/kitchen/request actions R(owner,manager,operator); `orders/{id}/receipt` R(owner,manager); state actions rely on `RestaurantRbacService` inside the service | `RestaurantOrderController`, `RestaurantKitchenController`, `RestaurantTableSettlementController`, `RestaurantTableServiceRequestController`, `RestaurantOrderChangeRequestController` | Domain errors are all returned as 422 `DOMAIN_VALIDATION_ERROR`/prefix code (`RestaurantOrderController.php:411-422`). |
| Top-level ALIASES of the same order, kitchen, table-session and delivery-quote routes | 493-512 | same as above | same controllers | 17 duplicate routes (`orders`, `orders/{id}/*`, `kitchen/orders`, `table-sessions*`, `delivery-quote`). No caller in `frontend/src` (it uses `/restaurant/...`). Unused surface (QUA-006). |
| `knowledge/*` | 516-531 | C(knowledge) + premium `knowledge_faqs`; writes R(owner,manager) | `KnowledgeController` | |
| `analytics/overview`, `restaurant/analytics` | 534-537 | C(analytics) + premium `analytics` + R(owner,manager) | `AnalyticsController` | Two paths to the same method. |

## 5. Inconsistent protection and convention flags

1. Tenant isolation relies on `tenant` + `business.member` for every tenant route and on manual `where business_id` in controllers; the Eloquent tenant scope is fail-open without context (ARC-001). `TenantIsolationRouteAuditTest` covers authenticated routes with ids; it explicitly skips `kds/*`, `storefront/*`, `superadmin/*`, WhatsApp connection QR/meta-config.
2. Role gating is not uniform: some routes use `business.role`, others rely on in-service permission checks (`orders/{id}/confirm|complete|cancel...`). The result is correct per RBAC matrix, but a reviewer cannot see the policy from the route file alone (QUA-010).
3. `internal/v1/whatsapp/events` is secret-protected only and shares the public API host (ARC-008). The `GATEWAY_SECRET` fallback `env('GATEWAY_SECRET')` is also read in the controller (`WhatsAppEventWebhookController.php:21`).
4. Response envelope inconsistencies: `MetaWebhookController` (5 `response()->json(['error'=>'string'])`), `CommercialBillingAdminController` (19 message-only 422s), `AuthController` (message-only success bodies at `:222,:650,:694`), `WalletTopUpAdminController`, `WalletController` (1 each). The dashboard client tolerates both shapes (`frontend/src/api/http.ts:105-111`), but third parties or new clients would not.
5. `whereUuid` is applied to billing/wallet routes but not to most orders/conversations/customers/menu `{id}` routes; a malformed id produces a PostgreSQL error that `bootstrap/app.php` converts to 404 (tested only through route-audit style tests; SQLite does not raise 22P02, so the mapping is only really exercised on PostgreSQL).
6. `POST auth/logout` is unauthenticated and rate limited at 10/min per IP together with login; shared-NAT customers (CGNAT) could trip the limiter for staff logging in from one restaurant network. Low.
7. Public write endpoints (web orders, receipts, service requests) are IP-throttled only; there is no CAPTCHA/proof-of-presence for `web-orders`. When the SuperAdmin charges the web channel, anonymous orders reserve the restaurant's wallet funds (ARC-005).
8. Public and tenant surfaces share `StorefrontController` (public checkout and owner QR/domain settings in the same 1835-line class) and the same `/storefront` vs `/table-ordering` naming split.

## 6. Counts by access class (declarations in `api.php`)

Public/secret: about 45. SuperAdmin: about 130 (commercial billing about 75, AI about 25, platform about 30). Tenant: about 160, of which about 20 are duplicate aliases. (Counts are from reading the file, rounded; exact totals depend on `Route::match`.)

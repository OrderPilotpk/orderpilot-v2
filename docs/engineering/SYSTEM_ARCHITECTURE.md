# OrderPilot - Verified System Architecture (audit snapshot)

Scope: Roadmap phases 0, 1, 7 (baseline, architecture, testing). Worktree `orderpilot-eng-wt`, develop at `49fe704d` (Merge PR #142), audit date 2026-11-26, launch Saturday 2026-11-28.
Method: read-only static reading of code, config, workflows and tests. Nothing was executed, built or started by this audit.

Status vocabulary: IMPLEMENTED (code path exists and is reachable), PARTIAL (exists but incomplete, flag-gated off by default, or half-retired), MISSING (not in code), UNVERIFIED (depends on production config or runtime that this audit could not see).

Executed baselines used (reported by earlier sessions, NOT re-run here): webui 345 tests pass (tsc/eslint/build clean); dashboard 1676 tests pass (tsc/build clean, ESLint not configured); backend PHPUnit on PostgreSQL passes except the known failing list given in the brief. CI gate facts are in `TESTING_STRATEGY.md`.

---------------------------------------------------------------------------------------------------

## 1. Repository and runtime topology

```
                          Customers (phone browser)                 WhatsApp customers
                                   |                                        |
                      webui/ (React 19, Vite 8)              Meta Cloud API  /  Baileys gateway (Node)
                 storefront: menu, checkout, tracking,                |                 |
                 table QR hub, receipt upload                         | POST            | POST + X-Gateway-Secret
                                   |                                  v                 v
   Staff / SuperAdmin       /api/v1/storefront/*          /api/v1/whatsapp/meta-webhook   /api/internal/v1/whatsapp/events
   frontend/ (React 18,             |                                  |                 |
   Vite 6) dashboard + KDS          |                                  +--------+--------+
        |  cookie orderpilot_token  |                                           |
        |  + X-Business-Id          v                                           v
        +-------------------->  Laravel 11 API (PHP 8.3-fpm + nginx, ECS Fargate "api" service)
                                    |   routes/api.php (339 route declarations)
                                    |   middleware: throttle:api, SetTokenFromCookie, auth:sanctum,
                                    |               tenant, business.member, business.role, capability, premium, kds.station
                                    |   Controllers (43 in Api/V1) -> Domain/* services -> Eloquent models (87)
                                    v
                       PostgreSQL (prod; sqlite only in CI/local)  <-- 112 migrations
                       Queue (QUEUE_CONNECTION from secrets; .env.example = database)
                       Cache / locks (CACHE_STORE from secrets; .env.example = database)
                       S3 (flysystem-aws-s3-v3): menu images, receipts, proofs, voice notes, statement PDFs
                       AWS Bedrock / Gemini (AI), Secrets Manager (managed credential), CloudFront (custom domains)
   ECS services (infra/aws/ecs):  api (php-fpm) | worker (`queue:work --sleep=1 --tries=3 --timeout=90 --memory=256`) | scheduler (`schedule:work`, exactly one)
```

Deployables: `backend/` (Laravel + `backend/whatsapp-gateway` Node/TS Baileys bridge), `frontend/` (dashboard, vercel.json present, also AWS workflow), `webui/` (customer storefront). `infra/aws/ecs/*.json` are task definition templates only; no Terraform/CloudFormation in repo (UNVERIFIED: how ALB routing, security groups, RDS, Redis and desired counts are provisioned).

## 2. Backend layering (verified)

| Layer | Where | What it really does |
|---|---|---|
| Routing | `backend/routes/api.php` (558 lines) | One `v1` prefix group, then public / `auth:sanctum` / superadmin / tenant groups. `internal/v1` group at the bottom. `routes/web.php` only serves `welcome`. |
| Global middleware | `bootstrap/app.php:10-33` | `trustProxies` (VPC ranges, AWS ELB header), `throttleApi('api')` (600/min per token, 1200/min per IP, `AppServiceProvider.php:114-120`), `StorefrontCustomDomainCors` and `SetTokenFromCookie` prepended (the latter is registered twice: global and `api` group, lines 31-32). |
| Exception rendering | `bootstrap/app.php:35-` | Maps ValidationException, AuthenticationException, BusinessSuspended, EmailVerificationRequired, RegistrationPending, malformed-uuid DB error (22P02) and 404 to the `ApiResponse::error` envelope. |
| Controllers | `app/Http/Controllers/Api/V1` (43), `Api/Internal` (1) | Mixed: some thin, some contain whole use cases (see `TECHNICAL_DEBT.md` QUA-001/002). |
| Domain services | `app/Domain/{AI,Agent,Business,CommercialBilling,Knowledge,MultiTenancy,Restaurant,WhatsApp}` | The real business logic. Restaurant order lifecycle: `RestaurantOrderService` (create), `RestaurantOrderActionService` (transitions), `RestaurantOrderStateMachine`, `RestaurantTableSessionService`, `RestaurantTableSettlementService`. Billing: `CommercialBilling/Wallet/*`, `Payg/*`, `CommercialOrderBillingService`. |
| Legacy-style services | `app/Services` (23 classes) | `GatewayEventProcessor` (WhatsApp ingest), `AuthService`, `StorefrontTenantResolver`, `ConversationService` (825 lines), etc. Two service namespaces (`App\Services` and `App\Domain\*\Services`) coexist. |
| Models | `app/Models` (87) | Tenant models use trait `BelongsToBusiness` (48 files reference it/TenantScope). |
| Jobs | `app/Jobs` (8) | `ProcessConversationMessage` (AI turn, `$tries=3`, `$timeout=150`), `SendWhatsAppMessage`, `CommercialOrderBillingJob`, `GenerateCommercialStatementPdf`, `IndexKnowledgeSource`, `SendPaygNotification`, `CleanupStorefrontCustomDomainInfrastructure`, and `ProcessIncomingWhatsAppMessage` (dead: empty `handle()`). |
| Events | `app/Events` (3) | `MessageCreated`, `ConversationUpdated`, `WhatsAppConnectionUpdated` are `ShouldBroadcast`, but `.env.example` has `BROADCAST_CONNECTION=log` and no Reverb/Pusher/Echo package exists in `composer.json` or `frontend/package.json`. The dashboard polls instead (30 `refetchInterval` sites). Status: PARTIAL (events are queued broadcast jobs that go to the log driver). |
| Console | `app/Console/Commands` (35) + `routes/console.php` | 12 scheduled commands (see 2.3). |

### 2.1 Multi-tenancy (verified)

* Tenant is chosen per request by `SetTenantContext` (`app/Http/Middleware/SetTenantContext.php:19-47`): header `X-Business-Id`, else `X-Workspace-Id`, else query `business_id`, else the user's first active membership. A non-UUID id resolves to no tenant (avoids a PostgreSQL 22P02).
* `EnsureBusinessMember` (`EnsureBusinessMember.php:22-98`) then requires an active `BusinessMember` row (SuperAdmin bypasses), blocks suspended/pending businesses and trial-expired businesses that `BusinessAccessPolicy::canUseDashboard` refuses.
* The tenant lives in a process-static: `CurrentBusinessResolver::$business` (`app/Domain/MultiTenancy/CurrentBusinessResolver.php`). Only two code paths ever call `set()`: `SetTenantContext.php:39` and `AuthenticateKitchenStation.php:41`.
* Eloquent global scope `tenant` in trait `BelongsToBusiness` (`app/Domain/MultiTenancy/Traits/BelongsToBusiness.php:25-29`) adds `WHERE <table>.business_id = <current>` only when a tenant is set. With no tenant set it adds nothing (fail-open). Queue jobs, console commands, webhooks and the public storefront never set a tenant, so they depend on explicit `business_id` predicates; `withoutGlobalScope(s)` appears 287 times in `app/`.
* Controllers additionally scope manually (`RestaurantOrder::where('business_id', $business->id)`), which is the actual defence in depth. See ARC-001.
* Isolation evidence in tests: `TenantIsolationRouteAuditTest` (15 tests) attacks every tenant route that takes an id with another tenant's id and is self-checking against new routes; `TenantIsolationTest` (3).

### 2.2 Authentication and sessions (verified)

* Laravel Sanctum personal access tokens (expiry 10080 min, `config/sanctum.php`). Login (`AuthController.php:395-415`) returns the token in JSON and also sets cookie `orderpilot_token` (HttpOnly, SameSite=Lax, Secure only when `APP_ENV=production`, 7 days only if "remember me"; SuperAdmin cookie lifetime = `security.superadmin.token_hours`).
* `SetTokenFromCookie` copies the cookie into the `Authorization` header when no bearer token is present, then lets Sanctum validate it (`SetTokenFromCookie.php:17-48`). The dashboard stores no token in JS (`auth.api.ts:304 getToken: () => null`); it keeps `orderpilot_session_active` and `orderpilot_business_id` in localStorage and sends `credentials: 'include'`.
* SuperAdmin: `EnsureSuperAdmin` (flag + mandatory TOTP setup when `security.superadmin.two_factor_required`); impersonation token endpoint `POST superadmin/businesses/{id}/impersonate`.
* KDS: separate station credential (`kds/pair` -> hashed credential with expiry, `AuthenticateKitchenStation.php:20-57`), no user session.
* Roles: `BusinessMemberRole` owner / manager / operator (plus platform roles). Enforcement is split: route middleware `business.role:*` AND a permission matrix in `RestaurantRbacService` checked inside `RestaurantOrderActionService::assertPermission`. Two mechanisms, one matrix: see QUA-010.

### 2.3 Scheduler and queue usage (verified, `routes/console.php`)

Scheduler runs as a single ECS task (`schedule:work`), every entry `onOneServer()->withoutOverlapping()`:
`ai:financialize-provider-calls` (5m), `ai:release-stale-reservations` (5m, AI cost reservations only), `commercial:generate-statements` (daily 00:15; legacy weekly statements), `whatsapp:prune-gateway-events` (02:00), `whatsapp:prune-billing-events` (02:30), `messages:scrub-old` (03:00), `orderpilot:repair-knowledge` (hourly), `commercial:reconcile-order-billing` (15m), `commercial:recover-statement-pdfs` (5m), `commercial:reconcile-access-lifecycle` (5m, no-op while `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off`), `commercial:process-billing-reminders` (hourly), `commercial:process-payg-notifications` (5m, no-op while mode off), `bot:alert` (5m).
Not scheduled: `app:check-subscription-expirations`, `ai:generate-billing-statements`. There is no scheduled job that releases stale WALLET holds of abandoned orders (ARC-005).
Queue: one worker command, no `--queue=` list, so only the `default` queue is consumed (`SendPaygNotification` dispatches to `config('commercial_notifications.queue')`, default `default`; OK as long as nobody changes that env var). `ProcessConversationMessage` serialises per conversation with `Cache::lock("lock:conversation:{id}")` (ttl 170 s, wait 30 s) and releases for 10 s on lock timeout; its `$timeout=150` is below `retry_after` 180 in `config/queue.php:57`.

### 2.4 Config surface

20 config files (`config/*.php`); notable custom ones: `commercial_billing`, `commercial_notifications`, `wallet`, `agent`, `ai`, `alerts`, `security`, `storefront`, `knowledge`. `.env.example` has 57 variables. 16 `env()` reads exist outside `config/` (`GeminiLlmClient.php:61`, `MetaCloudGateway.php:17,292`, `MetaConnectController.php:45`, `AuthService.php:153`, etc.); production runs `config:cache` (`docker/entrypoint.sh:10`), but ECS injects real environment variables so `env()` still resolves; low risk, inconsistent convention. Feature flags that default OFF and decide launch behaviour: `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off`, `COMMERCIAL_PAYG_NOTIFICATIONS_MODE=off`, `COMMERCIAL_ADDON_PURCHASES_ENABLED=false`, `COMMERCIAL_PAYG_COMMISSION_V2=false` (so `payg_launch_defaults` 5% / cap PKR 100 / items+delivery apply, `config/commercial_billing.php:90-107`), `AGENT_KERNEL_ENABLED=false`, `AGENT_ROLLOUT_MODE` (deploy variable), `AI_BEDROCK_PRICING_ENABLED=false`. Their PRODUCTION values are UNVERIFIED.

### 2.5 Third-party integrations

| Integration | Where | Notes |
|---|---|---|
| Meta WhatsApp Cloud API | `MetaWebhookController`, `MetaCloudGateway`, `MetaConnectController` | HMAC `X-Hub-Signature-256` verified over the raw body, fails closed when `META_APP_SECRET` is empty (`MetaWebhookController.php:91-112`). Graph API v21.0 / v23.0 pinned by env defaults. |
| Baileys (unofficial WhatsApp Web) gateway | `backend/whatsapp-gateway`, `BaileysWhatsAppGateway`, `WhatsAppEventWebhookController` | Shared secret header `X-Gateway-Secret` compared with `hash_equals`. |
| AI providers | `Domain/AI/Clients` (Gemini), Bedrock client, `config/ai.php` | Managed credential from AWS Secrets Manager; BYOK per business. |
| AWS S3 | Flysystem | Receipts, proofs, media. |
| CloudFront / ACM | `StandardCloudFrontDomainProvider` (840 lines), `StorefrontDomainProvisioningService`, `CleanupStorefrontCustomDomainInfrastructure` | Custom storefront domains. Its test `StorefrontCustomDomainLifecycleTest` is on the known-failing list: PARTIAL/UNVERIFIED. |
| dompdf | statement PDFs | Weekly statements (legacy). |
| Mail | `app/Mail` | Reset password, verification, alerts. |
| Payments | none | There is no online payment gateway. Customers pay cash on delivery/at table or send a manual receipt (JazzCash, EasyPaisa, bank transfer) that staff verify. Restaurants top up the wallet manually with a proof that a SuperAdmin verifies. |

## 3. Frontend structure

Dashboard `frontend/` (React 18.3, Vite 6, TS 5.7 strict, Tailwind 3, 464 ts/tsx files, 161 test files):
* Routing: `createBrowserRouter` in `src/app/router.tsx` (821 lines, 57 path entries, lazy routes, root `errorElement`). Guards: `AuthGuard` (calls `/auth/me`, hydrates the zustand workspace store), `SuperAdminGuard`, `CapabilityGuard`, `PremiumFeatureGuard`, `PublicOnlyGuard`. Vertical-driven shells via `src/verticals/registry.ts`.
* State: TanStack Query v5 for server state (`lib/queryPolicy.ts`: no retry on 401/403/422), zustand stores (`workspace`, `ui`, `notification`, `dateFilter`), react-hook-form + zod for forms.
* API client: `src/api/http.ts` `apiClient()` (fetch, `credentials: 'include'`, `X-Business-Id` from localStorage, tolerant of both `{error:{code,message,details}}` and Laravel `{message,errors}` envelopes, terminal-auth-code handling, impersonation awareness).
* Role gating is client-side UX only; the server is the authority (middleware + RBAC matrix).
* Non-restaurant verticals (salon, clinic, ecommerce, agency, other) have pages and routes, but their API modules are stubs that return `[]` or throw "Salon vertical is not enabled for this workspace." (`api/salon.api.ts:3-27`), and the backend has no routes for them, yet signup accepts those `business_type` values (`AuthController.php:91`). Status: PARTIAL (UI shell) / MISSING (backend).
* Other dead or fake: `broadcasts.api.ts` has no HTTP calls; `workspaceApi.getSettings/updateSettings` return `mockSettings` (`workspace.api.ts:164-169`) and are unreferenced.

Storefront `webui/` (React 19.2, Vite 8, TS 6, Tailwind 4, 74 ts/tsx files, 31 test files): `src/App.tsx` is a 1456-line monolith containing react-router `<Routes>` (`/`, `/checkout`, `/order/:orderId/track`, `/order/:publicOrderId/success`, `/store-unavailable`, `/store-not-found`), tenant resolution via `GET storefront/resolve` (custom domain / subdomain / `?tenant=` slug), hand-written API types in `lib/api.ts` (no codegen, no contract test), localStorage persistence for cart, tracking tokens, table session and checkout attempts (`lib/cartStorage.ts`, `trackingStorage.ts`, `tableSessionStorage.ts`, `checkoutAttempt.ts` provides the idempotency key). No data-fetching library. Zero `any`/`as any`; ESLint 10 with `eslint-plugin-react-hooks` 7 flat recommended (this includes the React Compiler rule set) and `noUnusedLocals`.

## 4. Traced workflows

### (a) Web order placement including the wallet hold

1. Customer checkout in `webui` builds the cart and an idempotency key (`lib/checkoutAttempt.ts`), `POST /api/v1/storefront/{slug}/web-orders` (`routes/api.php:103`, middleware `EnsureStorefrontTrialActive`, `RejectOversizedPublicOrderRequest`, `throttle:30,1`).
2. `StorefrontController::placeWebOrder` (`StorefrontController.php:970-1060`): validates inline with `Validator::make` (max lines/quantity/add-ons from `config/storefront.php`), resolves tenant via `StorefrontTenantResolver` (refuses inactive, pending, rejected), checks `BusinessOperatingHoursService`, normalises phone, validates payment method (`BusinessPaymentMethodService`; online methods only when the owner allows web online payments).
3. `DB::transaction` (L1006): `Business::lockForUpdate()` (serialises all public orders of one restaurant), idempotency lookup by `(business_id, idempotency_key)`, delivery/takeaway switches, `CommercialOrderIntakeGuard::assertIntakeAllowed($business,'web')` (account restriction), `CommercialAccessLifecycle::assertPublicOrderingAllowed` (channel pause policy), delivery quote (`DeliveryZoneService`), server-side pricing (`priceWebOrderItems`, ignores client price except a stale-cart check), upsert `Customer`, create `RestaurantOrder` (status `new`, `payment_status` `awaiting_receipt` or `pending`, `source=web`, hashed + encrypted tracking token via `OrderTrackingToken::issue()`), create items.
4. Wallet hold: `RestaurantOrderService::holdCommissionForPublicOrder` (`RestaurantOrderService.php:410-427`). Only when `PaygChannels::forOrder` resolves a channel, the business `BillingModeService::isPrepaid`, and `PaygChannelPolicy::isCharged` (SuperAdmin choice; default WhatsApp only, so web is FREE by default). It calls `WalletOrderLifecycle::reserveForOrder` -> `WalletService::reserve` (`WalletService.php:67`, row lock on `business_wallets`, idempotency key per order+step, `reserved_minor` increases). Insufficient funds or pricing refresh failure throws `CommercialAccessPausedException`, the transaction rolls back (no order, no hold) and the controller returns "online ordering paused" (`StorefrontController.php:1045`).
5. Response 201 with tracking token; retry with the same key returns 200 and the same order (and the encrypted token is decrypted for the retry).
6. Customer then uploads a receipt: `POST storefront/orders/{id}/payment-receipt` (authorised only by the tracking token header, two named throttles, 5 MB, jpg/png/webp/pdf, `StorefrontController.php:1066-1135`) -> `payment_status=verification_pending`. Staff verify/reject (`RestaurantOrderActionService::verifyPayment/rejectPayment`).
7. Staff advance: confirm -> preparing -> ready -> complete (`RestaurantOrderStateMachine` TRANSITIONS table; manual-online orders cannot advance until payment is verified, `assertCanAdvanceStatus`).
8. Completion: `RestaurantOrderActionService::complete` (`:190-242`) locks the order, advances, then `settleWalletOrder` (`:245-277`) calls `CommercialOrderBillingService::process` and requires a CHARGED billing entry AND a SETTLED hold AND a debit transaction, else throws `WALLET_SETTLEMENT_FAILED` and rolls the completion back (order stays `ready`). A queued `CommercialOrderBillingJob` (afterCommit, 5 tries) is the safety net; `commercial:reconcile-order-billing` every 15 minutes is the second net.
9. Cancel (`:290-333`) releases the hold in the same transaction. A rejected payment does NOT release the hold (`rejectPayment` `:443-475`).
Gaps: no stale-hold expiry (ARC-005); money values on the order are PHP floats/`float` casts while the wallet uses integer minor units (QUA-001).

### (b) Dine-in table order -> serve -> settle

1. QR menu: `GET storefront/{slug}/table/validate` checks the HMAC table token (`hasCurrentTableToken`, versioned by `rotate-token`). `POST table/session/resolve` and `table/session` handle an active visit with a per-visit session token (`RestaurantTableSessionService`).
2. `POST storefront/{slug}/orders` -> `StorefrontController::placeOrder` (`:334-800`, a 470-line action): inline validation, table configured/enabled/entitled checks, token or table-session credential check, COD only, then `DB::transaction` with `Business::lockForUpdate()`, idempotency lookup, `dine_in_enabled`, `assertIntakeAllowed($business,'qr_menu')`, `assertPublicOrderingAllowed(CHANNEL_TABLE_QR)`, per-item server pricing (duplicated pricing code with floats, `:516-690`), `RestaurantTableSessionService::acquireForOrder` (one active session per table via `active_slot`), create order `source=qr_menu`, `fulfillment_type=dine_in`, `payment_status=pending`, then the same `holdCommissionForPublicOrder` (charged only if SuperAdmin charges dine-in; supplemental orders of an open visit hold too).
3. Staff see it on Orders / KDS (`kds.station` token auth for the kitchen screen, `KdsController` calls the same `RestaurantOrderActionService` with a station actor). Customer can call the waiter / request bill / request order change or cancel (`createTableServiceRequest`, `createOrderChangeRequest`).
4. Serve: ready -> completed (wallet settlement per order if held, as in (a)). A dine-in COD order may be completed while cash is pending.
5. Settle: `POST restaurant/table-sessions/{session}/settle-and-close` (roles owner/manager/operator) -> `RestaurantTableSettlementService::settleAndClose` (`:98-183`): one transaction, lock business, session and all session orders; refuses if blockers exist (any order still new/confirmed/preparing, unsupported payment status/method, open change request); for each billable order marks cash paid (`settleCash`) and completes any `ready` order (which triggers wallet settlement); resolves leftover service requests; closes the session. Idempotent on a closed session.
Risks: wallet settlement failure of any one order aborts the whole table close (consistent, but UX path untested, TST-006); `placeOrder` supplies `$e->getMessage()` to the client on payment method failure (`:454`).

### (c) WhatsApp inbound message -> order

1. Meta: `POST /api/v1/whatsapp/meta-webhook` (`throttle:1200,1`) -> `MetaWebhookController::handle` verifies the HMAC, loops `entry[].changes[]`, resolves exactly one active `WhatsAppConnection` by `phone_number_id`/`waba_id` (`resolveConnection`), handles partner uninstall, then builds a canonical event and calls `GatewayEventProcessor::process` synchronously inside the HTTP request (`:323,362,385`). Baileys: `POST /api/internal/v1/whatsapp/events` (shared secret) -> same processor.
2. `GatewayEventProcessor::process` (`app/Services/GatewayEventProcessor.php:23-`): resolve connection/business, feature gate (`meta_cloud_api` / `baileys_gateway`), idempotency on `event_id` or `gateway_message_id` (table `whatsapp_gateway_events`), find or create `Customer` + `Conversation`, persist `Message`, broadcast events (log driver), and at `:500` dispatch `ProcessConversationMessage` only for inbound, non-blocked, `handling_mode=ai`, active business with `isAiEnabled()`.
3. `ProcessConversationMessage` (1514 lines, queue worker): per-conversation cache lock, checks (blocked, handling mode, business active; trial/billing gating is applied elsewhere, `isAiEnabled()` in the processor, not re-read in this job), then `ChatbotEngine` (`NativeChatbotEngine`) or the Agent Kernel when enabled for the business (`config/agent.php`, flags default off). `failed()` records a `BusinessIncident`, flags `needs_attention` and sends a deterministic fallback reply.
4. Order creation by the AI goes through tools: legacy `Domain/AI/Tools/CreateOrderTool.php:334` or the kernel's `Domain/Agent/Restaurant/CheckoutService.php:239`, both calling `RestaurantOrderService::createFromCart` (`:51-377`): idempotency check (twice, second under lock), `Business::lockForUpdate()`, `CommercialOrderIntakeGuard` (`whatsapp_ai`), operating hours, active cart `lockForUpdate`, `OrderConfirmationGuard::assertAuthorizedForOrder` (server-enforced customer confirmation), delivery address grounding, item revalidation, order creation, then `holdWalletCommission` (`:384-399`): for prepaid, non-test WhatsApp orders, `WalletOrderLifecycle::reserveForOrder`; a shortfall throws `CommercialOrderRestrictedException` (customer-safe "ordering unavailable").
5. Staff then run the same lifecycle as (a)/(b). Completion debits the wallet.
Notes: `ProcessIncomingWhatsAppMessage` is dead code (never dispatched). Two AI stacks (`Domain/AI` and `Domain/Agent`) coexist; which one answers a given restaurant depends on `AGENT_*` production settings (UNVERIFIED). Outbound sends go through `SendWhatsAppMessage` job.

### (d) PAYG top-up -> wallet credit -> commission settle

1. Owner (only role `owner`, `throttle:20,1`) `POST /api/v1/billing/wallet/topups` multipart: amount in minor units (paisa), method (bank_transfer/jazzcash/easypaisa, `config/wallet.php`), reference, proof file, idempotency key -> `WalletTopUpService::submit` (`WalletTopUpService.php:47-134`): validates PKR, method availability (needs an active SuperAdmin receiving account), reference length, minimum from `WalletTopUpPolicy` (default PKR 500), prepaid mode; in a transaction locks the business, replays an identical key, takes `ReferenceClaimLock` so the same bank reference cannot be claimed twice or by a statement payment, stores the proof privately, creates `wallet_topups` status `pending`, writes an audit row. Unique-violation races are mapped back to idempotent results and the stored file is discarded.
2. SuperAdmin `POST superadmin/commercial-billing/wallet-topups/{topUp}/verify` -> `WalletTopUpService::verify` (`:136-164`): `assertSuperAdmin`, lock row, idempotent when already verified, refuses self-verification (`submitted_by_id === actor`), re-asserts prepaid, sets `verified`, and `WalletService::creditVerifiedTopUp` appends a ledger credit under `business_wallets` row lock with a per-top-up idempotency key (`WalletService::execute`, `:349-388`). After commit `CommercialAccessLifecycle::walletChanged` re-evaluates access (no-op while mode off). Reject and reverse (`reverseTopUpCredit`) are also SuperAdmin actions.
3. Orders: reserve (hold) when a charged-channel order is accepted (see (a)/(c)), so `available = balance - reserved` is atomically checked. At completion `CommercialOrderBillingService::process` prices with the pricing version pinned at order creation (`WalletPricing mismatch` guard in `WalletOrderLifecycle::settleForOrder`, `:134-153`): fee = eligible value x basis points, clamped by min/max (launch default 5% capped at PKR 100, items + delivery), writes an `OrderBillingEntry`, then `WalletService::settle` converts the hold into a debit (never more than the hold, `WalletFeeExceedsReservationException`). Trial orders settle at zero.
4. Refunds: SuperAdmin `POST .../orders/{order}/commission-refund` -> `CommissionRefundService` and `WalletOrderLifecycle::reverseSettlement` (ledger reversal).
5. Observability: `WalletService::verifyIntegrity`, SuperAdmin wallet summary/transactions endpoints, finance incidents (`CommercialFinanceIncidentService`).
Notes: top-ups are fully manual (no gateway); verification speed is an operational dependency named as a blocker in `docs/launch/LAUNCH_READINESS_CHECKLIST.md` (owner not yet assigned there).

## 5. Feature status table

| Feature | Status | Evidence / note |
|---|---|---|
| Multi-tenant workspaces, membership, roles (owner/manager/operator) | IMPLEMENTED | `SetTenantContext`, `EnsureBusinessMember/Role`, `RestaurantRbacService`; route audit test |
| Sanctum auth, HttpOnly cookie session, email verification, password reset | IMPLEMENTED | `AuthController`, `SetTokenFromCookie` |
| SuperAdmin 2FA (TOTP) | IMPLEMENTED | `EnsureSuperAdmin`, `SuperAdminTwoFactorService`; `SUPERADMIN_2FA_REQUIRED` prod value UNVERIFIED |
| Signup -> approval -> trial | IMPLEMENTED | `AuthService`, `TrialAndApprovalTest` |
| Menu / categories / variants / add-ons / deals, images, flyers | IMPLEMENTED | `RestaurantMenuController`, `RestaurantDealController` |
| Manual (staff) order creation | IMPLEMENTED | `RestaurantOrderService::createManualOrder` |
| Order state machine (new/confirmed/preparing/ready/completed/cancelled) | IMPLEMENTED | `RestaurantOrderStateMachine` |
| Kitchen board and KDS station (pairing code, revocable credential) | IMPLEMENTED | `KdsController`, `KitchenStationController` |
| Public web ordering (delivery/pickup, COD or manual online payment + receipt) | IMPLEMENTED | `placeWebOrder`, receipt upload |
| Delivery zones and quotes | IMPLEMENTED | `DeliveryZoneService` |
| Dine-in QR ordering, table sessions, waiter/bill requests, order change requests, settle-and-close | IMPLEMENTED | `placeOrder`, `RestaurantTableSettlementService` |
| Customer order tracking by token | IMPLEMENTED | `orderStatus`, `ThrottlePublicOrderTracking` |
| Custom storefront domains (CloudFront) | PARTIAL | Lifecycle test on known-failing list; prod provider UNVERIFIED |
| WhatsApp Meta Cloud connection + inbound/outbound | IMPLEMENTED | `MetaWebhookController`, `MetaConnectController` |
| WhatsApp Baileys transport | IMPLEMENTED | gateway under `backend/whatsapp-gateway`; unofficial protocol |
| Inbox (conversations, takeover, search, media) | IMPLEMENTED | `ConversationController` |
| AI ordering bot (NativeChatbotEngine + tools) | IMPLEMENTED | `ProcessConversationMessage`; several bot/RAG tests known failing on PG |
| Agent Kernel (new agent architecture) | PARTIAL | Flag default off; production rollout UNVERIFIED |
| Knowledge base (FAQ, website sync, RAG, pgvector) | IMPLEMENTED / PARTIAL | `KnowledgeController`; pgvector CI proof only on two feature branches |
| Prepaid wallet (reserve/settle/release/reverse, ledger, integrity check) | IMPLEMENTED | `WalletService` |
| Manual wallet top-up with proof + SuperAdmin verify/reject/reverse | IMPLEMENTED | `WalletTopUpService` |
| PAYG commission per completed order, WhatsApp charged by default, web/dine-in selectable | IMPLEMENTED | `PaygChannelPolicy`, `PaygChannels`, `PaygPricingResolver` |
| Pricing versions pinned at order acceptance, trial = free | IMPLEMENTED | `WalletOrderIntegrationTest` |
| Commission refund by SuperAdmin | IMPLEMENTED | `CommissionRefundService` |
| Commercial access lifecycle (healthy/grace/paused) | PARTIAL | Behind `COMMERCIAL_ACCESS_LIFECYCLE_MODE` default `off` |
| PAYG in-app billing notices | PARTIAL | Behind `COMMERCIAL_PAYG_NOTIFICATIONS_MODE` default `off` |
| Add-on purchases / entitlements | PARTIAL | Reads only; purchase off by default (`COMMERCIAL_ADDON_PURCHASES_ENABLED`) |
| Weekly / monthly statements, weekly payments | PARTIAL (retired in UI, alive in backend) | Restaurant weekly screen removed (commit eb8d39a7); backend routes, scheduler `commercial:generate-statements` and SuperAdmin statement/collection routes remain |
| Legacy AI billing statements | PARTIAL | Read-only archive; `ai:generate-billing-statements` unscheduled |
| SuperAdmin finance (wallet queues, contribution, receivables, incidents) | IMPLEMENTED | `CommercialBillingAdminController`, `PrepaidAdminController` |
| Online payment gateway (cards, JazzCash API) | MISSING | manual proof flow only |
| Realtime push to dashboard (websockets) | MISSING / PARTIAL | broadcast events fire to log driver; UI polls |
| Salon / clinic / ecommerce / agency verticals | MISSING (backend), PARTIAL (UI shell) | stub APIs |
| Broadcast campaigns | MISSING | `broadcasts.api.ts` has no calls |
| E2E browser tests in CI | MISSING | Playwright/Cypress specs exist but no workflow runs them |
| Static analysis (PHPStan), PHP lint (Pint) in CI, dependency audit in CI | MISSING | no entries in `.github/workflows` |
| Production observability (Sentry/APM, request-id correlation) | UNVERIFIED | `ApiResponse` request_id is a throwaway uuid (QUA-011); `docs/launch/MONITORING_AND_ALERTS.md` is a plan |
| Backups / restore drill | UNVERIFIED | `docs/launch/BACKUP_RESTORE_DRILL.md` is a procedure, not evidence |

## 6. What could not be verified here

Production env values (feature flags, queue/cache driver, `SANCTUM_STATEFUL_DOMAINS`, `SESSION_*`, `TRUSTED_PROXIES`), ALB routing (is `/api/internal/v1/*` reachable from the internet?), ECS desired counts, RDS settings, Redis presence, whether branch protection marks the three CI jobs as required, and anything that requires running code (no tests, builds, servers were run by this audit).

# PHASE 0 — Repository Baseline, Risk Inventory & Test Harness (READ-ONLY)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN.md` v1.0
**Date:** 2026-11-12
**Status:** STOPPED — AWAITING REVIEW. No code, migration, DB, config or deployment change was made. This file is the only artifact (untracked, not committed).

---

## 0. Baseline identity

| Item | Value |
|---|---|
| Remote | `origin` = `github.com/ebadwebdev9231/orderpilot-v2` (merge commits reference `OrderPilotpk/*` branches) |
| `origin/develop` HEAD (fetched 2026-11-12) | **`2e81c9ee76467925e72cc6efbb81e023aebda8a2`** — "Merge pull request #99 from OrderPilotpk/fix/trial-to-paid-state-reconciliation" |
| Plan's audited baseline | `2e81c9e…` — **identical; plan baseline is still current** |
| `origin/main` | `70f69d16fb8aecc1d2e20d7c454c9ec650f6ac12` |
| Local checkout | branch `fix/trial-to-paid-state-reconciliation` @ `fd0fe1d`; `git diff HEAD origin/develop` is **empty** (tree byte-identical), working tree clean. All reads below are therefore of `develop`. |
| Draft PR #56 | Branch `chore/dual-billing-develop-integration` still exists @ `b3efc83`; **not an ancestor of develop** (unmerged). PR metadata could not be fetched (`gh` not installed; GitHub API returns 404 for both repos — private). Not touched. |
| Toolchain | PHP 8.2.12 (XAMPP, Windows), Composer, Node 24.22, Vitest 4.1.11. Docker daemon **not running** → no Postgres. |
| Migrations | 97 files in `backend/database/migrations`. Latest billing: `2026_11_12_000001_create_payg_pricing_settings`. |

---

## 1. Test evidence (baseline, not new-code defects)

| Suite | Command | Result |
|---|---|---|
| Backend full (SQLite `:memory:` per `phpunit.xml`) | `php artisan test` | **2513 passed, 6 failed** (15579 assertions, 370 s) |
| Backend billing-focused | `php artisan test --filter='Payg\|Wallet\|Trial\|Commercial\|AiFinancial\|AiBilling\|Approv\|AccessPolicy\|Premium\|Storefront\|MetaWebhook\|GatewayEvent\|BillingMode\|Pricing'` | **710 passed, 0 failed** (4767 assertions) |
| Frontend unit | `vitest run --root D:/…/frontend` | **116 files / 1048 tests passed** |
| Frontend typecheck | `tsc --noEmit -p .` | **0 errors** |
| Postgres concurrency / financial cycle (`phpunit.pgsql.xml`: 8 + 2 test files, incl. `PostgresWalletConcurrencyTest` 16 cases) | — | **NOT RUN — Docker/Postgres unavailable. NOT VERIFIED.** |
| `vite build`, Playwright/Cypress E2E, staging | — | **NOT RUN** (build writes `dist/`; E2E need running stack). |

**6 backend baseline failures** (all outside billing; appear environment-specific to this Windows/XAMPP host — not proven):

1. `MenuFlyerStorageAndMediaDeliveryTest > 6 baileys gateway sends valid payload structure` (:269)
2. `TrustedProxyTest > a sender outside the private ranges is not trusted at all` (:55)
3. `UploadExtensionSafetyTest > a php script pretending to be an image is not stored` (500 vs 422)
4. `UploadExtensionSafetyTest > the helper refuses a type outside the allow list` — `finfo::file(C:\…\php4A40.tmp): Failed to open stream`
5. `WhatsAppLidAndJidRoutingTest > gateway service sends target jid…` (:240)
6. `WhatsAppLidAndJidRoutingTest > real e164 phone sending still works` (:264)

**Harness gotcha (frontend):** running Vitest with a lowercase drive cwd (`d:/…`) makes **all 116 files fail to load** ("Vitest failed to find the runner" / "reading 'config'") with 0 tests executed. Using `--root D:/…` (uppercase) runs clean. CI is unaffected; local scripts should pin the root.

---

## 2. Verified call trees

All paths relative to `backend/` unless prefixed `frontend/`.

### 2.1 Signup → approval → trial

```
POST /auth/signup → AuthService::signup (app/Services/AuthService.php:29, one DB::transaction :31)
  ├─ User (email_verification_required)                      :32-38
  ├─ Business is_active=false, approval_status='pending',
  │   requested_plan='trial', plan=PlatformSettings::getDefaultPlan() (may be null)   :43-68
  ├─ BusinessMember(owner), BusinessHour week                 :71-92
  └─ NO subscription / wallet / billing-mode / pricing / trial_ends_at

POST /superadmin/businesses/{id}/approve  (routes/api.php:121, EnsureSuperAdmin)
  → SuperAdminController::approveBusiness (app/Http/Controllers/Api/V1/SuperAdminController.php:736)  — NO DB::transaction, NO state guard
     ├─ trialDays = (int) request('trial_days', PlatformSettings::getTrialDays() /*default 14, 0..365*/)  :750
     ├─ business.approval_status='approved', is_active=true, trial_ends_at=now+trialDays → save()       :752-756
     ├─ CommercialPricingProvisioner::applyPlatformTemplate()                                            :759
     │    ├─ if BillingModeService::isEligibleAsNewBusiness (flag ON ∧ not prepaid ∧ no billing history)
     │    │     applyPaygPricing (own tx): payg_trial 0% version [cap NULL] + payg_global version + business_billing_modes row
     │    └─ else weekly template (own tx) | TEMPLATE_NOT_CONFIGURED | ALREADY_PRICED
     │    any Throwable → logs, returns FAILED  (comment: "Approval must still succeed")
     ├─ FAILED/NOT_CONFIGURED → only a WARNING string in the response                                   :762-766
     └─ Subscription::updateOrCreate(monthly; trialing+amount 0, or active+plan.price_monthly if trialDays=0) :769-781
   Second path with the same pattern: SuperAdminController::storeBusiness (:1068-1154).
   No wallet row is created (WalletService::summary treats missing wallet as 0).

Trial predicates (app/Models/Business.php)
  isTrialExpired() :56  — false if trial_ends_at null, pending/rejected, OR activeSubscription status=active ∧ amount>0 (:71-73); else now >= trial_ends_at
  isTrialActive()  :105 — mirrors the paid-subscription exclusion
  isTrialExpiredForDisplay() :100 — also excludes any verified top-up / legacy AI top-up (display only)
  No trial_started_at column exists. No extension endpoint/UI exists (grep-verified).
```

### 2.2 Access & entitlement

```
BusinessAccessPolicy (app/Domain/CommercialBilling/Access/BusinessAccessPolicy.php)
  PREPAID_CORE_FEATURES = ['analytics','knowledge_faqs']                                :45
  isOperational  = is_active ∧ approved                                                  :60
  isPrepaid      = business_billing_modes row (flag-independent)                         :65 → BillingModeService.php:44
  canUseDashboard = operational ∧ (¬trialExpired ∨ prepaid)                             :71
  canUseStorefront = ¬trialExpired → true; else operational ∧ prepaid  (no wallet check) :81
  expiredPrepaidMayTakeAiOrders = operational ∧ prepaid ∧ hasFundsForAnOrder            :95
  premiumFeatureDenial / featureEnabled / premiumPaused                                  :105-157
  hasFundsForAnOrder = wallet.available_minor >= maximumExposureMinor                    :160
  maximumExposureMinor = previewFor(now).maximum_fee_minor; null/<1/exception → PHP_INT_MAX :169-182
  status() → {billing_mode, trial_state, wallet_state, new_ai_orders_permitted, paid_features_restricted, reason_code} :189

Business::hasFeature (Business.php:276): override → active subscription plan → broadcast/voice false → null plan (gateway/catalog/order only) → Starter/Pro/Business lists
Business::isAiEnabled (Business.php:316): expired subscription or expired trial pauses bot unless expiredPrepaidMayTakeAiOrders; then hasFeature('ai_bot') (NOT the policy's featureEnabled)

Middleware
  premium (bootstrap/app.php:39 → RequirePremiumFeature) used ONLY on premium:knowledge_faqs (routes/api.php:464), premium:analytics (:482)
  EnsureStorefrontTrialActive (class at routes/api.php:87) → storefront menu/table/order/web-orders/delivery-quote (:88-99): 403 TRIAL_EXPIRED when expired ∧ ¬canUseStorefront
  EnsureBusinessMember: BUSINESS_SUSPENDED; TRIAL_EXPIRED when expired ∧ ¬canUseDashboard (:84-91)
Login (AuthService.php:204-310): picks business passing canUseDashboard → expired-unfunded PREPAID owner CAN log in; expired WEEKLY owner gets TrialExpiredException.

Frontend
  GET /auth/me (AuthController.php:458-506) → access = policy.status(), features
  GET /workspace (WorkspaceService.php:130-141) → analytics/knowledge via featureEnabled, broadcast via hasFeature
  frontend/src/lib/premiumAccess.ts — broadcast hard-coded 'unavailable' (:36); "core" is only a comment, flags come from backend
  frontend/src/components/shared/PremiumFeatureGuard.tsx — reads currentWorkspace.features, children unmounted while locked
  frontend/src/components/layout/AppShell.tsx:48 — wallet banner only when prepaid ∧ expired ∧ PREPAID_TOP_UP_REQUIRED
  frontend/src/features/settings/components/BillingModeSwitch → WalletBillingSettings (prepaid) | BillingUsageSettings (weekly)
```

### 2.3 Wallet, top-ups and commission

```
Top-up (routes/api.php:253-259 owner-only POST, throttle 20/1; admin :170-175)
  WalletController::submitTopUp → WalletTopUpService::submit (:47): PKR, method, reference, min (PaygPricingSettings.effectiveAt().minimumTopupMinor),
     tx + Business lockForUpdate, idempotency replay, active receiving account, assertPrepaid, ReferenceClaimLock, cross-table dup check → status pending
     Uniques: reference_key, proof_key (sha256), (business_id, idempotency_key)
  verify (:136): SuperAdmin, lockForUpdate, pending only, no self-verify, assertPrepaid → WalletService::creditVerifiedTopUp (key wallet_topup:{id}:credit)
     ** no trial gate ** → credit is immediate during trial
  reject (:166) frees reference/proof; reverse (:197) → WalletService::reverse (balance may go negative)

Order reserve — at ORDER CREATION, not operator confirmation
  CheckoutService.php:239 / CreateOrderTool.php:334 → RestaurantOrderService::createFromCart (app/Domain/Restaurant/Services/RestaurantOrderService.php:48)
     DB::transaction :77 { Business lock :78; CommercialOrderIntakeGuard::assertIntakeAllowed :93 (account restriction only, no wallet);
       order source='whatsapp_ai' hard-coded :320; items; holdWalletCommission :358 → WalletOrderLifecycle::reserveForOrder (:80)
         → PaygPricingResolver::versionForNewOrder (pins version) → fee → WalletService::reserve (key order:{id}:reserve)
       insufficient funds → CommercialOrderRestrictedException → whole order rolled back }   ← atomic order+hold: CONFIRMED
  RestaurantOrderActionService::confirm (:34) — no wallet call

Settle: RestaurantOrderActionService::complete (:190) → settleWalletOrder → CommercialOrderBillingService::process (:255) → settleWalletFee (:162)
        → syncReservationForOrder + settleForOrder (WalletOrderLifecycle.php:132) → WalletService::settle; failure rolls completion back (:267-276)
        prepaid non-WhatsApp orders → 'prepaid_source_free' (CommercialOrderBillingService.php:115-119)
Release: cancel (:290) → releaseForOrder (WalletOrderLifecycle.php:154)
Reversal: WalletOrderLifecycle::reverseSettlement (:164) — **NO CALLERS**; completed orders cannot be cancelled (RestaurantOrderActionService.php:304)
Order edits: none change value after creation; WalletService::resize / syncReservationForOrder exist but are not invoked by any edit path

Pricing
  config/commercial_billing.php:41-45 payg_defaults: 300 bps, max_fee_minor 7500 (hard-coded), minimum_topup_minor env WALLET_MINIMUM_TOPUP_MINOR=50000
  PaygPricingSettingsService.php:27-31 BILLABLE_SOURCES=['whatsapp_ai'], ELIGIBLE_COMPONENTS=['items','delivery'], DISCOUNT_TREATMENT='after_discount'
  PaygPricingResolver: sources payg_trial / payg_global / payg_override; trialAttributes() rate 0, cap NULL (:169-175); previewFor returns non-global versions as-is (:124-129)
  EligibleOrderValueCalculator.php:10-54: Σ line_total + delivery_fee − discount (floored 0); no tax/tips. Fee = bps × value, min floor, max cap (WalletOrderLifecycle.php:189-205)
  Source normalization: CommercialSourceNormalizer::normalize (:37-50) on server-set column (qr_menu→table_qr, storefront/online→web)

WalletService: business_wallets.balance_minor/reserved_minor; append-only wallet_transactions (credit/reservation/adjustment/debit/release/reversal);
  source types only wallet_topup | restaurant_order; execute() idempotency check → lockForUpdate → recheck; uniques on idempotency, source+revision, reverses, reservation source.
  reserve(): `if ($amountMinor > $wallet->availableMinor()) throw` (WalletService.php:76)

Flag COMMERCIAL_PREPAID_BILLING_ENABLED (config :34, default false): gates only new-business eligibility and switchToPrepaid; isPrepaid ignores it. Absent from .env.example.
Weekly coexistence (routes/console.php): commercial:generate-statements daily 00:15, reconcile-order-billing /15 min, recover-statement-pdfs /5 min,
  process-billing-reminders hourly — prepaid businesses excluded via assertLegacyBilling / entriesForPeriod.
```

### 2.4 AI cost

```
Call sites: AgentKernelConversationHandler.php:188, NativeChatbotEngine.php:201, GroundingJudge.php:68
Recorders: app/Domain/AI/Metering/{Bedrock,Gemini}ProviderCallRecorder (create :114/:111); embeddings Gemini/Titan clients
After call: ManagedFeePolicyResolver::snapshot → ProviderCallPricingService::price (cost_status calculated|no_usage|unresolved; Bedrock unresolved unless ai.bedrock.pricing_enabled)
            → AiProviderCallFinancializer::financialize → AiSpendReservationSettlementService
Financializer statuses: pending, calculated, unresolved_fx, unresolved_fee, not_billable(BYOK), no_provider_cost, internal_only; missing cost/FX leave PKR NULL (not 0)
  Managed + valid global/custom fee snapshot → calculated, managed_service_fee_pkr, billable_ai_total_pkr, orderpilot_billable=true (:88-92)
FX: FxRateSnapshotResolver requires exactly one manual snapshot covering the call time
Attribution: ai_provider_calls.business_id required FK; no order_id column; non-order chats attributed to business
Wallet: no AI source type in WalletService — **no AI cost reaches the wallet today**
Runtime spend: AiSpendAuthorizationService::authorizeManagedRuntime always approves (:31-34); budget authorize() has no runtime callers
Legacy: BusinessAiBillingAccountService 50/80/90/95/100% event rows (no notification); ai:generate-billing-statements --finalize manual/deprecated;
        admin write endpoints return 410, but the fee setting is still READ and snapshotted every call
Admin overview (AiBillingController.php:92-120) sums only calculated rows; reports *_unconverted_pkr separately
```

### 2.5 Meta / WhatsApp

```
GET/POST meta webhook (routes/api.php:52-53) → MetaWebhookController::handle (:91)
  HMAC-SHA256 X-Hub-Signature-256 with app secret, hash_equals, reject if unconfigured (:93-112)  ← spoofing protection CONFIRMED
  resolveConnection: phone_number_id must match exactly one connection, WABA must agree (:28-55)
  messages → message.received; SMB echoes → outbound message.received; statuses → message.status, event_id='{id}_{status}' (:224-381)
  → GatewayEventProcessor::process (app/Services/GatewayEventProcessor.php:24)
      dedupe by event_id/gateway_message_id + DB unique (business_id,event_id); duplicate insert caught
      audit WhatsAppGatewayEvent with sanitizePayload — AUDIT_DROP_KEYS includes 'raw' (:661-664) → Meta `pricing`/`conversation` objects are DISCARDED
      status forward-only (isBackwardStatusTransition :593-626)
      status for an unknown message → returns 'unknown_message' (:108): not stored, not retried, Meta gets 200
  audit rows pruned after 14 days (90 for failed) — whatsapp:prune-gateway-events daily 02:00
Transports: whatsapp_connections.transport meta_cloud|baileys; DualWhatsAppGateway; Baileys Node service (backend/whatsapp-gateway) → POST whatsapp/events (shared secret)
Outbound: SendWhatsAppMessage job (:208) → MetaCloudGateway::sendMessage POST /{phone_number_id}/messages (templates supported); 3 tries 2/5/10 s
  only pre-send check is the transport feature gate — NO budget/quota/wallet check
No per-number counter, billable ledger, rate table, allowance or billing-owner field anywhere (migrations + app grep).
```

### 2.6 Notifications & scheduler

`routes/console.php`: `ai:financialize-provider-calls` /5m, `ai:release-stale-reservations` /5m, `commercial:*` (above), `whatsapp:prune-gateway-events`, `messages:scrub-old`, `orderpilot:repair-knowledge`, `bot:alert` /5m, `inspire`.
`app:check-subscription-expirations` exists but is **not scheduled**. `CommercialBillingReminderService` = weekly-statement stages only (`bill_ready`, `pre_due` −2d, `due`, `overdue_3/7`), stores dashboard rows via `insertOrIgnore`, **sends no email/WhatsApp**. `BotAlertService` emails platform owner on bot/transport failures only. No trial D−4/D−2, wallet threshold, Meta usage or low-balance notification exists.

### 2.7 Finance UI

- SuperAdmin `frontend/src/features/superadmin/pages/FinancePage.tsx` — tabs Overview / Restaurants / Payments / Wallet Top-ups / Costs / Setup, backed by `CommercialBillingAdminController`, `BusinessWalletAdminController`, `WalletTopUpAdminController`, `AiBillingController`, `PaygPricingSettingsService`.
- Overview KPIs come from `OrderBillingEntry` fees + weekly statements (`CommercialAdminReadService.php:57-69`); top-ups are returned separately under `prepaid_wallet` and labelled "Restaurant funds held in wallets, not OrderPilot revenue" (`FinanceOverview.tsx:321-327`, service docblock :87).
- `DashboardPage.tsx:88/338` "Commercial Revenue" card uses `net_revenue` = **weekly statements only** → under-counts PAYG commissions.
- Owner: `BillingModeSwitch` → `WalletBillingSettings.tsx` (balance / held / available, top-up form & history, owner-only add funds; **renders no trial-specific "available after trial" state**) or legacy `BillingUsageSettings.tsx` (1975 lines; weekly bills/payments).

---

## 3. Cross-check of plan §1.2 pitfalls

| # | Plan claim | Verdict | Evidence / nuance |
|---|---|---|---|
| 1 | Flag default false; converted prepaid stays prepaid | **CONFIRMED** | `config/commercial_billing.php:34`; `BillingModeService.php:44-47` ignores flag; no code deletes mode rows |
| 2 | Fallback 3% / PKR 75 cap / PKR 500 min | **CONFIRMED** | `config/commercial_billing.php:41-45`; SuperAdmin `payg_pricing_settings` versions override |
| 3 | Only `whatsapp_ai` commissioned; base = items+delivery after discount | **CONFIRMED** | `PaygPricingSettingsService.php:27-31`; `EligibleOrderValueCalculator.php`; no tax/tips |
| 4 | Null cap → `PHP_INT_MAX` → blocks funded restaurants | **PARTIAL (trap is real, latent today)** | `BusinessAccessPolicy.php:169-182`. New `payg_global` versions always carry a cap (≥1, default 7500) so normal funded PAYG restaurants are NOT blocked today. Blocked paths that exist now: (a) `payg_override` "keep current" copied from capless legacy weekly pricing (`PaygPricingResolver.php:161`; weekly template sets no cap) → such a restaurant is AI-paused after trial **regardless of balance**; (b) resolver exceptions; (c) during trial `status().wallet_state='insufficient'` for every prepaid tenant (display only). Removing the cap without replacing admission would block everyone. |
| 5 | Approval saved before provisioning; FAILED leaves approved | **CONFIRMED** | `SuperAdminController.php:752-766`; no transaction; also `storeBusiness` |
| 6 | Accepts `trial_days`; creates monthly Subscription; paid sub alters `isTrialExpired` | **CONFIRMED** | `:750`, `:769-781`; `Business.php:71-73`. Shipped UI does not send `trial_days` (`superadmin.api.ts:342` supports it). |
| 7 | Top-up verifiable during trial, credited immediately; 0% trial prevents deduction | **CONFIRMED** | no trial gate in `WalletTopUpService`; trial = 0% pinned version. Owner UI has no "available after trial" copy. |
| 8 | `canUseStorefront` keeps expired prepaid storefront regardless of balance; no grace | **CONFIRMED** | `BusinessAccessPolicy.php:81-88`; no grace table/state |
| 9 | `premiumAccess.ts` knowledge/analytics core, broadcast unavailable | **PARTIAL** | broadcast hard-coded unavailable (`:36`) ✔; "core" is decided in backend `PREPAID_CORE_FEATURES` (prepaid+operational only), not in the TS file |
| 10 | Finance overview mixes top-ups with commission | **REFUTED (Finance Overview)** | top-ups separated and labelled not-revenue. Residual: SuperAdmin Dashboard "Commercial Revenue" excludes PAYG commissions (under-count, not mixing) |
| 11 | Financializer legacy managed fee could become a customer charge | **CONFIRMED (dormant)** | fee still snapshotted per call and `billable_ai_total_pkr` computed; not wired to wallet; statements finalize only via manual deprecated command |
| 12 | No Meta billable-message ledger | **CONFIRMED + worse** | pricing metadata actively stripped (`GatewayEventProcessor.php:662`); audit pruned at 14 d → **no history to backfill** |
| 13 | No unified trial/wallet/Meta alert policy | **CONFIRMED** | §2.6 |
| 14 | Legacy weekly/AI/subscription/PR #56 coexist | **CONFIRMED** | weekly jobs still scheduled; AI statement tables; `subscriptions`; PR #56 branch unmerged |

---

## 4. New findings not in the plan

| ID | Finding | Evidence | Severity |
|---|---|---|---|
| N1 | **Re-approval is a trial-extension side door.** `approveBusiness` has no "already approved" guard. Calling it again resets `Business.trial_ends_at` and the Subscription to now+N, while the provisioner returns `ALREADY_PRICED` (pricing trial still ends on the original date). Access says "trial", pricing charges commission — and it violates "no trial extensions". | `SuperAdminController.php:736-781`, `CommercialPricingProvisioner.php:49,58` | P0 |
| N2 | **`trial_days=0` (API) creates `active` Subscription with `amount=price_monthly`** → `isTrialExpired()` is permanently false for that business (trial never ends for access purposes). `trial_days` is also unvalidated (negative accepted). | `:750,773-775`; `Business.php:71-73` | P0 (API-only today) |
| N3 | Commission hold and trial pin happen at **order creation** (`createFromCart`), not operator acceptance. Plan's "accepted_at" must be defined as creation time or the hold point must move. | `RestaurantOrderService.php:358`; `confirm()` has no wallet call | P1 (contract) |
| N4 | A **negative wallet blocks even 0% trial orders** (`0 > available` throws). | `WalletService.php:76` | P1 |
| N5 | **No commission reversal path is wired**: `reverseSettlement` has no callers; completed orders cannot be cancelled/refunded. | `WalletOrderLifecycle.php:164`; `RestaurantOrderActionService.php:304` | P1 |
| N6 | Live managed AI is **never spend-limited** (`authorizeManagedRuntime` always approves). Only the expired/unfunded bot pause limits cost. | `AiSpendAuthorizationService.php:31-34` | P1 (profitability) |
| N7 | Meta status for a not-yet-stored message is **silently dropped** (200 to Meta, no retry) → future meter would undercount. | `GatewayEventProcessor.php:106-108` | P1 for Phase 5 |
| N8 | `isAiEnabled` uses `hasFeature('ai_bot')` (plan-based); a PAYG business on a null/unknown plan without an active subscription would be refused `ai_bot`. Currently masked because approval always creates a Subscription on a plan. Removing the Subscription in Phase 2 would expose it. | `Business.php:276-314, ~338` | P1 (Phase 2 coupling) |
| N9 | `app:check-subscription-expirations` not scheduled → legacy subscription statuses never advance automatically. | `routes/console.php` | P2 |
| N10 | `COMMERCIAL_PREPAID_BILLING_ENABLED`, `WALLET_MINIMUM_TOPUP_MINOR` missing from `.env.example`; trial length and AI fee live in DB platform settings. | `.env.example` | P2 |
| N11 | Stale comments claim wallet is "not wired to order creation" — it is. | `WalletOrderLifecycle.php:35`, `WalletService.php:34` | P3 |
| N12 | Local Vitest on lowercase drive path fails 100% at load. | §1 | P3 (tooling) |

---

## 5. Risk register (ordered)

| Pri | Risk | Phase that must own it |
|---|---|---|
| P0 | Cap removal without order-specific admission blocks all AI orders (`PHP_INT_MAX`) — already biting capless `payg_override` tenants | 3 (atomic with cap change) |
| P0 | Half-approved tenant (approval committed, pricing FAILED / template not configured) | 2 |
| P0 | Re-approval / `trial_days` / paid-Subscription paths extend or bypass the trial (N1, N2, pitfall 6) | 2 |
| P0 | Legacy managed AI fee still computed per call; any future wiring would surcharge PAYG customers | 4 (regression test that PAYG never debits AI) |
| P0 | Weekly statements & prepaid wallet coexist; cutover could double-collect | 10 |
| P1 | No refund/reversal path for completed commissioned orders (N5) | 3 |
| P1 | Commission base change (drop delivery) must be forward-only versioned | 3 |
| P1 | Unbounded managed AI spend on non-converting chats (N6) | 4/7 |
| P1 | Meta pricing metadata discarded + 14-day prune → Phase 5 starts from zero history; dropped early statuses (N7) | 5 (consider early capture, see §6) |
| P1 | Expired prepaid storefront open regardless of balance; no grace lifecycle | 2/7 |
| P1 | Removing legacy Subscription exposes plan-based `ai_bot` gate (N8) | 2 |
| P1 | Postgres concurrency suites unverified in this baseline | before 3 |
| P2 | Dashboard revenue card under-counts PAYG; trial `wallet_state` shows insufficient | 8/9 |
| P2 | Unscheduled subscription expiry command; env docs drift | 2/10 |

**Not verifiable from this environment (explicitly out of scope / NOT VERIFIED):** production billing cohorts (counts of weekly vs prepaid vs override tenants, capless overrides, open holds, unpaid statements, negative wallets), PR #56 metadata, live Meta invoice/billing ownership, staging behaviour, Postgres concurrency results.

---

## 6. Ordered recommendation

1. **Approve Phase 0**, then before Phase 1:
   - Run `phpunit.pgsql.xml` (PostgresConcurrency + PostgresFinancialCycle) on a Docker/Postgres host and append results here.
   - Authorise a **read-only aggregate cohort export** (counts only): businesses by billing mode; `payg_override` versions with `maximum_fee_minor IS NULL`; prepaid tenants with trial expired and `available < cap`; open `wallet_reservations`; negative wallets; unpaid weekly statements; active Subscriptions with `amount > 0`; approved businesses without pricing versions. This sizes N1/N2/pitfall-4 exposure in production.
2. **Phase 1 (contracts + characterization tests)** must settle these blocking decisions:
   - D1 "Accepted at" = order creation (current hold point) vs operator confirmation (N3). *Recommend: keep creation; rename in contract.*
   - D2 Forward-only commission base change to items-after-discount (drop delivery) and default rate 5% — confirm with owner.
   - D3 Re-approval: idempotent no-op / 409 for already-approved businesses. *Recommend 409.*
   - D4 Legacy `Subscription` for PAYG cohort: stop creating vs keep as non-authoritative record (N8 coupling).
   - D5 Negative-wallet policy for trial orders (N4).
   - D6 Refund/reversal trigger for completed orders (N5) — who can initiate, and when.
   - D7 Whether to authorise a tiny **early, additive-only** change to stop discarding Meta `pricing`/`conversation` fields (store a redacted subset) so Phase 5 has history. *Recommend yes, as its own reviewed PR, since every day lost is unrecoverable.*
   - Characterization tests to add (failing-by-design for target behaviour): T03 rollback, re-approve, `trial_days=0`, capless override funded tenant, trial wallet_state, Rs 2,000 @5% = Rs 100, delivery exclusion, AI never debits wallet.
3. Phases 2 → 3 as the plan orders; **Phase 3 cap removal must ship with order-specific admission in the same PR.**
4. Do not touch PR #56; treat as read-only reference only if needed.

---

```text
PHASE: 0 — Repository baseline, risk inventory, test harness (read-only)
BRANCH: none created (read on local fix/trial-to-paid-state-reconciliation, tree == origin/develop)
BASE HEAD: 2e81c9ee76467925e72cc6efbb81e023aebda8a2 (origin/develop)
NEW COMMIT(S): none
PR: none
SCOPE CHANGED: none (this untracked PHASE_0_BASELINE.md only)
ROOT CAUSE(S): see §3 / §4
IMPLEMENTATION: none
FINANCIAL/ACCESS INVARIANTS: traced; P0 gaps listed §5
MIGRATION IMPACT: none
TESTS RUN: backend 2513 pass / 6 fail (env-suspect, non-billing); billing filter 710/710; frontend 1048/1048; tsc 0 errors
TESTS NOT RUN: Postgres suites (no Docker), vite build, E2E, staging
RISKS/OPEN QUESTIONS: §5, decisions D1–D7 §6
STAGING/PROD CHANGES: NONE
NEXT PHASE: Phase 1 — recommendation only; not started
STATUS: STOPPED — AWAITING REVIEW
```

---

## Addendum A — Phase 1 follow-up evidence (2026-11-12, appended; sections above are unchanged)

Phase 0 was conditionally accepted (plan V1.1 §21.1). Phase 1 re-examined the open items. Details and commands: `docs/billing/PHASE_1_CONTRACT.md`.

| Phase 0 item | Phase 1 finding |
|---|---|
| 6 backend failures "appear environment-specific — not proven" | **Root-caused with evidence; all six are host configuration, none are code defects.** 3 × `BAILEYS_GATEWAY_URL=http://127.0.0.1:3011` in local `backend/.env` (tests hard-code the default `localhost:3001`; `phpunit.xml` does not pin it) — pass with the default. 1 × `APP_URL=https://…` in local `.env` triggers `URL::forceScheme('https')` (`AppServiceProvider.php:99-101`) — passes with `APP_URL=http://localhost`. 2 × Windows Defender quarantines the web-shell test fixture: `Get-MpThreatDetection` lists ThreatID 2147753919 on `C:\Users\…\Temp\php4A40.tmp` at 13:43:48, the exact file in the Phase 0 failure trace. CI uses `.env.example` (`APP_URL=http://localhost`, `BAILEYS_GATEWAY_URL=http://localhost:3001`) on Linux, so none of the three causes applies there. CI was not re-run from this machine. |
| Postgres suites NOT RUN | **Run locally** on throw-away `pgvector/pgvector:pg16` (port 55432): all 97 migrations apply; `PostgresConcurrency` **65/65 OK (657 assertions)**. `PostgresFinancialCycle` **12 tests: 2 errors, 4 failures, 1 skipped** — all in the legacy AI budget path retired by `26d9a7a` (2026-09-30, `authorizeManagedRuntime`); the suite has only had formatting changes since (`aec69d1`) and **no CI workflow runs it**. Pre-existing stale suite, not a wallet regression. |
| N1 re-approval | Additionally: on re-approval of an already-prepaid business the provisioner returns `template_not_configured` (not `already_priced`), so the SuperAdmin receives a false "no pricing" warning. Characterized in `BillingBaselineCharacterizationTest`. |

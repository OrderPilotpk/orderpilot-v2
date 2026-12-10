# Monthly Subscription Billing and Dynamic Plans — Final Design Specification

**Status:** FINAL DRAFT for owner approval. Owner decisions D-1..D-22 (2026-12-09) are incorporated. **No application code, migration, data, infrastructure or production access was used or changed.**
**Date:** 2026-12-09
**Baseline:** `feat/website-tab` @ `6d6dbfd4` (contains `develop` @ `bedeb1ba`).
**Companion documents (drafts, same approval gate):**
- [`docs/billing/BILLING_POLICY_CONTRACT_V1_MONTHLY_ADDENDUM.md`](../../billing/BILLING_POLICY_CONTRACT_V1_MONTHLY_ADDENDUM.md): binding rules, error codes, invariants and traceability (merged into the contract on approval).
- [`docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql`](../../billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql): read-only production queries, for separately approved execution.

**Conventions.** *Verified* = read in code at the cited path. *Prior art* = the unmerged branch `integration/dual-billing-ai-sync` (`2212f024`, draft PR #11, 653 commits behind `develop`); it is **not** merged and nothing is copied without adaptation.

---

## 0. What changed since the previous draft

| Area | Change |
|---|---|
| Decisions | All 22 owner decisions incorporated (§1). Open items shrink to external dependencies and a few assumptions (§24). |
| Historical orders | The nullable pin is no longer "interpret with the current model". A deterministic resolver using existing financial records and effective dates, plus a read-only audit that must show zero mismatches before enablement (§4). |
| New finding | **The immutable `business_billing_modes` row stays after a switch**, and 11 places in 8 files read it directly. After PAYG → Monthly they would keep treating the restaurant as PAYG (wallet notices, lifecycle reconcile, admin read models). Phase 1 redefines "current model" through one function and migrates every reader (§4.3, Appendix A). |
| New finding | `CommercialOrderBillingService.php:116,169` and `RestaurantOrderService.php:386,413` branch on the **current** mode, not the order's. They move to the order's pin (§4.2). |
| Rollout | Five independent controls; **disabling onboarding never stops servicing** (§19). Safe rollback with a binary floor, since an older release cannot safely process monthly data (§19.3). |
| Payments | Full invoice / payment / period / entitlement matrices; DB constraints for exactly one successful payment per invoice; reconciliation of duplicates, wrong amounts and overpayments (§9). |
| Transitions | Scheduled transitions are a separate, revalidated, cancellable record (§5.3). |
| Consent | Payment requires acceptance of the exact plan version and price (§9.6). |
| Locking | Lock graph of existing financial paths reviewed; new order proposed (§17). |

---

## 1. Requirements and owner decisions

### 1.1 Business requirements
| # | Requirement |
|---|---|
| BR-1 | Fixed-price monthly subscription is the primary, default model; public pricing advertises it. |
| BR-2 | PAYG (prepaid wallet + commission) stays unchanged as a SuperAdmin-assigned alternative. Existing PAYG restaurants are never auto-migrated. |
| BR-3 | Exactly one commercial model is active per restaurant. Monthly: no commission, no holds, no wallet gate. PAYG: no subscription charge or renewal obligation. |
| BR-4 | Plans are created, versioned and published by SuperAdmin with no code change; features come from the canonical catalog. |
| BR-5 | The public pricing page reads published public plans from a backend API. Only SuperAdmin switches models or plans in v1. |
| BR-6 | Retired weekly billing is not restored; the dual-billing branch is not merged; legacy backend removal is a separate decision. |

### 1.2 Decisions (final)
| ID | Decision | Where designed |
|---|---|---|
| D-1 | v1 blocks model transitions (both directions) while open wallet holds, unresolved finance incidents, pending top-ups or in-progress orders exist | §5.2 |
| D-2 | 14-day trial preserved; monthly restaurants get their plan's features; trial never restarts; a switch after trial expiry makes the first payment due immediately | §8.4, §5.1 |
| D-3 | Grace 3 days (configurable); renewal invoice 7 days before expiry (configurable); expiry policy as listed | §8, §10 |
| D-4 | Wallet balance never confiscated, debited or auto-refunded; no wallet-to-subscription conversion; exceptional off-platform refund through an audited workflow | §5.4 |
| D-5 | Payment verified after coverage ended starts a new full month from verification and resets the anchor; early/on-time renewal extends from the existing end | §8.3 |
| D-6 | Archived plans: no new subscribers, hidden publicly; existing subscribers keep renewing on their version | §6.3 |
| D-7 | New version never modifies subscriptions; scheduled move at renewal with ≥ 30 days' notice; issued invoices never replaced | §8.6 |
| D-8 | No partial payments; one invoice = one full payment; audited reconciliation for duplicates, wrong amounts, overpayments | §9.5 |
| D-9 | PKR only; integer minor units | §16 |
| D-10 | Cancellation at period end by default; no automatic proration, refund or credit; exceptional actions audited; refund ≠ reversal ≠ complimentary | §8.7 |
| D-11 | Submitter and verifier must differ, including payments entered by SuperAdmin | §9.4 |
| D-12 | At most one recommended published public plan | §6.2 |
| D-13 | Plan changes only at the next renewal; no immediate upgrades, proration, overlap or credits | §8.6 |
| D-14 | SuperAdmin may grant an implemented feature outside a plan: reason, expiry date, immutable audit; cannot bypass suspension, inactivity, dependencies, unavailability or opt-in | §7.5 |
| D-15 | Override hardening approved in principle | §7.6 |
| D-16 | Replace the mock plans page; remove fabricated counts, prices, dates | §14 |
| D-17 | Per-plan daily AI limit via existing infrastructure; nothing advertised until metering, enforcement, reset and customer behaviour are defined; no staff-seat limits | §7.4 |
| D-18 | Plan-change requests go through the support channel (WhatsApp preferred); no self-service | §12 |
| D-19 | No legacy zero-amount subscription for monthly restaurants; consumers updated | §8.8 |
| D-20 | In-app + email notices on the existing outbox, no duplicates or stale sends | §13 |
| D-21 | Marketing site is in a separate repo; design the API and server-side validation; identify the repo before integration; do not block internal work | §11, §24 |
| D-22 | Ordinary billing invoices and receipts only; no statutory tax-invoice claim, no invented tax data | §15 |

---

## 2. Verified current system

### 2.1 Billing model today
- `BillingModeService` (`app/Domain/CommercialBilling/BillingModeService.php`) is binary: a row in `business_billing_modes` means `prepaid_payg`, no row means `legacy_weekly`. The row is unique per business and **immutable** (`BusinessBillingMode` refuses update and delete). Only `switchToPrepaid()` exists (one-way).
- `BusinessApprovalService::approve()` refuses a new non-prepaid restaurant (`PAYG_ONBOARDING_UNAVAILABLE`, L62-66).
- 62 references in 29 files branch on "prepaid or not" (Appendix A). `access.billing_mode` is `'prepaid' | 'weekly'` (`BusinessAccessPolicy.php:264`); the frontend shows "Weekly billing has been retired" for anything else (`BillingModeSwitch.tsx:44-47`).

### 2.2 What "not prepaid" means today (traps for a third model)
| Path | Behaviour for a non-prepaid restaurant | Evidence |
|---|---|---|
| Dashboard / storefront after trial | **Locked** | `BusinessAccessPolicy::canUseDashboard` L83-91, `canUseStorefront` L93-100; `AuthService.php:284`; `EnsureBusinessMember.php:84`; `EnsureStorefrontTrialActive.php:29` |
| Entitlements | Legacy plan semantics | `EntitlementResolver::resolve()` → `legacy()` |
| Trial expiry | An `active` subscription with `amount > 0` overrides it | `Business::isTrialExpired()` L82-106 |
| Weekly statements | Daily job picks every non-prepaid business with pricing and **finalizes** a statement | `CommercialGenerateStatementsCommand.php:32-33` |
| Commission | Priced at completion (only wallet-path orders are pinned at creation) | `CommercialOrderEligibilityService.php:36` |

### 2.3 Direct readers of the immutable mode row (stale after a switch)
`CheckSubscriptionExpirationsCommand:22`, `CommercialGenerateStatementsCommand:33`, `CommercialPaygReadinessCommand:21`, `CommercialReconcileAccessLifecycleCommand:31`, `PrepaidAdminReadService:110,236,273,323,370`, `PaygNotificationProcessor:45,63`, `BusinessWalletAdminController:32` (verified by grep). All must read the resolved current model (§4.3).

### 2.4 Order creation, completion, cancellation (verified)
- **Four production creation sites** write `restaurant_orders` rows: `RestaurantOrderService.php:308` (cart/AI), `:672` (manual dashboard), `StorefrontController.php:705` (table QR), `:1042` (web). Each runs inside a transaction whose **first lock is the business row** (`RestaurantOrderService:81,437`; `StorefrontController:475,1010`). (`PaygChannels.php:123` builds a non-persisted order for channel evaluation.)
- Completion (`RestaurantOrderActionService::complete`, L186+) locks the **order row**, then settles the wallet **if the order has a hold** (`hasHold`, hold-based, not mode-based), then dispatches `CommercialOrderBillingJob` after commit. Cancel releases an active hold (`releaseWalletHold`).
- **Mode-based branches that break after a switch:** `CommercialOrderBillingService.php:116` (prepaid branch of `process`) and `:169` (`settleWalletFee`) use the **current** mode; `RestaurantOrderService.php:386` and `:413` decide holds at creation by the **current** mode.
- Refunds (`CommissionRefundService`) lock business → order → wallet and reverse via the ledger; the wallet service itself does not assert the mode on reversals.

### 2.5 PAYG (preserved)
Wallet (`Wallet/WalletService.php`: append-only, integer paisa, row lock, idempotency), `WalletOrderLifecycle`, versioned pricing and channel policy (`Payg/*`), access lifecycle (`Access/CommercialAccessLifecycle.php`, default off), PAYG notices (`Notifications/*`), `EntitlementResolver::payg()`.

### 2.6 Plans and subscriptions today
| Component | Status | Evidence |
|---|---|---|
| `plans` | Legacy: string key, `decimal(10,2)` price, boolean feature map read by legacy plan semantics. **Not reused.** | `2026_09_19_170000_*`, `Plan.php` |
| `subscriptions` | Compatibility only (zero-amount row at PAYG approval); no tenant scope | `BusinessApprovalService.php:143-165`, `Subscription.php` |
| `GET /superadmin/plans` | **Fabricates data**: seeds on GET, defaults to "Pro", fallback prices, `nextBillingDate = now + 15 days` | `SuperAdminController.php:1766-1770,1779,1803,1817` (verified) |
| Plan update/assign | Disabled (410); dead code would **rewrite all subscriber amounts** | `SuperAdminController.php:1833,1852-1855,1866` |
| `app:check-subscription-expirations` | Exists, **not scheduled** | `routes/console.php` |
| Mock `/admin/plans` | Mock matrix, "Most Popular" hard-coded, no nav link | `PlansBillingPage.tsx` |
| Hard-coded prices in UI | `AddBusinessModal.tsx:144-147` (Starter **9,999**, conflicts with the seeder's 4,999), `ChangePlanModal.tsx:28-30` | frontend |
| Staff seats | No invite/create endpoint exists; `max_staff_users` is display-only | `SubscriptionController.php:80-82` |
| Payment gateway | None | `composer.json` |

### 2.7 Reusable generic infrastructure (and what survives decommission)
| Piece | Reuse |
|---|---|
| `commercial_receiving_accounts` + service | **Reuse** (kept by the decommission plan) |
| `CommercialAuditService` / `commercial_audit_records` (per business, immutable) | **Reuse** |
| `CommercialPlatformPolicyAuditService` (platform audit) | **Reuse** for plan and platform-setting changes |
| `ReferenceClaimLock` (advisory lock on normalized bank reference; top-ups and statement payments) | **Extend** to subscription payments |
| Proof storage pattern (private disk, sha256, MIME/size) | **Follow** the `wallet_topups` pattern |
| `commercial_notification_events` / `_deliveries` outbox (immutable events, unique `(business_id, kind, dedupe_key)`, free-string `kind`) | **Reuse** for subscription notices |
| `commercial_payments` / `_allocations` / `_proofs` | **Not reused**: statement-bound and **dropped** by the legacy decommission plan |

---

## 3. Architecture overview

```text
BillingModeService::modelFor(business, at)   ← the ONLY "current model" decision
   ├ payg                  (existing rules untouched)
   ├ monthly_subscription  (new)
   └ legacy_weekly         (untouched; no new restaurants)

Order creation (4 sites, under the business lock) ── writes ──► restaurant_orders.commercial_model
Order completion / cancel / settle / refund / reconcile ── read ──► OrderCommercialModelResolver::for(order)  (never the current model)

SubscriptionPlan ─1:n─► SubscriptionPlanVersion (immutable once published)
BusinessSubscription (≤1 current) ─1:n─► SubscriptionPeriod (coverage)   SubscriptionInvoice ─1:1─► SubscriptionPayment (verified)
EntitlementResolver::monthly()  ← version of the covering period + derived state + overrides/grants
```

New code lives in `app/Domain/SubscriptionBilling/`; shared services are reused, not duplicated. PAYG code paths change only where they must stop reading the *current* model (§4.2).

---

## 4. Commercial model resolution and historical-order safety

### 4.1 Model history (append-only)
`business_commercial_models`: `id`, `business_id`, `sequence`, `model` (`payg` | `monthly_subscription`), `effective_from`, `previous_model`, `set_by_id`, `reason`, `readiness_snapshot`, `source_transition_id` (nullable), `created_at`. Model refuses update and delete. Unique `(business_id, sequence)` and `(business_id, effective_from)`.

`modelFor(business, at)`:
1. highest-sequence history row with `effective_from <= at`;
2. else a `business_billing_modes` prepaid row with `effective_from <= at` → `payg`;
3. else `legacy_weekly`.

Existing restaurants resolve exactly as today with **no backfill**. The `business_billing_modes` row remains forever as history and **stops being the source of truth for "current model"**.

### 4.2 Per-order pin and deterministic historical resolution
`restaurant_orders.commercial_model` (nullable string: `payg` | `monthly_subscription` | `legacy_weekly`).

**Writing the pin.** All four creation sites write it in the creation transaction, under the business lock, from `modelFor(business, now())`. **Phase 1 writes it even with every flag off**, so every order created after Phase 1 is pinned regardless of when monthly is enabled.

**Resolver** `OrderCommercialModelResolver::for(order)`, used by **every** billing-sensitive path:
1. `commercial_model` is set → that value (authoritative).
2. Otherwise (order created before the pin existed), the first rule that matches, using existing records:
   a. a `wallet_reservations` row for `(business, 'restaurant_order', order id)` exists, in any status → `payg`;
   b. an `order_billing_entries` row exists:
      - it has a `business_billing_statement_items` row → `legacy_weekly`;
      - its `exclusion_reason` is `prepaid_source_free`, `wallet_hold_closed` or `wallet_hold_missing`, or its fee was settled by a wallet debit → `payg`;
   c. otherwise `modelFor(business, order.created_at)` (the model **in force when the order was created**, never the current one).
3. If rules a and b contradict each other (a wallet reservation **and** a statement item) the result is `ambiguous`: the order is excluded from every automatic path, logged critical, and surfaced to SuperAdmin. Existing guards make this impossible (`CommercialStatementService::entriesForPeriod` excludes wallet-path orders); the audit below proves it for current data.

**Paths switched from "current mode" to the resolver** (Phase 1, behaviour-preserving while no switch exists):
- `CommercialOrderBillingService::process` L116 and `settleWalletFee` L169;
- `RestaurantOrderService` L386 and L413 (creation-time hold decision: at creation the pin *is* the model in force, so the two are identical by construction);
- the reconcile command (`CommercialOrderBillingReconcileCommand`) goes through `process`, so it inherits the rule;
- completion and cancel already follow the **hold** (`hasHold`/`activeHold`), which is the order's own record; they stay as is;
- commission refund and adjustments read the order's reservation/entry; a `monthly_subscription` pin makes both refuse with their existing "not eligible" errors (monthly orders have no debit and no charged entry);
- contribution and admin reports classify by pin/resolver (§14.4).

**Monthly orders:** no hold; `process` writes the entry as `excluded` with reason `subscription_billing` (final; the reconcile backstop skips it). Never charged, never on a statement, never in the wallet ledger.

**Proof obligations (Phase 1 exit criteria; all automated):**
1. *Equivalence:* for every fixture order state (PAYG held and settled; PAYG held and released; PAYG free channel; PAYG 0% trial hold; legacy with statement item; legacy pending) the resolver result equals the legacy derivation at the order's creation time, for orders **with and without** a pin.
2. *Switch invariance:* create orders, switch the model (PAYG → monthly → PAYG), then complete, cancel, reconcile, adjust and refund each pre-switch order; results are byte-identical to the same operations with no switch (ledger rows, entries, statuses).
3. *No cross-charging:* a property test over random interleavings of (create, complete, cancel, switch) asserts: no order has two charges; no monthly-pinned order has a wallet row, a charged entry or a statement item.
4. *Production data audit (read-only, separately approved):* `orders:audit-commercial-model` (Phase 1) and the inventory SQL report zero `ambiguous` and zero mismatches between the resolver and the legacy derivation before Phase 3 enables anything.
5. *No backfill* of historical pins is performed. (A batched, approved backfill remains an option only if the audit shows a need.)

### 4.3 Explicit model checks replace "not prepaid"
`BillingModeService` gains `modelFor`, `isMonthly`, `isLegacyWeekly`; `isPrepaid()` is **redefined** as `modelFor(now) === payg` (so a restaurant that left PAYG is no longer "prepaid" despite its old row). Every negative use is rewritten to name the model it means, and every raw SQL reader of `business_billing_modes` (§2.3) moves to a shared query scope. A source-level **surface test** enumerates all call sites and fails on any new binary check (the pattern already used in `frontend/src/__tests__/billingPhase5Surface.test.ts`).

---

## 5. Billing-model transitions (SuperAdmin only)

### 5.1 Immediate switch
`POST /superadmin/commercial-billing/businesses/{b}/commercial-model` with `{target_model, reason, idempotency_key}` (+ PAYG pricing choice for monthly → PAYG). `GET …/commercial-model/readiness` is the dry run. Execution: one transaction, **business row lock first**, readiness re-run, append history row (`effective_from = now()` taken after the lock), audit record. Idempotent per key.

- **PAYG → Monthly after the trial has ended:** the first subscription payment is due immediately (D-2). Grace (§8.2) starts at the switch (assumption A-2).
- **PAYG → Monthly during the trial:** the trial continues unchanged; the first invoice is due at trial end.
- `legacy_weekly → monthly`: not supported in v1 (`COMMERCIAL_MODEL_UNSUPPORTED_SOURCE`); no real weekly restaurants exist.

### 5.2 Readiness (v1 blockers, D-1; every blocker is listed in the 409 body)
| Blocker | PAYG → Monthly | Monthly → PAYG | Source |
|---|---|---|---|
| Open wallet holds (`wallet_reservations.status = 'active'`, `business_wallets.reserved_minor > 0`) | ✔ | n/a | `WalletReservation` |
| Pending top-ups (`wallet_topups.status = 'pending_verification'`) | ✔ | n/a | `WalletTopUp` |
| Negative wallet or unresolved finance incident (`commercial_finance_incidents.resolved_at IS NULL`) | ✔ | n/a | `CommercialFinanceIncident` |
| In-progress orders (`status NOT IN ('completed','cancelled','rejected')`, `is_test = false`) | ✔ | ✔ | mirrors `BillingModeService::readiness` |
| Orders completed in the last N seconds without a settled entry (billing job not yet run) | ✔ | ✔ | `order_billing_entries` |
| Open subscription invoice | n/a | ✔ | `subscription_invoices` |
| Pending subscription payment or open payment exception | n/a | ✔ | §9 |
| A scheduled transition already pending | ✔ | ✔ | §5.3 |
| Account not operational (suspended / not approved) | ✔ | ✔ | `is_active`, `approval_status` |

Preserved by construction: historical orders and refunds keep their pin; billing agreements are never rewritten.

### 5.3 Scheduled transitions (Monthly → PAYG at period end)
Separate table `business_commercial_model_transitions` (**not** the history): `id`, `business_id`, `from_model`, `to_model`, `effective_at`, `status` (`scheduled | executed | cancelled | blocked | superseded`), `pricing_choice`, `reason`, `scheduled_by`, `executed_history_id`, `blocked_reasons`, `blocked_at`, `lock_version`, timestamps. Unique partial: one `scheduled` or `blocked` row per business.

Rules:
- `effective_at` is **always the end of the latest non-voided paid period** (no arbitrary dates, so no refund question). An immediate Monthly → PAYG remains available as an explicit action with no automatic refund (D-10).
- **No renewal obligation at the same boundary:** while a transition is `scheduled`, `subscriptions:issue-invoices` skips that subscription; scheduling is refused if an invoice for that boundary is already `open` (void it first) or `paid` for a later period (`effective_at` must be that later end).
- **Execution** (`commercial-model:execute-due`, every 5 min, `onOneServer`): under the business lock, re-validate: status still `scheduled`, `lock_version` unchanged, current model still equals `from_model`, `now >= effective_at`, **and readiness at that moment**. All pass → append history row (`effective_from = actual execution time`, never back-dated), mark `executed`. Any readiness failure → mark `blocked` with reasons, notify SuperAdmin, **do not retry automatically**; SuperAdmin must reschedule or cancel.
- **No silent overrides:** an immediate switch, plan assignment, cancellation-at-period-end change or complimentary action on a business with a pending transition is refused with `COMMERCIAL_MODEL_TRANSITION_PENDING` until it is cancelled (explicit, audited). A transition whose premise no longer holds becomes `superseded`, never executed.
- Cancelling or rescheduling is a new audited action; the old row is kept.

### 5.4 Wallet after PAYG → Monthly (D-4)
Balance and history stay untouched and visible read-only. No new top-ups, holds or debits (existing `assertPrepaid` refusals become correct once `isPrepaid()` is model-aware). **No wallet-to-subscription conversion in v1.** A reversal of an earlier verified top-up or a commission refund on a pre-switch order still works (the wallet service does not assert the mode on reversals; a Phase 1 test pins this). An exceptional off-platform refund of a remaining balance is a separate audited SuperAdmin action: `wallet_balance_off_platform_refund` records amount, reason, bank reference and actor as a ledger `reversal`/adjustment with a required second-admin approval; it is not automatic and not part of any switch. (Its UI and exact ledger entry type are scoped in Phase 4 after approval of the wording.)

### 5.5 Monthly → PAYG
Requires PAYG terms provisioned from the current global terms (existing `establishPaygPricing` path); the wallet reopens; no new trial. Scheduled at period end by default (§5.3).

---

## 6. Plan management and versioning

### 6.1 Data
- **`subscription_plans`:** `id` uuid, `slug` (unique; immutable after first publish), `internal_name`, `status` (`draft | published | archived`), `visibility` (`public | private`), `display_order`, `is_recommended`, `current_version_id`, `created_by`, timestamps.
- **`subscription_plan_versions`** (immutable once published): `id`, `plan_id`, `version` (unique per plan), `name`, `description`, `price_minor` (bigint > 0), `currency` (`PKR`), `interval` (`month`), `features` json (catalog keys), `limits` json (registry keys), `status` (`draft | published | superseded`), `published_at/by`, `change_reason`. A model-level guard refuses any change to a published row except the one-way `published → superseded` (through the model, not raw SQL as in the prior art).

Plan edits are audited in `commercial_platform_policy_audits`. `plans` stays untouched as legacy.

### 6.2 Rules
- **Publish:** validates price > 0, currency, selectable features, dependencies (422 `PLAN_FEATURE_DEPENDENCY_MISSING` listing what is missing), limits against the registry; supersedes the previous current version under a plan row lock. One current version per plan (unique partial index).
- **Commercial edits create a new draft version.** Presentation (display order, recommended, visibility) is edited on the plan and audited.
- **Recommended:** at most one published public plan (partial unique index; D-12).
- **Subscriber counts:** only real `business_subscriptions` rows in live states, per plan and version; no default, no fallback.
- **No destructive deletion:** only never-published drafts can be deleted; FKs from subscriptions, periods and invoices are `restrictOnDelete`.

### 6.3 Archive (D-6)
`archived` removes the plan from the public API and from assignment pickers for new subscribers. Existing subscribers renew on their pinned version until an approved migration (§8.6). Versions are never deleted.

---

## 7. Feature catalog and complete enforcement inventory

### 7.1 Four layers, always evaluated in this order (distinct in code and in UI copy)
1. **Technical availability** — is the feature implemented and operational? (`FeatureCatalog` tier `unavailable`; platform switches such as `agent.ordering.enabled`; a WhatsApp connection existing.) Never overridden by anyone.
2. **Account access** — approved, active (not suspended), security restrictions, and for monthly the subscription access state (§10).
3. **Entitlement** — plan version of the covering period, trial rule, complimentary grant (`EntitlementResolver`).
4. **Owner setting** — owner-controlled switches (`metadata.table_ordering.enabled`, `delivery_enabled`/`takeaway_enabled`, `ai_active`, `allow_human_takeover`, web payments). An owner setting can only *narrow* what layers 1-3 allow.

A refusal states which layer refused (stable reason codes: `FEATURE_NOT_AVAILABLE`, `ACCOUNT_NOT_OPERATIONAL`, `SUBSCRIPTION_INACTIVE`, `FEATURE_NOT_IN_PLAN`, `OWNER_SETTING_OFF`), so the UI never tells a restaurant to "upgrade" for something it switched off itself.

### 7.2 Catalog extension (existing keys kept; one key added)
Each `FeatureCatalog` entry gains `class` (`mandatory | configurable | opt_in | unavailable`), `depends_on` and `plan_selectable` (default **false**). `web_ordering` is added. `order_placement` is relabelled "WhatsApp AI ordering". For PAYG every new key resolves exactly as today (`web_ordering` = core), so PAYG behaviour is unchanged.

**Rule (fail closed):** `plan_selectable` becomes true for a feature only in the same PR that closes every enforcement gap in §7.3 for it and adds the tests. Until then it is **included in every monthly plan version and shown as "included"**, never offered as optional. Non-selectable and unavailable features can never be enabled by a plan, a grant or an override.

### 7.3 Complete enforcement inventory (verified; gaps = work required before the feature is selectable)
| Feature | Class | Enforced today (file:line) | Required enforcement (new work) | Selectable v1? |
|---|---|---|---|---|
| `catalog_sync` | mandatory | AI menu tools (`EffectiveCapabilitiesResolver:69`, `RestaurantMenuCapability:36`) | None (menu editing and the public menu stay open; an expired restaurant keeps a readable menu) | No |
| `whatsapp_gateway` (inbox) | mandatory | Payload only | None; human inbox stays open after expiry (D-3) | No |
| `meta_cloud_api` | mandatory | `GatewayEventProcessor:47-52`, `SendWhatsAppMessage:173-188`, `ConversationController:125-138`, `MetaConnectController:42` | Subscription expiry must not drop inbound messages for human handling | No |
| `baileys_gateway` | opt-in | same + connection endpoints; off ⇒ disconnect (`SuperAdminController:1943-1959`); test-conversation skip `ConversationController:113` | Unchanged rule (SuperAdmin opt-in only; plans cannot grant it) | No |
| `ai_bot` | configurable | `Business::isAiEnabled()` → `GatewayEventProcessor:583`, `ProcessConversationMessage:201` (re-check at run), `AgentKernelRouting:159` | Add monthly branch; expiry disables (§10.2) | **Yes** |
| `order_placement` (WhatsApp AI ordering) | configurable | AI tools `CreateOrderTool:77`, `AddToCartTool:86`, `AddDealToCartTool:73`, `RemoveFromCartTool:52`, `UpdateQuantityTool:56`, `UpdateCartAddonsTool:93`; `EffectiveCapabilitiesResolver:69`; `RestaurantOrderingCapability:54` | Gate `CheckoutService`/`OrderDraftService` order creation (new agent path) inside the order transaction | **Yes** after gate |
| **`web_ordering`** (new) | configurable | **None**: `placeWebOrder` and `menu()` are not entitled | Check inside the web order transaction (`StorefrontController:1010+`, after the idempotency return) and in `menu().onlineOrdering.web`; ordering-unavailable message; never blocks tracking or existing orders | **Yes** after gate |
| `table_ordering` | configurable | `TableOrderingAvailabilityService:20` → `StorefrontController` validate 311, place 396/477, session 827, settings 1200/1397/1408, rotate 1522 | Block **new orders and new sessions** (done); **allow** hub, service requests (waiter/bill) and order-change requests on an already-open session so accepted orders can be settled (`tableSessionHub` 854, `createTableServiceRequest` 908, `createOrderChangeRequest` 894); frontend lock; `menu().tableOrderingEnabled` (L138) must combine entitlement and owner setting | **Yes** after frontend lock + tests |
| `voice_ordering` | configurable | Legacy engine only (`NativeChatbotEngine:164`) | Verify the new agent path; if it never transcribes, mark **non-selectable** (included/never advertised) | Only if the new agent transcribes |
| `analytics` | configurable | `premium:analytics` (`api.php:551`), frontend guard | Audit every summary endpoint that exposes analytics; after expiry history stays readable where appropriate (D-3) | **Yes** after audit |
| `knowledge_faqs` | configurable | `premium:knowledge_faqs` (`api.php:533`), `WorkspaceController:35-41` | Gate AI reads (`KnowledgeCapability:19`, `SearchKnowledgeTool`, `FaqSearchService`); `IndexKnowledgeSource` skips when not entitled (data kept) | **Yes** after gate |
| `menu_flyer_processing` | configurable | **None** (`api.php:444,474-475`, `SendMenuTool`, `MenuDeliveryService`) | Gate flyer upload/processing routes and AI flyer sending | **Yes** after gate |
| `broadcast` | unavailable | Payload only | Not built; never selectable, never advertised | No |
| Not in the catalog: delivery zones, website tab, custom domains, KDS/kitchen, table sessions/service requests, human takeover, web online payments, onboarding emails | — | Role checks only (`api.php:351-369,482-491`) | **Out of v1 plan scope.** They stay available to every operational restaurant and are **not** advertised as plan features (listed here so none is silently sold or withheld). Custom domains and website tab may be proposed later | No |
| Technical keys `ai_kernel`, `ai_efficient_model` | — | `getFeatureOverride` direct reads (`AgentKernelRouting:162`, `AgentKernelConversationHandler:210`) | Kept as allow-listed technical keys (§7.6); never plan features | No |

**Also required before Phase 3:** `/auth/me` returns the full entitlement map (it omits five keys today, `AuthController:390-396,500-506`), and the frontend reads `entitlements` (no check of `features.table_ordering` exists today).

**Settlement safety rule (all gated order channels):** a disabled `web_ordering` / `table_ordering` / `order_placement` blocks only *new order creation*. Completion, cancellation, kitchen flow, table bills and settlement of previously accepted orders never consult plan entitlements.

### 7.4 Usage limits (D-17)
- **`LimitCatalog`** starts **empty**. A limit key is added together with its metering, enforcement, tests and copy; plans may only carry registered limits. **Nothing is advertised as unlimited.**
- **First candidate: `ai_daily_runs`.** Existing infrastructure: `AgentUsageLimits::businessBudgetReached` counts `ai_runs` rows since the **business-local start of day** (`businesses.timezone`, default `Asia/Karachi`) against `agent.limits.business_daily_turns` (platform default 2,000; enforced at `ProcessConversationMessage:1359`; at the limit the conversation is flagged for a human and one notice per hour is sent).
- **Effective limit = `min(platform safety limit, plan limit)`** — the platform limit stays as a floor of safety.
- **To define before it may be advertised (Phase 2 gate):** exactly what counts as one unit (one `ai_runs` row — including failed or retried runs?); reset time (business-local midnight, same clock as today); the customer-facing behaviour (today's generic "assistant not available, our team will reply" text and a needs-attention flag — confirm wording per language); the owner-facing indicator (usage today and limit in the dashboard); behaviour of queued jobs at the boundary.
- Staff-seat limits are excluded until staff invitation exists.

### 7.5 Complimentary feature grants (D-14)
A grant is a row in `business_feature_grants`: `business_id`, `feature_key`, `reason` (required), `expires_at` (required), `granted_by`, `revoked_at/by`, immutable audit record. It adds an entitlement `admin_granted` **only** when layers 1-2 pass: not suspended, subscription in an entitled state (§10), the feature is implemented and not opt-in (opt-in features keep their own switch), and all its dependencies are entitled. Expiry is evaluated at read time; expired grants are inert. For PAYG, existing override semantics are untouched (a "force on" still grants nothing there).

### 7.6 Override hardening (D-15)
`SuperAdminController::updateFeatureOverride` (L1913) will: validate `feature_key` against the catalog plus an explicit allow-list (`ai_kernel`, `ai_efficient_model`); require a reason; write a `CommercialAuditService` record with actor and old/new values; keep the stored shape `metadata.feature_overrides[key] = {enabled, reason, updated_at}`. Backward compatibility: before the change, a read-only command reports existing override keys not in the catalog or allow-list (Phase 2 exit criterion) and the SuperAdmin UI is checked against that list; an unknown stored key is ignored by the resolver (unchanged) and never deleted automatically.

---

## 8. Subscription lifecycle

### 8.1 Data
- **`business_subscriptions`:** `id`, `business_id`, `plan_id`, `plan_version_id` (version for the **next** invoice), `scheduled_plan_version_id` + `scheduled_effective_period_start` (nullable), `started_at`, `trial_ends_at` (copied from the business, never edited), `anchor_day` (1..31), `timezone` (pinned), `cancel_at_period_end`, `cancelled_at`, `current_guard` (`'current'` while live; unique `(business_id, current_guard)`), timestamps. At most one current subscription per business.
- **`subscription_periods`:** `id`, `business_id`, `subscription_id`, `plan_version_id`, `starts_at`, `ends_at`, `source` (`payment | complimentary`), `subscription_payment_id` (unique when set), `reason`, `voided_at/by`, `void_reason`. Unique `(subscription_id, starts_at)`; non-overlap of non-voided periods enforced in the service under the business lock and by a Postgres-only exclusion constraint (`btree_gist`) where the extension is available (checked in Phase 0 inventory), always covered by a concurrency test.
- **`subscription_invoices`:** `id`, `invoice_number` (unique, sequential per local month from a locked counter table), `business_id`, `subscription_id`, `plan_version_id`, `plan_snapshot` json, `amount_minor`, `currency`, `kind` (`initial | renewal | reactivation`), `expected_period_start`, `issued_at`, `due_at`, `status` (`open | paid | void`), `void_reason/by/at`, `receiving_accounts_snapshot`. **Immutable:** amount, version, snapshot and dates never change; only `open → paid`, `open → void`, `paid → open` (on payment reversal, §9.3) transitions exist, each via the model with an audit record.
- **`subscription_status_transitions`:** `(business_id, sequence)` unique; `from_state`, `to_state`, `cause`, `at`; records each derived change once.

### 8.2 States (derived at read time; recorded by a job)
`covered_until` = latest of `trial_ends_at` and the end of the latest non-voided period. `grace_anchor` = `max(covered_until, subscription.started_at)`.

| State | Condition at time *t* (half-open, no gaps, no overlaps) |
|---|---|
| `trialing` | `t < trial_ends_at` and no period covers *t* |
| `active` | a non-voided period covers *t* (`starts_at ≤ t < ends_at`); flags: `invoice_open`, `payment_pending`, `cancel_at_period_end` |
| `grace` | not covered, `covered_until ≤ t < grace_anchor + grace_hours` (only when `grace_hours` is configured) |
| `expired` | not covered and `t ≥ grace_anchor + grace_hours` (or grace not configured) |
| `cancelled` | `cancelled_at` set and not covered |

A payment pending verification **does not change the state** (it must not extend access indefinitely, D-3). Pending/rejected claims never count as coverage.

### 8.3 Period arithmetic (D-5)
For a payment verified at *V* with `E = covered_until`:
`period.starts_at = max(V, E)`; `period.ends_at` = next calendar-month boundary from `starts_at` in the business timezone, anchored on `anchor_day` (clipped to the month length, recomputed from the stored anchor each time so a 31st never drifts: port of prior-art `CalendarBillingAnchor` and its tests). If `V > E` (late) the anchor **resets** to the local day of *V*; if `V ≤ E` (early or on time) the anchor is unchanged and no prepaid day is lost. The first payment during the trial starts at `trial_ends_at`; the first payment after trial expiry starts at *V*.

### 8.4 Journey and boundary table
| Case | Rule |
|---|---|
| Trial expiry at the exact boundary | `t = trial_ends_at` → not trialing (end-exclusive, contract T-2); `active` if a period starts there, else `grace`/`expired` |
| Grace after trial with no previous paid period | `grace_anchor = trial_ends_at`; grace applies (assumption A-1); plan access preserved |
| Switch after the trial has expired | `started_at` = switch time; first invoice due immediately; grace from `started_at` (A-2) |
| Renewal invoice issuance | At `period.ends_at − invoice_lead_days` (7, configurable) for the subscription's pinned version; **one open invoice per subscription** |
| Early renewal | Paid before the end: next period starts at the current end |
| Late renewal | Paid after the end: new period starts at verification; anchor resets |
| Payment pending at expiry | State follows the clock; verification later creates the period from *V* (access lost in between is not credited) |
| Cancellation at period end | No further invoices; state `cancelled` at the end; no grace after a deliberate cancellation (A-3) |
| Scheduled plan change | Takes effect for the invoice whose `expected_period_start ≥ scheduled_effective_period_start` (§8.6) |
| Archived-plan renewal | Renews on the pinned version; archive does not block renewal |
| Complimentary period | `source = complimentary`, starts at `max(now, covered_until)`; audited with reason |
| Payment reversal | §9.3 |

Boundary tests (§21) assert every row at *t − 1s*, *t*, *t + 1s*.

### 8.5 Jobs (`routes/console.php`; `onOneServer`, `withoutOverlapping`; single scheduler service per `docs/deployment/aws-mvp.md`)
| Command | Frequency | Effect | Idempotency |
|---|---|---|---|
| `subscriptions:issue-invoices` | hourly | Initial and renewal invoices inside the lead window; skips subscriptions with `cancel_at_period_end` or a scheduled model transition at that boundary | Partial unique `(subscription_id, expected_period_start)` and one-open-invoice index; subscription row lock |
| `subscriptions:reconcile` | every 5 min | Records state transitions; emits notices | `(business_id, sequence)` unique; state is derived, the job only records |
| `commercial-model:execute-due` | every 5 min | Scheduled transitions (§5.3) | Row `lock_version` + status |
| `commercial:generate-statements` (existing) | daily | **Skips monthly restaurants** | — |

### 8.6 Plan and price changes (D-7, D-13)
- New version publication changes nothing for existing subscriptions.
- **Move subscribers to a new version:** SuperAdmin action with an impact preview (count, current vs new price) and a confirmation of that count (the `PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED` pattern). `scheduled_effective_period_start` must be **≥ 30 days after the notice** and **later than the period start of any invoice already issued** — so an issued invoice is never replaced. A notice event is sent at scheduling (§13). Cancelling a schedule before it takes effect is an audited action.
- **Upgrades/downgrades** (including between plans): a SuperAdmin schedules `scheduled_plan_version_id` for the next renewal; the 30-day notice applies to **price increases**; a restaurant-requested change (via support) may use a shorter effective date if the restaurant has agreed in writing (assumption A-4). No proration, no overlapping periods, no credits.
- Entitlements always follow the version of the **period covering now**.

### 8.7 Cancellation and refunds (D-10)
- Default: `cancel_at_period_end` (SuperAdmin; or recorded from a restaurant's support request).
- Exceptional immediate cancellation: explicit SuperAdmin action with reason; coverage ends now; **no automatic money movement**.
- **Three distinct records:** a *money refund* (off-platform; `subscription_refunds` row: amount, bank reference, reason, actor, second approver) • a *payment reversal* (money never received; §9.3) • *complimentary access* (a period with no payment). None substitutes for another and each has its own audit event.

### 8.8 Legacy compatibility (D-19)
Monthly approval writes **no** `subscriptions` row. Consumers updated in Phase 4 (each with a test): `SubscriptionController::show/plans` (monthly returns real data, `billing_model: 'monthly_subscription'`), `AppShell.tsx:60,199-208` banner (reads subscription; monthly uses the new status), `Business::isTrialExpired/isTrialActive/legacyPlanHasFeature/isAiEnabled`, `CheckSubscriptionExpirationsCommand` (skip monthly), `WorkspaceService:94,105`, `SuperAdminController` plans/Business 360 (L467, L505-508), approval's `writeCompatibilitySubscription`.

---

## 9. Payments, state matrices and reconciliation

### 9.1 Recommendation: direct manual payment with SuperAdmin verification
| Approach | Verdict |
|---|---|
| 1. Direct subscription payment, manual SuperAdmin verification | **Recommended.** Matches how money arrives today (top-ups). Receiving accounts, proof storage, reference lock and audit exist; no wallet coupling |
| 2. Via the PAYG wallet | Rejected for v1 (D-4). Wallet holds customer funds (contract W-4); mixing revenue and held funds; wallet paths assert PAYG |
| 3. Payment abstraction (manual now, gateway later) | Deferred. Seams only: `collection_method` (`manual_transfer`), nullable `provider`/`provider_reference`, status machine compatible with asynchronous confirmation. No interface with one implementation |

### 9.2 Tables
**`subscription_payments`:** `id`, `business_id`, `subscription_invoice_id` (required FK), `amount_minor`, `currency`, `collection_method`, `payment_method` (from active receiving accounts), `external_reference`, `reference_key` (normalized by `ReferenceClaimLock::key`), `status` (`pending_verification | verified | rejected | reversed`), `accepted_plan_version_id`, `accepted_amount_minor`, `accepted_at`, submit/verify/reject/reverse actor+time+reason columns, `verified_amount_minor`, proof columns (disk, path, MIME, size, sha256), `idempotency_key`.

**Constraints (database-enforced; Postgres and SQLite):**
1. `UNIQUE (business_id, idempotency_key)`.
2. **Exactly one live payment per invoice:** unique partial index on `(subscription_invoice_id) WHERE status IN ('pending_verification','verified')`. A second concurrent submission for the same invoice — even with a different bank reference — violates it and is refused (`SUBSCRIPTION_PAYMENT_ALREADY_PENDING`).
3. **One open invoice per subscription:** unique partial `(subscription_id) WHERE status = 'open'`.
4. **One period per payment:** unique `subscription_periods.subscription_payment_id`.
5. `CHECK (verified_by_id IS NULL OR verified_by_id <> submitted_by_id)` (D-11).
6. `CHECK (status <> 'verified' OR verified_amount_minor = amount_minor)`.
7. Reference uniqueness: partial unique on `reference_key` for non-rejected rows, plus the cross-table check under the advisory lock (§9.4).
8. Amount must equal the invoice amount: refused at submit (`SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH`).

### 9.3 State-transition matrices

**Payment**
| From → To | Trigger | Effects (one transaction) |
|---|---|---|
| ∅ → `pending_verification` | Owner submits (invoice `open`, no live payment, amount equal, terms accepted) | Proof stored, audit |
| `pending_verification` → `verified` | A **different** SuperAdmin verifies; confirms received amount = invoice amount; reference not claimed elsewhere | Invoice `open → paid`; period created (§8.3); payment row `verified`; audit; notice |
| `pending_verification` → `rejected` | SuperAdmin with reason | Invoice stays `open`; payment no longer live; notice |
| `verified` → `reversed` | SuperAdmin with reason (money not received / entered in error) | **Period voided** (`voided_at`); invoice `paid → open` (due date unchanged, so it shows overdue); access re-derived from the remaining non-voided periods (may become `grace` or `expired` immediately); audit; notice |
| any other | — | refused (`SUBSCRIPTION_PAYMENT_INVALID_TRANSITION`) |

**Invoice**
| From → To | Trigger |
|---|---|
| ∅ → `open` | Issuance job or SuperAdmin reactivation invoice |
| `open → paid` | Payment verified |
| `open → void` | SuperAdmin with reason; only when no live payment exists (a pending payment must be rejected first) |
| `paid → open` | Payment reversal only |
| `void`, `paid` otherwise | terminal / immutable |

**Period:** created only by payment verification or a complimentary action; `voided` only by payment reversal or an audited SuperAdmin void; never edited; never overlaps.

**Entitlement after reversal:** state derived again; if the voided period covered *now* and no other coverage exists, access follows §10 immediately. **Reactivation after reversal:** a new payment for the (reopened) open invoice, or a reactivation invoice at the current pinned version if SuperAdmin voids the stale one; the period then starts at the new verification time (D-5).

### 9.4 Verification and reference rules
- **Separation of duties (D-11):** `verified_by` ≠ `submitted_by` for every payment, **including payments a SuperAdmin enters on a restaurant's behalf**; enforced in the service and by the CHECK constraint. Operationally a second authorised administrator is required; the verification screen states this and shows who submitted. There is no override flag.
- **Lock order** `business → advisory reference lock → subscription → invoice → payment` (§17). The reference lock key is the existing normalized `method:REFERENCE`; **the same reference cannot be claimed in `wallet_topups`, `subscription_payments` or open payment exceptions**; `WalletTopUpService` gets the symmetric check (a disclosed, small change to PAYG code, covered by tests).
- Verification is idempotent: verifying a verified payment returns it.

### 9.5 Reconciliation of exceptions (D-8)
`subscription_payment_exceptions`: `id`, `business_id`, `kind` (`duplicate_transfer | incorrect_amount | overpayment | underpayment | unmatched_receipt`), `amount_minor`, `reference_key`, `related_invoice_id`, `related_payment_id`, `status` (`open | resolved`), `resolution` (`refunded_off_platform | closed_no_action | applied_to_pending_invoice`), `refund_reference`, `reason`, created/resolved actor+time. An exception **never creates a period**. Resolutions: *refunded_off_platform* (bank reference required, second-admin confirmation), *closed_no_action* (reason), *applied_to_pending_invoice* (only when the exception amount equals an open invoice and the normal verify path then runs, so activation happens exactly once). The reference lock covers exception references.

### 9.6 Pricing consent
- **Signup** stores the quoted `plan_version_id` and `price_minor` shown on the pricing card and a recorded acceptance (`terms_accepted_at`, IP-less, version of the terms text).
- **Every payment submission** carries `accepted_plan_version_id` and `accepted_amount_minor`; the server compares them with the immutable invoice and refuses a mismatch (`SUBSCRIPTION_TERMS_CHANGED`). The pay dialog shows plan name, version, price, period dates and requires an explicit acceptance.
- **Price changed between signup and invoicing, or at a scheduled migration:** the invoice carries a `terms_changed` flag (version differs from the one last accepted); the dashboard and the invoice notice state the old and new terms before the Pay action is enabled; payment is impossible without accepting the displayed terms. An amount that differs from accepted terms is never charged.

---

## 10. Entitlements and access

### 10.1 `EntitlementResolver::monthly()` precedence (new branch; `payg()` and `legacy()` untouched)
1. Account not operational → `administratively_denied`
2. Unknown / unimplemented → `unavailable`
3. SuperAdmin switch-off → `administratively_denied`
4. Opt-in feature (Baileys) without switch-on → `not_purchased` (`ADMIN_OPT_IN_REQUIRED`)
5. Mandatory feature → `core` (subject to §10.3)
6. Subscription state `expired` or `cancelled` (not covered) → `subscription_inactive` (`SUBSCRIPTION_INACTIVE`)
7. Feature in the version of the covering period (or, in `trialing`/`grace`, the plan version of the subscription's latest coverage or pinned version) → `plan_included`
8. Active complimentary grant (§7.5) → `admin_granted`
9. Otherwise → `not_purchased` (`FEATURE_NOT_IN_PLAN`)

`Business::hasFeature()` delegates here, so API middleware, AI tools, queued jobs (re-check at run time), storefront checks and `/workspace` inherit it. `/auth/me` carries the full map.

### 10.2 Order and AI admission for monthly
No wallet admission check (`expiredPrepaidMayTakeAiOrders` stays PAYG-only). `isAiEnabled()` gets a monthly branch: allowed in `trialing`, `active` and `grace` when `ai_bot` is entitled. New orders are checked inside the order lock against the channel entitlement and the access state; refusal uses the existing customer-safe `ONLINE_ORDERING_PAUSED` (403) with a friendly ordering-unavailable message (public menu stays readable).

### 10.3 Access policy (D-3, final)
| Surface | trialing / active | grace | expired / cancelled |
|---|---|---|---|
| Login, dashboard, billing, payment, history | ✔ | ✔ + banner | **✔** (never a login trap) |
| Existing orders: complete, cancel, kitchen/KDS, settlement, table bills | ✔ | ✔ | **✔** |
| Human inbox (read and reply) | ✔ | ✔ | **✔** |
| Plan access ("normal purchased access") | per plan | **preserved** | — |
| AI assistant / new WhatsApp AI orders | per plan | per plan | **✘** |
| New web orders | per plan | per plan | **✘** (friendly message; menu readable) |
| New table QR orders and sessions | per plan | per plan | **✘** (open sessions can still settle) |
| New manual dashboard orders | ✔ | ✔ | **✘** |
| Historical premium data (analytics, knowledge) | per plan | per plan | read-only |
| Suspension / security restrictions | always win at every stage | | |

Enforced in Laravel on every entry point (API, public storefront, agent tools, queues), never only in React.

---

## 11. Public pricing API and signup

`GET /api/v1/public/subscription-plans`: unauthenticated, throttled, **only** `published` + `public` plans with their current version; `Cache-Control: public, max-age=300` and an `ETag` from a `plans_revision` counter bumped on every publish, archive, visibility or order change. Feature labels come from the catalog; an unavailable or non-selectable-but-included feature is listed only as "included" when truly implemented. Contract example:

```json
{ "data": { "currency": "PKR", "revision": 42, "plans": [ {
  "slug": "basic", "version": 3, "name": "Basic", "description": "…",
  "price": { "amount_minor": 500000, "currency": "PKR", "interval": "month" },
  "features": [ { "key": "order_placement", "label": "WhatsApp AI ordering" } ],
  "limits": [], "is_recommended": false, "display_order": 1 } ] } }
```

- **Signup:** `POST /auth/signup` accepts `plan_slug`; the server validates an existing, published, **public** plan (422 `PLAN_NOT_AVAILABLE` otherwise), stores `businesses.requested_subscription_plan_id`, the quoted version and the accepted price (§9.6). The price is **never taken from the client**. Private plans are SuperAdmin-assignable only. The free-text `requested_plan` stays untouched.
- **Approval** (flags permitting): one transaction creates the model row, trial, `business_subscriptions` for the confirmed plan (prefilled; SuperAdmin may change), no commission pricing, no prepaid row, **no legacy subscription**.
- **Website (D-21):** separate repo, not identified. The API above is the contract; the site links to `/signup?plan=<slug>`; cache revalidation by ETag. **Phase 6 starts by identifying that repository and its deploy pipeline**; nothing internal is blocked on it.

---

## 12. UI specification

**Restaurant (`Wallet & Billing`, monthly variant)** — `BillingModeSwitch` routes by model; the "retired" message stays for legacy only. Sections: plan card (name, version, price, state badge, plain-English line: "Paid until 24 Jan", "Free trial until 24 Dec · Rs 0 due today"); included / not-included features with the refusing layer; next invoice with receiving accounts and the Pay dialog (owner only; managers read-only; consent checkbox; proof upload; idempotency key); history of invoices, receipts and payments; other published plans with **"Request a change" opening WhatsApp/support** (D-18). Locked screens and buttons explain the reason code and link here. Plain-English copy (contract language rule).

**SuperAdmin** — plan builder at `/admin/finance?section=plans` (list with real counts, editor sheet with grouped features, disabled non-selectable entries, live pricing-card preview, publish dialog with required reason, version history with diffs and subscriber counts); restaurant finance profile "Commercial model" card (model and history, readiness list, switch and schedule dialogs, assign/schedule plan, complimentary period, cancel, invoices, payments, periods, grants); subscription payments queue (proof viewer, submitter shown, verify / reject / reverse, exceptions tab); directory column and filter by model and plan; overview with subscription revenue **kept apart** from PAYG commission and top-ups. The mock `PlansBillingPage`, `EditPlanModal`, `ChangePlanModal` fallbacks, `AddBusinessModal` hard-coded list and `MOCK_PLAN_FEATURES` are removed (D-16); their surface tests are updated.

---

## 13. Notifications (D-20)
Reuse `commercial_notification_events` / `_deliveries` and the leased-retry email transport; add `kind`s (`subscription_invoice_issued`, `subscription_due_soon` at 3 and 1 days, `subscription_grace_started`, `subscription_expired`, `subscription_payment_verified`, `subscription_payment_rejected`, `subscription_plan_change_scheduled`, `subscription_transition_blocked` (SuperAdmin)). In-app notices come from the same events (existing `BillingNotices` surface).
- **No duplicates:** dedupe key `<subject_id>:<stage>` under the existing unique `(business_id, kind, dedupe_key)`.
- **No stale sends:** each notice is **revalidated at send time** (invoice still `open`, state unchanged, payment unchanged) and dropped if outdated, as `PaygNotificationDeliveryService` already does for wallet/access notices.
- Own flag `SUBSCRIPTION_NOTICES_MODE` (`off | observe | on`); recipients are owners (and managers for read-only notices) using the existing recipient snapshot rules; copy requires approval (Phase 6). Uses a separate mode from `COMMERCIAL_PAYG_NOTIFICATIONS_MODE`.

## 14. API and reporting
### 14.1 Owner/manager (`/api/v1/billing/subscription*`; tenant + member + `role:owner,manager`; POST = owner only)
`GET /billing/subscription` • `GET …/invoices`, `…/invoices/{id}` (+ document download §15) • `GET …/payments`, `POST …/invoices/{id}/payments` (multipart proof, idempotency key, accepted version and amount) • `GET …/payments/{id}/proof` • `GET …/plans`.

### 14.2 SuperAdmin (`/api/v1/superadmin/subscription-billing/*`; `EnsureSuperAdmin` + 2FA)
Plans (list, create, show, presentation update, version draft create/update/publish, archive, preview, subscribers) • subscribers move preview/confirm/schedule/cancel • per business: assign plan, schedule plan change, complimentary period, cancel/uncancel, grants • invoices: void, reactivation invoice • payments: queue, verify, reject, reverse, enter on behalf • exceptions: list, create, resolve • refunds record • `…/businesses/{b}/commercial-model` (GET readiness, POST switch, POST/DELETE scheduled transition).

### 14.3 Public
`GET /api/v1/public/subscription-plans`.

### 14.4 Existing responses (additive)
`access.billing_mode` gains `'monthly'`; `/subscription` and `/subscription/plans` return real data for monthly; `/workspace` `plan`; `/auth/me` full entitlements. `GET /superadmin/plans` stops fabricating values (D-16). Reporting classifies orders by pin/resolver; contribution and finance overview show **subscription revenue verified in the period separately** from PAYG commission and top-ups; the wallet integrity and AI-source invariants stay.

Error codes (stable; all in the addendum): `PLAN_FEATURE_DEPENDENCY_MISSING`, `PLAN_VERSION_IMMUTABLE`, `PLAN_NOT_AVAILABLE`, `SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH`, `SUBSCRIPTION_PAYMENT_ALREADY_PENDING`, `SUBSCRIPTION_TERMS_CHANGED`, `SUBSCRIPTION_INVOICE_NOT_OPEN`, `PAYMENT_REFERENCE_ALREADY_CLAIMED`, `PAYMENT_SAME_ACTOR`, `COMMERCIAL_MODEL_NOT_READY`, `COMMERCIAL_MODEL_TRANSITION_PENDING`, `COMMERCIAL_MODEL_UNSUPPORTED_SOURCE`, `SUBSCRIPTION_INACTIVE`, `FEATURE_NOT_IN_PLAN`.

## 15. Invoice and receipt documents (D-22)
Ordinary billing **invoice** and **payment receipt**: business name, customer (restaurant) name and address on file, sequential number, issue and due dates, plan name and version, period start and end (local), amount in PKR, payment method and reference (receipt), status. Generated from the immutable invoice snapshot with the existing PDF pipeline (`dompdf`, private disk, queued, recoverable). **No tax fields, rate or registration number** are printed or stored; the document title is "Invoice" / "Payment receipt" and carries no statutory wording. A line "Tax treatment to be confirmed" is **not** printed. Tax requirements are an external dependency (§24); adding them later is an additive snapshot version.

## 16. Database changes (all additive; each migration with an exact `down()`)
| Change | Why | Simpler alternative rejected because |
|---|---|---|
| `business_commercial_models` | Model history | The existing table is immutable and PAYG-only |
| `business_commercial_model_transitions` | Scheduled switches, revalidated | A flag on the history row would make history mutable |
| `restaurant_orders.commercial_model` (nullable) + index | The order's agreement | Inference alone is ambiguous after a switch |
| `subscription_plans`, `subscription_plan_versions` | Dynamic, immutable plans | `plans` is legacy, decimal and fabricated |
| `business_subscriptions`, `subscription_periods`, `subscription_status_transitions` | Lifecycle and coverage | Compatibility `subscriptions` lacks tenant scope and has decimal amounts |
| `subscription_invoices`, `subscription_invoice_counters` | Immutable billing record; sequential numbers | — |
| `subscription_payments`, `subscription_payment_exceptions`, `subscription_refunds` | Manual payments and reconciliation | `commercial_payments` is statement-bound and scheduled for removal |
| `business_feature_grants` | Complimentary grants | Using `feature_overrides` has no expiry or audit |
| `businesses.requested_subscription_plan_id`, quoted version, `terms_accepted_at` (nullable) | Validated signup plan and consent | `requested_plan` is free text with legacy meaning |
| Postgres exclusion constraint on periods (if `btree_gist` available) | Hard no-overlap | Service check alone is not DB-enforced |

All money columns are `bigint` paisa; `CommercialMoney` is reused; JSON validated against the catalogs; tenant-owned models use `BelongsToBusiness` and services pass `business_id` explicitly.

## 17. Lock order and concurrency review

**Existing lock graph (verified):**
- Order creation (4 sites): **business** → (insert order) → wallet row → reservation row (`RestaurantOrderService:81,437`; `StorefrontController:475,1010`; `WalletService::execute`).
- Order completion/cancel: **order** → (process: order again, entry) → wallet → reservation. It takes **no business lock**.
- Commission refund: **business → order → wallet** (`CommissionRefundService:78,82`).
- Top-up submit: **business → reference advisory lock** (`WalletTopUpService:86,99`). Verify/reverse: top-up row → wallet → (same top-up row).
- Add-on purchase: business → wallet. Approval and `switchToPrepaid`: business. Access lifecycle: state row taken after any business/wallet lock.

No existing cycle: business precedes order, order precedes wallet, and nothing takes order → business.

**Proposed order for new code (never reversed):** `business → reference advisory lock → subscription → invoice → payment → order → wallet → reservation / top-up → lifecycle state`.
- **Subscription payment paths never touch order or wallet rows in v1** (D-4), so they cannot form a cycle with PAYG paths; they extend the chain only after `business`.
- Verify/reverse by payment id: read the business id without a lock, then lock in order and **re-read and re-validate** under the locks.
- **Model switch** locks `business` first, then the wallet row for the readiness read (`business → wallet` matches creation and add-on purchase). It takes no order or top-up row locks.
- **Why serialization holds:** every hold-creating path takes the business lock first, so no new hold or top-up submission can appear during a switch; completion takes only the order lock but a switch is blocked while any order is in progress, and the order pin makes a late billing job independent of the current model.
- Reversal of an old verified top-up during a switch (top-up → wallet, no business) cannot deadlock with the switch (business → wallet); it can only make the wallet negative afterward, which raises the existing incident and does not gate monthly access.
- **Gate:** the lock graph is encoded in a test helper that records lock acquisition order in Postgres (`pg_locks` snapshots at barriers) and a set of deadlock-hunting concurrency tests (§20). Any new lock must be added to this document in the same PR.

## 18. Security and financial safeguards
Tenant isolation: explicit `business_id` on every query, 404 for another tenant's id, private disk for proofs streamed after authorization, public endpoint exposes published public data only. Authorization: owner submits and pays, owner/manager read, operator none, SuperAdmin + 2FA for every write; submitter ≠ verifier. Immutability at the model layer for versions, invoices (except the three allowed transitions), periods (except void), transitions, history; corrections are new rows. Every money, plan, model and entitlement action records actor, reason and old/new values. No double charge by pin + uniques + explicit checks + the invariant test (§20). Flags off ⇒ no monthly record can be created and PAYG is byte-identical.

## 19. Rollout controls, migration and rollback

### 19.1 Five independent controls (`config/commercial_billing.php`; each wired into `deploy-backend-aws.yml` `PROD_*` validation and the launch checklist)
| Control | Env | Default | Governs | Does **not** govern |
|---|---|---|---|---|
| New monthly onboarding | `COMMERCIAL_MONTHLY_ONBOARDING_ENABLED` | false | approval onto monthly; default model for new restaurants | Anything for existing monthly restaurants |
| Plan publication / public availability | `SUBSCRIPTION_PLAN_PUBLICATION_ENABLED` | false | publish action; public endpoint returns plans (else `plans: []`) | Existing subscriptions on already-published versions |
| Model transitions | `COMMERCIAL_MODEL_TRANSITIONS_ENABLED` | false | switch and schedule endpoints; the executor still runs already-scheduled rows only if enabled and otherwise leaves them `scheduled` | Servicing |
| Existing-subscription servicing | `SUBSCRIPTION_SERVICING_ENABLED` | false until Phase 3 enablement, then **true permanently** | invoice issuance, reconcile job. Owner payment submission, SuperAdmin verification and entitlement derivation are **never flag-gated** once any monthly record exists | Onboarding |
| Notifications | `SUBSCRIPTION_NOTICES_MODE` | off | delivery of subscription notices | Everything financial |

**Hard rule:** turning onboarding (or publication, or transitions) off never prevents an existing customer from renewing, paying, or keeping purchased entitlements. A startup health check logs critical and raises a SuperAdmin alert if `SUBSCRIPTION_SERVICING_ENABLED` is false while any monthly subscription exists.

### 19.2 Migration
Additive migrations only, no backfill, no destructive operation. Each migration is validated (apply → rollback → re-apply) on disposable Postgres (`PostgresBillingMigrationRollbackTest` pattern) and on a uniquely named SQLite file, never `backend/database/database.sqlite` (`docs/LOCAL_DATABASE_SAFETY.md`). `migrate --pretend` reviewed in the deploy dry run. Backups per the launch checklist. Production inventory (§22 / SQL file) runs before Phase 3 under separate approval; development needs no production credentials.

### 19.3 Rollback after monthly records exist
- **The older binary cannot safely process monthly data:** it would treat a monthly restaurant as non-prepaid (weekly lockout, weekly statement eligibility, legacy plan features).
- **Rollback floor:** the **Phase 1 release** is the minimum binary once any monthly row exists. Phase 1 already contains the model-aware checks and a **degraded-but-safe monthly mode**: monthly restaurants keep dashboard and storefront access, all implemented features stay allowed, no commission/hold/statement/wallet behaviour applies, and no monthly feature is enforced. Rolling back from Phase 3+ to Phase 1 therefore never locks anyone out or charges anyone; it only pauses plan enforcement, invoicing and verification screens.
- **Procedure:** (1) set servicing and onboarding flags per the cause; (2) roll back the ECS task definition only to an image ≥ the floor (the deploy workflow records the floor and refuses lower images while `business_commercial_models` has a monthly row — checked by `subscriptions:assert-rollback-safe`); (3) if the defect is in Phase 1 itself, **roll forward** with a hotfix; (4) data is never deleted; wrong charges are fixed by reversal, void or complimentary period.
- **Schema rollback** only while the new tables are empty (`migrate:rollback`), after export of any rows; otherwise tables stay (older code ignores them).
- Phase 1 ships first and bakes in production with flags off before any monthly record can exist.

## 20. Testing and release gates
- **Unit:** calendar anchor (28–31-day months, 31st anchor, timezone pin, DST zones), period arithmetic for early/on-time/late, invoice numbering, plan validation, resolver precedence (every row of §10.1), historical resolver rules (§4.2).
- **Feature (SQLite, CI):** plans (publish, immutability, archive, delete refusal, real counts), public endpoint (only published public; ETag changes), signup validation and consent, approval provisioning per model, invoice issuance and idempotent reruns, payment lifecycle and matrices (§9.3), exceptions, consent mismatch, separation of duties (same actor refused; SuperAdmin-entered payments need a second admin), state boundaries at *t−1s/t/t+1s* for every row of §8.4, transitions both directions with every blocker, scheduled transitions (revalidation, block, cancel, supersede, no renewal invoice at the same boundary), access matrix §10.3 on **every surface** (API `premium:`, storefront web, table incl. open sessions, WhatsApp inbound, AI tools, queued jobs re-check, manual dashboard orders), tenant isolation (404), role matrix (owner, manager, operator, outsider, SuperAdmin, SuperAdmin without 2FA), audit records, notices (no duplicates, stale dropped), documents.
- **Invariants (every phase):** monthly-pinned orders have no wallet row, charged entry or statement item; PAYG commission, holds, refunds unchanged; `test_invariant_the_wallet_ledger_has_no_ai_source_type`; no `business_billing_modes` direct reader remains outside the shared scope (surface test).
- **PostgreSQL concurrency — mandatory release gate** (`scripts/disposable-pg-test.sh`, results pasted in each PR; CI stays SQLite, so this gate is manual and recorded, and a CI job for `phpunit.pgsql.xml` is proposed in Phase 1): parallel verify of one payment; two payments for one invoice with different references; the same bank reference as top-up, subscription payment and exception at once; submit racing reverse; double invoice job; renewal racing cancel; publish racing assignment; model switch racing order creation, completion and billing job; scheduled transition racing an immediate switch; deadlock hunt over the full lock chain (§17) with randomized interleavings; reversal of a top-up racing a switch.
- **Regression:** full Laravel suite incl. Phase 1–10 billing tests, `PaygLifecycleIntegrationTest`, wallet/PAYG suites, storefront/table/WhatsApp/agent suites; frontend Vitest (surface tests updated) and `tsc`; monthly journey added to `frontend/e2e/phase10-billing-release.spec.ts`.
- **Environment:** no production credentials or write access are needed; all tests use disposable databases.

## 21. Acceptance criteria
1. Flags off: every existing test passes unchanged; no plan, subscription, invoice, payment or model row can be created; PAYG responses are unchanged except for additive fields.
2. The resolver proof obligations of §4.2 pass, including the production audit with zero mismatches (separately approved run).
3. A switch (either direction) never changes the treatment of any order created before it; no order is charged twice; monthly orders create no hold, debit, charged entry or statement item.
4. One current model per restaurant per instant; one current subscription; one open invoice; one live payment per invoice; one period per payment; no overlapping periods; all enforced in the database and proven under concurrency on Postgres.
5. State derivation has no gaps or overlaps at every boundary in §8.4; a pending payment never extends access.
6. Submitter ≠ verifier for every payment including SuperAdmin-entered ones.
7. A payment reversal voids the period, reopens the invoice and re-derives access immediately; reactivation starts a new month from verification.
8. Price consent: a payment whose accepted version/amount differs from the invoice is refused; a changed price is displayed before payment.
9. Published versions and issued invoices are never modified; moving subscribers needs ≥ 30 days and never alters an issued invoice.
10. Each configurable feature is selectable only after its enforcement is complete (§7.3); disabled web/table/WhatsApp ordering blocks new orders on every path, direct API and old links, while accepted orders can still be completed, cancelled and settled.
11. The §10.3 policy holds on every surface; login, billing, payment, history, existing-order handling and the human inbox always work; suspension always wins.
12. Disabling onboarding, publication or transitions never stops servicing; rollback to the floor binary is safe (§19.3).
13. Every money, plan, model, grant and entitlement action is audited with actor, reason and old/new values.
14. No fabricated price, count or date remains in any API or screen; no tax data is invented.

## 22. Phased implementation plan (each phase ships with new flags off and the full regression suite green)
| Phase | Scope | Measurable exit criteria |
|---|---|---|
| **0 — Approvals and inventory** | Written approval of this spec and the addendum; read-only production inventory (SQL file) executed under separate approval; identify the marketing-site repo | Inventory report filed; zero ambiguous orders; list of any existing overrides outside the catalog; `btree_gist` availability recorded |
| **1 — Model foundation (no behaviour change)** | `business_commercial_models`, `modelFor`/`isMonthly`/`isLegacyWeekly`, redefined `isPrepaid`, migration of all direct readers (§2.3), order pin on the four creation sites, resolver, pin-based `CommercialOrderBillingService` and `RestaurantOrderService` branches, weekly generator and expiry-command exclusions, monthly degraded-safe access (§19.3), flags and deploy wiring, `orders:audit-commercial-model`, PG CI job proposal | Existing suites 100% green (counts recorded); resolver equivalence and switch-invariance tests green on SQLite **and** Postgres; surface test finds zero direct readers; audit command reports 0 mismatches on seeded fixtures; migration apply/rollback/re-apply verified; PAYG E2E unchanged |
| **2 — Catalog and plans** | Catalog metadata + `web_ordering`; enforcement gaps closed per feature; override hardening; plan tables, admin API, platform audit; public endpoint; signup validation and consent; `LimitCatalog` (empty) | Per feature: gap tests green before `plan_selectable` flips; public endpoint contract test; ETag changes on publish; no fabricated values; override command report reviewed |
| **3 — Subscriptions** | Subscriptions, periods, invoices, payments, exceptions, transitions table, calendar anchor port, jobs, `monthly()` resolver branch, access policy, notices events, documents | All §20 unit/feature suites green; **all Postgres concurrency scenarios green with recorded output**; boundary matrix green; invariant suite green |
| **4 — Onboarding and switching** | Approval provisioning per model, default-model control, immediate and scheduled transitions, grants, wallet read-only behaviour, legacy-consumer updates (§8.8) | Transition tests both directions with every blocker; scheduled-transition tests; legacy-consumer tests; staging pilot with one restaurant |
| **5 — UI** | SuperAdmin plan builder/preview/payments queue/model card; restaurant subscription page; feature-lock messages; removal of mock and hard-coded plan data | Vitest + `tsc` + build green; surface tests updated; screenshots 1280/390; a11y assertions; no hard-coded plan data remains |
| **6 — Notices, E2E, integration, release** | Notices copy/flags, monthly E2E journey, public-site integration after repo identification, pilot, production flag decisions | E2E green; notices dedupe/stale tests green; signed release checklist; separate written approval for each production flag |

### 22.1 Proposed Phase 1 scope for approval (precise)
**In scope:**
1. Migrations (additive): `business_commercial_models`, `restaurant_orders.commercial_model` (+ index). `business_commercial_model_transitions` deferred to Phase 4.
2. `BillingModeService`: `modelFor`, `isMonthly`, `isLegacyWeekly`, model-aware `isPrepaid`; shared query scope for model membership.
3. Replace all direct `business_billing_modes` readers listed in §2.3 and the statement/expiry commands' filters.
4. `OrderCommercialModelResolver` and its use in `CommercialOrderBillingService` (L116, L169) and `RestaurantOrderService` (L386, L413); pin write at the four creation sites.
5. Explicit-model rewrite of the negative checks in Appendix A that gate access/entitlement/statements, with monthly mapped to the degraded-safe behaviour of §19.3 (open access, no enforcement, no billing).
6. Config flags (all default off) and `deploy-backend-aws.yml` validation; `subscriptions:assert-rollback-safe` skeleton.
7. `orders:audit-commercial-model` (read-only) and the surface test.
8. Tests: resolver equivalence, switch invariance via direct history-row fixtures (no public way to create a monthly row yet), property test, lock-order fixture, Postgres runs.
9. Contract addendum merged into `BILLING_POLICY_CONTRACT_V1.md`.

**Out of scope for Phase 1:** plans, subscriptions, payments, UI, any endpoint that creates a monthly record, notifications, public API. After Phase 1 no code path can create a monthly model row.

## 23. Assumptions to confirm (listed so they are not decided silently)
- **A-1** Grace (3 days) also follows trial expiry when no paid period exists.
- **A-2** For a switch after trial expiry, grace starts at the switch (first invoice due immediately).
- **A-3** A deliberately cancelled subscription gets no grace after its paid end.
- **A-4** A restaurant-requested plan change recorded via support may take effect at its next renewal without the 30-day notice (the notice applies to price changes imposed by OrderPilot).
- **A-5** Due-soon reminders at 3 and 1 days before `due_at`.
- **A-6** The `legacy_weekly → monthly` path is unsupported in v1.

## 24. Remaining blockers and external dependencies
| # | Item | Blocks |
|---|---|---|
| X-1 | Approval of this spec and the addendum, including A-1..A-6 | Phase 1 start |
| X-2 | Separately approved execution of the read-only production inventory | Phase 3 start (not Phase 1) |
| X-3 | Identify the marketing-website repository, owner and deploy pipeline | Phase 6 integration only |
| X-4 | Tax / FBR requirements for statutory invoices | Tax fields only; v1 documents carry none |
| X-5 | Approved copy for notices (English/Urdu) and the AI-limit customer message | Phase 6; Phase 2 for the AI limit |
| X-6 | Decision to merge, close or rescope branch `refactor/remove-legacy-weekly-billing-backend`; this feature does not depend on `commercial_payments` | None (independent) |
| X-7 | Missing PAYG master plan file named in the contract (cannot verify its decisions) | None |
| X-8 | A CI job running the Postgres suites (currently manual, recorded in PRs) | Recommended in Phase 1 |

## Appendix A — billing-mode call sites to audit (`develop`; file:line)
- **Direct `business_billing_modes` readers (stale after a switch; must move to the shared scope):** `CheckSubscriptionExpirationsCommand:22`; `CommercialGenerateStatementsCommand:33`; `CommercialPaygReadinessCommand:21`; `CommercialReconcileAccessLifecycleCommand:31`; `PrepaidAdminReadService:110,236,273,323,370`; `PaygNotificationProcessor:45,63`; `BusinessWalletAdminController:32`.
- **Core:** `BillingModeService.php:45,56,64,76,82,99,161-224`; `Models/BusinessBillingMode.php`.
- **Order commission / wallet:** `RestaurantOrderService.php:386,413`; `CommercialOrderBillingService.php:56,116,169`; `Wallet/WalletOrderLifecycle.php:88`; `Wallet/WalletTopUpService.php:96,156`; `Payg/PaygPricingResolver.php:202`; `CommercialPricingVersionService.php:147,167`; `Contribution/RestaurantContributionService.php:84,99,136,189`.
- **Statements / weekly:** `CommercialStatementService.php:52,106,260`; `CommercialPaymentService.php:55,135`.
- **Entitlements:** `EntitlementResolver.php:87-94`; `AddonPurchaseService.php:67`; `EntitlementController.php:35`; `EntitlementAdminController.php:34`; `SubscriptionController.php:31-107`; `WorkspaceService.php:94,105`.
- **Trial / login / access:** `Business.php:72-74,92,149,373`; `BusinessAccessPolicy.php:77-264`; `CommercialAccessLifecycle.php:92,154`; `AiOrderStatusResolver.php:39`; `AuthService.php:284`.
- **Notifications (PAYG-only; keep):** `PaygNotificationProcessor.php:45,63`; `PaygNotificationDeliveryService.php:181`; `TrialNoticeDetector.php:57`; `WalletNoticeDetector.php:86`; `MetaAllowanceNoticeDetector.php:325`.
- **Admin reads:** `CommercialAdminReadService.php:329`; `CommercialReadService.php:424`; `CommercialBillingAdminController.php:118-377`; `BillingSummaryController.php:49,57`.
- **Approval:** `BusinessApprovalService.php:62,82`; `CommercialPricingProvisioner.php:118`.
- **Frontend:** `types/index.ts:781`; `AppShell.tsx:62`; `BillingModeSwitch.tsx:44`; `subscription.api.ts:18`; `workspace.api.ts:89`; `billingSummaryApi.ts:75`; `PaygBillingOverview.tsx:103,177,228`; admin `prepaidAdminApi.ts:75,142,196`, `commercialBillingAdminApi.ts:37,409`, `RestaurantWalletTab.tsx:19,183`, `RestaurantFinanceProfile.tsx:200,246`, `RestaurantBillingSections.tsx:348,403`, `CommercialOrderDrawer.tsx:25`.

## Appendix B — prior-art reuse (`integration/dual-billing-ai-sync`; not merged)
| Component | Use |
|---|---|
| `CalendarBillingAnchor` + clipping/DST tests | **Port** |
| `SubscriptionPlanVersion` immutability + version service | **Adapt** (catalog keys; model-level supersede; no decimal `plans` write) |
| `business_subscriptions.current_guard` | **Adapt** |
| `SubscriptionInvoice` immutability hook and idempotent issue | **Adapt** (sequential numbers; `expected_period_start`) |
| Lifecycle state machine | **Design only** (derived state; `expired` added) |
| Renewal/lifecycle commands (lock, cursor batches) | **Adapt** |
| `ProvisionSubscriptionPlanVersionsCommand` | **Optional port** |
| Late-payment re-anchoring with supersede | **Replaced** by `starts_at = max(V, covered_until)` (§8.3) |
| Subscription payments + allocations, audit service, billing contracts, classifier/backfill, access policy | **Not reused** |
| Frontend plan/owner screens | **Reference only** |
| Tests (~255 methods) | Mine for cases; **no Postgres concurrency tests existed** |

## Appendix C — documentation discrepancies to fix with this work
Contract C-1 (channels now configurable); D1/C-2 (non-wallet orders priced at completion); `routes/console.php` comment (statements finalized daily); `WalletOrderLifecycle` docblock (wired in); contract header's missing PAYG master plan; `FeatureCatalog` label for `order_placement`; `MEMORY/BILLING_BYOK_ARCHITECTURE.md` (weekly described as current).

---

## 25. Owner approval record and phase corrections (2026-12-09)

The owner approved this specification and the contract addendum (now section 17 of `docs/billing/BILLING_POLICY_CONTRACT_V1.md`) subject to the corrections below, and authorised **Phase 1 only**. This section is the single place where those approvals and open corrections are tracked; where it differs from an earlier section it governs.

### 25.1 Approved assumptions A-1..A-6, with the owner's clarifications

| # | Approved as |
|---|---|
| A-1 | Three-day grace period after trial expiry. |
| A-2 | Grace starts at a PAYG-to-monthly transition made after trial expiry. **Repeated billing-model switching must never grant repeated free-access periods** (design consequence for Phase 4: grace from a transition is granted at most once per restaurant, recorded on the model history, and a later switch back and forth never renews it). |
| A-3 | No grace after a deliberate cancellation. |
| A-4 | Shorter notice for a customer-requested plan change, provided explicit customer consent is recorded. |
| A-5 | Payment reminders three days and one day before the payment is due. |
| A-6 | Direct legacy-weekly to monthly transitions are excluded from v1 (`COMMERCIAL_MODEL_UNSUPPORTED_SOURCE`). |

### 25.2 Corrections by phase

| Phase | Correction | Status |
|---|---|---|
| 1 | `modelFor(now)` preserves the real `isPrepaid` behaviour, including effective dates (a prepaid row counts now whatever its `effective_from`) | **Done**, tested (`CommercialModelResolutionTest`) |
| 1 | Historical order resolution detects *all* contradictory financial evidence (reservation, wallet transaction, fee-record exclusion reasons, statement item, subscription exclusion, and a pin that disagrees with any of them) | **Done**, tested (`OrderCommercialModelTest`) |
| 1 | Missing or invalid model data never produces a charge | **Done**, tested |
| 1 | Rollback compatibility preserves suspension, approval, security restrictions, technical availability, explicit switch-off and opt-in requirements, and is not a customer access policy | **Done**, tested (`MonthlyCompatibilityModeTest`); wording in contract MR-3 |
| 1 | PostgreSQL financial integration tests are a mandatory CI gate | **Done as a workflow job** (`backend-postgres-financial`); marking it a *required* status check is a repository setting only the owner can change |
| 1 | The shared scope and the single-restaurant resolver give identical results | **Done**, tested on SQLite and PostgreSQL |
| Inventory | Fail-fast or savepoint execution; errors captured next to results; reviewed against the real schema; validated on a disposable database; no customer-identifying free text; not run on production without separate approval | **Done and validated on a disposable PostgreSQL 16** (45 queries, 0 errors; one deliberately broken query produced exactly one error line while 44 others returned). Not run anywhere else |
| 2 | Distinguish and align five feature classes across spec and contract: **mandatory**, **implemented but not yet selectable**, **configurable**, **admin opt-in**, **unavailable**. An unavailable feature is never included in a plan or advertised as operational | Open (Phase 2) |
| 3 | Payment reversal when a later renewal invoice already exists: reopening the paid invoice would violate the one-open-invoice rule; define the audited resolution for historical and current reversals | Done: the reversed invoice reopens with its original terms; an unpaid later invoice is voided by the system, a later paid one stays paid, a later one with a pending payment blocks the reversal; see `docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md` |
| 3 | Legacy commercial payments (`commercial_payments`) join the duplicate bank-reference protection until that subsystem is decommissioned | Open (Phase 3) |
| 3 | A payment-exception resolution can never reuse a consumed bank transfer | Open (Phase 3) |
| 3 | Invoice snapshots keep the correct customer and business details; receipts show the actually activated period, including for late payments | Open (Phase 3) |
| 4 | A scheduled transition must not block itself in its own readiness check | Open (Phase 4) |
| 4 | Safe handling of a blocked scheduled transition when the subscription has ended and no renewal invoice was generated | Open (Phase 4) |

### 25.3 Monthly notification and document matrix (Phase 5; copy for separate approval)

Existing outbox, retries, deduplication and stale-notice protection are retained unchanged. The monthly matrix must explicitly contain:

| Event | Notes |
|---|---|
| Account approval and trial activation | monthly restaurants only |
| Initial subscription invoice | with downloadable invoice and an authenticated link to the billing page |
| Renewal invoice | same |
| Upcoming payment reminders | 3 days and 1 day before due (A-5) |
| Payment submitted / verified / rejected | verified includes a downloadable receipt |
| Grace period started | A-1 / A-2 |
| Subscription expired | |
| Subscription reactivated | |
| Plan change scheduled and activated | |
| Subscription cancellation | A-3 |

Rules: **no cross-model notifications** (a PAYG restaurant never receives a monthly subscription notice and a monthly restaurant never receives a PAYG wallet notice; enforced where each notice is generated and again at send time by revalidating the model); downloadable invoices and payment receipts; invoice e-mails carry an authenticated link to the billing page; English and Urdu copy is prepared and approved separately **before** delivery is enabled (`notices_mode` stays `off`); **no statutory tax claims and no invented tax details** on any document (contract MD-1, MD-2).

### 25.4 Phase 1 scope and status

Authorised and delivered in Phase 1: additive history and pin migrations; central explicit model resolution; shared current-model query scope; migration of every affected direct reader; historical order resolution; pinning on all four production creation paths plus a model-level safety net; explicit weekly, PAYG and monthly checks; safe compatibility behaviour; five default-off controls and deployment wiring; read-only audit command; rollback-protection command; automated tests and a PostgreSQL CI gate; the contract update. **Not authorised and not built:** any monthly customer-creation endpoint, subscription payment, plan builder, frontend work or public pricing integration. The legacy weekly backend is untouched.

### 25.5 Phase 1 closure findings (2026-12-09)
- **Baseline.** On the exact `origin/develop` commit `5f63a211` in a CI-equivalent environment (`.env.example`): 3218 passed, 0 failed. The six failures seen earlier were caused only by the developer's local `.env` (`COMMERCIAL_PREPAID_BILLING_ENABLED=true` breaks the two flag-default tests; `BAILEYS_GATEWAY_URL=http://127.0.0.1:3011` instead of the `:3001` the tests assume breaks the four WhatsApp and flyer tests). No test or product code was changed for them.
- **Immutability** is now enforced by database triggers as well as model events (contract MR-6); wallet monitoring follows the wallet (MR-7); migration rollbacks refuse over monthly data.

### 25.6 Purchased add-ons when a restaurant switches to monthly (resolved design; confirm at Phase 4 approval)
Contract MT-10 is the rule. In short: running purchased add-on periods are honoured to their end date, never terminated or refunded by the switch, never renewed or re-sold afterwards, never double-charged against the plan, shown to the SuperAdmin as an informational item that must be acknowledged, and any refund is a separate audited human decision. The monthly entitlement resolver therefore unions the plan version with running add-on periods; Phase 4 may not enable switching before that union and its tests exist.


## 25.7 Phase 3 review and closure requirements (owner, Phase 3 review)

Phase 3 was accepted for continued development subject to the following. Status is tracked in the Phase 4 completion report.

| Item | Requirement | Status |
|---|---|---|
| Reversal | The Phase 3 "stand-in invoice" (an unrelated open invoice standing in for a reversed paid invoice) is **rejected**. Reversed payments are never collected revenue; obligations stay accurate; purchased terms are immutable; an unrelated invoice never silently replaces an obligation; pricing consent stays valid; the plan-version pointer is derived from authoritative records, never blindly rolled back. Explicit scenarios are defined in `docs/billing/SUBSCRIPTION_REVERSAL_SCENARIOS.md` | Phase 3 closure |
| Payment after cancellation | Funds for a subscription that can no longer be activated automatically create an audited payment exception; no indefinite pending state; manual reconciliation and two-person refund approval are preserved | Phase 3 closure |
| Integration | Real-backend browser journeys repeated on the final integrated branch; table-ordering lock, changed-terms consent, expired access and servicing-disabled mode verified in a browser; active/trialing restaurants cannot use features excluded from their plan; generated PDFs inspected visually; the activated period is exposed in the SuperAdmin payment API/UI; servicing availability is readable without a failed request; `/auth/me` entitlement cost benchmarked; lock-order verification | Phase 3 closure |

## 25.8 Phase 4 authorization and corrections (owner)

**Gate deviation (documented, not silently approved).** Section 19 and the Phase 1 authorization placed the production inventory gate *before development*. During Phases 2 and 3 development proceeded on disposable databases without the owner explicitly moving that gate; the owner has now ratified the move **for local development only**. This is not authorization to access production. The production inventory (`docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql`, checklist `docs/billing/PRODUCTION_INVENTORY_CHECKLIST.md`), the historical-order audit, the feature-override impact review (`docs/billing/PHASE2_OVERRIDE_IMPACT.md`) and rollback-readiness checks remain **mandatory before any production activation**, and no monthly customer is activated or migrated before they pass.

**Purchased PAYG add-ons (supersedes contract MT-10 (a)-(f) and section 25.6 for v1).** For v1, a billing-model transition is **blocked** (`ACTIVE_PURCHASED_ADDON`) when an active purchased add-on would lose its remaining entitlement and no approved resolution exists. The switch never silently terminates purchased access, confiscates wallet balances or refunds automatically. The "honour and union" behaviour of MT-10 is deferred until it is separately approved.

**Phase 4 scope.** Monthly-first onboarding (control `onboarding_enabled` stays off in production), controlled PAYG-to-monthly and monthly-to-PAYG transitions (new control `transitions_enabled`, off), SuperAdmin subscription controls, UI consistency for the commercial model, and tenant lifecycle/retention. Out of scope: customer migration or activation, production queries or deployment, marketing-website integration, actual subscription e-mail delivery (copy and delivery approval is a separate release gate), automatic PR merges, Phase 5.

**Pull-request organisation.** The Phase 2 closure (real-backend Plan Builder journey, accessibility fixes, `table_ordering` lock, PAYG regression matrix, override impact report) lives in PR #242 (Phase 3). PR #240 must therefore **not** be deployed independently as a complete plan-management release; the merge sequence and dependency review are performed separately.

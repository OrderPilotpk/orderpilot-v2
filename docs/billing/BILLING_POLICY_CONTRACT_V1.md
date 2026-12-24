# OrderPilot Billing Policy Contract — V1

**Status:** Phase 1 deliverable — for review. Binding product decisions are D1–D7 (plan V1.1 §21.2). Items marked **PROPOSED** need product sign-off before any rollout; items marked **PENDING SIGN-OFF** are launch hypotheses, not approved values.
**Source of truth:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` (§21 overrides older wording). Baseline: `develop` @ `2e81c9ee76467925e72cc6efbb81e023aebda8a2`, evidence in `docs/billing/PHASE_0_BASELINE.md`.
**Executable form:** `backend/tests/Feature/Phase1/BillingBaselineCharacterizationTest.php` (what the code does today) and `backend/tests/Feature/Phase1/BillingContractTargetSpecTest.php` (what this contract requires; skipped until built). §16 maps each rule to its tests.

Language rule for every customer-facing string derived from this contract: plain English (Urdu-ready), never internal names such as `prepaid_payg`, `basis_points`, `idempotency`.

---

## 1. Terms and units

| Term | Meaning |
|---|---|
| Minor unit | Paisa. All wallet, commission and add-on amounts are **integer paisa** (`*_minor`). No floats. Provider source costs (AI USD, FX, Meta) use decimal strings and are converted once, at a recorded FX snapshot. |
| Rounding | `round_half_up(value_minor × rate_bps / 10000)` — today's `CommercialMoney::multiplyBasisPoints` (`intdiv(x·bps + 5000, 10000)`). Kept. |
| Available funds | `balance_minor − reserved_minor` of `business_wallets`. Pending top-ups are never funds. |
| Order creation | The successful server-side transaction that inserts a `restaurant_orders` row (today `RestaurantOrderService::createFromCart`, and the storefront/dashboard creators). **Not** restaurant confirmation/acceptance. (D1) |
| Trial instant | `approved_at` — the single moment a pending business becomes approved. |
| PAYG cohort | Businesses whose `business_billing_modes.mode = prepaid` (product name "Pay as you go"). |
| Legacy cohorts | Weekly-statement businesses; legacy AI-budget/statement records; legacy `subscriptions`/`plans`. Their history is never rewritten. |

## 2. Account state model

State is **multidimensional**; one display label is derived from it and is never accounting truth.

| Dimension | Values | Source of truth (today → target) |
|---|---|---|
| approval | pending · approved · rejected · archived | `businesses.approval_status` |
| operational | active · manually_suspended | `businesses.is_active` (+ suspension metadata) |
| trial | not_started · active · ended | `trial_ends_at` today → `trial_started_at` + `trial_ends_at`, both written once at approval (Phase 2) |
| funding | funded · insufficient · negative | wallet summary vs. the **exact fee of the next order** (Phase 3); never "cap" based |
| commercial_access | healthy · grace · paused | **`CommercialAccessLifecycle` (Phase 7, §11a)**: durable state + immutable transitions; default **off** |
| entitlement (per feature) | core · trial · paid_addon · not_purchased · administratively_denied · unavailable | **`EntitlementResolver` (Phase 6, §5a)**; `Business::hasFeature()` delegates to it |
| whatsapp_budget | within_allowance · billable · near_cap · blocked_by_limit · direct_billed · unknown | none today → Phase 5 |

**Precedence (highest first):** (1) security / approval / manual suspension / explicit admin prohibition → (2) trial entitlement, only for capabilities that really work → (3) active paid add-on → (4) core → (5) `NOT_PURCHASED` / `UNAVAILABLE` / `ACCESS_PAUSED` with an actionable message. A top-up never overrides (1).

Display labels (derived): *Waiting for approval*, *On free trial (N days left)*, *Active*, *Top up to resume new AI orders*, *Paused*, *Suspended*.

## 3. Trial contract (D3)

- T-1 Signup starts nothing: no trial, no pricing, no wallet, no subscription charge. *(today: holds — characterized)*
- T-2 The trial starts at the approval instant and lasts **exactly 14 days**; end is exclusive (`now >= trial_ends_at` ⇒ ended). Stored in UTC, shown in the restaurant's timezone.
- T-3 Trial dates are written **once**. No extension by any path: no endpoint, no UI, no scheduler, no repeat approval, no request parameter, no platform-setting change applied to an existing business.
- T-4 A verified top-up during the trial does not move, shorten or end the trial, does not make commission collectible, and does not buy anything.
- T-5 Trial unlock is capability-aware: features without a working backend (broadcast, voice) stay "Not available yet" even in the trial.
- T-6 Manual suspension during the trial wins over the trial.
- T-7 The trial-length platform setting (`PlatformSettingsService::getTrialDays`, 0..365) **must not** govern new PAYG approvals. **Implemented (Phase 2):** PAYG approvals and direct creations use the constant `BusinessApprovalService::PAYG_TRIAL_DAYS = 14`; the setting still governs legacy weekly approvals only.

## 4. Approval contract (D3, T03)

State machine: `pending → approved` (once) · `pending → rejected` · `approved ⇄ suspended` (via `is_active`, separate endpoint) · `* → archived`. No other transition into `approved`.

| Request | Result |
|---|---|
| Approve a `pending` business | 200. In **one** DB transaction under a row lock on the business: approval fields, `trial_started_at`, `trial_ends_at`, billing mode, the 0% trial pricing version + the post-trial version, the compatibility subscription (§5). If any part fails, nothing commits. |
| Approve a business that is not `pending` | **409 `BUSINESS_ALREADY_APPROVED`** (or `BUSINESS_NOT_PENDING` for rejected/archived). Dates, pricing, subscription unchanged. |
| Reject a business that is not `pending` | **409 `BUSINESS_NOT_PENDING`** (Phase 2): an approved business is stopped by suspension, never by rejection. |
| Re-approve a restored (archived → pending) business | Approves, but **keeps the original trial dates and pricing** (`already_priced`); a trial is never restarted. |
| `trial_days` present with any value other than 14 (incl. 0, negative) for a PAYG approval | **422** validation error on `trial_days`. The business stays `pending`. |
| Concurrent double approval | Exactly one succeeds; the other gets 409. |
| Provisioning cannot complete (e.g. no pricing source) | Approval does not commit: **409 `COMMERCIAL_PRICING_NOT_PROVISIONED`** with a plain message for the SuperAdmin (implemented in Phase 2; applies to legacy weekly approvals too, which now need a configured template). A business that is *already* half-provisioned in production is fixed by a separate, audited repair action — never by re-approval. |
| `storeBusiness` (SuperAdmin direct creation) | Same rules as approval. |

## 5. Subscription compatibility (D4)

- S-1 The legacy `subscriptions` table and records stay for now (compatibility; some UI and `Business::hasFeature` read them).
- S-2 A new PAYG approval may still write one compatibility row, but with **amount 0** and never a customer charge. It is not a price, not an invoice, and never shown as "subscription paid".
- S-3 For the PAYG cohort, `isTrialExpired()` / `isTrialActive()` **ignore subscriptions entirely** (today any active paid subscription disables expiry — `Business.php:71-73`).
- S-4 Legacy (non-PAYG) businesses keep their historical contract semantics until their cohort is migrated (Phase 10). Their rows are not rewritten to fake trial semantics.
- S-5 Core PAYG features — including the WhatsApp AI bot — must not depend on a plan/subscription after day 14. Today `Business::isAiEnabled()` calls the plan-based `hasFeature('ai_bot')`; removing or expiring the compatibility subscription would switch the bot off. The canonical entitlement (Phase 6, or an interim core list in Phase 2) must replace that dependency **before** any subscription is removed or expired. `app:check-subscription-expirations` stays unscheduled until then. **Implemented (Phase 6):** PAYG `ai_bot` is a core entitlement, and `isAiEnabled()` no longer reads the subscription record or its expiry for PAYG (§5a E-2).

## 5a. Entitlement contract (Phase 6)

- E-1 **One decision.** `EntitlementResolver` is the only entitlement decision; `Business::hasFeature()`, `BusinessAccessPolicy::featureEnabled()/premiumFeatureDenial()`, the AI tools and capabilities, queue workers, `/auth/me`, `/workspace` flags and the SuperAdmin feature table all read it. React only displays it (`entitlements` in `/workspace`, `GET /billing/entitlements`).
- E-2 **PAYG precedence:** (1) not approved/active → `administratively_denied` (account); (2) unknown or unimplemented feature → `unavailable`; (3) explicit SuperAdmin switch-off → `administratively_denied`; (4) an add-on candidate: a *sellable* SKU covers it and the trial is active → `trial`; else an active paid period whose **purchased catalog version** covers it → `paid_addon` (any SKU; a later version never adds or removes coverage of an existing period; honoured until it ends, even after sales stop or the SKU is retired); else a sellable SKU covers it → `not_purchased`; (5) otherwise `core`. A SuperAdmin force-on does not grant a sellable add-on. Plans, subscription tiers and subscription expiry are never inputs.
- E-3 **Feature catalog** (`FeatureCatalog`): core = order placement, catalog, WhatsApp inbox, Baileys and Meta Cloud connections, WhatsApp AI, analytics, knowledge, menu flyers. Add-on candidates (implemented) = table QR ordering, voice-note ordering: **core until an add-on SKU covering them is approved and sales are enabled** (product decision 2026-11-13). Unavailable = broadcast (not implemented): never enabled, not by the trial, a plan or an override, for any cohort.
- E-4 **Trial:** the immutable 14-day trial (end-exclusive at `trial_ends_at`) enables every implemented feature; it is the `trial` state only for features of a sellable add-on. It never enables an unavailable feature and never debits a wallet.
- E-5 **Add-on catalog** (`addon_catalog_versions`, append-only): SKU, version, covered features (add-on candidates only), price (integer paisa), renewal period (days), status draft/approved/retired, effective time, product approval reference. An approved version needs all of them. **Nothing is seeded; no SKU, price or period is invented** (§15.4). Recording terms is not exposed over HTTP.
- E-6 **Sellable** = `COMMERCIAL_ADDON_PURCHASES_ENABLED` (default **false**) and the latest version approved, in effect, priced > 0 and with a period. Only a sellable SKU turns its features from core into add-on features.
- E-7 **Purchase / renewal accounting** (`AddonPurchaseService`, refused with `ADDON_PURCHASES_DISABLED` while off): one paid period per call, pinned to the catalog version; the exact price is held and settled on the wallet (`source_type = addon_purchase`) under the wallet row lock, refused when available funds are below it (W-5b); `(business, idempotency_key)` unique, a repeat returns the original period; purchases of one restaurant serialized by a business row lock; a renewal starts at the current period's end (contiguous, unique per business/SKU/start); `business_addon_purchases` is immutable and names its wallet transaction. Only approved PAYG restaurants can buy, and **never during the free trial** (`ADDON_TRIAL_ACTIVE`, 409: no advance-purchase contract is approved; nothing is held, debited or changed). No automatic renewal exists.
- E-8 **No wallet effect** for trial entitlements, core features, Meta usage or any add-on that is not sellable. A paid period bought while sellable stays honoured until it ends.
- E-9 **Legacy weekly** restaurants keep their plan semantics (`Business::legacyPlanHasFeature`, S-4), reported as `core` / `not_purchased` (source `legacy_plan`) or `administratively_denied`; only an unimplemented feature changes (unavailable). No subscription row is rewritten, backfilled or migrated.
- E-10 **Billing responses:** `/subscription` reports PAYG as `billing_model: payg`, amount 0, real trial end, `plan: null`, entitlements; a legacy row with its *stored* amount; no row as `status: none` (no invented plan, price or period). `/subscription/plans` is empty for PAYG. `/workspace` `plan` is `payg` for PAYG, and `ai_disabled_reason` is `PREPAID_TOP_UP_REQUIRED` when only the wallet pauses new AI orders.

## 6. Wallet contract

- W-1 The wallet is append-only (`wallet_transactions`: credit, reservation, adjustment, debit, release, reversal). No "set balance" operation exists or will be added. Corrections are reversals/adjustments with actor, reason and the original transaction id.
- W-2 Only **verified** top-ups credit the wallet (`pending → verified/rejected`, `verified → reversed`). Verification is SuperAdmin-only, never by the submitter. Minimum top-up: current PKR 500 (`payg_pricing_settings`, env fallback `WALLET_MINIMUM_TOPUP_MINOR`), audited setting.
- W-3 Every mutation carries business id, immutable source reference, idempotency key, currency, integer amount, timestamp; is guarded by DB uniqueness and a wallet row lock (today: `wallet_tx_idempotency_unique`, `wallet_tx_source_unique`, `wallet_tx_reverses_unique`, `wallet_reservations_source_unique`, `lockForUpdate` in `WalletService::execute`). Kept.
- W-4 A top-up is **customer money held**, not OrderPilot revenue (Finance Overview already separates it — keep).
- W-5 **Negative balance (D5):** only a reversal can make the balance negative.
  - a. A **zero-amount** hold (a 0% trial order) is allowed on a negative wallet. Today `WalletService::reserve` refuses it (`0 > available`) — must change.
  - b. Any **positive** hold, add-on purchase or renewal is refused while available funds are below its exact amount.
  - c. Already-created orders, admin corrections, refunds, billing access and audit stay possible.
  - d. A negative wallet raises a SuperAdmin finance incident (Phase 7). Manual anti-fraud suspension is independent and higher precedence. **Implemented (Phase 7, §11a L-9)** while the lifecycle is observe/enforce: one uncleared incident per restaurant (partial unique index), its cause traced from the ledger (or `unresolved`), cleared when the balance is back ≥ 0, acknowledgeable while outstanding, resolvable by a SuperAdmin with a reason only after clearance; nothing is charged to recover the debt.
- W-6 The `COMMERCIAL_PREPAID_BILLING_ENABLED` flag only controls whether *new* businesses become PAYG. It never moves an existing PAYG business back to weekly billing (today: holds — `BillingModeService::isPrepaid` ignores the flag).

## 7. Commission contract (D1, D2)

- C-1 **What is charged:** completed orders whose server-set source normalizes to `whatsapp_ai`. QR (`table_qr`) and web orders are not commissioned at launch. The client can never choose the source.
- C-2 **Pin time (D1):** the pricing version and trial/paid eligibility are pinned at **order creation**, in the same transaction that creates the order and its hold. An order created at `trial_ends_at − 1s` keeps 0% even if accepted or completed later; an order created at/after `trial_ends_at` gets the paid version. Stale provisional orders are handled by existing domain expiry, never by repricing.
- C-3 **Formula (new versions, D2):** `fee_minor = round_half_up(eligible_minor × rate_bps / 10000)` where `eligible_minor = max(0, Σ item line totals − order discount)`. Delivery, taxes, tips and pass-through amounts are excluded. Examples: PKR 2,000 items + PKR 200 delivery at 5% → **PKR 100.00 (10,000 paisa)**; PKR 5,000 items → PKR 250.
- C-4 **Default rate:** 5% for new PAYG versions, admin-configurable globally, with audited per-business override (business override wins; effective dates required). **Implemented in Phase 3 behind the activation switch `COMMERCIAL_PAYG_COMMISSION_V2` (default off).** While the switch is off, the built-in terms remain the launch terms (3%, PKR 75 cap, items + delivery), so deploying activates nothing. Turning the switch on is the production activation decision: **PENDING SIGN-OFF**.
- C-5 **No per-order fee cap on new versions.** Old versions keep their cap and their items+delivery basis forever; their snapshots are immutable. **Implemented (Phase 3):** `payg_pricing_settings.max_fee_minor` is nullable (null = no maximum), and each saved terms row records `eligible_value_components`. Rows saved before Phase 3 read as items + delivery. Switching the built-in terms never refreshes an already-priced restaurant, because `PaygPricingResolver` refreshes only when a different *saved* terms row takes effect.
- C-6 **Admission (plan §5.3)** (**implemented in Phase 3**: `BusinessAccessPolicy::admissionFloorMinor()` replaces `maximumExposureMinor()`; the exact fee is held in `createFromCart` → `WalletOrderLifecycle::reserveForOrder` under the wallet lock. Since the Phase 3 review the bot's early gate is the **smallest** fee an order can cost, i.e. the minimum fee or 1 paisa, for capped and uncapped prices alike. A restaurant with PKR 30 can take an order whose exact commission is PKR 10. Caps are unchanged and still bound every fee): before an order is created, compute *that order's* exact fee from its pinned version and compare it with available funds under the wallet lock. Create order + hold atomically, or neither. No synthetic exposure such as `PHP_INT_MAX`; a missing/failed pricing lookup fails closed **for that order** with a clear reason, not for the whole account. A separate **maximum single-order value** (abuse guard, PROPOSED value) is not a commission cap.
- C-7 **Shipping rule:** cap removal, rate change and the new admission check ship together in one PR with Postgres concurrency tests. None of them may ship alone.
- C-8 **Settlement:** exactly once on completion; settle ≤ hold; a failure rolls the completion back (today: holds). Cancel/reject releases the hold.
- C-9 **Changes after creation:** no order-value edit path exists today. If one is added, the hold is resized atomically before the larger exposure commits.
- C-10 **Forward-only:** a new global rate applies to orders created after its effective time. Accepted/created orders, settled entries and historical wallet rows are never repriced. Existing negotiated rates (`payg_override`) and legacy cohorts move only by explicit, contract-aware cutover (Phase 10).
- C-11 **Activation safeguard (Phase 3 review):** switching `COMMERCIAL_PAYG_COMMISSION_V2` changes only the *built-in* terms. Those have no saved id, so no restaurant that already has a price moves, and saved terms rows are read exactly as saved. A SuperAdmin **save** of global terms is what moves restaurants on the global terms (at their next order). A save that would move any of them to a **different commission basis**, or **remove their per-order maximum**, is refused with 409 `PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED` and the impact (`affected_restaurants`, `basis_change`, `cap_removed`). It proceeds only when the request repeats exactly that `confirmed_affected_restaurants` number, so a stale or blind confirmation fails. `POST …/setup/payg-pricing/impact` previews the impact without saving. The confirmed impact is audited with the change. Overrides, trial prices and legacy prices are never counted and never move. A change of rate or minimum top-up alone on the same basis and cap keeps the existing behaviour (no confirmation).

## 8. Commission refund contract (D6)

- R-1 Who: **SuperAdmin only.** A restaurant may request a review (support path); it can never trigger a wallet credit.
- R-2 What: a **full** reversal of one settled commission debit. Partial refunds are out of scope until a separate policy is approved. Food/order principal is never refunded through this action.
- R-3 Valid reasons (enumerated, plus free text): `dispute_upheld`, `incorrect_charge`, `duplicate_charge`, `administrative_correction`.
- R-4 Effect: one `reversal` wallet transaction referencing the original debit (`wallet_tx_reverses_unique` already prevents a second one), via `WalletOrderLifecycle::reverseSettlement` → `WalletService::reverse`. The order status is **unchanged**. The order billing entry is **immutable and is NOT changed**: it keeps `billing_status = charged` and its gross `fee_amount_minor`, as the record of what was charged. The refund status is **derived** from the wallet reversal of that order's debit. Finance read models show it next to the gross: order rows (owner and SuperAdmin) carry `commission_refund` (amount, time, reversal id) and `net_fee`; the overview carries `refunded_fee` and `accrued_net_fee` beside `accrued_gross_fee`; `prepaid_wallet` carries `commissions_refunded` and a `net_commissions_collected` already net of it. Refunds are counted in the period they are posted. An audit row records actor, reason, original debit and amounts.
- R-5 Idempotent: replaying the same request returns the same result and credits nothing more. **The idempotency key is unique per restaurant across all refunds:** a key already used for one order can never refund another (409 `COMMISSION_REFUND_KEY_REUSED`). This is enforced by serializing a restaurant's refunds on its row (lock order business → order → wallet) and backed by a partial unique index on refund audit rows (`commercial_audit_refund_idempotency_unique`).
- R-6 Tenant-scoped: the order must belong to the business in the route.
- R-7 **Implemented (Phase 3):** `POST /api/v1/superadmin/commercial-billing/businesses/{business}/orders/{order}/commission-refund` with `reason_code`, `reason`, `idempotency_key` (`CommissionRefundService`). It writes one `reversal` wallet row and one `wallet_commission_refunded` audit record; audit records are now immutable (update refused). The SuperAdmin overview reports `refunded_fee` and `accrued_net_fee` next to the gross, and `prepaid_wallet.commissions_refunded`.

## 9. AI cost contract

- A-1 **No AI surcharge.** Managed AI provider cost is an OrderPilot expense inside the commission economics. No AI amount ever debits a restaurant wallet. Executable guard: `test_invariant_the_wallet_ledger_has_no_ai_source_type` (must stay green in every phase).
- A-2 The legacy managed-fee snapshot (`managed_service_fee_pkr`, `billable_ai_total_pkr`) is historical data only for the PAYG cohort; it must never be wired to the wallet or a statement for PAYG.
- A-3 Every managed call is attributed to its business (today: `ai_provider_calls.business_id` required). Unknown cost/FX stays **unresolved**, never shown as PKR 0.
- A-4 Runtime spend is currently unlimited (`authorizeManagedRuntime` always approves). Any future limit must not surprise-charge the restaurant or block safe trial use; it protects OrderPilot's cost, it is not a customer price (Phase 4/7 design).
- A-5 **Cost basis (Phase 4).** OrderPilot's AI expense is `provider_cost_pkr` of **managed** calls: provider USD price × the historical FX snapshot of the call. The retired managed fee and `billable_ai_total_pkr` are never cost or revenue. Restaurant-paid (BYOK, `business_api`) calls cost OrderPilot 0 and are only counted.
- A-6 **Every call in exactly one bucket:**
  - **resolved:** USD and PKR known. This includes `unresolved_fee`, because the unresolved part there is only the legacy fee.
  - **unconverted:** USD known, PKR not yet.
  - **unpriced:** the cost is unknown.
  - **no usage:** a genuine 0.
  - **metering incomplete:** the cost is unknown.
  - **restaurant-paid (BYOK).**
  Unknown costs are counted and flag the figures `complete: false`; they are never shown as 0. Failed calls with usage are costed. Calls are attributed to their restaurant whether or not they led to an order.
- A-7 **Period and late resolution.** A call belongs to the period of its own time (`started_at`, else `created_at`). That is also the instant its FX snapshot is chosen for, so a cost resolved later (e.g. when the FX rate is entered) lands in the call's original period. A past period's AI cost can change only while it still has unresolved calls. Re-financializing never double-counts, because the report is derived from the call rows, not from events.
- A-8 **Estimated vs invoiced (one active reconciliation per provider and period).** Per-call and per-restaurant AI costs are **estimates** (usage × price catalog × FX). A provider invoice is recorded per **provider and exact period** (`ai_provider_invoice_records`, append-only):
  - Revision 1 is the first record. Each correction is the next revision of the **same** slot. The latest revision is the active reconciliation.
  - The database enforces unique `(provider, period_start, period_end, revision)`.
  - A second record for the same slot is refused (409 `AI_PROVIDER_INVOICE_PERIOD_EXISTS`), and so is a period overlapping another period of the provider (409 `…_PERIOD_OVERLAP`). Concurrent writers are serialized per provider.
  - A correction must name the **current** record of exactly that provider and period. Another provider or period gives 422 `…_CROSS_PERIOD_CORRECTION`: there is no period-reclassification contract. An earlier revision gives 409 `…_STALE_CORRECTION`.
  - The active record is compared with the estimate for the same provider and period: invoiced, estimated, difference, and calls with unknown cost.
  - Invoices are platform-level and **not** allocated to restaurants. No per-restaurant figure is "verified" (`invoice_verified: false`).
- A-9 **Contribution (SuperAdmin only), PAYG and weekly kept apart.** Each restaurant row has a `billing_model`. An order is PAYG when it is on the wallet path (it has a wallet reservation).
  - **PAYG:** gross commission (charged entries by order completion) − commission refunded (wallet reversals by posting time) = net. Net − estimated, resolved AI cost = **contribution after estimated AI provider cost**.
  - **Weekly:** shown as accrued gross plus billing adjustments (waivers, refunds, corrections, manual, reversals; signed) recorded in the period, with `statement_reconciled: false`. Weekly fees settle through statements (statement adjustments, disputes, collections per statement period), so a weekly restaurant gets **no** contribution figure (`excluded`, `WEEKLY_BILLING_NOT_RECONCILED`). A restaurant with both models in the period is excluded the same way (`MIXED_BILLING_IN_PERIOD`).
  - **Totals** are kept per model.
  - `ai_cost.all_captured_managed_costs_resolved` means every captured OrderPilot-paid call has a resolved PKR cost. It is not invoice verification.
  - `managed_tokens` counts OrderPilot-paid calls only; `restaurant_paid_tokens` (BYOK) is reported apart.
  - Meta messaging is a separate, labelled step from Phase 5 (`contribution_after_ai_and_meta`, M-8); other direct costs and overhead are excluded; this is not profit. Wallet top-ups are reported beside it, never as revenue.
  - Each restaurant's AI cost is rounded half-up to paisa once, and totals are sums of the rounded rows.
  - Endpoints: `GET /api/v1/superadmin/commercial-billing/contribution`, `…/contribution/businesses/{business}`, `GET|POST …/ai-provider-invoices`.

## 10. Meta / WhatsApp usage contract (D7 first, metering later)

- M-1 **Now (Track B, capture only):** from signed Meta Cloud webhooks, persist the minimal normalized billing facts of each status — provider message id, status, phone-number id, business, connection, `pricing.billable`, `pricing.pricing_model`, `pricing.category`, `pricing.type`, `conversation.id/origin.type/expiration`, provider timestamp — with no message text, no customer name, no full recipient number (hash only). Duplicates are idempotent; statuses arriving before the message row exists are still captured. These rows are kept beyond the 14-day gateway-audit cleanup under their own retention rule. No charges, rates or allowance logic.
- M-2 **Phase 5 (built):** the 1,000 free **service** messages are per **WhatsApp business phone number per calendar month (UTC)** — not per restaurant, not templates. The allowance is counted from the 1st of the month even when a report starts mid-month (`services.meta.free_service_messages_per_number_month`, default 1000). Templates follow their own category/market rates. Incoming messages are never outbound billable.
  - **Evidence, not attempts.** A message counts only from captured Meta status facts (M-1): it is *delivered* if any `delivered` or `read` status exists for it, at the **earliest** such provider time; that time decides its month. `sent` alone, a send attempt in `messages`, or a `failed` status never counts as delivered (`failed` without a delivery is reported as `failed_not_delivered`).
  - **One message, one count.** Facts are consolidated per (business, provider message id). Duplicates, retries, delayed and out-of-order statuses never count twice.
  - **Field-aware evidence (review fix).** Each field — `billable`, category, pricing type, recipient market — is resolved on its own from all stored rows of the message: the first row that HAS the field, in the order `delivered` → `read` → `sent` → `failed`, then earliest provider time, received time, id (deterministic). A field missing on one status is taken from another status of the same message.
  - **Contradictions are flagged, never resolved by guessing.** Different non-null values for `billable` → the message is `conflicting_pricing` (neither free nor billable); for category → category `conflicting` (unpriced, `unresolved_category`); for market → `unresolved_market`. Each is counted in `evidence.conflicts` and makes the estimate incomplete. A pricing-type disagreement is reported only.
  - **Free vs billable is Meta's own flag.** `billable: false` is free (reported by `pricing.type`, e.g. `free_customer_service`); `true` is billable; missing is `unknown_pricing` (never assumed free or billable). Categories: Meta's `pricing.category` (`service`, `utility`, `marketing`, `authentication`, `authentication_international`), else `unknown` (a billable message with an unknown category is unpriced, `unresolved_category`).
  - **Cross-check, never correction.** Where the allowance and Meta's flag disagree, it is reported (`mismatches.billable_within_free_allowance`, `mismatches.free_beyond_allowance`) and Meta's flag stays the evidence.
- M-3 **Billing owner:** if Meta bills the restaurant directly, OrderPilot shows usage only and never debits the wallet. Only an OrderPilot-billed number may be passed through at cost, if the signed commercial policy enables it. Unknown ownership never auto-debits. **Phase 5:** no pass-through exists (no policy is signed); nothing is debited for any owner.
  - Ownership is recorded per WhatsApp phone-number id (`whatsapp_number_billing_owners`, append-only): `restaurant_direct`, `orderpilot` or `unknown`, with effective time, reason (3–500 chars) and SuperAdmin actor. A number with no record is `unknown`.
  - Changes are **forward only** (an effective time more than 5 minutes in the past is refused, 422 `WHATSAPP_BILLING_OWNER_RETROACTIVE`), each later than the current record (409 `…_NOT_LATER`), and only for a number connected to that restaurant (404 `…_NUMBER_NOT_FOUND`). Concurrent writers are serialized per number. Past usage is never re-attributed.
  - A message's owner is the record in force at its delivery time. **Ownership is classified for every billable or undetermined (unknown/conflicting pricing) message before, and independently of, price resolution** (review fix): a message without market, category, rate or FX is still counted under its owner (`by_owner.*.billable_messages / undetermined_messages / unpriced_messages`).
- M-4 Meta Cloud allowance rules are never applied to Baileys connections.
- M-5 Usage shown to customers is labelled *estimated* until reconciled with provider billing.
- M-6 **Estimated Meta cost (Phase 5).** Only for delivered, Meta-billable messages: the rate in force at delivery for (market, category) from the append-only rate card (`whatsapp_rate_versions`: market = recipient's calling code, category, currency, rate per message, effective time, source reference; SuperAdmin, unique per market/category/effective time). The rate versions used are listed as evidence. A missing market, category or rate is counted as unpriced (`unresolved_market` / `unresolved_category` / `unresolved_rate`) and the figure is `estimated_complete: false`; it is never 0. Non-PKR estimates are converted with the FX snapshot in force at delivery (unconverted messages are counted, never dropped). Estimates are never invoice-verified (`invoice_verified: false`); Meta invoice reconciliation is not built.
- M-7 **Who bears it.** Only messages on `orderpilot`-owned numbers are an OrderPilot cost (`orderpilot_borne`). Direct-billed numbers are shown, never an OrderPilot cost. Unknown-owner billable and undetermined messages are counted (`unknown_owner_billable_messages`, `unknown_owner_undetermined_messages`), priced or not, and never attributed to anyone (fail closed). `orderpilot_borne.complete` is true only if the period is covered by evidence (M-10), every OrderPilot-billed message is determined, priced and converted, and there are no unknown-owner billable or undetermined messages. Unpriced direct-billed messages do not make OrderPilot's own cost incomplete.
- M-8 **Reporting.** Restaurant: `GET /api/v1/billing/whatsapp-usage` — its own numbers only: delivered by category, free/billable, unknown pricing, allowance used, estimated Meta charges by currency, who Meta bills (`you_directly`/`orderpilot`/`not_confirmed`), `charged_to_wallet: false`; never OrderPilot cost or margin. SuperAdmin: `GET …/superadmin/commercial-billing/whatsapp-usage[/businesses/{business}]`, `GET|POST …/businesses/{business}/whatsapp-numbers/{phoneNumberId}/billing-owner`, `GET|POST …/whatsapp-rates`. The contribution report adds `meta_cost` and, for PAYG, `contribution_after_ai_and_meta` (the AI-only `contribution` is unchanged).
- M-9 **Retention.** Captured billing facts are deleted when received more than `services.meta.billing_capture_retention_days` ago (default **400**, minimum 30; daily `whatsapp:prune-billing-events`, `--dry-run` available). The rows hold no message text, names or full numbers (recipient HMAC hash + calling code only). 400 days is a **proposal** pending privacy sign-off (§15).
- M-10 **Evidence coverage (review fix).** Every report carries `evidence_coverage` for its period: `complete`, or `capture_disabled` (capture is off now), `no_evidence` (nothing captured yet), `before_first_retained_evidence` (the period starts before the oldest retained fact — capture start or what pruning left), `out_of_retention` (the period starts before now − retention days), `period_in_progress` (the period ends after now: figures are observed to date, `observed_until` = now, and will change; final review). Only a fully elapsed period can be `complete` (`period_elapsed: true`). Anything but `complete` makes every estimate, `orderpilot_borne.complete`, `meta_cost.all_evidence_resolved`, `contribution_after_ai_and_meta.costs_resolved` and the PAYG total false — so an old, pruned or uncaptured period is never a complete zero, even when no restaurant row exists (`meta_evidence_coverage` on the contribution report). Allowance months carry `evidence_complete`. No aggregate is retained beyond the raw facts (data minimization).
- M-11 **Same-status enrichment (review fix).** Capture keeps PR #101's first row of a (message, status). A later signed event with the same status is stored as a further immutable row only if it carries a field value not already present in the **union** of the stored variants of that (message, status) (e.g. pricing or a recipient the first lacked, or a contradicting value); identical retries, less informative repeats and combinations of already-stored values are duplicates (final review). Unique key: (business, message, status, `evidence_hash` = sha256 of the canonical evidence fields). At most 5 rows per (message, status); writers of one (business, message, status) are serialized on PostgreSQL by a transaction-scoped advisory lock inside the capture savepoint, so the limit holds under concurrency (final review). Rows are never updated. Counting is per message, so a variant never counts twice.

## 11. Access-control contract (launch target, plan §4.2)

| Situation | Owner login & Billing | Existing orders | New WhatsApp AI orders | Public QR/web orders |
|---|---|---|---|---|
| Pending / rejected | Status page only | — | No | No |
| Trial | Yes | Yes | Yes, 0% | Yes where implemented |
| Trial + verified top-up | Yes ("used after <date>") | Yes | Yes, 0% | Yes |
| After trial, funds ≥ next order's exact fee | Yes | Yes | Yes | Per entitlement |
| After trial, funds < next fee (incl. negative) | **Yes, never a login trap** | Yes | **No**, immediately | Grace (PROPOSED 72 h), then paused with a friendly message |
| Suspended | Recovery/support path only | SuperAdmin-defined | No | No |

Enforcement is in Laravel on every entry point (API, public storefront, bots/agent tools, queues, KDS sessions), never only in React. Today: expired weekly owners are locked out (`TrialExpiredException`); expired PAYG owners can log in (keep); the expired-PAYG storefront is open regardless of funds **while the Phase 7 lifecycle is off (the default)**; with it enforced, grace and pause follow §11a.

## 11a. Commercial access lifecycle contract (Phase 7)

Applies to approved **PAYG** restaurants after their trial (`isTrialExpired()`). Weekly restaurants, pending/rejected restaurants and running trials are `not_applicable` / `healthy (TRIAL_ACTIVE)` and are never restricted by it.

- **L-1 Activation (default off).** `COMMERCIAL_ACCESS_LIFECYCLE_MODE` = `off` (default: nothing recorded, behaviour identical to Phase 6) · `observe` (state, transitions and finance incidents recorded; no channel restricted) · `enforce` (as observe, plus the storefront policy L-6). `enforce` applies **only** while `COMMERCIAL_ACCESS_GRACE_HOURS` is explicitly set (whole hours 1..720); there is **no default length**. Unknown or malformed values never restrict (unknown mode = off; invalid hours = not configured; a channel value other than `closed` = open). **72 hours is the plan's proposal, not an approved value (§15.3).**
- **L-2 States.** `healthy` (funded: available funds ≥ the admission floor, C-6; or pricing unreadable — `PRICING_UNAVAILABLE` is an OrderPilot problem, never a shortfall) → `grace` (available funds below the floor) → `paused` (grace length elapsed while still short). Any state → `healthy` when available funds reach the floor again. Pending top-ups are never funds (W-2).
- **L-3 One dimension, lower precedence.** Approval, manual suspension (`is_active`), security and tenant authorization are checked first everywhere and always win (§2). The lifecycle never writes `is_active`; a funded wallet never lifts a suspension (T16).
- **L-4 Never an input to a WhatsApp AI order.** Every paid AI order needs its exact commission held at creation (C-6, `WalletOrderLifecycle::reserveForOrder`); an expired trial with insufficient funds refuses new paid AI orders **immediately** (and `isAiEnabled()` stays off), in grace as in any state. A stale state row can neither admit nor refuse an AI order.
- **L-5 Determinism.** The state is derived at read time from the durable row, the live wallet and the clock (`decide()`): a pause takes effect at the exact grace-end second even if no job ran. `reconcile()` records each change once as an immutable, per-restaurant numbered transition (unique business + sequence) under a row lock on the restaurant's state row, taken **after** any business/wallet lock (no lock inversion). Triggers: every committed wallet change (after commit; never for a replay or rollback; failures are logged, never surfaced as a failed payment), and `commercial:reconcile-access-lifecycle` every five minutes (trial end, grace end, repair). Grace starts when first recorded; scheduler latency can only lengthen it.
- **L-6 Storefront policy.** Per state (`grace`, `paused`) and public channel (`table_qr`, `web`): `open` | `closed`; **PROPOSED** defaults open in grace, closed when paused. Applied only to **new** public orders, inside the order transaction under the business lock, after the idempotency check (a retried order that exists is returned). Refusal: 403 `ONLINE_ORDERING_PAUSED`, customer-safe message with no billing detail. The public menu stays readable and carries `restaurant.onlineOrdering` (`tableQr`, `web`, `pausedMessage`). Unaffected: existing orders and their fulfilment, order tracking, table visits and service requests, dashboard (manual) orders, the KDS, the inbox.
- **L-7 Grace is not reset by money that comes and goes.** A new episode continues the previous episode's clock unless the total of verified, non-reversed top-up money has grown since that episode started (`grace_funding_minor`). Released holds, commission refunds and recalled money never reset it; past the previous end, a new shortfall is `paused` at once (`GRACE_ALREADY_USED`). An episode recorded while only observing gets a full grace when enforcement starts.
- **L-8 Recovery.** Verified funding that brings available funds to the floor restores `healthy` and the policy's channels at once, unless suspended (L-3). It never restarts or moves the trial (T-3) and never changes a past charge, hold or wallet row.
- **L-9 Finance incidents (W-5d; review round 1).** `commercial_finance_incidents`, kind `wallet_negative_balance`: **open** when the balance goes below zero (at most one uncleared per restaurant and kind, partial unique index) → optional **acknowledged** (a SuperAdmin note while the debt remains; it stays *outstanding*) → **cleared** (a recorded fact: the balance is back ≥ 0) → **resolved** (a SuperAdmin, with a reason, **only after clearance**: before it, 409 `FINANCE_INCIDENT_NOT_CLEARED`; also enforced by the model). An outstanding (uncleared) incident therefore always stays in the default queue, and a later negative episode always opens a new incident. **Attribution comes from the ledger:** the opening transaction is the row that took the balance from ≥ 0 to < 0 (its previous balance = `balance_after − balance_delta`), the clearing transaction the row that brought it back; a transaction id reported by a callback is only recorded in the audit, with whether it matched. When the ledger cannot single the row out (several crossings within one second — timestamps have second precision), the cause is `unresolved` and no transaction is named. `opening_balance_minor` is the balance right after the causing row; `detected_balance_minor` the balance when recorded. Acknowledgement and resolution: SuperAdmin, 3..500 chars, audited, same request replays, a different one is 409. Opening facts immutable. No charge, hold or debit is ever made to recover a debt. Opened during the trial too (the trial itself is unaffected).
- **L-10 Visibility.** Owner/manager: `GET /billing/access` and `/workspace` `commercial_access` (state, grace times, channels; no amounts). SuperAdmin: `GET …/businesses/{business}/access-lifecycle` (policy, decision with wallet facts, transitions, incidents), `GET …/finance-incidents`, `POST …/finance-incidents/{incident}/acknowledge`, `POST …/finance-incidents/{incident}/resolve` (queue filters `unresolved` (default) · `outstanding` · `open` · `acknowledged` · `cleared` · `resolved`; each row carries the current balance; `outstanding_total`). No customer notification is sent by this phase.
- **L-11 Legacy weekly** billing, its trial-expired lockout and the weekly `CommercialBillingAccountControl` restriction are unchanged.

## 12. API error mapping

| Code | HTTP | When | Status |
|---|---|---|---|
| `REGISTRATION_PENDING` / `REGISTRATION_REJECTED` | 403 | login to an unapproved business | existing |
| `BUSINESS_SUSPENDED` | 403 | suspended business | existing |
| `TRIAL_EXPIRED` | 403 | legacy weekly business after trial | existing (legacy only) |
| `PREPAID_TOP_UP_REQUIRED` | (status reason) | PAYG after trial, funds below next fee | existing reason code |
| `FEATURE_NOT_ENTITLED` / `PREMIUM_ACCESS_RESTRICTED` | 403 | premium route denied | existing |
| `WALLET_INSUFFICIENT_FUNDS` | 422 | positive hold/purchase above available funds | existing (internal) |
| `ORDERING_TEMPORARILY_UNAVAILABLE` | 403 | order refused because its commission could not be held, or the account is restricted (`CommercialOrderRestrictedException`) | existing; customer-safe message kept. The owner-facing reason must say "top up" vs "restricted" separately (Phase 2/8) |
| `WALLET_SETTLEMENT_FAILED` | 409 | completion rolled back | existing |
| `BUSINESS_ALREADY_APPROVED` / `BUSINESS_NOT_PENDING` | 409 | repeat or invalid approval; rejecting a non-pending business | **implemented (Phase 2)** |
| `VALIDATION_ERROR` with `error.details.trial_days` | 422 | PAYG: any value but 14; legacy weekly: not a whole number 0..365 | **implemented (Phase 2)** |
| `COMMERCIAL_PRICING_NOT_PROVISIONED` | 409 | approval could not provision pricing (business stays pending) | **implemented (Phase 2)** |
| `COMMISSION_REFUND_NOT_ELIGIBLE` (422), `COMMISSION_ALREADY_REFUNDED` (409, another key), `COMMISSION_REFUND_KEY_REUSED` (409), `COMMISSION_REFUND_ORDER_NOT_FOUND` (404, also for another tenant's order), `COMMISSION_REFUND_FORBIDDEN` (403); same key → 200 with `replayed: true` | | refund rules R-1..R-6 | **implemented (Phase 3)** |
| `PRICING_UNAVAILABLE` | (status reason) | PAYG after trial but the restaurant's pricing cannot be read; not "top up" | **implemented (Phase 3)** |
| `ONLINE_ORDERING_PAUSED` | 403 | new QR/web order while the access policy closes that channel (§11a L-6); customer-safe, no billing detail | **implemented (Phase 7)** |
| `FINANCE_INCIDENT_FORBIDDEN` (403), `FINANCE_INCIDENT_NOT_FOUND` (404), `FINANCE_INCIDENT_NOT_CLEARED` / `FINANCE_INCIDENT_ALREADY_RESOLVED` / `FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED` / `FINANCE_INCIDENT_ALREADY_CLEARED` (409), `VALIDATION_ERROR` (422, reason/note); same request → 200 `replayed: true` | | finance incident acknowledgement and resolution (L-9) | **implemented (Phase 7)** |
| `ADDON_PURCHASES_DISABLED` / `ADDON_NOT_ELIGIBLE` (403), `ADDON_NOT_PURCHASABLE` (404), `ADDON_IDEMPOTENCY_KEY_REUSED` / `ADDON_PURCHASE_CONFLICT` / `ADDON_TRIAL_ACTIVE` (409), `ADDON_INSUFFICIENT_FUNDS` (402); same key → 200 with `replayed: true` | | add-on purchase E-7 | **implemented (Phase 6)** |

## 13. Financial invariants (must hold after every phase)

1. No customer wallet debit for AI cost. (A-1)
2. A top-up is never revenue; earned commission, add-on revenue and top-ups are reported separately.
3. One settlement per order; settle ≤ hold; one reversal per debit.
4. `balance = Σ credits − Σ debits ± reversals/adjustments` and `reserved = Σ open holds` for every wallet (`WalletService::verifyIntegrity`).
5. Available funds never go below zero through a positive hold, purchase or renewal; only reversals create negative balances.
6. No pricing snapshot, settled entry or historical wallet row is mutated; corrections are new rows.
7. No trial date is changed after approval.
8. Every money/entitlement-changing admin action records actor, reason, old/new values, effective time.
9. No wallet debit, hold or charge for Meta/WhatsApp usage, for any billing owner, without a separately approved pass-through policy. (M-3)
10. No wallet debit for trial entitlements, core features or a non-sellable add-on; an add-on debit is exactly the pinned catalog price, once per idempotency key. (E-7, E-8)
11. The commercial access lifecycle moves no money, never writes a suspension and never decides a WhatsApp AI order; a negative balance is never recovered by an automatic charge. (§11a)

## 14. Migration and cutover invariants

- Additive schema only; no table or historical row deleted or rewritten to simplify UI.
- New pricing rules are new versions with effective times; existing negotiated and legacy versions are untouched.
- Cohort cutover (weekly → PAYG, capless overrides, paid subscriptions) needs a per-business dry-run report and to-the-paisa reconciliation before any write (Phase 10), and counts-only production inventory first (plan §21.4 Track C, **not yet authorized**).
- Every financial change ships with a replay/rollback (compensating entry) plan and green Postgres concurrency tests.

## 15. Still requiring product sign-off (not decided by D1–D7)

1. Final default commission (5% suggested) and whether any existing tenant is moved.
2. Maximum single-order value (abuse guard) and its value.
3. Grace length (72 h suggested) and exactly which capabilities it covers. **Phase 7** built it behind `COMMERCIAL_ACCESS_LIFECYCLE_MODE=off` with no default length; still open: the length, the per-channel policy for grace and paused, whether supplemental orders at an already-open table visit count as new intake (today: yes), whether a paused restaurant's own dashboard orders stay open (today: yes), customer/owner notifications, and the rollout order (observe → enforce).
4. Add-on SKUs and prices (PKR 2,000 / 500 / 999 are hypotheses). Phase 6 built the foundation only: which features each SKU covers, prices, renewal periods, cancellation/refund terms, auto-renewal and the go-live of `COMMERCIAL_ADDON_PURCHASES_ENABLED` are open.
5. Meta pass-through enablement and disclosure text; billing-owner data source (Phase 5 records it manually per number, SuperAdmin, forward only; default `unknown`).
6. Retention period for captured Meta billing facts (400 days implemented as the default in Phase 5, minimum 30; still needs privacy sign-off).
7. Whether `trial_days`/trial-length setting is removed or kept read-only for legacy.
8. Meta billing month: Phase 5 uses the UTC calendar month; confirm against Meta's billing timezone for each WABA (staging evidence).

## 16. Traceability

| Rule | Characterization (today, green) | Target (skipped until built) | Phase |
|---|---|---|---|
| T-1/T-2 | `test_signup_starts_no_trial_and_approval_starts_it` | `test_target_d3_trial_is_exactly_fourteen_days_end_exclusive`, `test_target_d3_platform_trial_setting_does_not_govern_payg` — **executable** | 2 ✔ |
| T-3, §4 repeat/restore/reject | (legacy test retired in Phase 2) | `test_target_d3_repeat_approval_is_a_conflict_and_changes_nothing`, `…_trial_dates_are_immutable_after_approval`, `…_restored_business_keeps_its_original_trial`, `…_a_rejected_or_archived_business_cannot_be_approved_directly`; Postgres `PostgresBusinessApprovalConcurrencyTest` — **executable** | 2 ✔ |
| §4 trial_days | `test_legacy_weekly_zero_trial_days_…` (weekly cohort, kept by S-4) | `test_target_d3_trial_days_override_is_unprocessable`, `test_target_d3_legacy_weekly_trial_days_are_validated` — **executable** | 2 ✔ |
| §4 T03 | (legacy test retired in Phase 2) | `test_target_t03_failed_provisioning_leaves_no_half_approved_business` — **executable** | 2 ✔ |
| S-3/S-5 | `test_legacy_weekly_an_active_paid_subscription_bypasses_trial_expiry` (weekly cohort, kept by S-4) | `test_target_d4_payg_subscription_is_zero_amount_and_never_bypasses_trial`, `test_target_d4_subscription_expiry_job_skips_payg` — **executable** | 2 ✔ |
| T-4 | `test_a_top_up_verified_during_the_trial_is_credited_and_the_trial_end_is_unchanged` | — (invariant) | — |
| §2 funding | (legacy test retired in Phase 2) | `test_target_trial_wallet_state_reflects_verified_funds` — **executable** | 2 ✔ |
| W-5 (D5) | (legacy test retired in Phase 2) | `test_target_d5_zero_hold_is_allowed_on_a_negative_wallet_but_positive_is_not`; Postgres `…_top_up_reversal_racing_trial_and_paid_holds…` — **executable** | 2 ✔ |
| C-3..C-5 (D2) | `test_while_the_commission_v2_switch_is_off_the_built_in_terms_are_the_launch_terms`, `test_a_launch_terms_price_keeps_charging_items_plus_delivery_capped`, `test_the_eligible_value_has_no_tax_or_tip_component` (invariants) | `test_target_d2_…` and `Phase3\CommissionAdmissionRefundTest` (PKR 100, no cap, rounding, no repricing on activation, saved-terms basis) — **executable** | 3 ✔ |
| C-6 | `test_a_capped_global_payg_restaurant_with_funds_is_admitted_after_the_trial` (invariant; capless legacy test retired) | `test_target_t12_…`, `Phase3\…::test_an_order_the_wallet_cannot_cover_is_refused_alone_and_the_restaurant_stays_open`, `…_admission_floor_of_each_kind_of_price`; Postgres `PostgresCommissionConcurrencyTest` — **executable** | 3 ✔ |
| C-2 (D1) | existing `WalletOrderIntegrationTest` (hold at creation) | `WalletOrderIntegrationTest::test_the_price_is_pinned_at_creation_on_both_sides_of_the_trial_end_second` — **executable** | 2 ✔ |
| R-* (D6) | (legacy test retired in Phase 3) | `test_target_d6_…`, `Phase3\…` refund tests (once, access, eligibility, immutability, reporting); Postgres parallel refunds — **executable** | 3 ✔ |
| A-1 | `test_invariant_the_wallet_ledger_has_no_ai_source_type` | — (invariant, all phases) | all |
| A-4 | `test_legacy_managed_ai_runtime_is_always_authorized` | — (design pending) | 4/7 |
| §11 grace, §11a | `test_while_the_access_lifecycle_is_off_an_expired_unfunded_prepaid_storefront_stays_open` (default-off invariant) | `test_target_t15_storefront_pauses_after_grace`; `Phase7\CommercialAccessLifecycleTest` (activation, AI admission independent of grace, worker, exact-second pause, channel policy, recovery, no grace reset, observe→enforce, suspension precedence, paused keeps login/billing/orders, incidents, idempotency, legacy, tenant scope); Postgres `PostgresCommercialAccessLifecycleConcurrencyTest` — **executable** | 7 ✔ |
| M-1 (D7) | Track B branch tests (`MetaBillingStatusCaptureTest`) | — | Track B |
| M-2 | — | `Phase5\WhatsAppUsageMeteringTest` (evidence not attempts, duplicates/out-of-order, allowance per number and month, mismatches, month end-exclusive); Postgres `PostgresWhatsAppMeteringTest` (parallel retries, 1,000/1,001 and month boundary) — **executable** | 5 ✔ |
| M-3, M-7 | — | `Phase5\…::test_only_orderpilot_billed_numbers_are_an_orderpilot_cost_and_unknown_fails_closed`, `…_ownership_is_forward_only_tenant_checked_and_superadmin_only`; Postgres parallel owner changes — **executable** | 5 ✔ |
| M-6, M-8, M-9 | — | `Phase5\…` rate card, contribution, restaurant view, pruning tests — **executable** | 5 ✔ |
| M-2 evidence, M-3 owner, M-10, M-11 (review) | — | `Phase5\WhatsAppEvidenceReviewTest` (partial, conflicting, duplicated, out-of-order; owner counted without price; coverage states; enrichment and variant limit; fingerprint); Postgres parallel bare/priced same-status events — **executable** | 5 ✔ |
| §13.9 | — | `Phase5\…::test_meta_usage_never_creates_a_wallet_transaction`; Postgres parallel capture (wallet rows unchanged) — **executable** (invariant, all phases) | 5 ✔ |
| E-1..E-10 | — | `Phase6\CanonicalEntitlementsTest` (one decision everywhere, PAYG core on a Starter plan, AI independent of subscription expiry, trial boundary, admin denial, unavailable broadcast, legacy plan semantics, honest billing responses, purchases disabled, catalog validation, exact idempotent debit and contiguous renewals); Postgres `PostgresAddonEntitlementConcurrencyTest`; frontend `phase6Entitlements.test.tsx` — **executable** | 6 ✔ |

## 17. Monthly subscription billing (V1 addendum)

**Status:** Section 17 of `BILLING_POLICY_CONTRACT_V1.md`. **Phase 1 (commercial-model foundation) is implemented**: MS-1, MS-2, MS-3 (order treatment), MH-1..MH-7, MR-1 (controls declared, default off), MR-2, MR-3 and invariants 12 and 14 (order level). Everything else in this section (transitions, plans, subscription lifecycle, payments, plan-based access, notifications, documents) is **specified but not implemented** and becomes executable only in its own approved phase.
**Source:** `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` and the owner decisions D-1..D-22 of 2026-12-09.
**Relation to V1:** purely additive. Every V1 rule keeps its meaning for PAYG (`prepaid_payg`). Where this addendum and V1 differ for a monthly restaurant, this addendum governs that restaurant only.

Language rule (V1 preamble) applies: customer-facing strings are plain English (Urdu-ready) and never show internal names such as `monthly_subscription`, `grace_anchor` or `pin`.

---

## 17.1 Terms

| Term | Meaning |
|---|---|
| Commercial model | Exactly one of `payg`, `monthly_subscription`, `legacy_weekly` in force for a restaurant at an instant (history in `business_commercial_models`) |
| Order pin | `restaurant_orders.commercial_model`: the model in force when the order was created |
| Plan / plan version | `subscription_plans` / `subscription_plan_versions`; a published version is immutable |
| Period | A covering interval of one calendar month (`subscription_periods`) |
| `covered_until` | The later of `trial_ends_at` and the end of the latest non-voided period |
| Grace | The configured window (`grace_hours`, default config 72) after `max(covered_until, started_at)` |
| Live payment | A `subscription_payments` row in `pending_verification` or `verified` |

## 17.2 One model at a time (MS-1..MS-6)

- **MS-1** Exactly one model is in force per restaurant per instant. History rows are append-only with unique `(business_id, sequence)` and `(business_id, effective_from)`.
- **MS-2** The *current* model is decided only by `BillingModeService::modelFor()` (one restaurant) and `CommercialModelScope` (queries); the two must give identical answers and a parity test proves it. No code reads `business_billing_modes` directly for it (surface test). The immutable PAYG row remains as history. With no history row the answer is exactly the pre-Phase-1 answer: a prepaid row means PAYG **whatever its `effective_from`** (as `isPrepaid` always did), no row means legacy weekly. A history row with an unknown value makes the model *unresolvable*: no model-specific rule applies and nothing is charged (MH-7).
- **MS-3** A monthly restaurant incurs no commission on any channel: no wallet hold, no settlement, no charged `order_billing_entries` row, no statement item. Its orders are recorded `excluded` with reason `subscription_billing`.
- **MS-4** A PAYG restaurant incurs no subscription charge or renewal obligation. All V1 wallet, commission, pricing, access and entitlement rules (T, W, C, R, A, M, L, E sections) are unchanged.
- **MS-5** Only a SuperAdmin changes the model (or the plan). Restaurants cannot switch in v1.
- **MS-6** `legacy_weekly → monthly_subscription` is not supported in v1 (`COMMERCIAL_MODEL_UNSUPPORTED_SOURCE`). The weekly engine is neither restored nor removed by this feature.

## 17.3 Order pin and historical resolution (MH-1..MH-6)

- **MH-1** Every order creation path writes the pin inside the creation transaction under the business lock (`RestaurantOrderService` cart and manual paths; `StorefrontController` table and web paths). Phase 1 writes it even while every flag is off.
- **MH-2** An order's treatment (completion, cancellation, settlement, reconciliation, adjustment, refund, reporting) follows its pin, never the restaurant's current model.
- **MH-3** An order's model is decided in this order: (1) its own pin; (2) otherwise, deterministically and from its own records only: a wallet reservation (any status), a wallet transaction, or a fee record excluded as `prepaid_source_free` / `wallet_hold_closed` / `wallet_hold_missing` → `payg`; a fee record on a weekly statement item → `legacy_weekly`; a fee record excluded as `subscription_billing` → `monthly_subscription`; (3) otherwise the model in force at `order.created_at` (history, then the prepaid row from its `effective_from`).
- **MH-4** *Any* contradiction makes the order `ambiguous`: records of more than one model on the same order, **or** a pin that disagrees with the records. An ambiguous order is excluded from every automatic path (no hold, charge, settlement, statement or fee record is created for it), logged critical, and listed by `orders:audit-commercial-model`, which exits non-zero. Production must contain zero ambiguous orders before monthly is enabled.
- **MH-5** No historical backfill of pins. A switch never rewrites an order, entry, reservation, ledger row, statement or payment.
- **MH-7** Missing or invalid model data never produces a financial charge: an unknown pin, an unknown history value, or an order with no usable creation time resolves to *no model*; `isPrepaid`, `isMonthly` and `isLegacyWeekly` are all false for it, the failure is logged critical, and the order or restaurant is selected by no model scope. An unresolvable restaurant keeps the legacy access behaviour it had before (no new lock-out) and is never billed.
- **MH-6** A commission refund on a pre-switch PAYG order still credits the wallet after a switch to monthly; a monthly-pinned order is never refundable as a commission (it has no debit).

## 17.4 Transitions (MT-1..MT-9)

- **MT-1** Immediate and scheduled transitions run in one transaction, **business row lock first**, re-checking readiness under the lock.
- **MT-2** v1 readiness blockers (D-1): open wallet holds; pending top-ups; negative wallet or unresolved finance incident; in-progress non-test orders; recently completed orders without a settled entry; open subscription invoice; pending subscription payment or open payment exception; a pending scheduled transition; account not operational. All blockers are returned together.
- **MT-3** `effective_from` of a history row is the real execution time, never back-dated.
- **MT-4** Scheduled transitions live in `business_commercial_model_transitions`. `effective_at` is the end of the latest non-voided paid period. Execution re-validates status, `lock_version`, `from_model` and readiness at the effective time; failure marks the row `blocked` (SuperAdmin notified). **Founder decision 2026-12 (supersedes "no automatic retry"):** a temporary blocker (orders in progress/unsettled, a pending subscription payment) leaves a `scheduled` row scheduled and re-checked on a bounded cadence until `grace_hours` after `effective_at`; after that it executes if eligible, otherwise becomes `blocked`; blocked rows are re-checked automatically; see BILLING_MODEL_TRANSITIONS_API.md.
- **MT-5** While a transition is pending, any immediate switch, plan assignment or cancellation change is refused (`COMMERCIAL_MODEL_TRANSITION_PENDING`). A transition whose premise is gone becomes `superseded` and never executes.
- **MT-6** A subscription with a pending transition at a boundary receives no renewal invoice for that boundary (only while the row is `scheduled` and not stale: suppression ends `grace_hours` after `effective_at`); scheduling is refused while an invoice for it is `open`.
- **MT-7** PAYG → monthly after trial expiry: the first invoice is due immediately; the trial is never restarted by any transition or plan change.
- **MT-8** Wallet balances are never confiscated, debited or automatically refunded by a transition; there is no wallet-to-subscription conversion in v1 (D-4). An exceptional off-platform refund is a separate audited SuperAdmin workflow with a second approver.
- **MT-9** Historical orders, refunds, billing agreements and financial records are preserved by every transition.
- **MT-10** *(superseded for v1 by spec §25.8: a transition is BLOCKED while an active purchased add-on would lose its entitlement; the design below is deferred)* *Purchased PAYG add-ons at a switch to monthly.* A paid add-on period that is still running (`business_addon_purchases.period_ends_at` in the future) is a purchased entitlement and is **neither silently terminated nor automatically refunded**. (a) The monthly entitlement decision is the union of the plan version and every still-running purchased add-on period, so the feature stays on until that period ends, whatever the plan contains; (b) there is no automatic renewal and no new add-on purchase for a monthly restaurant (the wallet is closed to it), so each period simply runs out; (c) a feature that is also in the plan is never charged twice and the add-on's remaining value is not converted or credited; (d) any money refund is the exceptional, audited, second-approver workflow of MT-8 and is decided by a person, never by the switch; (e) the readiness check lists the running add-on periods (feature, end date) as an **informational** item the SuperAdmin must acknowledge in the switch record, not as a blocker; (f) the switch is refused until this behaviour is implemented and tested (Phase 4 entry condition).

## 17.5 Plans and versions (MP-1..MP-8)

- **MP-1** Plans and versions are created and published by SuperAdmin with no code change. Nothing is hard-coded: no name, price, feature set or tier.
- **MP-2** A published version never changes (name, description, price, features, limits). A commercial change is a new version.
- **MP-3** Price is `price_minor` (integer paisa, > 0); currency is `PKR` in v1 (D-9).
- **MP-4** Features come only from the canonical `FeatureCatalog`. A feature is selectable only when its enforcement is complete and tested; non-selectable or unavailable features are never enabled by a plan, grant or override.
- **MP-5** Publishing validates feature dependencies and registered limits; failure returns `PLAN_FEATURE_DEPENDENCY_MISSING`.
- **MP-6** Plans referenced by any subscription, period or invoice cannot be deleted. Archived plans disappear from public pricing and new assignment but existing subscribers renew on their version (D-6).
- **MP-7** At most one published public plan is recommended (D-12).
- **MP-8** Subscriber counts are computed from real rows; no placeholder, default or fallback value appears in any API or screen.

## 17.6 Subscription lifecycle (MS-L1..MS-L10)

- **L1** Trial: the existing 14 days (T-2/T-3), end-exclusive, never restarted. Monthly restaurants have the features of their selected plan, subject to account restrictions (D-2).
- **L2** State is derived at read time from periods, the trial and the clock, with half-open intervals and no gaps or overlaps: `trialing`, `active`, `grace`, `expired`, `cancelled`. A job only records transitions.
- **L3** A payment pending verification, a rejected payment or a reversed payment never counts as coverage and never extends access.
- **L4** Period start = `max(verification time, covered_until)`. A late payment (verified after coverage ended) starts a new full period at verification and resets the anchor; early or on-time renewal extends from the existing end, losing no prepaid day (D-5). Month length uses the stored anchor day, clipped to the month, in the business timezone (no 30-day arithmetic).
- **L5** One current subscription per restaurant; one open invoice per subscription; one live payment per invoice; one period per payment; non-voided periods never overlap. Enforced in the database where possible and always under the business lock.
- **L6** Renewal invoices are issued `invoice_lead_days` (default config 7) before the period end, for the subscription's pinned version. An issued invoice is immutable and never silently replaced (D-7).
- **L7** Grace (config, 72 hours; no hard-coded value in code) preserves normal purchased access. After expiry the §17.8 policy applies.
- **L8** Cancellation takes effect at the end of the paid period by default. No automatic proration, refund or credit (D-10). Money refund, payment reversal and complimentary access are three distinct audited records.
- **L9** Plan changes (upgrade or downgrade) take effect only at the next renewal; no immediate change, proration, overlapping period or credit (D-13). Moving existing subscribers to a new version needs ≥ 30 days' notice, a confirmed impact count, and a boundary later than any issued invoice (D-7).
- **L10** Monthly approval writes no legacy `subscriptions` row; legacy consumers are updated so a monthly restaurant never inherits legacy banners, expiry rules or placeholder behaviour (D-19).

## 17.7 Payments (MP-P1..MP-P9)

- **P1** Collection is manual bank transfer with proof, verified by a SuperAdmin (spec §9.1). Not through the wallet (D-4). Seams for a future gateway only (`collection_method`, nullable provider fields).
- **P2** One invoice requires one full payment: amount must equal the invoice amount at submission and at verification; no partial payments (D-8).
- **P3** Exactly one live payment per invoice, enforced by a unique partial index; concurrent submissions with different bank references are refused with `SUBSCRIPTION_PAYMENT_ALREADY_PENDING`.
- **P4** Submitter and verifier must differ for every payment including payments entered by a SuperAdmin; enforced in the service and by a CHECK constraint (`PAYMENT_SAME_ACTOR`) (D-11).
- **P5** A bank reference can be claimed once across `wallet_topups`, `subscription_payments` and payment exceptions, serialized by `ReferenceClaimLock`.
- **P6** Verification: invoice `open → paid`, period created, audit written, in one transaction; idempotent.
- **P7** Reversal of a verified payment voids its period, reopens the invoice (`paid → open`, due date unchanged) and re-derives access immediately; reactivation is a new payment (new period from verification) or a reactivation invoice.
- **P8** Duplicate transfers, incorrect amounts, overpayments and unmatched receipts are recorded as payment exceptions and resolved through an audited process (`refunded_off_platform`, `closed_no_action`, `applied_to_pending_invoice`); an exception never creates a period or activates a subscription twice (D-8).
- **P9** Consent: every payment carries the accepted plan version and amount; a mismatch with the immutable invoice is refused (`SUBSCRIPTION_TERMS_CHANGED`); a changed price is disclosed before payment; an amount different from the accepted terms is never charged.

## 17.8 Access and entitlement (MA-1..MA-8)

- **MA-1** Evaluation order: technical availability → account access (approval, suspension, security, subscription state) → entitlement (plan version, trial, grant, override) → owner setting. A refusal names the layer.
- **MA-2** `EntitlementResolver::monthly()` is the only monthly decision; PAYG and legacy branches are unchanged.
- **MA-3** After expiry (and for a cancelled, uncovered subscription): login, billing, payments, historical data, completion, cancellation and settlement of existing orders, existing kitchen and table-bill functions, and the human inbox stay available. Disabled: AI automation, new WhatsApp AI orders, new web orders, new table QR orders and sessions, and new manual dashboard orders. The public menu stays readable with a customer-friendly "ordering unavailable" message.
- **MA-4** During grace, normal purchased plan access is preserved. Historical premium data remains readable where appropriate.
- **MA-5** Suspension and security restrictions always take precedence at every stage.
- **MA-6** A disabled channel blocks only *new order creation*; previously accepted orders are always settled normally. Enforcement is inside the order transaction on every creation path, so old links and direct API calls cannot bypass it.
- **MA-7** A complimentary grant needs a reason, an expiry date and an immutable audit record; it cannot bypass suspension, subscription inactivity, feature dependencies, unavailable features or opt-in features (D-14). PAYG override semantics are unchanged.
- **MA-8** Per-plan limits exist only when registered with metering, enforcement, reset timing and customer-facing behaviour defined; the effective limit is `min(platform safety limit, plan limit)`; nothing is advertised as unlimited (D-17).

## 17.9 Rollout and rollback (MR-1..MR-5)

- **MR-1** Five independent controls (onboarding, plan publication, transitions, servicing, notifications), all default off; disabling onboarding, publication or transitions never stops servicing of existing customers (renewal, payment submission, verification, entitlements).
- **MR-2** Additive migrations only; no backfill; exact `down()` validated on disposable Postgres.
- **MR-3** Once any monthly record exists, the Phase 1 release is the minimum deployable binary (`commercial:monthly-rollback-check` exits non-zero when monthly records exist). For a restaurant on the monthly model, Phase 1 contains a **technical compatibility behaviour, not a customer access policy**: it exists only so that a rollback to this build cannot lock a paying customer out by applying a weekly or PAYG rule the restaurant was never under. It keeps the dashboard, storefront and ordinary features open **only** for an approved and active restaurant; it never overrides suspension, approval, security restrictions, the technical availability of a feature, an explicit SuperAdmin switch-off, or an opt-in feature that was not switched on; it bills nothing and consults no plan. Its decisions carry the distinct source `monthly_compatibility` (entitlements) and reason code `MONTHLY_COMPATIBILITY` (access status) so they can never be mistaken for plan-based access, and later phases must not extend or rely on it.
- **MR-4** No financial row is ever deleted by a rollback; corrections are reversals, voids or complimentary periods.
- **MR-6** The two Phase 1 write guards are enforced by the database, not only by the application: a trigger refuses any change to `restaurant_orders.commercial_model` once the row exists (query-builder, raw SQL, upsert, bulk update and `withoutEvents()` included), and triggers refuse any update, delete or truncate of `business_commercial_models`. Migration `down()` methods refuse to run while a monthly record or a monthly-pinned order exists.
- **MR-7** Wallet integrity monitoring follows the existence of a wallet record, never the restaurant's current model: a wallet that exists stays verified after any later transition.
- **MR-5** Development and tests need no production credentials or write access.

## 17.10 Documents and tax (MD-1..MD-2)

- **MD-1** Invoices and payment receipts are ordinary billing documents with accurate business, customer, invoice, payment, amount and period data, generated from immutable snapshots.
- **MD-2** No statutory tax-invoice claim is made; no tax rate or registration number is hard-coded or invented. Tax fields arrive later as a versioned, additive snapshot after independent confirmation of the requirements (D-22).

## 17.11 Notifications (MN-1..MN-3)

- **MN-1** In-app and e-mail notices through the existing outbox for: invoice issued, due soon, grace started, expired, payment verified, payment rejected, plan change scheduled.
- **MN-2** Unique `(business_id, kind, dedupe_key)` prevents duplicates; each notice is revalidated at send time and dropped if outdated.
- **MN-3** Subscription notices have their own mode (`off | observe | on`), independent of the PAYG notification mode.

---

## 17.12 New error codes

| Code | HTTP | When |
|---|---|---|
| `PLAN_NOT_AVAILABLE` | 422 | Signup/assignment names a plan that is not published and public (or not assignable) |
| `PLAN_VERSION_IMMUTABLE` | 409 | Attempt to change a published version |
| `PLAN_FEATURE_DEPENDENCY_MISSING` | 422 | Publish with a missing dependency or non-selectable feature |
| `SUBSCRIPTION_INVOICE_NOT_OPEN` | 409 | Payment or action on a non-open invoice |
| `SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH` | 422 | Amount differs from the invoice |
| `SUBSCRIPTION_PAYMENT_ALREADY_PENDING` | 409 | A live payment already exists for the invoice |
| `SUBSCRIPTION_PAYMENT_INVALID_TRANSITION` | 409 | Transition not in the matrix |
| `SUBSCRIPTION_TERMS_CHANGED` | 409 | Accepted version or amount differs from the invoice |
| `PAYMENT_REFERENCE_ALREADY_CLAIMED` | 409 | Bank reference already used in a top-up, payment or exception |
| `PAYMENT_SAME_ACTOR` | 403 | Verifier equals submitter |
| `COMMERCIAL_MODEL_NOT_READY` | 409 | Readiness blockers (body lists all) |
| `COMMERCIAL_MODEL_TRANSITION_PENDING` | 409 | A scheduled transition blocks the action |
| `COMMERCIAL_MODEL_UNSUPPORTED_SOURCE` | 422 | Unsupported source model |
| `COMMERCIAL_MODEL_FORBIDDEN` | 403 | Not a SuperAdmin |
| `SUBSCRIPTION_INACTIVE` | 403 | Feature/channel refused because the subscription is expired or cancelled |
| `FEATURE_NOT_IN_PLAN` | 403 | Feature not in the covering plan version |
| `OWNER_SETTING_OFF` | 403 | Refused by an owner-controlled switch |
| `ONLINE_ORDERING_PAUSED` (existing) | 403 | New public order refused; customer-safe message |

## 17.13 New financial invariants (extend V1 §13)

12. A monthly-pinned order has no wallet transaction, wallet reservation, charged billing entry or statement item.
13. Every subscription payment is submitted and verified by different actors; a payment verifies once; an invoice has at most one live payment; a period has at most one payment; non-voided periods never overlap.
14. An order's treatment never changes after creation, whatever the restaurant's model becomes.
15. No published plan version, issued invoice, verified payment, period (except void), transition or model-history row is ever modified; corrections are new rows.
16. A restaurant's access is never extended by a pending, rejected or reversed payment, and never reduced by a model switch of another restaurant.
17. Verified subscription revenue is reported apart from PAYG commission and wallet top-ups (top-ups remain customer funds, W-4).

## 17.14 Traceability (Phase 1 rows are executable; later rows are targets)

| Rule | Test (to be written; Postgres where marked ⛁) |
|---|---|
| MS-1, MS-2 | `MonthlyPhase1\CommercialModelResolutionTest` (equivalence, effective-date edge cases, scope/resolver parity for every history shape); `MonthlyPhase1\ModelSurfaceAndJobsTest` (no direct reader of `business_billing_modes`); Postgres `PostgresMonthlyPhase1Test` ⛁ — **executable** |
| MS-3 (order treatment), inv. 12 | `MonthlyPhase1\OrderCommercialModelTest` (a monthly order is excluded and never held, charged or put on a statement; an ambiguous order is never billed) — **executable**; the create/complete/cancel/switch property test ⛁ comes with the later phase |
| MH-1..MH-5, MH-7 | `MonthlyPhase1\OrderCommercialModelTest` (pin on every path, switch invariance, immutability, every contradiction kind, unknown values), `ModelSurfaceAndJobsTest` (audit command is read-only and fails on problem orders), `PostgresMonthlyPhase1Test` ⛁ — **executable** |
| MT-1..MT-9 | `ModelTransitionReadinessTest`, `ScheduledTransitionTest`, `TransitionRacesOrderCreationTest` ⛁ |
| MP-1..MP-8 | `PlanVersionImmutabilityTest`, `PlanPublishValidationTest`, `PublicPlansEndpointTest` |
| L1..L10 | `SubscriptionBoundaryMatrixTest` (every row at t−1s, t, t+1s), `PeriodArithmeticTest`, `LegacyConsumersTest` |
| P1..P9 | `PaymentStateMatrixTest`, `OneLivePaymentPerInvoiceTest` ⛁, `SameReferenceAcrossTablesTest` ⛁, `SeparationOfDutiesTest`, `PaymentReversalTest`, `PaymentExceptionTest`, `PricingConsentTest` |
| MA-1..MA-8 | `MonthlyEntitlementPrecedenceTest`, `ExpiredAccessMatrixTest` (every surface), `DisabledChannelBlocksNewOrdersOnlyTest`, `GrantBoundsTest`, `AiDailyLimitTest` |
| MR-1..MR-4 | `ModelSurfaceAndJobsTest` (controls default off, rollback check), `MonthlyCompatibilityModeTest` (suspension, approval, opt-in, switch-off and unavailable features still win), `PostgresBillingMigrationRollbackTest` ⛁ (rolls the Phase 1 migrations back and re-applies them) — **executable**; independence of the five controls is tested when each is first read |
| MN-1..MN-3 | `SubscriptionNoticeDedupeTest`, `StaleNoticeDroppedTest` |
| MD-1..MD-2 | `InvoiceDocumentContentTest` (no tax fields) |

## Launch terms update, 24 Nov 2026

The built-in launch terms (used while `COMMERCIAL_PAYG_COMMISSION_V2` is off) are now **5%, at most PKR 100 per order, on items + delivery**. They were 3% and at most PKR 75 when C-4 above was written. The `COMMERCIAL_PAYG_COMMISSION_V2` switch is still off. This was decided by the owner. The new terms apply to restaurants priced from now on; a version saved by a SuperAdmin still overrides them, restaurants that already have a price keep it, and the 14 day trial stays at 0%. The earlier reports (Phase 0 baseline, Phase 3 report) are history and are not rewritten.

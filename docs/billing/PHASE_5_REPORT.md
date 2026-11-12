# PHASE 5 — WhatsApp Meta billing evidence, usage metering, ownership-aware cost and reporting (report)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` §6 / Phase 5 · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §10 (M-2, M-3 extended; new M-6 … M-9), §13.9 (new invariant)
**Date:** 2026-11-12 · **Status:** STOPPED — AWAITING REVIEW. Phase 6 not started. Draft PR to be opened against `feat/phase-4-ai-cost-contribution`.

## 1. Branch, base, PR

| | |
|---|---|
| Branch | `feat/phase-5-whatsapp-metering` (Phase 5 commit `8cd8c01`) |
| Base | `ea42e4f` = head of `feat/phase-4-ai-cost-contribution` (Draft PR #104), stacked on #103 → #102 → #100 → `develop` `2e81c9e` |
| Dependency | PR #101 (Meta billing status capture, `ff9582b`) is **merged into this branch** (merge commit `a8c9aea`), as chosen by the product owner ("stack on #101"). PR #101's own branch is **unchanged**. Until #101 merges, this PR's diff also shows #101's files. |
| PR | Draft, **base `feat/phase-4-ai-cost-contribution`** |
| Untouched | PRs #56, #100–#104; `develop`; shared or production DBs and settings. `COMMERCIAL_PAYG_COMMISSION_V2` stays `false`. `META_BILLING_CAPTURE_ENABLED` stays `false` by default. |

## 2. Diagnosis (read before any change)

| Area | Finding |
|---|---|
| Cloud API sending | `MetaCloudGateway::sendMessage` POSTs `/{meta_phone_number_id}/messages`; templates via `options['template_name']`. A send produces only a `wamid` and a `messages` row with `status = sent`: **no billing evidence**. |
| Signed webhook statuses | `MetaWebhookController` verifies `X-Hub-Signature-256`, resolves the connection by `phone_number_id` + WABA, and processes `value.statuses[]`. `GatewayEventProcessor` stores an audit copy but **drops the `raw` key (pricing)** and is pruned after 14 days. Before #101, pricing was discarded. |
| PR #101 (Track B) | Persists one row per (business, provider message id, status) in `whatsapp_message_billing_events` (`insertOrIgnore`): `pricing.billable/pricing_model/category/type`, conversation id/origin/expiry, provider time, HMAC recipient hash, error codes. Own savepoint; never changes webhook processing. Off by default. **It is the only billing evidence in the system.** Gap found: **no recipient market**, which Meta rates depend on → fixed here (§3.1). |
| Phone number / business attribution | A connection belongs to one business; `meta_phone_number_id` / `phone_number_id` identify the WhatsApp business number. #101 attributes each status to the business owning the receiving number only. |
| Billing owner | `whatsapp_connections` has **no** field for who Meta bills. Embedded Signup / coexistence numbers are normally on the restaurant's own WABA (billed directly), but this is not provable from data → new owner record, default `unknown` (§3.3). |
| Meta pricing fields | Per-message pricing (PMP) statuses carry `pricing.billable`, `pricing.pricing_model`, `pricing.category`, `pricing.type`. Values used here are documented assumptions (§7). |
| Cleanup jobs | `whatsapp:prune-gateway-events` (14 days) does not touch billing facts (#101 test). Billing facts had **no** retention → bounded here (§3.6). |
| Phone parsing | No `libphonenumber` in composer → small calling-code table (§3.1). |
| Baileys | Baileys connections send no Meta status webhooks, so they produce no billing facts and no allowance applies (M-4 holds by construction). |

## 3. What was built

### 3.1 Recipient market (additive change to #101's capture, on this branch only)
- Migration `2026_11_16_000001`: nullable `recipient_country_code` (string 4) on `whatsapp_message_billing_events`.
- `CallingCode::of()` — longest-prefix match (3, 2, 1 digits) against the ITU E.164 calling-code list; 7–15 digits required, otherwise `null` (never guessed). Only the calling code is kept (e.g. `92`), never the number.
- `MetaBillingStatusRecorder` writes it. Shared codes `1` (NANP) and `7` (RU/KZ) are one market each — an approximation (§7).

### 3.2 Usage ledger (`WhatsAppUsageLedger`, read-only, derived from captured facts)
- **Delivered** = any `delivered` or `read` status; time = earliest such provider time (else received time). That time decides the period and the month. Send attempts, `sent` alone and `failed` never count as delivered; `failed` without delivery → `failed_not_delivered`.
- Statuses are consolidated per (business, provider message id): duplicates, retries, delayed and out-of-order statuses count once. Statuses are loaded from 31 days before the window so a message delivered before the window is not counted in it.
- **Free / billable / unknown** from Meta's own `pricing.billable` (pricing from `delivered`, else `read`, `sent`, `failed`). Categories from `pricing.category`, else `unknown`. Free messages broken down by `pricing.type`.
- **Allowance per business number per UTC calendar month** (`free_service_messages_per_number_month`, default 1000), counted from the 1st of the month even for a mid-month report. Per month: `allowance_limit`, `service_delivered`, `allowance_used`, `allowance_remaining`.
- **Cross-check, not correction**: `mismatches.billable_within_free_allowance`, `mismatches.free_beyond_allowance`.

### 3.3 Billing owner per number (`WhatsAppBillingOwnershipService`, table `whatsapp_number_billing_owners`)
- Append-only (model update/delete throw). `restaurant_direct` | `orderpilot` | `unknown`; effective time, reason (3–500), SuperAdmin actor.
- Forward only (> 5 min in the past → 422 `WHATSAPP_BILLING_OWNER_RETROACTIVE`); each record later than the current one (409 `…_NOT_LATER`, unique `(phone_number_id, effective_from)` as backstop); the number must be connected to that restaurant (404 `…_NUMBER_NOT_FOUND`); SuperAdmin only (403). Writers per number are serialized (transaction-scoped advisory lock on PostgreSQL), including the first record.
- A message's owner = the record in force at delivery. No record → `unknown`.

### 3.4 Rate card and estimated cost (`WhatsAppRateCardService`, table `whatsapp_rate_versions`)
- Append-only rate versions: market (calling code), category, currency, rate per delivered message (decimal 24,12), effective time, **source reference required**, notes, SuperAdmin. Unique (market, category, effective_from) → 409 `WHATSAPP_RATE_DUPLICATE`. Validation codes `WHATSAPP_RATE_MARKET_INVALID / _CATEGORY_INVALID / _CURRENCY_INVALID / _AMOUNT_INVALID / _SOURCE_REQUIRED`.
- Cost is estimated **only for delivered, Meta-billable messages**: rate in force at delivery for (market, category). Per number: `cost.by_currency`, `cost.by_owner{messages, pkr, unconverted_messages}`, `unresolved_market`, `unresolved_rate`, `rate_version_ids` (evidence), `estimated_complete`. Non-PKR → PKR with the FX snapshot in force at delivery (existing `FxRateSnapshotResolver`). Unknowns are counted, never 0.
- **Estimate ≠ invoice**: `basis: estimated`, `invoice_verified: false` everywhere. Meta invoice reconciliation is **not** built (needs real invoices, §8).

### 3.5 Reporting
- **Restaurant** `GET /api/v1/billing/whatsapp-usage?period_start&period_end` (current tenant only): per own number — delivered by category, free (by reason), billable (by category), unknown pricing, failed-not-delivered, allowance per month, estimated Meta charges by currency, `estimated_complete`, `meta_bills` (`you_directly` / `orderpilot` / `not_confirmed`), `charged_to_wallet: false`, a plain note. No OrderPilot cost, margin or other tenants.
- **SuperAdmin** (inside the existing SuperAdmin commercial-billing group): `GET whatsapp-usage`, `GET whatsapp-usage/businesses/{business}`, `GET|POST businesses/{business}/whatsapp-numbers/{phoneNumberId}/billing-owner` (POST throttled 30/min), `GET|POST whatsapp-rates` (POST 60/min). Period `[start,end)` UTC, default current month, ≤ 366 days.
- **Contribution** (Phase 4 report): each row adds `meta_cost` (`basis: estimated`, `invoice_verified: false`, `orderpilot_borne_estimated`, exact PKR, unconverted / unknown-owner / unresolved counts, `all_evidence_resolved`) and `contribution_after_ai_and_meta` (PAYG only; weekly/mixed excluded with the Phase 4 reason). The Phase 4 AI-only `contribution` is **unchanged**. PAYG totals add `meta_cost_orderpilot_borne_estimated` and `contribution_after_ai_and_meta`.

### 3.6 Retention (proposal, needs privacy sign-off)
- `services.meta.billing_capture_retention_days` = env `META_BILLING_CAPTURE_RETENTION_DAYS`, default **400**, floor **30**. 400 days = a billing year plus a reconciliation margin.
- `whatsapp:prune-billing-events [--dry-run]` deletes rows by `received_at` in chunks of 1,000; scheduled daily 02:30, `withoutOverlapping`, `onOneServer`.
- Rows hold no text, names or full numbers (HMAC hash + calling code). Owner and rate records are small admin records with no customer data; kept (they are the evidence for past estimates).

### 3.7 What is deliberately NOT done
No wallet debit, hold or charge for any Meta usage; no pass-through; no Meta source type on the wallet; no frontend; no add-ons, grace or Phase 6 work; capture stays off by default.

## 4. Files

| File | Change |
|---|---|
| (merge `a8c9aea`) | PR #101 as is: recorder, model, migration `2026_11_13_000001`, webhook hook, config flag, `.env.example`, capture test, `META_BILLING_STATUS_CAPTURE.md` |
| `database/migrations/2026_11_16_000001_add_recipient_country_code_to_whatsapp_message_billing_events.php` | new (additive column) |
| `database/migrations/2026_11_16_000002_create_whatsapp_number_billing_owners_table.php` | new table |
| `database/migrations/2026_11_16_000003_create_whatsapp_rate_versions_table.php` | new table |
| `app/Models/WhatsAppNumberBillingOwner.php`, `app/Models/WhatsAppRateVersion.php` | new, immutable |
| `app/Domain/WhatsApp/Billing/CallingCode.php` | new |
| `app/Domain/WhatsApp/Billing/WhatsAppUsageLedger.php` | new |
| `app/Domain/WhatsApp/Billing/WhatsAppBillingOwnershipService.php` | new |
| `app/Domain/WhatsApp/Billing/WhatsAppRateCardService.php` | new |
| `app/Domain/WhatsApp/Services/MetaBillingStatusRecorder.php` | + `recipient_country_code` |
| `app/Domain/CommercialBilling/Contribution/RestaurantContributionService.php` | + `meta_cost`, `contribution_after_ai_and_meta`, totals, note |
| `app/Http/Controllers/Api/V1/WhatsAppUsageController.php`, `WhatsAppUsageAdminController.php` | new |
| `app/Console/Commands/PruneWhatsAppBillingEventsCommand.php`, `routes/console.php` | new command + schedule |
| `config/services.php` | + retention days, + allowance per number/month |
| `.env.example` | + `META_BILLING_CAPTURE_RETENTION_DAYS`, `META_FREE_SERVICE_MESSAGES_PER_NUMBER_MONTH` |
| `routes/api.php` | + 1 tenant route, + 6 SuperAdmin routes |
| `tests/Feature/MetaBillingStatusCaptureTest.php` | + country code assertion; column set compared sorted (SQLite ignores `after()`) |
| `tests/Feature/Phase5/WhatsAppUsageMeteringTest.php` | new (14 tests) |
| `tests/PostgresConcurrency/PostgresWhatsAppMeteringTest.php` | new (3 tests) |
| `tests/PostgresConcurrency/wallet_worker.php` | + `record_meta_statuses`, `set_whatsapp_owner` actions (statuses file restricted to the temp dir) |
| `docs/billing/BILLING_POLICY_CONTRACT_V1.md` | §10 M-2/M-3 extended, M-6 … M-9; A-9 note; §13.9; §15; §16 |

## 5. Migration impact

- **Additive only.** One nullable column on #101's table, two new tables. No existing row rewritten, no backfill, no data migration. Existing billing facts keep `recipient_country_code = null` → their cost is `unresolved_market` (counted, not 0).
- Requires #101's migration `2026_11_13_000001` first (same branch, ordered by timestamp).
- Rollback: `down()` drops the two tables and the column; no other table depends on them.
- Runtime: nothing is computed on write besides the calling code; reports are derived on read. The new scheduled pruning deletes nothing while the table is empty or capture is off.
- **Not run on any shared or production database.** Verified only on SQLite in-memory and a throw-away PostgreSQL 16 container (fresh `migrate:fresh` each run).

## 6. Test evidence (Windows 11, PHP 8.2.12; throw-away `pgvector/pgvector:pg16`)

| Suite | Result |
|---|---|
| `tests/Feature/Phase5` (SQLite) | **14 passed** (67 assertions) |
| `tests/Feature/MetaBillingStatusCaptureTest.php` (SQLite) | **9 passed** |
| `tests/Feature/Phase4` (SQLite, after contribution change) | **14 passed** (165 assertions) |
| Full backend suite (SQLite) | **2,630 passed, 1 skipped, 0 failed** (16,414 assertions) |
| `PostgresWhatsAppMeteringTest` | **3 passed** (37 assertions); also re-run twice on the same non-fresh DB: passed (rerun-safe) |
| `PostgresConcurrency` (all), fresh DB, run 1 / run 2 | **82 passed / 82 passed** |
| `PostgresFinancialCycle`, fresh DB, run 1 / run 2 | 2 errors, 4 failures, 1 skipped — **identical to the pre-existing baseline** (stale legacy AI budget fixtures; unchanged since Phase 0) |
| Phase 5 + capture + Phase 4 feature tests on PostgreSQL | **14 / 9 / 14 passed** |
| Pint (Phase 5 files only) | passed. `config/services.php` and `routes/api.php` were already non-compliant at the base; Pint's unrelated changes there were reverted and only Phase 5 lines added. |

What the tests prove (selection):
- Evidence, not attempts: a `messages` row with `status = sent`, a `sent`-only status and a `failed` status are not delivered; delivered without pricing is `unknown_pricing`.
- Read-before-delivered, repeated retries and a late `sent` → one message, one billable count, one row per status.
- Allowance per number and per month (two numbers on one restaurant are separate; mid-month report counts from the 1st; new month resets); mismatches reported, Meta's flag kept.
- Rate in force by effective time, market and category; rate version ids returned; missing rate / market counted; USD→PKR via FX (`0.0235 USD × 280 = 6.58`).
- Only `orderpilot` numbers are OrderPilot cost; `restaurant_direct` shown only; `unknown` counted, never attributed.
- Ownership: forward only, tenant-checked (another restaurant's number → 404), invalid owner → 422, owner role → 403, records immutable.
- Contribution: PAYG `contribution` unchanged (AI-only), `contribution_after_ai_and_meta = −24.69` for two 12.345 PKR messages.
- Restaurant view: own numbers only, no `orderpilot_borne`, `charged_to_wallet: false`; SuperAdmin endpoints 403 for an owner.
- **No wallet debit**: after a signed billable webhook, the ledger, the contribution report and the SuperAdmin endpoint, the wallet transaction count and the wallet summary are identical, and `WalletService` has no Meta source type.
- Month boundary end-exclusive (`23:59:59` vs `00:00:00`).
- Pruning: 401-day-old row deleted, recent kept, dry run deletes nothing, 30-day floor enforced.
- **PostgreSQL**: six parallel webhook deliveries of the same 180 statuses (two orders) → exactly 180 rows, each inserted once, 60 messages counted once; bcmath estimate = PostgreSQL `numeric` product; wallet rows unchanged and balance 0. Default limit 1,000: the 1,000th service message free, the 1,001st billable, no mismatches; 23:59:59 of the 31st stays in May; June starts a new allowance. Six parallel owner changes at one instant → exactly one record, the rest `…_NOT_LATER`.
- A PostgreSQL-only defect was found and fixed during testing: a duplicate rate insert aborted an enclosing transaction (500 instead of 409/422). The insert now runs in its own savepoint.

## 7. Meta payload assumptions not verifiable here (need staging evidence)

1. **Pricing fields on PMP statuses**: that `pricing.billable` (bool), `pricing.pricing_model` (`PMP`), `pricing.category` (`service`, `utility`, `marketing`, `authentication`, `authentication_international`) and `pricing.type` (`regular`, `free_customer_service`, `free_entry_point`) arrive as assumed, on `sent` and/or `delivered`. Legacy conversation-based (`CBP`) payloads are captured but not specially interpreted.
2. **Which status carries the final pricing** (we prefer `delivered`, then `read`, `sent`, `failed`), and whether `billable` can change between statuses.
3. **Billing month and timezone**: implemented as the UTC calendar month; Meta may use the WABA's timezone or a different cycle.
4. **The free 1,000 service messages per number per month** (plan §6.1, from 2026-10-01): implemented as configuration and used only for visibility and cross-checking; Meta's `billable` flag stays the evidence.
5. **Market = recipient calling code**: Meta prices by recipient country; `+1` and `+7` are shared codes and treated as one market each. Meta's rate card may group countries differently ("Rest of …" regions) — rates would be recorded per calling code.
6. **Rates are per delivered message**; Meta's currency for a WABA may be USD or a local currency (both supported via FX).
7. **Ownership**: whether a number's WABA has OrderPilot's credit line (OrderPilot-billed) vs the restaurant's own payment method cannot be read from our data; it must be confirmed per number in Meta Business Manager and recorded manually.

**Staging evidence needed before trusting any figure:** a staging WABA with capture on, sending one of each category (service reply, utility template, marketing template, authentication) to a +92 number and one other market; the raw signed webhooks for `sent` / `delivered` / `read` / `failed`; Meta's billing/analytics view for the same messages and day; the WABA's timezone and currency; and one Meta invoice to compare with the estimate.

## 8. Risks and open questions (ranked)

1. **Ownership is manual and defaults to `unknown`**: until SuperAdmin records owners, no Meta cost is attributed (fail closed, by design). Data source still needs sign-off (§15.5).
2. **Rate card is manual**: rates must be entered from Meta's published rate card with a source reference; until then estimates are `estimated_complete: false`.
3. **Retention 400 days is a proposal** (§15.6).
4. **Report cost on very large periods**: the ledger loads and consolidates statuses in memory per request (chunked by 500 messages). Fine for current volumes; a materialised daily rollup may be needed at scale.
5. **#101 dependency**: this branch contains #101's commit; if #101 changes in review, this branch must be re-merged.
6. **Existing captured rows have no market** (only rows captured after this migration do).
7. No Meta invoice reconciliation yet (needs real invoices and a reconciliation contract, like Phase 4 A-8).

## 9. Not done (out of scope, by instruction)

Wallet debits or pass-through for Meta usage; Meta invoice reconciliation; frontend screens; add-on subscriptions; grace period; Phase 6. No merge, deploy, shared/production migration, production data access or setting change. `COMMERCIAL_PAYG_COMMISSION_V2=false`.

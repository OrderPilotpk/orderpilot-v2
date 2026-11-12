# PHASE 4 — Internal AI provider cost accounting and restaurant contribution (report)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` §5.5 / Phase 4 · **Contract:** `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §9 (new A-5 … A-9)
**Date:** 2026-11-12 · **Status:** STOPPED — AWAITING REVIEW. Phase 5 not started.

## 1. Branch, base, PR

| | |
|---|---|
| Branch | `feat/phase-4-ai-cost-contribution` |
| Base | `f181ead` = head of `feat/phase-3-commission-admission` (Draft PR #103), which is stacked on #102 → #100 → `develop` `2e81c9e` |
| PR | Draft, **base `feat/phase-3-commission-admission`** |
| Untouched | PRs #56, #100–#103; `develop`; shared or production DBs and settings. `COMMERCIAL_PAYG_COMMISSION_V2` stays `false`. |

## 2. Trace: managed AI call paths and existing financialization (read before any change)

| Step | Where | What it records |
|---|---|---|
| Call sites (business always known) | `Domain/Agent/Integration/AgentKernelConversationHandler.php` (customer conversations), `Domain/AI/Services/NativeChatbotEngine.php`, `Domain/AI/Evaluation/GroundingJudge.php` (evaluation), embeddings `GeminiEmbeddingClient` / `TitanEmbeddingClient` (recorded only when a business id is passed) | — |
| One row per provider attempt | `Domain/AI/Metering/{Gemini,Bedrock}ProviderCallRecorder` → `ai_provider_calls` | `business_id` (required FK), `conversation_id`, `ai_run_id`, `provider`, `provider_mode` (`managed` / `business_api` = BYOK), `requested_model` / `actual_model`, `attempt_index`, `status` (success/failed/prepared), `metering_state` (prepared/finalized/incomplete), token counts, `started_at` / `completed_at`. Retries are separate rows with their own usage, so there are no parent/child duplicates to collapse. |
| Pricing | `Domain/AI/Pricing/ProviderCallPricingService` + price catalog (`ai_model_pricing_versions`) | `provider_cost_usd` (decimal 24,12), `cost_status` (`calculated` / `no_usage` / `unresolved`), `pricing_version_id`, `cost_breakdown`. Bedrock stays `unresolved` unless `ai.bedrock.pricing_enabled`. |
| FX + financialization | `Domain/AI/Financial/AiProviderCallFinancializer` with `FxRateSnapshotResolver` (exactly one manual snapshot must cover the call time) | `fx_rate_snapshot_id`, `provider_cost_pkr` (decimal 24,12), `financial_status` (`pending`, `calculated`, `internal_only`, `not_billable` = BYOK, `unresolved_fx`, `unresolved_fee`, `no_provider_cost`), `financial_breakdown` (USD, FX rate/source, PKR). Also the **retired** managed-fee mark-up (`managed_service_fee_pkr`, `billable_ai_total_pkr`). |
| Late resolution | `ai:financialize-provider-calls` (scheduled every 5 min) | Retries `pending` / `unresolved_fx` / `unresolved_fee` when `cost_status = calculated`. Unpriced calls (`cost_status ≠ calculated`) are **not** re-priced automatically. |
| Wallet | `WalletService` source types are only `wallet_topup`, `restaurant_order` | No AI path reaches a wallet (invariant test unchanged). |
| Legacy AI billing | `AiSpendReservationSettlementService`, AI budget, AI statements (retired) | Not used by Phase 4. |

**Conclusions used by the design.**
- OrderPilot's AI expense = `provider_cost_pkr` of managed calls. The mark-up columns are not cost and not revenue.
- `unresolved_fee` rows have a known provider cost: only the legacy fee is unresolved.
- `unresolved_fx` means the USD cost is known but the PKR cost is not.
- `no_provider_cost` covers two different cases: a genuine no-usage call, and a call whose cost is unknown. They are separated with `cost_status`.

## 3. What was built (read-only reporting + one append-only record)

| Requirement | Implementation | Evidence |
|---|---|---|
| 2 Attribute cost by restaurant, provider, model, period | `Contribution/AiProviderCostLedger`: one pass over the period's calls (`lazyById`). Per restaurant and per `provider|model` (actual, else requested). Period = the call's own time (`started_at`, else `created_at`), `[start,end)` UTC. | per-model test; period-boundary test (start in, end out, `created_at` fallback) |
| 3 Preserve tokens, pricing version, FX, unresolved status | Nothing is written to calls. Tokens are summed; unresolved states are exposed per bucket; the FX snapshot stays on each call (`financial_breakdown.fx`). | late-resolution test checks the FX rate preserved on the call |
| 4 Gross commission, refunds, net, AI cost, contribution per restaurant | `Contribution/RestaurantContributionService`:<br>• **gross** = charged billing entries by order completion (same rule as the Finance overview);<br>• **refunded** = reversals of order debits by posting time (contract R-4);<br>• **net** = gross − refunded;<br>• **AI cost** = estimated, resolved PKR (rounded half-up once per restaurant);<br>• **contribution** = net − AI cost, labelled "after estimated AI provider cost (before Meta, other direct costs and overhead)";<br>• totals = sums of the rounded rows. | figures test (PKR 60 commission, exact PKR 153.736790092280 → 15,374 paisa, contribution −9,374); refund-period test |
| 5 AI cost never a wallet charge | No write path. The report reads; it never posts. | wallet summary and row count identical before and after 5 calls + financialization + report; Postgres: wallet untouched by parallel financialization |
| 6 No double counting; top-ups not revenue | Derived from immutable rows, so re-financializing is idempotent. The legacy mark-up is ignored. Top-ups are shown separately as `wallet_topups_received`. | the mark-up (PKR 70) is excluded; financialize ×2 gives the same figures; top-ups 50,000 sit beside contribution 6,000 |
| 7 No-order, failed and unresolved calls | Every call falls in exactly one bucket: `resolved` / `unconverted` / `unpriced` / `no_usage` / `metering_incomplete` / `byok`. Failed calls with usage are costed. A restaurant with AI cost and no orders is listed. Unknown cost marks `complete: false` and is **never 0**. | bucket counts test; "AI cost and no orders → negative contribution" test |
| 8 Estimated vs invoiced | Per-call and per-restaurant costs are labelled `basis: estimated`. New append-only `ai_provider_invoice_records` (a SuperAdmin records the provider invoice for a provider and period; corrections supersede; update and delete refused). `AiProviderInvoiceService::compare()` reports invoiced, estimated (managed calls of that provider and period), difference, and calls with unknown cost. Invoices are **not allocated** to restaurants, and nothing is called "verified". | invoice test: invoiced 0.62 vs estimated 0.50 → difference 0.12, 1 unknown-cost call → `estimate_complete: false`; BYOK and other providers excluded; per-restaurant cost unchanged by the invoice; duplicate → 409; correction replaces the current record; negative → 422; update → immutable |
| 9 PostgreSQL accounting and concurrency; late resolution; history | `PostgresAiCostAccountingTest` (3); feature tests for late FX resolution landing in October, November unaffected; refunds in a later period; history unchanged | §6 |
| 10 Preserve pricing and ledger history | No change to pricing versions, wallet ledger, billing entries or AI call rows | full suite + Postgres suites |
| Access | SuperAdmin-only routes. The restaurant never sees provider cost or margin. | owner → 403 on all three endpoints |

**API (SuperAdmin):**
- `GET /api/v1/superadmin/commercial-billing/contribution?period_start&period_end&page&per_page`: rows, totals, notes and `provider_invoices` overlapping the period
- `GET …/contribution/businesses/{business}`
- `GET …/ai-provider-invoices`
- `POST …/ai-provider-invoices` (throttled)

The period defaults to the current month and may be at most 366 days. No UI in this phase (Phase 9).

## 4. Files

**New**
- `app/Domain/CommercialBilling/Contribution/AiProviderCostLedger.php`
- `app/Domain/CommercialBilling/Contribution/RestaurantContributionService.php`
- `app/Domain/CommercialBilling/Contribution/AiProviderInvoiceService.php`
- `app/Http/Controllers/Api/V1/RestaurantContributionAdminController.php`
- `app/Models/AiProviderInvoiceRecord.php`
- `database/migrations/2026_11_15_000001_create_ai_provider_invoice_records_table.php`
- `tests/Feature/Phase4/RestaurantContributionTest.php` (10 tests)
- `tests/PostgresConcurrency/PostgresAiCostAccountingTest.php` (3 tests)
- this report

**Changed**
- `routes/api.php`: 4 SuperAdmin routes
- `tests/PostgresConcurrency/wallet_worker.php`: `financialize_ai_calls`, `record_ai_invoice` actions (+16 lines)
- `docs/billing/BILLING_POLICY_CONTRACT_V1.md`: §9 A-5 … A-9

No change to any existing service, model or calculation. Frontend unchanged.

## 5. Migration impact

- One new table, `ai_provider_invoice_records`: uuid id; provider; `[period_start, period_end)`; `invoiced_amount_usd` decimal(24,12); `invoice_reference`; notes; `supersedes_id` unique; `recorded_by_id`; `created_at`. Unique `(provider, invoice_reference)` and a period index.
- No existing table is altered and no row is written.
- Rollback: `migrate:rollback --step=1` drops the table.
- Verified on a throw-away PostgreSQL 16: migrate → rollback → migrate. Not run on any shared or production database.

## 6. Test evidence (Windows 11, PHP 8.2.12, Node 24.22; throw-away `pgvector/pgvector:pg16`)

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Phase4` | **10 passed** (120 assertions) |
| Full backend `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | **2603 passed, 1 skipped, 0 failed** (16,258 assertions). The skip is T15 (Phase 7). |
| `PostgresAiCostAccountingTest` | 5 consecutive runs on the **same** DB (no reset): OK (3 tests) each |
| ↳ exact accounting | 3 restaurants × 120 calls with 12-decimal costs: report = PostgreSQL `SUM(provider_cost_pkr)` to 12 decimals, per restaurant; BYOK counted, not costed |
| ↳ parallel financialization | 6 processes run `ai:financialize-provider-calls` at once over 40 pending calls → all 40 resolved once, report = exact expected sum, wallet untouched |
| ↳ parallel invoice | 6 processes record one reference → 1 row, 5 × `AI_PROVIDER_INVOICE_DUPLICATE` |
| `PostgresConcurrency` suite after `migrate:fresh` | **OK (76 tests)** on two consecutive fresh databases (73 + 3) |
| `PostgresFinancialCycle` | 2 errors, 4 failures, 1 skipped: **pre-existing**, identical to Phases 0–3 (stale legacy AI-budget suite, not in CI) |
| Phase 1/3/4 + `AiFinancializationTest` + `AiBillingApiTest` against PostgreSQL | **82 passed, 1 skipped** |
| Frontend `vitest` (cwd `D:\…`) / `tsc --noEmit` | **118 files / 1054 tests passed** / **0 errors** (no frontend change) |
| `pint --test` on new or changed PHP | pass (`routes/api.php` already failed on the base; not reformatted) |

**Problems hit while testing (all in my tests, all fixed):**
- My helper was first named `call()`, which collides with Laravel's HTTP helper (fatal error). Renamed to `aiCall()`.
- The first Postgres test seeded PHP's **global** `mt_rand`. Faker uses the same generator, so a rerun on the same DB repeated user emails (`users_email_unique`). Switched to `random_int`.
- An FX snapshot fixture would overlap itself on a rerun, which the resolver correctly refuses. It now uses `firstOrCreate`.

## 7. Risks and open questions (ranked)

1. **Bedrock calls are "unpriced" by default.** `ai.bedrock.pricing_enabled` is false, so managed Bedrock calls never get a USD cost. If production uses Bedrock, their cost shows as unpriced and every affected contribution is `complete: false`. It is not hidden as 0, but it is not costed either. Enabling Bedrock pricing is a separate config/catalog decision.
2. **FX is entered by hand.** Without a snapshot covering a call's time, costs stay "unconverted" until one is added. Then they land in their original period, so past months can still change while they have unresolved calls. A monthly FX-entry routine is needed.
3. **Estimates only.** Per-restaurant AI costs are estimates. Invoices are compared at provider/period level and are not allocated to restaurants. The reports say so (`basis: estimated`).
4. **Unpriced calls are never re-priced automatically** (pre-existing behaviour). A re-pricing job for calls priced after a catalog fix is a follow-up.
5. **Performance:** the report reads all calls of the period (batched, 1,000 rows at a time) and paginates the computed rows. That is fine for an admin report today; at large volumes, monthly pre-aggregates (derived, rebuildable) would be the next step.
6. **Period mismatch:** commission gross is by order completion, refunds by posting time, AI by call time. A refund or a late-priced cost can therefore move a figure into a later or earlier month. This is documented in `notes`.
7. **Not included:** Meta messaging cost (Phase 5), other direct costs, overhead, and weekly-statement adjustments. "Contribution" is labelled accordingly.
8. `provider_mode` NULL (legacy rows) is treated as OrderPilot-paid (counted as expense), the conservative choice.
9. Evaluation calls (`GroundingJudge`) are attributed to the business in their context. If evaluations run against real restaurants, that cost appears in their contribution; a dedicated evaluation tenant would separate it.
10. Carried over: no Postgres CI gate; stale `PostgresFinancialCycle`; local `.env` overrides needed for 4 tests.

## 8. Not done

No Meta charging, add-ons, grace, or UI. No change to commission rates or the activation switch (still off). No merge, deploy, shared or production migration, production setting or data access. PRs #56 and #100–#103 unchanged.

```text
PHASE: 4 — AI costing and restaurant contribution reporting (backend)
BRANCH: feat/phase-4-ai-cost-contribution (stacked on feat/phase-3-commission-admission / PR #103)
BASE HEAD: f181ead
NEW COMMIT(S): see PR
PR: Draft, base feat/phase-3-commission-admission
SCOPE CHANGED: §4 — read-only reporting services, SuperAdmin API, one append-only table
ROOT CAUSE(S): no per-restaurant AI cost/contribution view; estimate vs invoice not distinguishable — §2/§3
IMPLEMENTATION: §3
FINANCIAL/ACCESS INVARIANTS: AI never on a wallet; no double counting; top-ups not revenue; unresolved never 0; SuperAdmin only — pass
MIGRATION IMPACT: §5 — additive new table only
TESTS RUN: §6
TESTS NOT RUN: vite build, Playwright/Cypress E2E, staging, CI
RISKS/OPEN QUESTIONS: §7
STAGING/PROD CHANGES: NONE
NEXT PHASE: Phase 5 — recommendation only; not started
STATUS: STOPPED — AWAITING REVIEW
```

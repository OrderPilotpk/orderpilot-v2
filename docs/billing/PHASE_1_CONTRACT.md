# PHASE 1 — Final business contract and safety tests (report)

**Plan:** `ORDERPILOT_COMMISSION_PAYG_MASTER_IMPLEMENTATION_PLAN_V1_1.md` (§21 binding). **Date:** 2026-11-12.
**Status:** STOPPED — AWAITING REVIEW. Phase 2 not started.

---

## 1. Deliverables

| Deliverable | Where |
|---|---|
| Billing/trial/wallet/commission/subscription-compatibility/refund/Meta/access contracts, error mapping, invariants, rule→test map | `docs/billing/BILLING_POLICY_CONTRACT_V1.md` |
| Phase 0 report preserved + dated evidence addendum | `docs/billing/PHASE_0_BASELINE.md` (original sections unchanged; "Addendum A" appended) |
| Characterization tests (green, today's behaviour) | `backend/tests/Feature/Phase1/BillingBaselineCharacterizationTest.php` — 18 tests |
| Target specifications (skipped until built) | `backend/tests/Feature/Phase1/BillingContractTargetSpecTest.php` — 12 tests |
| Six baseline failures — investigation | §4 below |
| PostgreSQL concurrency requirements and blockers | §5 below |
| This report | `docs/billing/PHASE_1_CONTRACT.md` |
| Track B (separate branch): Meta status billing-fact capture | branch `feat/meta-billing-status-capture`, see §7 |

**No application code, migration, configuration, schedule or frontend change is in the Phase 1 branch.** It adds two test files and three Markdown files.

## 2. Branches

| | Phase 1 (Track A) | Track B |
|---|---|---|
| Branch | `docs/phase-1-billing-contract` | `feat/meta-billing-status-capture` |
| Base | `2e81c9ee76467925e72cc6efbb81e023aebda8a2` (`origin/develop`) | same |
| Commits | `68fbca0` (tests + contract + Phase 0 report), plus the commit adding this report | `ff9582b` |
| Upstream tracking | none (cannot push to `develop` by accident) | none |
| PR #56 | not touched | not touched |

## 3. How the tests are organized

- **Characterization** (`#[Group('phase1-characterization')]`). All pass now.
  - `INVARIANT` tests describe rules the contract keeps. The most important is `test_invariant_the_wallet_ledger_has_no_ai_source_type`, the "no AI surcharge" guard, which must stay green in every phase.
  - `legacy_*` tests pin behaviour the contract changes. Each docblock names the phase that changes it. That phase must invert or delete the test in the same PR and enable the matching target. A `legacy_*` test failing in any other PR signals an unplanned behaviour change.
- **Targets** (`#[Group('phase1-target')]`). Every test calls `markTestSkipped('PENDING Phase N (Dx): …')` with the reason, followed by the intended assertions. They are reported as **skipped, never as passing**. Routes marked PROPOSED (D6 refund, 409/422 codes) are proposals for review.
- Run only these: `php artisan test --filter='BillingBaselineCharacterizationTest|BillingContractTargetSpecTest'`

### Characterization list (18 pass)

| Test | Kind | Pins | Changes in |
|---|---|---|---|
| signup_starts_no_trial_and_approval_starts_it | invariant | T-1/T-2 | — |
| legacy_repeat_approval_resets_the_trial_end_while_pricing_keeps_the_original_end | legacy | N1 (P0) | Phase 2 |
| legacy_zero_trial_days_creates_a_paid_subscription_and_the_trial_never_expires | legacy | N2 (P0) | Phase 2 |
| legacy_negative_trial_days_are_accepted | legacy | N2 | Phase 2 |
| legacy_approval_commits_without_any_pricing_when_the_template_is_missing | legacy | pitfall 5 / T03 | Phase 2 |
| legacy_an_active_paid_subscription_bypasses_trial_expiry | legacy | pitfall 6 / D4 | Phase 2 |
| a_top_up_verified_during_the_trial_is_credited_and_the_trial_end_is_unchanged | invariant | T-4 | — |
| legacy_trial_wallet_state_is_insufficient_even_when_funded | legacy | display defect | Phase 2 |
| a_capped_global_payg_restaurant_with_funds_is_admitted_after_the_trial | invariant (today) | control for pitfall 4 | Phase 3 (re-express without cap) |
| legacy_a_capless_override_blocks_a_funded_restaurant_after_the_trial | legacy | pitfall 4 / §21.3-8 | Phase 3 |
| legacy_expired_unfunded_prepaid_storefront_stays_open | legacy | pitfall 8 | Phase 7 |
| legacy_a_negative_wallet_refuses_a_zero_amount_hold | legacy | D5 | Phase 2/3 |
| legacy_launch_fallback_terms | legacy | pitfall 2 | Phase 3 |
| legacy_current_fee_includes_delivery_and_is_capped | legacy | pitfall 3 (PKR 66 / 60 / 75) | Phase 3 (old versions keep this) |
| the_eligible_value_has_no_tax_or_tip_component | invariant | C-3 | — |
| legacy_reverse_settlement_has_no_caller_in_the_application | legacy | D6 | Phase 3 |
| invariant_the_wallet_ledger_has_no_ai_source_type | **invariant (P0)** | A-1 | never |
| legacy_managed_ai_runtime_is_always_authorized | legacy | §21.3-6 | Phase 4/7 |

**New finding while writing the tests:** re-approving an already-PAYG business returns `commercial_pricing: template_not_configured`, not `already_priced`. The provisioner treats the business as "not new" and checks the weekly template before checking for existing pricing. So the SuperAdmin is told pricing is missing when it isn't. This is pinned in the repeat-approval test and will be resolved by D3's 409.

### Target list (12 skipped)

D3 repeat approval 409 · D3 `trial_days` 422 · D3 exactly-14-days/end-exclusive · T03 no half-approved business · D4 zero-amount compatibility subscription with no trial bypass · D5 zero hold allowed on a negative wallet, positive refused · D2 5% items-only with no cap (PKR 2,000 + PKR 200 delivery → 10,000 paisa) · T12 order-specific admission with no `PHP_INT_MAX` · D1 creation-time pin across the trial boundary (placeholder for a Phase 2 end-to-end test) · D6 SuperAdmin full refund exactly once (PROPOSED route) · T15 grace pause · trial `wallet_state` reflects funds.

## 4. The six Phase 0 backend failures — investigation

Each was traced to a cause with direct evidence. **None is a code defect. Four come from this machine's local `backend/.env`, and two from Windows Defender.** I did not assume Windows; the evidence is below.

| # | Test | Root cause | Evidence |
|---|---|---|---|
| 1 | `MenuFlyerStorageAndMediaDeliveryTest > 6 baileys gateway sends valid payload structure` | Local `.env` sets `BAILEYS_GATEWAY_URL=http://127.0.0.1:3011`. `phpunit.xml` doesn't pin it, and the test fakes `http://localhost:3001/...` (the config default, `config/services.php:35`), so the request misses the fake. | `BAILEYS_GATEWAY_URL=http://localhost:3001 php artisan test --filter='WhatsAppLidAndJidRoutingTest\|MenuFlyerStorageAndMediaDeliveryTest'` → **17 passed** |
| 2 | `WhatsAppLidAndJidRoutingTest > gateway service sends target jid…` | same | same run |
| 3 | `WhatsAppLidAndJidRoutingTest > real e164 phone sending still works` | same | same run |
| 4 | `TrustedProxyTest > a sender outside the private ranges is not trusted at all` | Local `.env` `APP_URL` starts with `https://`, which triggers `URL::forceScheme('https')` (`AppServiceProvider.php:99-101`), so `isSecure()` is true even for an untrusted sender. | `--filter=TrustedProxyTest`: 1 failed / 5 passed; with `APP_URL=http://localhost` → **6 passed** |
| 5 | `UploadExtensionSafetyTest > a php script pretending to be an image is not stored` | Windows Defender quarantines the fixture file (it contains a classic web-shell line, `system($_GET["c"])`), so `finfo` can't open it and the request returns 500. | A probe script wrote the same content to a temp file: `exists, open-FAIL: … Invalid argument`; benign PHP content: `open-ok`. `Get-MpThreatDetection` shows ThreatID **2147753919** on `…\Temp\php4A40.tmp` at 13:43:48, **the exact file in the Phase 0 trace**, and on the probe file. |
| 6 | `UploadExtensionSafetyTest > the helper refuses a type outside the allow list` | same | same |

**CI comparison:** `ci.yml` copies `.env.example` (`APP_URL=http://localhost`, `BAILEYS_GATEWAY_URL=http://localhost:3001`) and runs on `ubuntu-latest`, so none of the three causes applies there. **I did not trigger CI from here**, so CI's actual result for this SHA is unverified until the PR runs it.

**Recommended follow-up (not done here, because it would change test infrastructure outside Phase 1 scope):** pin `BAILEYS_GATEWAY_URL` and `APP_URL` in `phpunit.xml`, as it already does for the DB and agent flags ("never inherit a local .env"). Developers on Windows should exclude the test temp path from Defender, or the fixture could be generated so it isn't a known signature.

**After the env fix, this machine's baseline is 2 failures (Defender), not 6.**

## 5. PostgreSQL concurrency testing — requirements and blockers

**Run in this phase** (throw-away container, no repository secrets, nothing shared):

```bash
docker run -d --name op-p1-pg -e POSTGRES_DB=orderpilot_concurrency_test -e POSTGRES_USER=orderpilot_test \
  -e POSTGRES_PASSWORD=orderpilot_ci_only -p 55432:5432 pgvector/pgvector:pg16
cd backend
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_DATABASE=orderpilot_concurrency_test \
       DB_USERNAME=orderpilot_test DB_PASSWORD=orderpilot_ci_only   # real env vars win over the ignored .env.pgsql.testing
php artisan migrate --force --env=pgsql.testing                     # all 97 migrations: OK
php vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite PostgresConcurrency      # OK (65 tests, 657 assertions)
php vendor/bin/phpunit -c phpunit.pgsql.xml --testsuite PostgresFinancialCycle   # 12 tests: 2 errors, 4 failures, 1 skipped
```

| Suite | Result | Interpretation |
|---|---|---|
| PostgresConcurrency (8 files: wallet, commercial accounting, commercial billing, orders, agent ordering, knowledge, catalog, general) | **65/65 OK** | Wallet holds/settle/top-up races and order concurrency are green at the baseline. |
| PostgresFinancialCycle | **6 not passing** (missing `AiSpendReservation`, "insufficient prepaid budget denies execution", Gemini fake response) | All in the **legacy AI-budget path** that `26d9a7a` (2026-09-30, `authorizeManagedRuntime`) retired. The suite has only had formatting changes since (`aec69d1`) and **no workflow runs it**. Stale, pre-existing, and not a wallet regression. It must be updated or formally retired before Phase 4 relies on it. |

**Requirements for Phases 2/3 and later (financial gate, plan §21.4):**
1. Any change touching approval provisioning, `WalletService`, `WalletOrderLifecycle`, `RestaurantOrderService::createFromCart`, pricing resolution or admission must pass **all of `PostgresConcurrency`** on PostgreSQL 16, and add new races where behaviour changes. In particular: order-specific admission vs concurrent orders (T11), the D5 zero hold vs a concurrent reversal, the D6 refund replay vs a concurrent settle, and concurrent double approval (D3).
2. **CI gap (blocker for an automated gate):** `wallet-postgres.yml` triggers only on four old branch names and `workflow_dispatch`, and runs only `--filter PostgresWalletConcurrencyTest`. `ci.yml` uses SQLite. Today a Phase 2/3 PR into `develop` would **not** run Postgres automatically. **Recommendation (needs approval because it changes CI):** add `pull_request` to `develop` with path filters `backend/app/Domain/CommercialBilling/**`, `backend/app/Domain/Restaurant/**`, `backend/database/migrations/**`, and run the whole `PostgresConcurrency` suite. Until then, every financial PR must attach a manual `workflow_dispatch` run or the local commands above.
3. Local blocker found in Phase 0 (Docker daemon not running) is resolved: Docker Desktop 29.8.2 was started and the container above used.
4. Track B's new table was also verified on Postgres (§7).

## 6. Test commands and results (this machine, Windows 11, PHP 8.2.12)

| Command | Branch | Result |
|---|---|---|
| `php artisan test tests/Feature/Phase1` | Phase 1 | **18 passed, 12 skipped** (73 assertions) |
| `BAILEYS_GATEWAY_URL=http://localhost:3001 APP_URL=http://localhost php artisan test` | Phase 1 | **2535 passed, 12 skipped, 2 failed** (Defender #5/#6). That's the Phase 0 baseline of 2513, plus the 4 env-caused tests now passing, plus 18 new. |
| same | Track B | **2526 passed, 2 failed** (Defender #5/#6). Baseline 2517 + 9 new. |
| `php artisan test tests/Feature/MetaBillingStatusCaptureTest.php` | Track B | **9 passed** (43 assertions) on SQLite |
| same file via a temporary `phpunit.xml` copy pointing at PostgreSQL 16 (kept outside the repo) | Track B | **OK (9 tests, 43 assertions)** |
| `migrate` → `migrate:rollback --step=1` → `migrate` on PostgreSQL 16 | Track B | OK; `\d whatsapp_message_billing_events` shows the unique key, indexes and FK as designed |
| PostgresConcurrency / PostgresFinancialCycle | develop baseline | 65/65 OK / 6 stale legacy failures (§5) |
| `vendor/bin/pint --test` on every new file | both | pass. `MetaWebhookController.php` and `config/services.php` already failed Pint on `develop` (verified on the base files); I didn't reformat them, to keep the diff minimal. |
| Frontend (`vitest`, `tsc`) | — | **Not re-run**: neither branch changes frontend code. The Phase 0 results stand: 1048/1048 tests and 0 type errors, with the `--root D:/…` workaround. |
| `vite build`, Playwright/Cypress, staging, CI | — | **Not run** |

## 7. Track B — Meta status billing-fact capture (draft, separate)

Branch `feat/meta-billing-status-capture` @ `ff9582b`. Full design: `docs/billing/META_BILLING_STATUS_CAPTURE.md` on that branch.

- **What it does:** one additive table, `whatsapp_message_billing_events`. For each signed and attributed Meta status it stores the business number id, wamid, status, `pricing.billable/pricing_model/category/type`, conversation id/origin/expiry, provider timestamp, numeric error codes, and an HMAC of the recipient. **No content, names, recipient number or amounts.** Rows are deduplicated per (business, wamid, status), captured even when the message isn't stored yet, and not removed by the 14-day audit cleanup.
- **Safety:**
  - The switch `META_BILLING_CAPTURE_ENABLED` defaults to **false**.
  - The insert runs in its own transaction, which becomes a savepoint when nested. This was found necessary on PostgreSQL: there, a failed insert aborted the surrounding transaction and turned the webhook into a 500. SQLite never showed this.
  - Any failure is logged as `META_BILLING_CAPTURE_FAILED` with no customer data, and webhook processing is unchanged (tested).
  - `GatewayEventProcessor`, the sanitizer, message status handling and the prune command and its schedule are untouched.
- **Diff:**
  - New files: migration, model, recorder service, 9 tests, design doc.
  - Changed files: `MetaWebhookController.php` (+21 lines), `config/services.php` (+3), `.env.example` (+2).
- **Not included:** rates, allowance, charges, UI, backfill (the dropped history can't be recovered) and alerting infrastructure (the alarm is proposed for separate ops approval).
- **Needs approval before:** merge, any migration on staging/production, setting the switch, and the alarm.

## 8. Unresolved risks (ranked)

| # | Risk | Status |
|---|---|---|
| 1 | P0 defects N1 (repeat approval), N2 (`trial_days`), T03 (half-approved) are live in `develop`. They're pinned by tests, but **not fixed** (that's Phase 2). Exploitability is SuperAdmin-only (the API route sits behind `EnsureSuperAdmin`, and the shipped UI never sends `trial_days`). A standalone hotfix can be proposed if you consider accidental double-clicks a real risk. | open |
| 2 | Capless-override cohort (pitfall 4) may already block funded production restaurants. **Production exposure is unknown**: Track C (counts-only inventory) has not been authorized or run. | open, needs Track C |
| 3 | No automated Postgres gate for PRs into `develop` (§5.2). | open, CI change needs approval |
| 4 | `PostgresFinancialCycle` is stale (legacy AI budget). | open, Phase 4 prerequisite |
| 5 | Each day Track B stays unmerged and disabled, more Meta pricing evidence is permanently lost. | open, awaiting your decision |
| 6 | Meta webhook payload shape (`pricing.type`, `pricing_model` values) was taken from Meta's current documentation and fixtures. It has **not** been checked against a live Meta payload from this account. | open; verify on staging after approval |
| 7 | Retention for captured Meta facts (PROPOSED 400 days) and the pruning job need privacy sign-off. | open |
| 8 | Product sign-offs listed in contract §15 (final rate, max order value, grace, add-on prices, pass-through, trial setting). | open |
| 9 | The local `.env` leaks into the default test run (§4). A fix in `phpunit.xml` is proposed. | open, low |

## 9. Explicitly not done

No Phase 2+ code. No merge, deploy, migration on any shared database, production configuration or production data access. PR #56 untouched. No customer pricing or historical transaction changed. Docker/Postgres was used only as a local, throw-away container.

```text
PHASE: 1 — Final business contract and safety tests
BRANCH: docs/phase-1-billing-contract   (Track B: feat/meta-billing-status-capture)
BASE HEAD: 2e81c9ee76467925e72cc6efbb81e023aebda8a2
NEW COMMIT(S): 68fbca0 + report commit   (Track B: ff9582b)
PR: see the hand-off message (branches pushed for review; PRs to be opened as drafts)
SCOPE CHANGED: Phase 1 = 2 test files + 3 docs; Track B = see §7
ROOT CAUSE(S): §4 (six failures), contract §§3-11
IMPLEMENTATION: none in Phase 1 (tests/docs only); Track B capture-only
FINANCIAL/ACCESS INVARIANTS: characterized; AI-surcharge invariant guarded; Postgres concurrency 65/65
MIGRATION IMPACT: Phase 1 none; Track B one additive table, rollback = drop table
TESTS RUN: §6
TESTS NOT RUN: frontend re-run (no FE change), vite build, E2E, staging, CI
RISKS/OPEN QUESTIONS: §8
STAGING/PROD CHANGES: NONE
NEXT PHASE: Phase 2 — recommendation only; not started
STATUS: STOPPED — AWAITING REVIEW
```

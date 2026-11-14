# AI cost anomaly monitoring (internal, read-only)

**Branch:** `feat/ai-cost-anomaly-monitoring` (from Phase 10 head `981b5d5`) · **Status:** Draft for review · **Bot behaviour: unchanged.**

## 1. What it is

Three internal notices added to the **existing** platform-owner alert email (`BotAlertService`, scheduled every 5 minutes by `bot:alert`, mailed only when `ALERTS_ENABLED`, with the existing 6-hour cooldown). It reads the per-call ledger `ai_provider_calls` — the same table and the same call classification (`AiProviderCostLedger::bucketOf`) that the restaurant contribution report uses — and tells the owner when managed-AI provider cost looks unusual.

| Notice (alert code) | Raised when | Never raised when |
|---|---|---|
| `ai_cost_spike:{business}` | A restaurant's **resolved** estimated cost in the last 60 min is more than 5× its own busiest hour of the previous 7 days, with at least 20 managed calls in the window. **Every** restaurant is checked; the listing cap (5, worst multiple first, plus an `ai_cost_spike_more` count) applies only to the anomalies found | the restaurant has fewer than 24 distinct hours of history; fewer than 20 calls; increase ≤ 5×; BYOK calls; the only "cost" is unresolved |
| `ai_cost_unresolved` | at least 20 managed calls in the last 24 h (older than 30 min) and ≥ 25 % have no resolved cost (unpriced, not yet in PKR, or usage never finalized) | calls younger than 30 min (financialization is asynchronous); genuine `no_usage` zeros; fewer than 20 calls; < 25 % |
| `ai_cost_run_loop:{run}` | one AI run made ≥ 40 provider calls in the window | below 40 calls; BYOK |

Every threshold is an environment-configurable **monitoring** threshold in `config/alerts.php` (`ai_cost.*`). None is a spending cap, none is a price, none changes any behaviour.

## 2. What it does NOT do (constraints, and how they are enforced)

No new AI limit, no automatic shutdown, no charge to a restaurant, no change to any customer reply, tool, prompt, model, routing, history, rate limit, order flow or AI availability. It never blocks, delays or reroutes a provider call.

- **Not in the request path.** It is called from exactly one place: `BotAlertService::problems()`, which only the scheduled command, the dry-run command and nothing in a customer/AI request uses for decisions. A test scans `app/` and fails if any other file references `AiCostAnomalyMonitor` (`test_the_monitor_is_referenced_only_by_the_scheduled_alert_service_never_by_the_ai_request_path`).
- **Read-only.** A test records every SQL statement of a run and fails unless each one starts with `select`, and checks row counts and a hash of the whole ledger are unchanged.
- **Failure-isolated.** The call is wrapped in `try/catch`: if monitoring throws, the other alerts (WhatsApp token, failed sends, stuck turns, queue…) are unaffected (tested). `BotAlertService` is resolved lazily, so constructing it is exactly as before for its other caller (`BusinessIncidentService::recipients()`).
- **Switch:** `AI_COST_MONITOR_ENABLED=false` returns nothing.

## 3. Financial honesty

- Costs are OrderPilot's **estimate** (provider USD rate card × the FX snapshot of the call). Every spike message says "Estimate … not an invoice". Nothing is called invoice-verified.
- **Only resolved calls are ever summed into an amount** (USD and PKR both known, usage finalized). Unpriced, unconverted and unfinalized calls are counted and disclosed ("N more call(s) in the window have no resolved cost yet and are NOT included") and are **never turned into an amount**; the unresolved notice contains no money figure ("cost is unknown, not zero").
- BYOK calls (the restaurant pays its own provider) are excluded; a genuine `no_usage` zero is neither cost nor gap.
- The SQL used for the 24 h and baseline aggregates mirrors `bucketOf`; tests build every kind of call (SQLite **and** PostgreSQL, rows with and without `started_at`) and assert the monitor's tally equals the ledger's own classification.
- **Same time attribution as the ledger:** a call belongs to a period by `started_at`, or by `created_at` when it has none (`AiProviderCostLedger::summarize`). See §9.

## 4. False-positive protections

1. **Own-history baseline, busiest hour, not an average** — a lunch rush is compared with last week's busiest hour; a quiet restaurant is not "spiking" against its night hours.
2. **No judgement without history** — fewer than 24 distinct active hours in the past 7 days → silent (new/quiet restaurants).
3. **Minimum volume** — fewer than 20 calls in the window is noise whatever it costs.
4. **5× multiplier** (≥ 1.5 enforced in code) and a strictly-greater comparison.
5. **Unresolved cost never counts** towards a spike, and the unresolved notice has a 30-minute grace plus a minimum volume and a 25 % share.
6. **Cooldown** — the existing per-code 6-hour cooldown applies; codes are per restaurant/run so one noisy restaurant cannot mask another.
7. **Cap** — at most 5 restaurants/runs listed per signal per run.
8. **Healthy synthetic traffic** (200,000 calls, 40 restaurants, 5 % unresolved) raises nothing (PostgreSQL test).

## 5. Database / query overhead

No migration, no new index. Both arms of every read start from the **existing** `(metering_state, started_at)` index (verified by `EXPLAIN` on PostgreSQL — see §9 for the plan).

Measured on real PostgreSQL with ~206,000 calls over 8 days (200,000 managed calls with a `started_at` plus 6,000 historical rows without one) across 40 restaurants, **all 40 being spike candidates** (`PostgresAiCostMonitorOverheadTest`): **5–6 SQL statements, ≈ 130–160 ms per run**, every 5 minutes. With 41 candidates and a 12,000-call window: 11–17 statements (the window is read in chunks of 2,000 rows, so statements grow with *calls in the window*, never with restaurants; baselines are one grouped statement per 500 candidate restaurants). Memory is one aggregate row per restaurant plus one 2,000-row chunk.

History of the design: the first version loaded 24 h and baseline rows (54 statements / 2.8 s); the first fix of the review added the `created_at` fallback with a single `OR` and PostgreSQL silently switched to a **parallel sequential scan** — caught by the plan assertion in the PostgreSQL test and replaced by two index-shaped arms combined with `UNION ALL`.

## 6. Files modified

| File | Change |
|---|---|
| `backend/app/Domain/AI/Monitoring/AiCostAnomalyMonitor.php` | **new** — the read-only monitor |
| `backend/app/Domain/Agent/BotAlertService.php` | **+9 lines, 0 deleted**: one `use`, and a `try { $problems += app(AiCostAnomalyMonitor::class)->problems(); } catch …` block at the end of `problems()` |
| `backend/config/alerts.php` | **+24 lines**: the `ai_cost` threshold block |
| `backend/tests/Feature/AiCostAnomalyMonitorTest.php` | **new** — 22 tests |
| `backend/tests/PostgresConcurrency/PostgresAiCostMonitorOverheadTest.php` | **new** — 3 PostgreSQL tests: volume/index/overhead, parity with the ledger, small-restaurant spike |
| `docs/billing/AI_COST_MONITORING.md` | **new** — this document |

**AI request-path code changed: NO.** `git diff 981b5d5 --name-only -- backend/app` lists only the two files above; nothing under `app/Domain/AI` other than the new `Monitoring` class, nothing in `AgentRuntime`/`AgentKernel`, tools, prompts, models/routing, WhatsApp, order or wallet code. `BotAlertService` is the existing scheduled-alert class, not a conversation component.

## 7. Behaviour regression results (baseline = unchanged `981b5d5`)

The baseline was captured **before** any change (JUnit, 2769 cases, 0 failing, 0 skipped).

| Suite | Baseline `981b5d5` | After the review fixes | Difference |
|---|---|---|---|
| Laravel full suite (SQLite) incl. the 24 AI-evaluation fixture cases (`tests/Feature/AiEvaluation`), AI metering/pricing/financialization, AI billing/orchestration, `BotAlertTest`, contribution (Phase 4) | 2769 passed | **2791 passed** | **+22 new tests; every one of the 2769 baseline cases is still present and passing** (compared case by case from the JUnit files; 0 removed, 0 failing) |
| PostgreSQL concurrency (safe runner) | 102 passed | **105 passed** | +3 (this monitor's PostgreSQL tests) |
| PostgreSQL financial cycle (AI metering/costing) | 11 passed, 1 skipped | **11 passed, 1 skipped** | none |
| PostgreSQL financial reads | 38 passed | **38 passed** | none |
| Live LLM evaluation (`php artisan ai:eval`) | not run | not run | needs real provider credentials and incurs cost; the scripted evaluation fixtures above run unchanged |

## 8. Operating notes

- Try it without sending anything: `php artisan bot:alert --dry-run` (prints current problems including the AI cost notices).
- Tune or disable through `AI_COST_*` environment variables (see `config/alerts.php`); no code change or deploy of the bot is needed.
- Not done on purpose: any per-restaurant AI cap or shutdown (the Phase 10 blocker B1 about an unbounded managed runtime remains a **product decision**; this monitor only makes unusual spend visible to the owner).

## 9. Review fixes (review of `d586872`)

### 9.1 Ledger parity: time attribution and legacy rows
`AiProviderCostLedger` puts a call in a period by `started_at`, **or by `created_at` when `started_at` is null**; the first version required a non-null `started_at` and so ignored historical rows the contribution report counts. Now:
- Reads are `UNION ALL` of two arms: **A** `started_at ∈ [from, to)`; **B** `started_at IS NULL AND created_at ∈ [from, to)`. The hour bucket for baselines is `COALESCE(started_at, created_at)`, as in the per-call attribution.
- **Metering state.** `ai_provider_calls.metering_state` is `NOT NULL DEFAULT 'finalized'` (migration `2026_09_25_000009` backfilled every historical row) and the model additionally reads a missing value as finalized. So the legacy semantics are: historical rows are finalized. The SQL mirrors of `bucketOf` use `COALESCE(metering_state, 'finalized')` defensively; a test pins the model accessor.
- **Plan.** A single `OR` across the two arms made PostgreSQL fall back to a *parallel sequential scan*. The two-arm form plans as `Append → Index Scan using ai_provider_calls_metering_state_started_at_index` (arm A) and `Bitmap Index Scan … (metering_state = ANY(…) AND started_at IS NULL)` + `created_at` filter (arm B). Arm B visits only the historical, never-growing set of rows without `started_at`.
- **Tests** (SQLite and PostgreSQL): calls without `started_at` are attributed by `created_at` and equal the ledger's own period totals; `started_at` wins over `created_at`; historical finalized rows with genuine zero usage are neither cost nor gap while unpriced ones are a gap (e.g. 12 of 22, with 30 zero-usage rows excluded); the SQL tallies equal `bucketOf` over every kind of call, with and without `started_at`; unresolved cost never becomes an amount.

### 9.2 Spike candidate selection
The first version took the **five highest-spending** restaurants and only then compared them with their history, so a small restaurant with a genuine 20× spike could be hidden behind five larger restaurants spending normally. Now **every** restaurant with ≥ 20 managed calls and a resolved cost in the window is checked: their histories come from **one grouped statement per 500 candidates** (hour buckets reduced to `(hours, peak)` inside the database, no N+1), the anomalies are ranked worst multiple of their own history first, and only then is the display cap of 5 applied, with an `ai_cost_spike_more` notice for the rest. The same rule applies to run loops (`ai_cost_run_loop_more`). Restaurant names for the listed alerts are fetched in one statement.
- **Tests:** five stable high-volume restaurants plus a sixth, smaller restaurant with a 20× spike → only the sixth is reported (SQLite, and at volume on PostgreSQL with 40 larger restaurants); eight spiking restaurants → the five worst are listed and "3 more" is noted; 30 candidates → exactly one baseline statement.

### 9.3 Still true
Read-only (every statement is a `select`, asserted), internal, failure-isolated, referenced only by the scheduled alert service. No AI prompt, model, routing, runtime, tool, history, reply, rate-limit, availability, ordering, wallet, commission or financial code changed; `git diff 981b5d5 --name-status` lists exactly the six files in §6.

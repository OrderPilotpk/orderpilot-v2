# AI cost anomaly monitoring (internal, read-only)

**Branch:** `feat/ai-cost-anomaly-monitoring` (from Phase 10 head `981b5d5`) · **Status:** Draft for review · **Bot behaviour: unchanged.**

## 1. What it is

Three internal notices added to the **existing** platform-owner alert email (`BotAlertService`, scheduled every 5 minutes by `bot:alert`, mailed only when `ALERTS_ENABLED`, with the existing 6-hour cooldown). It reads the per-call ledger `ai_provider_calls` — the same table and the same call classification (`AiProviderCostLedger::bucketOf`) that the restaurant contribution report uses — and tells the owner when managed-AI provider cost looks unusual.

| Notice (alert code) | Raised when | Never raised when |
|---|---|---|
| `ai_cost_spike:{business}` | A restaurant's **resolved** estimated cost in the last 60 min is more than 5× its own busiest hour of the previous 7 days, with at least 20 managed calls in the window | the restaurant has fewer than 24 distinct hours of history; fewer than 20 calls; increase ≤ 5×; BYOK calls; the only "cost" is unresolved |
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
- The SQL used for the 24 h and baseline aggregates mirrors `bucketOf`; a test builds every kind of call and asserts the monitor's tally equals the ledger's own classification.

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

No migration, no new index. Reads use the **existing** `(metering_state, started_at)` index (verified by `EXPLAIN` on PostgreSQL: *Index Scan using ai_provider_calls_metering_state_started_at_index*, no sequential scan).

Measured on real PostgreSQL with 200,000 managed calls over 8 days across 40 restaurants (`PostgresAiCostMonitorOverheadTest`): **10 SQL statements and ≈ 114 ms per run**, every 5 minutes. Design that got there (the first version loaded the 24 h and baseline rows and took 54 statements / 2.8 s — replaced by grouped SQL aggregates): the window (≈ 1 hour of calls) is read row by row and classified by the ledger itself; the 24 h unresolved tally and the per-restaurant 7-day hourly baseline are one grouped read each; baselines are computed only for at most 5 candidates. The PostgreSQL run also exposed a SQLite-only leniency (a `GROUP BY` that selected extra columns) which was fixed.

## 6. Files modified

| File | Change |
|---|---|
| `backend/app/Domain/AI/Monitoring/AiCostAnomalyMonitor.php` | **new** — the read-only monitor |
| `backend/app/Domain/Agent/BotAlertService.php` | **+9 lines, 0 deleted**: one `use`, and a `try { $problems += app(AiCostAnomalyMonitor::class)->problems(); } catch …` block at the end of `problems()` |
| `backend/config/alerts.php` | **+24 lines**: the `ai_cost` threshold block |
| `backend/tests/Feature/AiCostAnomalyMonitorTest.php` | **new** — 16 tests |
| `backend/tests/PostgresConcurrency/PostgresAiCostMonitorOverheadTest.php` | **new** — volume/index/overhead test |
| `docs/billing/AI_COST_MONITORING.md` | **new** — this document |

**AI request-path code changed: NO.** `git diff 981b5d5 --name-only -- backend/app` lists only the two files above; nothing under `app/Domain/AI` other than the new `Monitoring` class, nothing in `AgentRuntime`/`AgentKernel`, tools, prompts, models/routing, WhatsApp, order or wallet code. `BotAlertService` is the existing scheduled-alert class, not a conversation component.

## 7. Behaviour regression results (baseline = unchanged `981b5d5`)

The baseline was captured **before** any change (JUnit, 2769 cases, 0 failing, 0 skipped).

| Suite | Baseline `981b5d5` | After | Difference |
|---|---|---|---|
| Laravel full suite (SQLite) incl. the 24 AI-evaluation fixture cases (`tests/Feature/AiEvaluation`), AI metering/pricing/financialization, AI billing/orchestration, `BotAlertTest`, contribution (Phase 4) | 2769 passed | **2785 passed** | **+16 new tests; every baseline test still present and passing (0 removed, 0 failing)** — compared case-by-case from the JUnit files |
| PostgreSQL concurrency (safe runner) | 102 passed | **103 passed** | +1 (the overhead test) |
| PostgreSQL financial cycle (AI metering/costing) | 11 passed, 1 skipped | **11 passed, 1 skipped** | none |
| PostgreSQL financial reads | 38 passed | **38 passed** | none |
| Live LLM evaluation (`php artisan ai:eval`) | not run | not run | needs real provider credentials and incurs cost; the scripted evaluation fixtures above run unchanged |

## 8. Operating notes

- Try it without sending anything: `php artisan bot:alert --dry-run` (prints current problems including the AI cost notices).
- Tune or disable through `AI_COST_*` environment variables (see `config/alerts.php`); no code change or deploy of the bot is needed.
- Not done on purpose: any per-restaurant AI cap or shutdown (the Phase 10 blocker B1 about an unbounded managed runtime remains a **product decision**; this monitor only makes unusual spend visible to the owner).

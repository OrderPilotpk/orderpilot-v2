# PHASE 9 — SuperAdmin billing controls (report)

**Plan:** Master Plan V1.1 — Phase 9 section and §10 (SuperAdmin requirements), read in full before coding; §3, §6.4, §9 for shared wording · **Contract:** `BILLING_POLICY_CONTRACT_V1.md` (read in full; §2, T-2/T-4, W-1/W-5, §7, R-4, §10 M-2…M-10, §11, §15.4)
**Date:** 2026-11-14 · **Status:** STOPPED — AWAITING FINAL RE-REVIEW (guard remediation in sections 9 and 10). Phase 10 not started.

```text
BRANCH:       feat/phase-9-superadmin-billing-controls (created from feat/phase-8-restaurant-billing-ui at exactly ffba501)
PR:           Draft, base feat/phase-8-restaurant-billing-ui (PR #109 itself unchanged, unmerged)
STAGING/PROD: NONE. No deployment, no shared database, no migration, no env change.
MIGRATIONS:   NONE added. Every figure is read from existing tables.
FLAGS:        all OFF and untouched — COMMERCIAL_PREPAID_BILLING_ENABLED, COMMERCIAL_PAYG_COMMISSION_V2, COMMERCIAL_ADDON_PURCHASES_ENABLED,
              COMMERCIAL_ACCESS_LIFECYCLE_MODE=off (no grace length), META_BILLING_CAPTURE_ENABLED=false
```

## 1. What was built (extension, not a second system)

Existing screens, routes, services and middleware were inspected first (Finance page with six tabs, `RestaurantBillingDetailSheet`, Wallet Top-ups queue, Setup, `commercialBillingAdminApi`, `CommercialAccessAdminController`, `EntitlementAdminController`, WhatsApp/contribution admin controllers, `WalletService`, `CommercialFinanceIncidentService`, the commercial audit log). Phase 9 **adds one tab and one sheet panel** and reuses everything else:

| Piece | Where |
|---|---|
| Finance → **PAYG** tab (Health · Restaurants · Incidents · Pricing & Features); the six existing tabs are untouched | `finance/payg/PaygControl.tsx`, wired in `FinancePage.tsx` |
| **PAYG** tab inside the *existing* restaurant billing sheet (prepaid restaurants only): Ledger · Access · Features · WhatsApp · Contribution · History | `PrepaidRestaurantPanel.tsx`, `RestaurantBillingDetailSheet.tsx` |
| Four read-only endpoints (`prepaid/overview`, `prepaid/restaurants`, `prepaid/config`, `businesses/{b}/prepaid-detail`) under the existing SuperAdmin commercial-billing group | `PrepaidAdminController`, `Admin/PrepaidAdminReadService`, `Admin/BillingConfigReport` |
| Catalog endpoint now also returns every version (newest first) | `EntitlementAdminController::catalog` |
| Commission-terms formatter shared with Phase 8 (no second copy) | `Payg/CommissionTermsPresenter` |
| Typed client for endpoints that existed (Phase 5/6/7) but had no screen | `prepaidAdminApi.ts` |

Mutations: **only** the two existing, audited, idempotent finance-incident endpoints (acknowledge / resolve), now with a UI. Top-up approve/reject/reverse keep their Phase 3/7 screen; pricing keeps Finance → Setup. No new money-moving endpoint exists.

## 2. Plan traceability

| Requirement | Status | Evidence |
|---|---|---|
| Unified billing overview: cohorts, trial status, wallet health, access states, incidents | **Done** | `PaygHealth`; `prepaid/overview`; every number links to the list it counts. |
| Per-restaurant detail: verified balance, available funds, holds, commissions, top-ups, refunds, wallet history | **Done** | Ledger panel (breakdown from ledger rows, holds, top-up claim counts, commission terms now / after trial). Wallet transaction history reuses the existing Wallet tab; commission refunds shown as ledger reversals. |
| Top-up approve/reject/reverse with accurate audited status | **Existing, unchanged** | Linked from Health and the Ledger panel; History panel shows the audit trail. |
| Negative-wallet incidents: outstanding / acknowledged / cleared / resolved, audited | **Done** | `PaygIncidents` (filters, URL state, confirm dialog, reason 3–500, double-submit lock, friendly 409/403/404 messages); the server (Phase 7) already enforces SuperAdmin-only, idempotent replay and "resolve only when cleared". |
| Read-only PAYG pricing versions, commission rules, entitlement/add-on catalog versions | **Done** | `PaygPricingFeatures` (no input, switch, checkbox or button on that page — asserted). |
| WhatsApp usage + Meta billing owner, estimates separated from invoices | **Done** | WhatsApp panel: "Estimate only … not verified against any Meta invoice", "Invoice: not verified", unknown-owner alert, incomplete-evidence wording. |
| Filtering, pagination, dates, empty/error/loading, tenant-safe drill-down | **Done** | URL-synced filters; per-section loading/empty/error with retry; detail keyed by id and tested to never contain another restaurant's rows. |
| Feature-flag and configuration visibility without enabling policies | **Done** | `BillingConfigReport` uses an explicit whitelist (the services config holds secrets); unset grace length is "Not configured". |
| **SKU price editor / grace-period editor** | **Deliberately not built** | The brief says read-only for pricing/catalog; no SKU price, grace length, auto-renewal or Meta pass-through is approved (contract §15.4, M-3). Shown as "not implemented / not configured". |
| Anomalies at list level | **Partly** | Negative balance, ledger mismatch, missing pricing, suspended-but-funded, outstanding incident, expired add-ons. Unresolved FX and missing Meta ownership are reported **per restaurant** (WhatsApp panel), not as list filters. |

## 3. Safety gates

1. **No invented terms** — nothing renders a default for price, grace, commission, renewal or pass-through; unreadable/unset values say so.
2. **No second ledger / balance math** — the read service sums only `wallet_transactions`, `wallet_reservations`, `business_wallets`, `wallet_topups`, incident tables. The list aggregate for "ledger mismatch" applies the same three invariants as `WalletService::verifyIntegrity`; a test tampers a wallet and asserts both agree. Every listed figure is asserted equal to `WalletService::summary`.
3. **Legacy weekly preserved** — weekly restaurants are excluded from PAYG counts (shown as a separate number) and the PAYG sheet tab is hidden for them; no weekly file was changed other than the Finance tab list.
4. **Reports verified against the ledger** — see tests below; PostgreSQL race tests assert zero inconsistent reads while the ledger churns.
5. **Tests**: unauthorized (anonymous, owner, manager), mutations refused for non-SuperAdmin, double-submit (UI lock + server idempotent replay), concurrent reads vs. ledger writes, tenant boundaries, audit history.
6. **Flags OFF**, 9. no merge/deploy/prod/shared migration/earlier-PR change/Phase 10.

## 4. Test evidence (Windows 11, PHP 8.2.12, Node 24; throw-away `pgvector/pgvector:pg16` on 127.0.0.1:55432)

| Suite | Result |
|---|---|
| Laravel full suite (SQLite) | **2713 passed** (17 426 assertions) |
| Phase 9 backend feature tests (14) + Phase 8 API tests (14) | 28 pass on SQLite **and** on PostgreSQL |
| PostgreSQL `PostgresConcurrency` suite (fresh DB) | **97 passed** (incl. 2 new Phase 9 read-vs-write races) |
| Dashboard Vitest | **1131 passed** (121 files) incl. 20 new Phase 9 tests; `tsc --noEmit` clean; `npm run build` OK; no `dist` tracked |
| Storefront (`webui`) Vitest / tsc | 119 passed / clean |
| Pint | passes on new files |

(Round-0 figures; the re-run figures are in section 8.6.) Accessibility is asserted in component tests (named controls, labelled tables with `caption`/`scope`, `aria-pressed` filters, `role=alert` on the mismatch and unknown-owner warnings, dialog with labelled textarea). **Visual screenshots (desktop / 390 px) were NOT produced this round** — a browser harness needs authenticated SuperAdmin fixtures that I did not build; this is a gap for the reviewer or Phase 11.

## 5. Findings during the work (disclosed)

- **PG-only SQL bug found and fixed:** `LIKE ? ESCAPE '\'` fails under PDO-pgsql (HY093) yet passes on SQLite; changed to `ESCAPE '!'`. Found only by the PostgreSQL race tests.
- **False "ledger mismatch" under concurrent writes:** multi-statement reads straddled a commit; reads now run in a `REPEATABLE READ` snapshot on PostgreSQL (negative control confirmed the failure without it).
- **Phase 8 defect fixed here:** `ledgerView()` matched `'adjustment'`, but the ledger type is `reservation_adjustment`, so held-amount changes showed as "Wallet entry". Fixed in `billingDisplay.ts` + type comment, regression test added to `phase8BillingUi.test.tsx`. This touches Phase 8 code and is called out for the reviewer.
- `financeWorkspaceSurface.test.ts` pins the Finance tab list; updated from six to seven sections (the one intended change to an existing test).
- **PostgresFinancialCycle suite: 6 failures, pre-existing.** Reproduced identically on `ffba501` in a clean worktree (AI spend-reservation code, no relation to Phase 9). Not part of the required gate; not fixed here.
- **Environment note:** `.env.pgsql.testing` points at port 5432 (the local PostgreSQL service). Before I exported `DB_PORT=55432`, two runs of `migrate:fresh` and the pgsql suite executed against the disposable database **`orderpilot_concurrency_test` on the local 5432 service**, wiping its tables. It is the named throw-away test database, but contrary to earlier reports' "local service untouched", this round touched it. Other databases were not affected.
- Pint reordered unrelated imports in `routes/api.php`; that churn was reverted so the route diff is 6 added lines.

## 6. Risks

| Risk | Mitigation / residual |
|---|---|
| List queries over many restaurants | Paginated (≤50/page); not load tested, no query-count assertion. |
| Snapshot read cost on PG | Read-only, short; only on the four GET endpoints. |
| Incident actions are the only writes | Server-side SuperAdmin check, reason required, idempotent; UI lock + confirmation. |
| Visual regressions untested | See §4; recommend a browser pass in Phase 11. |

## 7. Product decisions needed (none taken here)

1. SKU prices and the add-on sale switch (still unapproved).
2. Grace length (72 h remains a proposal only; unset shows "Not configured").
3. Whether unresolved-FX / missing-Meta-owner should become list-level filters.
4. Whether SuperAdmin should be able to edit commission from the PAYG tab or keep it only in Setup (current: Setup only).

## 8. Review remediation (review of `1c36418`)

### 8.1 P1 — fail-closed disposable PostgreSQL
> **Superseded in part by §9:** the command listener described below was bypassable (`DB_URL`, `--database`) and does not run at all under `APP_ENV=testing`; the connector in §9.2 is the real enforcement.

Cause: `.env.pgsql.testing` (git-ignored) pointed at port 5432, and the only guard was a database-name pattern, so two `migrate:fresh` runs reached `orderpilot_concurrency_test` on the local service (disclosed in §5).

| Layer | Behaviour |
|---|---|
| `App\Support\Testing\DisposableDatabaseGuard` | A PostgreSQL target is accepted only if: loopback host; port inside **55000–55999** (5432 and every well-known port are outside it); database `orderpilot_concurrency_test`; user `orderpilot_test`; a per-run `DISPOSABLE_PG_TOKEN`; **and** the database carries the marker comment `orderpilot-disposable-test-db:<token>`. Static checks run first and a target that fails them is **never connected to**; only a target that passes is asked for its marker (one read-only SELECT). |
| Migrations | A `CommandStarting` listener (AppServiceProvider) runs the guard before `migrate:fresh/refresh/reset/rollback` and `db:wipe` whenever the default connection is PostgreSQL in a test environment (`testing`, `pgsql.testing`) or the database is the dedicated test name. SQLite `:memory:` runs are unaffected. |
| Test execution | `tests/TestCase::createApplication()` runs the same guard for every PostgreSQL test; a plain `php artisan test -c phpunit.pgsql.xml` (no token, port 5432 from the .env file) now fails closed. |
| Runner | `backend/scripts/disposable-pg-test.sh [config [artisan test args]]` starts a throw-away `pgvector/pgvector:pg16` bound to `127.0.0.1:<random 55000-55999>`, random password and token, sets the marker, exports the real `DB_*` variables (which override every .env file), migrates through the guarded command, runs the tests and always removes the container. |
| Ordinary feature tests on PostgreSQL | `phpunit.pgsql.feature.xml` (suite `PostgresFinancialReads` = Phase 8 + Phase 9 feature tests) replaces the earlier hand-edited temporary `phpunit.xml` copy. |

Tests (`tests/Unit/DisposableDatabaseGuardTest.php`, 20 tests, no database contacted): 15 rejected configurations (5432 as int and string, 5433, 54999, 56000, missing port, remote and private hosts, empty host, production-like and other test database names, wrong user, wrong driver, no token, short token) each assert a refusal **and that the marker probe was never called**; the marker is accepted only when equal to the token (null, empty, another token, an unrelated comment are all refused); an unreachable target is refused; range boundaries are inclusive; destructive-command scoping; and the command listener refuses `migrate:fresh` on port 5432 without calling the probe. Nothing destructive was run against any rejected target. Manual check: `migrate:fresh` with `DB_PORT=5999` and no token is refused before any connection. The local service on 5432 was not touched in this round.

### 8.2 P2 — missing-pricing classification
`pricingInForce()` only proves a **stored** version; `PaygPricingResolver::versionForNewOrder/previewFor` prices a restaurant with no stored version from the platform terms, which are stored automatically at its first order. "No stored version" is therefore not "cannot be priced". Now:
- `missing_pricing` is replaced by **`no_stored_pricing`** (neutral, "not an error": the platform terms will be stored at the first order) and a separate **`pricing_unavailable`** (alarm) that applies only when the platform terms themselves cannot be resolved or are out of range. The list, overview, cohort filter and detail use one definition. The overview carries `platform_pricing` (available, version, rate, source); the restaurant detail carries `pricing.effective` read through the canonical resolver (`previewFor`: source, stored or not, rate).
- Tests: no stored version → not unavailable, equals the resolver's effective rate, cleared after `versionForNewOrder` stores it; a corrupt platform row (200%) → only restaurants without a stored version are `pricing_unavailable`, while a stored version still prices; list and detail agree.

### 8.3 P2 — mismatch counts consistent with the cohort
`mismatchedBusinessIds()` included soft-deleted restaurants while the cohort excludes them. It now counts only the live PAYG cohort; mismatches of soft-deleted restaurants are reported **separately** (`anomalies.ledger_mismatch_deleted`, shown on Health as "Deleted restaurants", not hidden). Test: a live and a soft-deleted restaurant with tampered wallets → overview 1 + 1 deleted, the drill-down returns exactly the live one, and the deleted one's direct detail still explains its ledger.

### 8.4 Mandatory visual verification
Method: a temporary Playwright harness (not product code; kept as `phase9/visual-harness.mjs.txt`) against the Vite dev server with **every `/api/v1` call mocked** (SuperAdmin session through `/auth/me`; no backend, no real data), Chromium, desktop 1280×900 and mobile 390×844, in three modes: normal, API error, empty. 45 screenshots and JSON reports are in `docs/billing/phase9/`. Screens: Health, Restaurants, Incidents, Pricing & Features, the restaurant sheet with all six PAYG sections, the incident dialog (open, conflict), error and empty states.

Actual defects found and fixed:
1. **A deep link to the PAYG tab was rewritten to Overview** (Radix focuses the first tab trigger when the sheet opens, and the PAYG trigger did not exist until the wallet loaded). The trigger now stays mounted when it is the open tab; a legacy restaurant sees an explicit message. A functional bug the unit tests could not see.
2. **Focus was lost after closing the incident dialog** (a state-opened Radix dialog has no trigger to return to). Focus now returns to the opener, or to the result message when the opener was disabled by the action.
3. Health: the "Show restaurants" links floated outside their cards at uneven heights; incident-status tiles overlapped on mobile; anomaly rows wrapped into three-line pills with detached counts. Rebuilt (links inside cards, 2×2 tiles on mobile, pill / count / explanation rows, non-wrapping pills).
4. Restaurants: at 390 px only two columns of a wide table were visible. Below `md` it is now a stacked, labelled card list (single markup, same test ids); wallet amounts no longer break mid-figure.
5. Restaurant sheet: the seventh tab ("PAYG") was clipped on desktop; the tab list now wraps.

Results after the fixes: **0 px page-level horizontal overflow** on every screen at both widths in all three modes (wide tables scroll inside their own container on desktop). No page errors apart from the intentional 409. Keyboard, at both widths: Enter on "Acknowledge" opens the dialog with focus inside it; the confirm button stays disabled until a 3–500-character reason is entered; Tab cycles only inside the dialog; a stale-state 409 shows the friendly message and keeps the dialog open; Escape closes it and focus returns to the opener.
Not covered: Firefox/WebKit, real screen-reader output (only role/name assertions in Vitest) and real backend data.

### 8.5 Query cost and snapshot performance
`PostgresPrepaidAdminReadCostTest` (real PostgreSQL; 40 then 200 PAYG restaurants, each with a verified top-up):

| Report | SQL statements | Time (200 restaurants, warm) |
|---|---|---|
| Overview | 11 (same at 40 and 200) | ≈ 27 ms |
| List, 25-row page | 34 (same at 40 and 200) | ≈ 66 ms |
| List, 50-row page | 59 | ≈ 114 ms |
| One restaurant's detail | 14 (same at 40 and 200) | ≈ 23 ms |

Finding: the list issues **about one statement per row of the page** (each row asks the canonical `PaygPricingResolver::previewFor` for its terms), so its cost is bounded by the page size (≤ 50) and does **not** grow with the cohort; this is asserted (≤ 3 × rows + 15). I did not batch it, because that would duplicate the pricing decision logic outside the canonical resolver. Remaining risks: the mismatch aggregate and the ledger breakdown scan `wallet_transactions` grouped by wallet, i.e. **O(total ledger rows) per overview**; this was measured only at small volume and at millions of rows should become an incrementally maintained check or a scheduled job (later phase). The REPEATABLE READ snapshot lasts only as long as the read-only report (tens of milliseconds) and showed no blocking in the race tests.

### 8.6 Verification (exact)
| Suite | Result |
|---|---|
| Laravel full suite (SQLite) | **2736 passed** (17 540 assertions) |
| Guard unit tests | 20 passed |
| PostgreSQL `PostgresConcurrency` (safe runner, fresh container) | **98 passed** (1374 assertions; includes the 2 read-vs-write races and the cost test) |
| PostgreSQL `PostgresFinancialReads` (Phase 8 + 9 feature tests, safe runner) | **31 passed** (361 assertions) |
| PostgreSQL `PostgresFinancialCycle` | 6 failed / 5 passed — unchanged from `ffba501` (pre-existing AI spend-reservation failures, out of scope) |
| Dashboard Vitest / `tsc` / build | **1136 passed** (121 files) / clean / OK |
| Storefront Vitest / `tsc` | 119 passed / clean |
| Pint (new and changed PHP) | passes |

Every container started by the runner was removed. Flags remain OFF; no migration was added; earlier PRs are untouched.

### 8.7 Remaining risks
- The guard protects commands and tests run through Laravel; someone running `psql`/`dropdb` by hand is outside it.
- `.env.pgsql.testing` (git-ignored, not changed) still contains port 5432. It is now harmless because the guard refuses it, but should be corrected locally.
- Ledger-scan cost at scale and per-row pricing statements (§8.5).
- The visual review used mocked data; repeat once against a seeded staging backend in Phase 11.

## 9. Final PostgreSQL guard remediation (review of `5b48500`)

Two P1 bypasses were confirmed and closed, and the work found a **third, larger gap in my own §8.1** which is also closed and disclosed here.

### 9.1 What was wrong
1. **`DB_URL`.** Laravel lets a connection URL override host, port, database and user. The guard verified the separate `DB_*` fields while Laravel could connect somewhere else.
2. **`--database`.** The command listener only looked at the *default* connection, so `migrate:fresh --database=pgsql` (default SQLite) or `--database=other` escaped it.
3. **(Found while building the negative controls.)** Laravel **does not dispatch `CommandStarting` at all when `APP_ENV=testing`** (`Kernel` skips `rerouteSymfonyCommandEvents()` under `runningUnitTests()`). In that environment — the one `phpunit.xml` uses — my §8.1 command listener never ran, so `migrate:fresh --database=pgsql` under `APP_ENV=testing` reached the connection attempt (against an unreachable port in my reproduction; nothing was contacted that mattered). The `TestCase` guard covered test runs, but not a command run by hand in that environment.

### 9.2 Fix — one choke point plus two supporting layers
| Layer | Behaviour |
|---|---|
| **`GuardedPostgresConnector`** (bound as `db.connector.pgsql`) — **the universal enforcement** | Every PostgreSQL connection the application opens goes through it, in every environment and whichever way the connection was selected (default, `--database`, `DB::connection()`, workers, tinker). It receives the **effective** configuration (a URL has already been merged into host/port/database/user). In a test environment, or whenever the effective database is the dedicated test database, it (1) runs the static checks and throws **before opening anything**, (2) opens the connection, (3) reads the marker **through that very connection** and drops it unless it equals the runner's token. Production/development connections pass through untouched. |
| Static checks (extended) | In addition to loopback / port 55000-55999 / database / user / token: the connection `url` must be empty; **`DB_URL` and `DATABASE_URL` must not be set in the real environment** (so a URL cannot hide behind safe-looking fields); the configuration must **not be cached** (`config:cache` would ignore the runner's variables); `read`/`write` host lists and non-string hosts are refused. |
| Command listener (still useful where Laravel dispatches the event) | Now validates the connection the command **will really use** (`--database` option, else default; both `--database=x` and `--database x`): SQLite `:memory:` allowed; PostgreSQL must pass the full guard; any other or undefined connection is refused. Guarded commands widened to `migrate`, `migrate:install`, `migrate:fresh/refresh/reset/rollback`, `db:wipe`, `db:seed` (all take `--database`). |
| `TestCase` | Every PostgreSQL test now runs the full guard on the effective config and context (not only when the database name matched a pattern). |
| Runner | Exports `DB_URL=""` and `DATABASE_URL=""` (empty, so neither the shell nor a `.env` file can supply one), refuses to run if `bootstrap/cache/config.php` exists, and runs everything through the guarded connector and listener. |

### 9.3 Negative controls (nothing destructive ran against any rejected target)
Unit tests (`DisposableDatabaseGuardTest` 36, `GuardedPostgresConnectorTest` 6; no database contacted — a spy replaces the only code that opens a connection, so each refusal also proves "never contacted"):
- safe `DB_*` + unsafe connection URL, in config **and** in the environment (`DB_URL`, `DATABASE_URL`) → refused, not contacted;
- effective config produced by an unsafe URL (prod host, 5432, other database) → refused in `testing` and `pgsql.testing`;
- default SQLite + `migrate:fresh --database=pgsql` (`=`, space and `ArrayInput` forms, with other options) → refused; `db:wipe` likewise; default `:memory:` without the option still allowed;
- verified disposable default + `--database=other` / a MySQL / a SQLite file connection → refused, and the verified marker does not authorise a different connection;
- missing/short token, wrong/missing/mismatching marker, effective-connection mismatch, cached configuration, read/write hosts → refused;
- the correct container works for every guarded command and for an explicit `--database` naming the same verified connection; production/staging/local pass through, except the dedicated test database name.

Real CLI controls (each against an unreachable or unsafe target; all refused before connecting): `APP_ENV=testing` and `pgsql.testing` with safe `DB_*` + `DB_URL=…:5999`; `APP_ENV=testing`, default SQLite, `migrate:fresh --database=pgsql` and `db:wipe --database=pgsql`; `--database=other`; no token. On real PostgreSQL (`PostgresDisposableGuardLiveTest`, through the runner): the effective connection has no URL, its marker equals the token and its database is the dedicated one; `migrate:fresh/db:wipe/migrate:refresh/migrate:reset --database=other|mysql|sqlite` are refused by the real kernel and the schema is intact afterwards.
The local PostgreSQL service on port 5432 was not contacted.

### 9.4 Verification (exact)
| Suite | Result |
|---|---|
| Guard unit tests (guard + connector) | 42 passed (202 assertions) |
| Laravel full suite (SQLite) | **2758 passed** (17 669 assertions) |
| PostgreSQL `PostgresConcurrency` (safe runner, fresh container; includes the live guard test) | **101 passed** (1404 assertions) |
| PostgreSQL `PostgresFinancialReads` (Phase 8 + 9 feature tests, safe runner) | **31 passed** (361 assertions) |
| Pint on new/changed PHP | passes |
| Dashboard / storefront | unchanged this round (last results in §8.6) |
Containers started by the runner were removed. One test change: `PostgresPrepaidAdminReadCostTest` failed once in the shared full-suite run because other suites' restaurants changed what it measured; it now measures only its own `CostBench` restaurants (it passed alone and passes in the full run).

### 9.5 Remaining risks
- Anything that bypasses Laravel's database manager (a raw `psql`, a script using PDO directly, another tool) is outside the guard.
- A test-context connection to a PostgreSQL that is not the dedicated database/user pair is refused by design, so any future second disposable database needs its own explicit entry.
- The guard keys on `APP_ENV` (`testing`, `pgsql.testing`) or the dedicated database name; a developer running destructive commands in another environment against a differently named development database is not covered (intended).
- `.env.pgsql.testing` (git-ignored, unchanged) still names port 5432; it is now refused rather than harmful.

## 10. Final test-safety correction (review of `2ccf485`)

### 10.1 The gap, and a finding that went further than the review
Under `APP_ENV=testing` Laravel dispatches no `CommandStarting`, and the PostgreSQL connector only sees PostgreSQL. A destructive command could therefore still select a SQLite file, MySQL, MariaDB or SQL Server connection with `--database`.

While building the negative controls I found that **a connector-level fix would not have been enough**: `db:wipe` on a SQLite *file* connection never opens a connection — `SQLiteBuilder::dropAllTables()` truncates the file directly with `file_put_contents`. I reproduced it on a disposable temporary file: with `APP_ENV=testing`, a file connection without a `foreign_key_constraints` key was truncated from 8192 to 0 bytes by `db:wipe` (the review's `sqlite_file` example). So the enforcement point had to be earlier than any connection.

### 10.2 Fix — the earliest reliable point: creating the connection object
`App\Support\Testing\TestEnvironmentConnectionGuard` registers `Connection::resolverFor()` for `sqlite`, `mysql`, `mariadb` and `sqlsrv` (PostgreSQL keeps its stricter connector from §9). Laravel builds a connection object — from the **effective** configuration, a URL already merged — before any command can use it (`DB::connection($name)`), however it was selected (`--database`, default, URL, code). In `testing` / `pgsql.testing` it refuses unless the database is **in-memory SQLite** (`:memory:` or a `file:…mode=memory` URI): a SQLite file, MySQL, MariaDB or SQL Server is never constructed, so nothing is opened, looked up or truncated. In every other environment (development, staging, production) it only builds the stock Laravel class: behaviour is unchanged. It does not depend on `CommandStarting`. The pure rule is `DisposableDatabaseGuard::nonPostgresViolations()`.

### 10.3 Negative controls through actual command invocation
Feature test `TestEnvironmentDatabaseGuardTest` (`APP_ENV=testing`, default SQLite `:memory:`, **real kernel** `Artisan::call`): `migrate:fresh`, `db:wipe`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `migrate` and `db:seed`, each with `--database=` set to a SQLite file (with a sentinel table and row; with and without the `foreign_key_constraints` key), a missing SQLite file, MySQL, MariaDB and SQL Server (unreachable ports, so any connection attempt would raise a different error) — every one is refused with our message; afterwards the sentinel file is **not truncated, keeps its row and gained no table**, and the missing file was **not created**. A URL-merged effective config pointing at a file is refused; safe operations (`migrate:fresh` on the default memory database, with an explicit `--database=sqlite`, `migrate:status`, `db:wipe`) still return 0; development/production environments are unaffected. **Control check:** with the guard registration disabled the two refusal tests fail (the file is truncated); it was then restored.

Real CLI, outside PHPUnit (`APP_ENV=testing`): `db:wipe`, `migrate:fresh` and `migrate:refresh` with the default connection a SQLite file → refused, file 8192 bytes before and after with its row; default memory + `db:wipe --database=mysql`, `migrate:fresh --database=mariadb`, `--database=sqlsrv` → refused without connecting; `migrate:fresh` on memory works; default memory + `--database=pgsql` (port 5999) and safe `DB_*` + unsafe `DB_URL` → still refused by the PostgreSQL guard; through the runner the verified container still migrates and passes its suites, and `PostgresDisposableGuardLiveTest` still refuses `--database=other|mysql|sqlite` on real PostgreSQL. Nothing was run against a rejected database other than disposable temporary files created for the control; port 5432 was not contacted.

### 10.4 Verification (exact)
| Suite | Result |
|---|---|
| New feature test (4) + guard unit tests (42) | pass |
| Laravel full suite (SQLite) | **2762 passed** (17 742 assertions) |
| PostgreSQL `PostgresConcurrency` (safe runner, includes live guard test) | **101 passed** (1408 assertions) |
| PostgreSQL `PostgresFinancialReads` (safe runner) | **31 passed** (361 assertions) |
| Pint | passes |
Containers removed. Dashboard and storefront untouched this round (results in §8.6).

### 10.5 Remaining risks
- The rule is environment-keyed (`testing`, `pgsql.testing`); a destructive command run in another environment against a development database is intentionally outside it.
- A test that legitimately needs a SQLite file or another driver would now be refused; none exists in the current suite (2762 pass), and it would need an explicit, reviewed exception.
- Code that bypasses Laravel's database manager (raw PDO, `psql`, `sqlite3`) is outside every layer.

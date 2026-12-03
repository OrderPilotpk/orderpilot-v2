# OrderPilot: production readiness master record

Baseline: develop `49fe704d` (2026-11-26). Launch target: Saturday 2026-11-28.
This file is the index of the evidence-based audit and the status of its remediation. It states what was actually verified and what was not.
Context correction to older plans: weekly/"monthly" billing is retired; billing is PAYG prepaid wallet with commission per completed order.

## 1. Phase status

| Phase | Scope | Audit | Remediation | Open items |
|---|---|---|---|---|
| 0 Discovery and baseline | architecture, inventory, risk register | DONE (`SYSTEM_ARCHITECTURE.md`, `API_INVENTORY.md`) | n/a | Production values of flags and secrets are UNVERIFIED |
| 1 Architecture and code quality | layering, debt, dependencies | DONE (`TECHNICAL_DEBT.md`, `RISK_REGISTER_ARCH_QUALITY_TESTS.md`) | QUA-008 fixed (PR #144); rest scheduled after launch | God classes, float money in storefront pricing (BIZ-001), Laravel 11 end of security support (QUA-009) |
| 2 Security | auth, authorization, tenancy, uploads, webhooks, secrets | DONE (`SECURITY_*`) plus two read-only reviews of the recent code | SEC-001 (P1) fixed (PR #144) | SEC-002 to SEC-007 and 15 P3 scheduled; SEC-003 and SEC-005 need owner checks |
| 3 Database and data integrity | schema, constraints, locks, indexes, migrations | DONE (`DATABASE_ARCHITECTURE.md`, `FINANCIAL_INVARIANTS.md`) | DB-001, DB-005, DB-007 fixed (PR #144) | No CHECK constraints or ledger triggers (DB-003); backup and restore not demonstrated (DB-002, owner) |
| 4 Core business logic | state machines, tables, catalog, customers | DONE (`BUSINESS_LOGIC_RELIABILITY.md`) | table flow and Open tables shipped earlier (PR #138, #139) | Table sessions never expire (BIZ-004), pricing implemented four times (BIZ-001), customer erasure (BIZ-003) |
| 5 Financial and billing | wallet, PAYG, refunds, invariants | DONE: no P0; 23 invariants mapped to code and tests | FIN-002 integrity check added (PR #144) | FIN-001 production flags (owner decision), holds never expire (FIN-003/ARC-005, matters only when web or dine-in is charged), unreconcilable order cannot complete (FIN-004) |
| 6 WhatsApp and AI | webhooks, retries, grounding, handoff | DONE (`WHATSAPP_AI_RELIABILITY.md`) | WA-001, WA-003, WA-005 fixed (PR #144) | One worker serialises all bot turns (WA-002, owner: desired count), media downloaded synchronously (WA-004), no circuit breaker (WA-006), no platform AI spend cap (WA-007) |
| 7 Testing and quality | strategy, coverage vs risk, CI gates | DONE (`TESTING_STRATEGY.md`) | storefront tests in CI (PR #145) | Backend CI runs on SQLite (TST-001), known PostgreSQL failures not triaged (TST-002) |
| 8 Performance | hot paths, polling, images | DONE (`PERFORMANCE_BASELINE.md`), estimates only, nothing measured | orders list bound (PR #144), table hub poll (PR #144) | Images streamed by PHP (PERF-003, owner: CDN), no load test run |
| 9 DevOps | workflows, env, rollback, deploy safety | DONE (`INFRASTRUCTURE.md`) | OPS-001 to OPS-005, ARC-008 (PR #145) | CORRECTION 2026-11-28: the production backend workflow HAS run (5 successful manual deploys 6-10 Nov, last at `70f69d16`); the hardened version had not, until its dry run on `main` succeeded on 2026-11-28 (run 46133422109: guards, required checks and image build pass, migrate and deploy skipped). The storefront and dashboard production workflows are still unrun and their production variables are not set |
| 10 Monitoring | alerts, logs, uptime | DONE (`MONITORING_STRATEGY.md`) | alarm script, failed-jobs alert (PRs #144, #145) | Nothing wakes a human until the owner runs the alarm script and names an on-call (MON-001) |
| 11 Production acceptance | regression, staging acceptance, restore and rollback rehearsal | NOT DONE | n/a | Needs the owner tasks below and a staging walkthrough |

## 2. Findings by area

| Register | P0 | P1 | P2 | P3 |
|---|---|---|---|---|
| `RISK_REGISTER_ARCH_QUALITY_TESTS.md` | 0 | 3 | 15 | 17 |
| `SECURITY_RISK_REGISTER.md` | 0 | 1 | 6 | 15 |
| `RISK_REGISTER_DB_BILLING_LOGIC.md` | 0 | 3 | 14 | 11 |
| `RISK_REGISTER_INTEGRATION_DEVOPS_PERF.md` | 0 | 9 | 20 | 10 |
| Total | 0 | 16 | 55 | 53 |

Some P1s appear in two registers (for example the unbounded orders list is DB-001 and PERF-001).

## 3. What is remediated (merged to develop)
- PR #144 (code): SEC-001, WA-001, WA-003, WA-005, DB-001, PERF-001, PERF-002, DB-005, DB-007, FIN-002/MON-004, MON-003, PERF-004, QUA-008.
- PR #145 (infra, workflows, docs): OPS-001, OPS-002 (mechanism; value is an owner decision), OPS-003, OPS-004, OPS-005, ARC-008, SEC-005 and OPS-013/OPS-014 (docs), MON-001 (script for the owner), TST-003, OPS-009.
- Earlier merged work verified by QA rounds 1 to 3 and two security reviews: storefront redesign, web payments with receipt upload, table settlement, PAYG channel policy.

## 3a. Verification log (2026-11-27 and 28, develop `2b116489`)
Executed, with evidence:
- Merged to develop with green CI: PR #144 (code fixes), #145 (infra and workflows), #146 (these documents), #147 (Meta usage capture switch), #148 (Symfony security patches), #143 (QA round 3), #149 (receivables sort fix). Staging deploy of `2b116489` succeeded; staging API `/up` and dashboard return 200.
- `composer audit`: the 5 Symfony advisories are cleared (PR #148, lock file only). 5 advisories remain, all `laravel/framework` 11.x, fixed only in Laravel 12 (temporary signed URL path confusion, CRLF in the email rule, task output injection, debug page XSS). Accepted for launch, upgrade scheduled first after launch (QUA-009).
- `npm audit --omit=dev`: dashboard has `zod` (high, memory exhaustion on oversized collections) and `react-router` (2 moderate, open redirect and SSR hydration); both fixes are breaking upgrades, deferred. Storefront: 0.
- PostgreSQL concurrency suite (`phpunit.pgsql.xml`, 125 tests, real parallel processes: wallet, commission once, idempotency, duplicate completion, notifications): pass, 1 deliberate skip. Run on a clean worktree with its own vendor.
- TST-002 verdicts for the known PostgreSQL-only failures, each run on PostgreSQL:
  - `SuperAdminRestaurantWalletTest` (2): TEST BUG, fixture uses non-uuid order ids (`open-order`, `o-1`); production always passes real uuids.
  - `CommercialAccountRestrictionTest ...deterministic_checkout...`: TEST BUG, fixture `source_message_id` is `msg-1`, not a uuid.
  - `CommercialAdminReceivablesAndOverviewTest` (2): PRODUCT BUG, fixed in PR #149. PostgreSQL sorts NULL sums as largest, so a descending sort listed zero-balance restaurants above those that owe money (SuperAdmin list ordering only, no ledger effect). Now passes on PostgreSQL and SQLite.
  - Still without a verdict: the weekly-statement unique-constraint test, the concurrent-signup test, the remaining uuid-fixture failures.
- Staging public storefront (host header `X-Storefront-Host`): COD pickup order, idempotent repeat returns the same order, JazzCash delivery order is `awaiting_receipt` with the delivery fee added, an unknown payment method is refused (`PAYMENT_METHOD_INVALID`).

Not executed: the whole Feature and Unit suites on PostgreSQL in one run (a test clears the disposable-database guard variable and every later test errors, so individual files were run); receipt upload and owner verification, dine-in table settlement and a WhatsApp order on staging (the staging Meta app is off); any production check.

## 3b. Status on 3 December 2026 (main `9434551e`)
What is deployed to production (all from `main`, manual workflow runs, each green):
- Backend `9d6a1e42` (2 Dec), dashboard `9434551e` (3 Dec). The production backend has now been deployed many times with the hardened workflow; the dry run on 28 Nov and the real runs since all passed. Earlier text saying the production workflows had never run is superseded.
- Production flags set: `COMMERCIAL_PREPAID_BILLING_ENABLED=true`, `META_BILLING_CAPTURE_ENABLED=true`, and the TEMPORARY `REGISTRATION_AUTO_APPROVE=true` (a new restaurant is approved when its owner verifies the e-mail; set `PROD_REGISTRATION_AUTO_APPROVE=false` and redeploy the backend to restore manual approval).
- Migrations run on production since 28 Nov: `whatsapp_meta_usage_points`, `whatsapp_meta_usage_syncs` (Meta pricing analytics), `whatsapp_message_sends` (a message counts when Meta accepts it). All additive.

Shipped since the 28 Nov record: moving a Meta number from another workspace after the owner agrees and Meta confirms control (#182); reading Meta's own message counts hourly, counting a reply the moment it is sent, a usage screen with the free allowance, payment banner and 10 second refresh (#184 to #190); the denser dashboard under 1600 px and the order cards of the owner's design (#191); the auto-approve switch (#170); the December-proof test (#180).

Gate status (section 4):
- Gate 4 (flags): DONE, values above.
- Gate 5 (RDS snapshot, PITR, restore rehearsal): NOT DONE. Production holds test data only (owner's statement), which lowers the risk but not the need.
- Gate 6 (production secrets): NOT VERIFIED by this repo's tooling (the CLI user has no IAM access). Production mail delivery is untested: new-restaurant sign-up depends on the verification e-mail arriving.
- Gate 7 (alarms, on-call, ECS counts, media CDN): NOT DONE.
- Gate 8 (dry runs, audits): backend dry run done; storefront dry run done on 3 Dec; `composer audit` and `npm audit` run (5 `laravel/framework` 11.x advisories remain, fix only in Laravel 12).
- Production walkthrough: WhatsApp connect, bot replies and the usage screen were seen working by the owner. Sign-up with e-mail verification, a real order completed with a commission entry, and dine-in on production are NOT confirmed.

Not yet live:
- **Public storefront on production.** AWS side created (bucket `orderpilot-webui-prod-074494041605`, CloudFront `E1EFDWGNX5KZS2`, role `GitHubActionsProdWebUIDeployRole`), GitHub settings added, dry run passed. The real run stopped at AWS login (`sts:AssumeRoleWithWebIdentity` refused): this repository has GitHub's immutable subject claim switched on, so the token's `sub` is `repo:OrderPilotpk@331537659/orderpilot-v2@1366380912:ref:refs/heads/main`, which the role's trust policy must accept. After that is fixed the same workflow is re-run, then the Cloudflare change last: replace the two `*` A records (currently Vercel addresses) with one `*` CNAME to the CloudFront domain, DNS only. Remove the temporary IAM user `orderpilot-prod-webui-setup` afterwards.
- Staging (`develop` `a12568ea`) is 20 commits behind `main`; PR #193 brings it level.

Open risks added or confirmed: the production SuperAdmin account is locked behind a 2FA the owner cannot use (reset needs `php artisan superadmin:reset-2fa` on a production container); GitHub Actions stopped for about a day on 30 Nov to 1 Dec for a billing reason (every deploy depends on it); a Settings test failed about half the time on `main` and could stop a dashboard deploy (fixed in #192); Meta now charges service messages per message after a monthly free allowance and may stop delivering without a payment method, and each restaurant's number needs one (credit-line sharing is not implemented).

## 4. Launch gates (conservative)
Engineering gates (code or CI):
1. PRs #144 and #145 merged to develop and staging deploys green, including the nginx image starting on staging. DONE 2026-11-27 (deploy of `2b116489` succeeded; the nginx change is exercised by that image build).
2. PostgreSQL suites run on the release commit with `scripts/disposable-pg-test.sh` and a one-line verdict for each known failing test (TST-002).
3. A staging walkthrough of WhatsApp, web, dine-in and JazzCash orders.
Owner-only gates (cannot be done in code), see `docs/launch/LAUNCH_READINESS_CHECKLIST.md` "Owner-only tasks":
4. Decide and set `PROD_COMMERCIAL_PREPAID_BILLING_ENABLED` (and the other `PROD_*` flags); record the production values (FIN-001).
5. RDS point-in-time recovery on, manual snapshot before the deploy, one restore rehearsal (DB-002).
6. Production secret checks: `MAIL_MAILER` is not `log`, `FILESYSTEM_DISK=s3`, `APP_URL`, `TRUSTED_PROXIES`, `SUPERADMIN_2FA_REQUIRED`, every SuperAdmin enrolled in 2FA.
7. Alarms created with `infra/aws/monitoring/create-alarms.sh`, an uptime check, and a named on-call; API desired count at least 2, worker at least 3, a CDN or proxy for `/api/v1/media/*`.
8. Dry runs of `deploy-backend-aws.yml` and `deploy-webui-aws.yml`; run `composer audit` and `npm audit` and decide on Laravel 12.

## 5. Accepted or deferred risks (with owner)
Deferred until after launch: BIZ-001 pricing consolidation, QUA-001/002 god classes, SEC-002 `meta-connect` token fallback, SEC-003 2FA scope, SEC-004 impersonation audit, SEC-006 CSP and HSTS at the edge, SEC-007 custom-domain claims, ARC-005/FIN-003 hold expiry (becomes a blocker if web or dine-in commission is switched on), DB-003 constraints and triggers, WA-004 asynchronous media download, WA-006 circuit breaker, WA-007 platform AI spend cap, TST-001 PostgreSQL CI job, Laravel 12 upgrade.

## 6. Method and limits
All audits were read-only static reviews of develop at `49fe704d`. They did not run servers, tests or load. Executed evidence in this record: QA rounds 1 to 3 (API and browser, local stack), the recent test suites (storefront 345, dashboard 1676, backend on PostgreSQL with the known failures listed in `TESTING_STRATEGY.md`), CI on every merged PR, and staging deploys. Not verified anywhere: production configuration, live ECS counts, RDS settings, a production restore, real Meta/WhatsApp behaviour, real payments, load behaviour. Items marked UNVERIFIED in the registers must be closed with production evidence before the release recommendation is signed.

## 7. Release recommendation
Not signed (position on 3 Dec 2026: suitable for a small pilot with restaurants the owner knows, not for a general launch until gates 5 to 7 and the production walkthrough in 3b are done). The code and CI evidence supports launching the PAYG model with WhatsApp charged and web and dine-in free, provided the engineering gates 1 to 3 pass and the owner completes gates 4 to 8. Anything unchecked there is a go/no-go risk, not a footnote.

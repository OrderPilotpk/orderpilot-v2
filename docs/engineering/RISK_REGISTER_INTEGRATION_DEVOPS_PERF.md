# Risk register: WhatsApp/AI reliability, performance, DevOps, monitoring

Audit of develop @ 49fe704d, 2026-11-26, launch Saturday 2026-11-28. Read-only, repository only; nothing run or called. Severity: P0 critical (security, data loss, financial integrity); P1 high-impact reliability; P2 medium; P3 low.

Key fact: each ECS task definition `secrets` array is a fixed allowlist of secret KEYS. A key present in Secrets Manager but not named there is not injected. Plain env is only APP_ENV, APP_DEBUG, RUN_MIGRATIONS, APP_URL, FRONTEND_URL plus what the deploy workflow adds. Staging and production share AWS account 074494041605.

Counts: P0 0; P1 9; P2 20; P3 10 (39). Section C has 10 UNVERIFIED items.

## A. CONFIRMED P1

### WA-001 (P1) A message whose processing fails once is lost permanently
- `backend/app/Services/GatewayEventProcessor.php:53-62` (duplicate check matches any row regardless of status), `:120-130` (audit row created outside the transaction, committed), `:136-214` (work in `DB::transaction`; failure sets audit `failed`, rethrows), `:315` (`Customer::create`), `:500` (dispatch inside transaction).
- Failure paths: (1) new customer sends two messages within ms; the second `Customer::create` violates `customers_business_id_phone_unique` (migration `2026_09_26_203000_...:26`); (2) deadlock/lock timeout; (3) Redis push failure at dispatch. Rollback, audit stays `failed`, 500; Meta redelivers; the check answers `duplicate_ignored` 200; the message was never stored.
- Repro (not run): two concurrent signed POSTs, different message ids, same new `from`; or force an exception after the audit insert and redeliver.
- Impact: order message dropped silently, no reply or incident; hits first contact.
- Fix: ignore `failed` rows in the check (or create the audit row inside the transaction); re-select on the customer unique violation; `->afterCommit()` on dispatch.
- Tests: forced-failure plus redelivery; parallel first-message race (pattern in `PostgresWalletConcurrencyTest`).
- Blocker: yes (conservative), small engineer change.

### WA-002 (P1) One worker process and one queue serialise all bot turns and WhatsApp sends
- `infra/aws/ecs/backend-worker-task-definition.json` (`queue:work ... --timeout=90`, no `--queue`); `deploy-backend-aws.yml:322-334` (service created with desired count 1); `ProcessConversationMessage.php:60-70` ($timeout 150).
- Only the PAYG notification job uses `onQueue`. A turn is up to 6 tool steps at 60 s per Bedrock call (`config/ai.php:41-46`, `config/agent.php:36`). Live desired count and autoscaling UNVERIFIED.
- Failure path: 10 customers in a minute with slow Bedrock gives 5 to 25 minutes before the last answer; other restaurants' sends and billing jobs wait; `bot:alert` warns at 50 jobs by email only.
- Fix: worker desired count >= 3 now (the per-conversation Redis lock serialises one chat); separate queue and worker for sends and billing; autoscale on depth.
- Blocker: the count (verified) is a go/no-go condition; queue split is not.

### PERF-001 (P1) Dashboard polls an unbounded orders list every 3 s
- `frontend/src/components/layout/NotificationPopover.tsx:21` (`useOrders()` no options), mounted by `Topbar.tsx:95`; `hooks/useOrders.ts:36-45` (3000 ms); `api/orders.api.ts:10-21` (no limit); `RestaurantOrderController.php:107-111` (`latest()->get()` with customer, items, statusEvents). Also unbounded: `OrdersTable`, `OrdersKanban`, `OrderDetailDrawer`, `QuickOrderModal`, `OrdersPage` without date filter (5 s).
- Failure path: 100 orders/day is about 3,000 after a month; each open tab then pulls all with items and events (MB of JSON) every 3 s onto 5 FPM workers; busiest tenants degrade first and starve others. Launch day fine; curve starts within weeks.
- Fix: server default and maximum `limit` (about 100) plus `has_more`; popover limit 20 or a count endpoint.
- Tests: no-param `GET /restaurant/orders` returns at most N rows.
- Blocker: not for Saturday; fix within two weeks (3-line change; do before launch if time).

### PERF-003 (P1) Dish and logo images are streamed by PHP through the API
- `backend/app/Models/MenuItem.php:59`; `MenuItemImageService.php:68-87` (`Storage::exists` plus streamed response, immutable 1 year); `routes/api.php:83-86` (`throttle:1200,1`); no FPM pool file in `backend/docker`, so image default 5 children (stock `php:8.3-fpm-alpine` value, not inspected); API cpu 512/mem 1024; `aws-mvp.md:18` desired count 1; `aws-mvp.md:42` Cloudflare proxy "can stay off".
- A 40-dish menu is 40 PHP requests each with S3 exists plus read; cache header only helps repeat visits.
- Failure path: lunch QR scans, 30 guests is about 1,200 image requests plus menu/hub calls against 5 workers per task shared with every dashboard.
- Fix: CloudFront/S3 or Cloudflare proxy for `/api/v1/media/*`; `pm.max_children` about 8-10 for 1 GB; API desired >= 2 with CPU target tracking.
- Blocker: owner actions yes; code change no.

### OPS-001 (P1) `LOG_CHANNEL` and `LOG_LEVEL` cannot be set in production
- Absent from all task definitions and workflows; `config/logging.php:21,57` defaults to `stack`/`single` (file in container); `.dockerignore` excludes `.env`. `aws-mvp.md:49`, `backend.production.env.example:12`, `LAUNCH_READINESS_CHECKLIST.md:20,62` say to put it in the secret, which has no effect (key not mapped). Console edits to the task definition are overwritten each deploy (re-rendered from repo).
- Impact: all `Log::error/critical` (bot failures, Meta send errors, CRITICAL wallet commission failures) go to an ephemeral file, invisible to CloudWatch and alarms; default level `debug` holds customer data. DB/email incident path still works.
- Fix: add both as `environment` entries in the three task definitions (or the workflow `set_env` step), staging too. Verify by grepping the log group after a staging deploy.
- Blocker: yes (about 5 lines).

### OPS-002 (P1) No way to set `COMMERCIAL_PREPAID_BILLING_ENABLED` in production
- `config/commercial_billing.php:34` default false ("no restaurant becomes prepaid ... wallet stays closed"). `deploy-staging.yml` sets it for staging only; `deploy-backend-aws.yml` and prod task definitions never mention it; not in the allowlist. Same for `COMMERCIAL_ACCESS_LIFECYCLE_MODE`, `COMMERCIAL_ACCESS_GRACE_HOURS`, `COMMERCIAL_PAYG_COMMISSION_V2`, `WALLET_MINIMUM_TOPUP_MINOR`, `COMMERCIAL_BILLING_*_DISK`, `STOREFRONT_*`, `META_GRAPH_API_VERSION`. `LAUNCH_READINESS_CHECKLIST.md:11-15` asks the owner to set some in production, impossible today. Commit `eb8d39a7` removed the weekly billing screen, so a prod restaurant would have neither weekly billing nor a wallet.
- Impact: the paid model is inactive in production (intended or not: UNVERIFIED).
- Fix: replicate the staging `set_env` with strict `true|false` validation in `deploy-backend-aws.yml`, fed by GitHub variables; add to the debug print; run `commercial:payg-readiness` on prod.
- Blocker: yes; billing owner confirms day-one mode.

### OPS-003 (P1) First production storefront deploy fails its own safety check
- `.github/workflows/deploy-webui-aws.yml:91-95` errors if `PROD_WEBUI_AWS_ACCOUNT_ID = 074494041605`. That account is used by prod (`deploy-frontend-aws.yml:25`, `deploy-backend-aws.yml:108`) and staging. Check is unconditional, so dry run fails too. Never run. `WEBUI_PRODUCTION_DEPLOY.md` section 2 flags it; the launch checklist has no engineering task.
- Impact: storefront cannot ship via the workflow; a live bypass defeats the isolation intent.
- Fix: decide the account; replace with bucket/role/distribution allowlist (`orderpilot-webui-prod-*`, role without "staging"); dry run today.
- Blocker: yes.

### OPS-004 (P1) Shared worker task-definition family with staging; runbook says "revision minus one"
- `deploy-staging.yml:310,630` registers staging worker as `orderpilot-backend-worker`; `infra/aws/ecs/backend-worker-task-definition.json:2` same name for prod; staging registers on every develop merge; `ROLLBACK_RUNBOOK.md:45`.
- Failure path: rolling the prod worker to N-1 can land on a STAGING definition (staging secrets, APP_ENV=staging); the prod worker stops consuming production jobs while health looks green (no worker health check).
- Fix: rename staging family to `orderpilot-backend-worker-staging`, update assertion at `deploy-staging.yml:630`; runbook selects by image tag.
- Blocker: conservative yes for the rename; at minimum fix the runbook line.

### MON-001 (P1) Nothing wakes a human
- No error tracker in `composer.json`; no alarms/SNS in `infra/`; only `bot:alert` email every 5 min with 6 h cooldown (`BotAlertService.php:34`), which runs inside the scheduler. With OPS-001, log-based alarms are impossible. `MONITORING_AND_ALERTS.md` lists 12 alerts, all "Not started".
- Fix: owner creates the alarm set in `MONITORING_STRATEGY.md` before Saturday; Sentry in week 1.
- Blocker: yes (owner task).

## A. CONFIRMED P2
- WA-003: bot job dispatched inside the transaction without `afterCommit` (`GatewayEventProcessor.php:500`, `config/queue.php` `after_commit=false`); if a worker pops it first, `ProcessConversationMessage.php:171-180` finds no message and returns silently. Fix `->afterCommit()` (as `RestaurantOrderActionService.php:225`).
- WA-004: media downloaded synchronously in the webhook (`MetaWebhookController.php:260-300`, `MetaCloudGateway.php:361-420`): 10 s + 20 s timeouts, no size cap, base64 in memory vs 512M; Meta documents up to 100 MB; failure occurs before the audit row so Meta retries repeatedly; one of 5 FPM workers held. `GatewayEventProcessor.php:395` stores voice base64 in `messages.metadata` (about 22 MB/row), read back at `NativeChatbotEngine.php:113`. Fix: queued download, size limits, durable disk, no base64 in metadata.
- WA-005: `ProcessConversationMessage.php:803-815` for `billing_configuration_required`, `BusinessApiCredentialRequired`, `BusinessApiRuntimeNotEnabled`, `AiMeteringUnavailable`, `AiProviderAttemptFinalization` only sets `needs_attention` and returns: no fallback reply, no incident (unlike `:817-871`). A new restaurant without a valid managed billing row (`AiSpendAuthorizationService.php:44-52`) gets silence. Fix: fallback plus `BusinessIncident`.
- WA-006: no circuit breaker or provider failover; each outage turn runs to 60 s timeouts, job fails at up to 150 s; backlog grows (with WA-002). Fix: Redis breaker with fast fallback and staff flag.
- WA-007: cost guard is 2,000 turns/business/day (`config/agent.php:76`, `AgentUsageLimits.php:55-70`); no platform cap or spend cap; `AiCostAnomalyMonitor` only emails (6 h cooldown). Fix: platform daily cap, lower default for new businesses, phone routing.
- PERF-002: N+1 `Conversation` query per order lacking `conversation_id` (`RestaurantOrderController.php:712-716`). Fix grouped lookup; query-count test.
- PERF-004: `routes/api.php:98` `tableSessionHub` `throttle:60,1` keyed by IP; guest page polls every 5 s (`webui/src/App.tsx:757`) = 12/min; restaurant wifi shares an IP, so a 6th guest gets 429 and frozen status silently. Fix: key by session token, raise limit, poll 10-15 s, handle 429.
- OPS-005: no `environment:` in any workflow; prod backend `dry_run` default false (`deploy-backend-aws.yml:36-39`) vs webui default true; `:108-109` falls back to staging account and region; no `ref == main` check for backend/dashboard. Fix: Environment `production` with reviewers, `dry_run` default true, main guard, no fallbacks.
- OPS-006: backend CI on SQLite (`ci.yml:60-62`); `wallet-postgres.yml` and `phase2b-pgvector-capability.yml` trigger only on stale feature branches; `ci.yml` does not run on develop pushes; staging deploy runs backend tests only; no `timeout-minutes`. Fix: run `phpunit.pgsql.xml` on PRs to develop/main.
- OPS-007: only the three ECS task definitions are IaC; API service, ALB/target group, RDS (Single-AZ per docs), Redis, S3, CloudFront, IAM (Bedrock/S3 for task role), alarms are not in the repo. Export live config for the launch log.
- MON-002: `/up` (`bootstrap/app.php:9`) is liveness only; internal health route checks nothing; worker/scheduler have no `healthCheck`; post-deploy check (`deploy-backend-aws.yml:410-420`) cannot see DB/Redis loss. Fix: deep health route (DB, Redis, worker heartbeat).
- MON-003: `failed_jobs` never read or alerted; `queue:prune-failed` not scheduled. Fix: count in `BotAlertService`; schedule prune.
- MON-004: `WalletService::verifyIntegrity()` and the ledger-mismatch view (`PrepaidAdminReadService.php:27,312`) are read-only admin views; nothing scheduled or alerted. Fix: daily `wallet:verify` mailing on mismatch; run manually before and after launch.
- MON-005: single scheduler running `schedule:work` also hosts `bot:alert`; stops during deploys (`minimumHealthyPercent=0`). Fix: ECS running-count alarm plus external heartbeat.

## B. POTENTIAL P2
- WA-010: `CatalogFactualValidator.php:527-538,1068-1115` returns replies unchanged (`bypassed_non_menu`) when no catalog/cart tool was used and the text has no menu/price keyword (e.g. "Zinger kitne ka hai?"); a price from model memory would pass. Not reproduced. Order totals are protected separately (`CreateOrderTool.php:113-120,317-322`, unique `restaurant_orders_biz_idempotency_unique`, deterministic confirmation `ProcessConversationMessage.php:335-419`). Fix: detect any currency pattern; run `ai:eval` on real menus.
- WA-011: outbound retry after connection timeout can duplicate a message (`MetaCloudGateway.php:268-274`, `SendWhatsAppMessage.php:176-185`); accepted deliberately in code.
- PERF-005: polling fan-out (about 44 req/min idle dashboard, even hidden tab, `OrderAlertCenter.tsx:58-59`; 90-130 busy); `api` limiter 600/min per token (`AppServiceProvider.php:114-119`). Fix: realtime channel or longer intervals with ETag.
- PERF-007: storefront single chunk: 0 `lazy(` in `webui/src`, `App.tsx` 1,456 lines, no `manualChunks`; small dependency set; sizes UNVERIFIED. Fix: lazy-load checkout, tracking, table hub.
- OPS-012: `AiSpendAuthorizationService.php:118,164` refuses managed turns without a current USD to PKR FX snapshot; `fx:record-rate` not scheduled. Fix: owner records a rate with no end date; run `ai:billing-readiness`.
- OPS-013: `backend.production.env.example` sets `MAIL_MAILER=log`; `FILESYSTEM_DISK` must be `s3` or receipts, proofs, PDFs and voice copies sit on task-local disk the worker cannot read (`InboundMediaStorage.php`, `PaymentReceiptStorageService.php:118-130`, `CommercialPaymentProofStorageService.php:121-125`). Owner checks.
- OPS-014: docs conflict on ECS cluster (`orderpilot-production` at `aws-mvp.md:30` vs `orderpilot-cluster`), API desired count (1 vs 2+), and `META_VERIFY_TOKEN` (docs) vs `META_WEBHOOK_VERIFY_TOKEN` (code).

## P3
- WA-008: no STOP/opt-out; no caller uses template sends; after 24 h sends fail non-retryable and only ai/agent/system senders flag the chat (`SendWhatsAppMessage.php:249`).
- WA-009: hard-coded Graph versions (`MetaWebhookController.php:188` v21.0, `MetaCloudGateway.php:17` default v21.0, `:292` v23.0).
- PERF-006: `ShouldBroadcast` events with no `config/broadcasting.php` and no Echo client enqueue no-op `BroadcastEvent` jobs on the single queue; production `BROADCAST_CONNECTION` UNVERIFIED.
- PERF-008: non-menu part of the storefront menu endpoint recomputed per request; analytics aggregates uncached.
- OPS-008: staging `APP_ENV=staging` skips config/route/view cache (`entrypoint.sh:10-14`) and leaves `bot:alert` OFF (`config/alerts.php:5`); first exercised in production.
- OPS-009: no Dependabot, no audit steps, actions pinned by major tag only; `actions/checkout@v7` at `deploy-webui-staging.yml:25` unconfirmed.
- OPS-010: worker `stopTimeout` 120 vs job timeout 150; php-fpm default stop signal under supervisord; ALB draining UNVERIFIED. Fix: stopTimeout 170, `stopsignal=QUIT`.
- OPS-011: non-hashed dashboard assets uploaded `immutable` for 1 year (`deploy-frontend-aws.yml:57-62`); dashboard CloudFront lacks HSTS/nosniff (known).
- MON-006: `AgentRuntime.php:158` finding in the old doc is already fixed (logs argument names only); re-verify the checklist row; set `LOG_LEVEL=info` after OPS-001.
- (OPS-014 doc inconsistencies are listed above under B.)

## C. UNVERIFIED
1. Live desired counts and autoscaling for API, worker, scheduler.
2. CDN/Cloudflare proxy in front of the API; ALB health check, draining, idle timeout.
3. Production secret contents (FILESYSTEM_DISK, MAIL_MAILER, QUEUE_CONNECTION, CACHE_STORE, SESSION_DRIVER, DB_*, REDIS_*); task-role permissions for Bedrock and S3.
4. Whether production uses the legacy bot or the Agent Kernel (`AGENT_ROLLOUT_MODE` defaults `off`); kernel failure modes not traced in depth.
5. Meta: webhook timeout/retry schedule, templates, token expiry, live mode, messaging limits.
6. RDS: Single-AZ, PITR, restore drill, connection limits vs task count.
7. Bundle sizes.
8. CloudFront behaviours (SPA fallback, headers), S3 policies, wildcard certificate, custom domains.
9. Branch protection, OIDC trust, `actions/checkout@v7`.
10. Real Bedrock latency and quotas in ap-south-1 for `global.anthropic.claude-haiku-5-5`.

## Launch blockers (conservative)
Engineer: OPS-001, OPS-002, OPS-003, OPS-004 (rename or at least runbook), WA-001 (+WA-003), PERF-001 (recommended), dry runs of both prod workflows.
Owner-only: MON-001 alarms/uptime/on-call; API desired >= 2 and worker >= 3; CDN/proxy for media; `FILESYSTEM_DISK=s3` and real mail; FX snapshot; Meta live/token/templates; `AGENT_ROLLOUT_MODE` and `ALERT_EMAILS`; RDS PITR, snapshot and restore drill; ECR lifecycle; branch protection and OIDC trust; production storefront account decision; day-one billing mode.

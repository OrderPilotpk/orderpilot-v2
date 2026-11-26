# Monitoring strategy (audit of develop @ 49fe704d, 2026-11-26)

Repository-only audit. Nothing was run or called.

## What exists
- `bot:alert` every 5 minutes (scheduler), mail to `ALERT_EMAILS` or all superadmins; 6 hour cooldown (`BotAlertService.php:34`). ON only when `APP_ENV=production` (`config/alerts.php:5`), so never exercised on staging. Checks: invalid Meta token, 3+ failed sends in 30 min, bot turns stuck over 10 min, high bot failure rate, Bedrock throttling (3+), queue backlog 50+, PAYG notice delivery failures, negative wallet incidents, Meta allowance gaps, AI cost anomalies.
- `BusinessIncidentService` incidents (bot job failure, AI errors, quota) in SuperAdmin Business Issues plus email.
- `SensitiveDataRedactor`, redacting nginx access log, SuperAdmin `system-health` and `bot-health`.
- `commercial:reconcile-order-billing` every 15 min; retention scrubs.

## What is missing
- No error tracker (no Sentry/Bugsnag/Flare in composer.json).
- No CloudWatch alarms or SNS in the repo (`infra/` holds only three ECS task definitions).
- No uptime checks. Alerts reach email only.
- Application logs do not reach CloudWatch: `LOG_CHANNEL`/`LOG_LEVEL` cannot be set in production (OPS-001), so log metric filters cannot work.
- `/up` is liveness only (MON-002); worker and scheduler have no health check.
- `failed_jobs` is never read or alerted on (MON-003).
- Wallet ledger check `WalletService::verifyIntegrity()` is not scheduled (MON-004).
- No scheduler dead-man heartbeat; `bot:alert` runs inside the scheduler (MON-005).
- MON-001 (P1): nothing wakes a human. Launch blocker, owner task.

## Minimum viable alerts (SNS to SMS/phone push; named on-call plus backup)
| # | Alert | Threshold | Who |
|---|---|---|---|
| 1 | Uptime `api.orderpilot.pk/up` (later deep health route) | 2 failures in a row, 1 min interval | owner |
| 2 | Uptime `app.orderpilot.pk` and one live storefront URL | same | owner |
| 3 | ALB 5xx; p95 target response time | 10 in 5 min; > 2 s for 5 min | owner |
| 4 | ECS running count: API < 2, worker < 1 (target 3), scheduler != 1 | 2-3 min | owner |
| 5 | Queue depth | >= 50 for 5 min | engineer |
| 6 | AI runs stuck `running` > 10 min (already in `bot:alert`; route to phone) | any | engineer |
| 7 | `failed_jobs` rows | > 5 in 15 min | engineer |
| 8 | Log metric filter ERROR/CRITICAL (after OPS-001) | >= 10 in 5 min; any CRITICAL | engineer |
| 9 | Meta webhook 4xx/5xx; zero inbound messages for 60 min in opening hours | > 5 in 5 min | owner/engineer |
| 10 | RDS CPU > 80% 10 min, free storage < 20%, connections > 80%, backup failure | | owner |
| 11 | Redis memory > 80%, evictions > 0 | | owner |
| 12 | Wallet integrity mismatch, negative balance, orders without billing entry | any | engineer |
| 13 | Bedrock throttles >= 3/hour, provider error rate | route to phone | engineer |
| 14 | Scheduler heartbeat missing | 10 min | owner/engineer |
| 15 | AI cost anomaly | route to phone | engineer |

Add an error tracker (Sentry) in week 1. Re-verify the old doc finding about `AgentRuntime.php:158`: it now logs only argument names. Set `LOG_LEVEL=info` after OPS-001.

# Release checklist: go/no-go for production day (audit of develop @ 49fe704d, 2026-11-26)

Reuses `docs/launch/*` (LAUNCH_READINESS_CHECKLIST, ROLLBACK_RUNBOOK, MONITORING_AND_ALERTS, WEBUI_PRODUCTION_DEPLOY, BACKUP_RESTORE_DRILL). Nothing here was run.

## Corrections to existing docs
1. `LAUNCH_READINESS_CHECKLIST.md:20,62` and `aws-mvp.md:49`: `LOG_CHANNEL` and other variables are not read from the secret unless named in the task definition (OPS-001). Same for `WALLET_MINIMUM_TOPUP_MINOR`, grace hours and other commercial settings (OPS-002).
2. `ROLLBACK_RUNBOOK.md:45`: "current revision minus one" is unsafe because the worker family is shared with staging (OPS-004). Select by image tag; confirm secret ARN and `APP_ENV` in the definition.
3. `WEBUI_PRODUCTION_DEPLOY.md` section 2 and the checklist row "Storefront AWS side created": add the engineering task for the account guard (OPS-003).
4. `MONITORING_AND_ALERTS.md`: log finding 1 (`AgentRuntime.php:158`) is already fixed.
5. `meta-whatsapp-tokens.md`: the variable is `META_WEBHOOK_VERIFY_TOKEN`.
6. Re-status the rows "Queue worker and scheduler services running" and "Production secret has all required values".

## A. Tasks the engineers can do before Saturday
1. OPS-001: `LOG_CHANNEL=stderr`, `LOG_LEVEL=info` in the task definitions (staging first).
2. OPS-002: commercial/wallet env path and the agreed day-one mode, confirmed with billing.
3. OPS-003: fix the storefront account guard; run `deploy-webui-aws.yml` with `dry_run=true`.
4. OPS-004: rename the staging worker family; fix the runbook.
5. WA-001 and WA-003: ingestion fix, `afterCommit`; add both tests.
6. PERF-001: server default limit; cap the popover.
7. Run `deploy-backend-aws.yml` with `dry_run=true`.
8. On staging run and record: `bot:alert --dry-run`, `ai:billing-readiness`, `ai:pricing-readiness`, `commercial:payg-readiness`, wallet integrity check.
9. Staging full rehearsal (signup, approval, WhatsApp, bot order, web order, top-up, charge), plus duplicate-webhook replay and two-message new-customer test.
10. Rollback drill on staging with timings (`ROLLBACK_RUNBOOK.md` section 7).
11. Smoke list (`ROLLBACK_RUNBOOK.md` section 6) plus webhook GET verify, signed POST test, image load, table hub poll.

## B. Owner-only tasks
1. AWS: API desired count >= 2, worker >= 3 (or autoscaling), scheduler exactly 1.
2. CDN or Cloudflare proxy in front of `/api/v1/media/*`.
3. Production secret has the full key set; `FILESYSTEM_DISK=s3`; real `MAIL_MAILER`; redis for queue, cache, session. Confirm with a test mail and a receipt upload.
4. Alarms and uptime checks (`MONITORING_STRATEGY.md`), SNS to a phone, named on-call and backup.
5. RDS: PITR, backup retention, manual snapshot right before deploy, restore drill with timing; Multi-AZ or explicit acceptance of Single-AZ.
6. ECR lifecycle (keep 10+ images); branch protection on `main`; OIDC trust limited to `main`; Environment gate on production workflows.
7. Meta: live app, verified business, production webhook URL and verify token, system-user token expiry Never, templates and display names, number quality.
8. `AGENT_ROLLOUT_MODE`, `ALERT_EMAILS` (test a phone receives one), Bedrock access and quotas in ap-south-1, FX snapshot with no end date, Baileys decision.
9. Decide production storefront account, bucket, distribution; wildcard DNS and certificate; SPA fallback and security headers on CloudFront.
10. Legal, commercial, support and pilot tasks in `LAUNCH_READINESS_CHECKLIST.md`.

## Go / no-go (conservative)
No-go if any is open: OPS-001; OPS-002 (or a signed-off decision); OPS-003; alarms and on-call; worker and API counts; `FILESYSTEM_DISK=s3` and mail confirmed; green dry runs of both prod workflows; staging rehearsal; recorded restore plan. WA-001 is a recommended fix; WA-002 is satisfied by the worker count. The rest may follow in the first two weeks.

## Launch-day order
1. Manual DB snapshot. 2. Backend dry run (done earlier). 3. Backend deploy; watch migration task log and `/up`. 4. Dashboard deploy. 5. Storefront deploy; check a restaurant URL, a deep link, a hard refresh. 6. Smoke list with the wallet integrity check before and after. 7. Staffed first-day watch list (`MONITORING_AND_ALERTS.md` section 4). 8. Prefer a pilot subset on Saturday.

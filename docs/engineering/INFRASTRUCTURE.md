# Infrastructure (audit of develop @ 49fe704d, 2026-11-26)

Repository-only audit. Nothing was run, built, deployed or called. Anything about live AWS state is UNVERIFIED.

## 1. Verified deployment architecture (from repo files)
| Component | Evidence | Notes |
|---|---|---|
| API | ECS Fargate, cpu 512 / mem 1024, port 8080, `curl /up` health check (30 s, 3 retries, 15 s start). Image `backend/Dockerfile.aws`: php-fpm + nginx under supervisord. | The API service is not created or defined in the repo. PHP-FPM pool not configured: image default (5 children) applies. |
| Queue worker | `queue:work --sleep=1 --tries=3 --timeout=90 --memory=256`, stopTimeout 120, no health check | Prod service created by the workflow with desired count 1 and minimumHealthyPercent 0 (`deploy-backend-aws.yml:322-334`). |
| Scheduler | `schedule:work`, cpu 256 / mem 512, stopTimeout 60; deploy enforces desired = running = 1 | 12 scheduled commands in `routes/console.php`. |
| Migrations | One-off ECS task before the services update: `php artisan migrate --force && php artisan ai:sync-pricing-catalog`; abort on non-zero exit (`deploy-backend-aws.yml:257-298`) | New schema serves old code during the roll; backward-compat is a convention only. No automated pre-deploy snapshot. |
| Rolling deploy | `wait-for-service-stability: false`, then one `services-stable` wait, scheduler count check, `/up` poll (12 x 10 s) | No automatic rollback, no image-tag input. |
| Dashboard | Manual workflow, tests, build, S3 sync (hashed assets never deleted), `index.html` no-cache, CloudFront `/*` invalidation; bucket `orderpilot-frontend-prod-074494041605`, distribution `E1PNRRA64Q2DMU`, optional `ref` input | |
| Storefront | Staging deploys on develop merges. Production workflow not yet run and its production variables are not set in GitHub (found 2026-11-28); account guard fixed in PR #145. | |
| Staging | `deploy-staging.yml` on develop pushes: tests, jq-transformed task definitions with staging secret ARN, migrate task, API, worker `orderpilot-worker-staging-service`, scheduler | `APP_ENV=staging`. |

Environment separation: staging has its own roles and exact-value assertions. Staging and production share AWS account 074494041605 (evidence: prod dashboard bucket name, prod backend default account, staging hard-coded account), the worker task-definition family `orderpilot-backend-worker` (OPS-004) and probably the ECR repo and cluster. No `environment:` approval in any workflow; prod backend and dashboard are manual `workflow_dispatch`, gated only by unverified OIDC trust and branch protection.

## 2. Deployed versus only documented
- Exercised on staging (owner statement): backend, dashboard, storefront deploys of develop.
- Production backend deploys: 5 manual runs 6-10 Nov (old workflow); the hardened workflow's dry run on `main` passed on 2026-11-28. Not yet run: `deploy-webui-aws.yml` and `deploy-frontend-aws.yml` for production (variables missing).
- Documented only: ALB, RDS (Single-AZ per `aws-mvp.md:19`), Redis, S3, CloudFront, Cloudflare DNS, alarms, autoscaling, IAM.
- Absent: a Baileys gateway service. The Baileys webhook is fail-closed (no `GATEWAY_SECRET` injected).

## 3. Task-definition secrets (allowlist; a key not named here is not injected)
- API: APP_KEY, DB_CONNECTION/HOST/PORT/DATABASE/USERNAME/PASSWORD/URL, CACHE_STORE, QUEUE_CONNECTION, SESSION_DRIVER, REDIS_HOST/PORT/PASSWORD/URL, FILESYSTEM_DISK, AWS_BUCKET, AWS_DEFAULT_REGION, AWS_USE_PATH_STYLE_ENDPOINT, GEMINI_API_KEY, META_APP_ID, META_APP_SECRET, META_SYSTEM_USER_TOKEN, META_WEBHOOK_VERIFY_TOKEN, MAIL_MAILER/HOST/PORT/USERNAME/PASSWORD/ENCRYPTION/FROM_ADDRESS/FROM_NAME.
- Worker and scheduler: same minus SESSION_DRIVER, META_APP_ID, META_APP_SECRET, META_WEBHOOK_VERIFY_TOKEN.
- Plain env: APP_ENV, APP_DEBUG, RUN_MIGRATIONS, APP_URL=https://api.orderpilot.pk, FRONTEND_URL=https://app.orderpilot.pk. The prod workflow adds AGENT_*, AI_BEDROCK_*, BEDROCK_REGION, ALERT_EMAILS, META_EMBEDDED_SIGNUP_CONFIG_ID.

## 4. Env var inventory versus config
| Variable (config) | Production path today | Status |
|---|---|---|
| APP_KEY, DB_*, REDIS_*, MAIL_*, META_*, GEMINI_API_KEY, AWS_BUCKET | secrets allowlist | OK if the secret has the keys (a missing key stops the task from starting) |
| APP_URL | plain env | OK (signed email links use it) |
| FRONTEND_URL | plain env | OK |
| QUEUE_CONNECTION, CACHE_STORE, SESSION_DRIVER | secret | Must be redis (owner). Code defaults are `database` |
| FILESYSTEM_DISK | secret | Must be `s3` or receipts, proofs, PDFs, voice copies sit on task-local disk the worker cannot read (OPS-013) |
| MAIL_MAILER | secret | Example env says `log`; must be real (OPS-013) |
| LOG_CHANNEL, LOG_LEVEL | none | Cannot be set (OPS-001) |
| COMMERCIAL_PREPAID_BILLING_ENABLED, COMMERCIAL_ACCESS_LIFECYCLE_MODE, COMMERCIAL_ACCESS_GRACE_HOURS, COMMERCIAL_PAYG_COMMISSION_V2, WALLET_MINIMUM_TOPUP_MINOR, COMMERCIAL_BILLING_PAYMENT_PROOF_DISK, COMMERCIAL_BILLING_STATEMENT_PDF_DISK | none | Cannot be set (OPS-002); prepaid wallet stays OFF |
| STOREFRONT_BASE_DOMAIN (default orderpilot.pk), STOREFRONT_DOMAIN_PROVIDER (default configured_target), STOREFRONT_CLOUDFRONT_TEMPLATE_DISTRIBUTION_ID, STOREFRONT_ACM_REGION | none in prod (staging sets them) | Default base domain correct; custom domains not configurable via workflow |
| AGENT_*, AI_BEDROCK_*, BEDROCK_REGION, ALERT_EMAILS | workflow vars | OK; AGENT_ROLLOUT_MODE defaults `off` |
| TRUSTED_PROXIES | none | Default private ranges fine for an ALB |
| AI_PROVIDER (default gemini), GEMINI_MODEL, BEDROCK_MANAGED_MODEL_ID | none | Defaults apply; confirm intended provider |
| META_GRAPH_API_VERSION, META_TYPING_GRAPH_API_VERSION | none | Defaults v21.0 / v23.0 |
| GATEWAY_SECRET, BAILEYS_GATEWAY_URL, INTERNAL_API_SECRET | none | Baileys path effectively off |
| SESSION_DOMAIN, SESSION_ENCRYPT, SESSION_LIFETIME | none | Not injectable |
| ALERTS_ENABLED | derived from APP_ENV === production | ON in prod, OFF in staging |

## 5. Other facts
- `/up` is liveness only. Nginx sets HSTS/nosniff on the API; the dashboard CloudFront lacks them (known).
- php.ini: memory 512M, post/upload 20M, max_execution_time 60, opcache validate_timestamps 0.
- Staging `APP_ENV=staging` skips config/route/view cache that production runs (OPS-008).
- CI: backend tests on SQLite only; Postgres suites run only on stale feature branches (OPS-006). No Dependabot, no audit steps, no timeouts (OPS-009).
- Docs disagree on the ECS cluster (`orderpilot-production` vs `orderpilot-cluster`) and API desired count (1 vs 2+) (OPS-014).

## 6. UNVERIFIED
Live desired counts and autoscaling; CDN/Cloudflare proxy in front of the API; ALB health check, draining, idle timeout; production secret contents; task-role permissions (Bedrock, S3); RDS Multi-AZ, PITR, restore; CloudFront behaviours (SPA fallback, headers); S3 policies; wildcard certificate; branch protection and OIDC trust; `actions/checkout@v7` in `deploy-webui-staging.yml:25`.

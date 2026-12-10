# Launch readiness checklist (target: Saturday 28 Nov 2026)

Priority: **Blocker** = must be done before launch. **After launch** = can follow in the first weeks.
Status is honest: "Done" only where a file in this repository proves it. "Done (repo)" means the repository has it but nobody ran it live. "Not started" or "Needs owner" otherwise. Nothing here was run against production.

Related documents: [Storefront production deploy](WEBUI_PRODUCTION_DEPLOY.md), [Rollback runbook](ROLLBACK_RUNBOOK.md), [Monitoring and alerts](MONITORING_AND_ALERTS.md), legal drafts in [legal/](legal/) with [where to publish](legal/WHERE_TO_PUBLISH.md).

| Area | Check | Priority | Why it matters | Owner | How to verify | Status |
|---|---|---|---|---|---|---|
| Payments and wallet | Commission rate for launch: decided on 24 Nov 2026 as 5% of the order value (items and delivery) with at most Rs. 100 per order, 0% during the 14-day trial | Blocker | Restaurants are charged per order; the wrong rate is money lost or owed | Both | Merge the code default (branch `fix/launch-commission-5pct-cap100`). Then on PRODUCTION open SuperAdmin > Finance > Setup: if a terms version was ever saved there it overrides the code default, so check it shows 5% and Rs. 100. Place a test order on staging and read the ledger | Decided, code change not merged yet |
| Payments and wallet | Minimum top-up amount decided (default PKR 500) | Blocker | Shown to restaurants and enforced | Owner | `WALLET_MINIMUM_TOPUP_MINOR` in production; try a smaller top-up | Needs owner |
| Payments and wallet | The real bank, JazzCash and Easypaisa account details for top-ups are entered where restaurants see them | Blocker | Restaurants cannot pay otherwise | Owner | Open the dashboard Wallet page as a test restaurant | Needs owner |
| Payments and wallet | Someone is named and trained to verify top-up proofs, with a target response time | Blocker | Top-ups are manual; a slow check blocks restaurants | Owner | Written procedure and a test top-up end to end | Not started |
| Payments and wallet | Wallet balance, hold, settle and reverse tested end to end on staging (order created, completed, cancelled) | Blocker | Money must never be charged twice or lost | Both | Run the test order flow on staging and compare the ledger; run `wallet-postgres.yml` by hand | Done (repo: tests and workflow exist; staging run not verified) |
| Payments and wallet | Grace period for low-balance restaurants decided (`COMMERCIAL_ACCESS_GRACE_HOURS` has no default; 72 hours is only a proposal) | Blocker | Decides when a restaurant is paused | Owner | Production setting and the rule written in the Terms | Needs owner |
| Payments and wallet | Refund rules for the wallet decided and written | Blocker | Restaurants will ask on day one | Owner | Final [Refund and Cancellation](legal/REFUND_AND_CANCELLATION_DRAFT.md) | Not started |
| Payments and wallet | A daily check of the finance incident queue and negative wallets | Blocker | Early warning for billing faults | Owner | Superadmin finance page; `bot:alert` email for negative wallets | Done (repo: alert exists); routine Not started |
| Backend | Production deploy workflow exists and has a dry run | Blocker | Controlled releases | Engineering | `.github/workflows/deploy-backend-aws.yml` | Done |
| Backend | Dry run of the production backend deploy completed green | Blocker | Proves secrets, roles and task definitions are right | Engineering | Run workflow with `dry_run` on | Not started |
| Backend | Production secret has all required values (database, Redis, APP_KEY, Meta, mail). `LOG_CHANNEL` and `STOREFRONT_BASE_DOMAIN` are NOT read from the secret: the task definitions and the deploy workflow set them (see Production feature flags below) | Blocker | Missing values break the app at start | Both | Compare with `docs/deployment/backend.production.env.example` | Needs owner |
| Backend | Queue worker and scheduler services running (scheduler exactly 1) | Blocker | Bot replies, billing and statements need them | Engineering | ECS console; the deploy workflow checks the scheduler count | Done (repo: workflow checks); live Not started |
| Backend | `APP_DEBUG=false` and a safe `LOG_LEVEL` in production | Blocker | Debug leaks data; debug logs hold customer data | Engineering | Task definitions set `APP_DEBUG=false`, `LOG_CHANNEL=stderr` and `LOG_LEVEL=info` as plain environment (a secret key of that name is never injected) | Done (repo); confirm on the live task definition after the first deploy |
| Backend | Fix log findings 1 and 2 (bot tool arguments, email address) | Blocker | Customer personal data in CloudWatch | Engineering | See [Monitoring section 5](MONITORING_AND_ALERTS.md); grep the logs after | Not started |
| Backend | Fix remaining log findings 3 to 11 | After launch | Lower risk, still tidy | Engineering | Same | Not started |
| Backend | Deep health route that checks the database and Redis | After launch | `/up` stays 200 when the database is down | Engineering | Call it with the database stopped on staging | Not started |
| Database | Production database is PostgreSQL with automated backups and point-in-time recovery on | Blocker | The only way back from a bad migration | Owner | AWS console; [rollback runbook section 5](ROLLBACK_RUNBOOK.md) | Needs owner |
| Database | A restore from backup has been practised once, with the time written down | Blocker | An untested backup is a guess | Both | Restore to a scratch database on staging | Not started |
| Database | Manual snapshot taken right before the launch deploy | Blocker | Clean restore point | Engineering | Snapshot name recorded in the launch log | Not started |
| Database | Migrations tested against PostgreSQL (CI uses SQLite) | Blocker | A SQLite pass does not prove PostgreSQL | Engineering | Staging deploy ran the migrations; `wallet-postgres.yml` for the wallet part | Done (repo: staging flow runs `migrate`; not verified) |
| Database | Redis (cache, locks, queue) sized and monitored | Blocker | Conversation locks and queue depend on it | Both | ElastiCache metrics and alarm | Needs owner |
| Frontend | Dashboard production deploy workflow exists, manual | Blocker | Controlled releases | Engineering | `.github/workflows/deploy-frontend-aws.yml` | Done |
| Frontend | Dashboard bucket, CloudFront and domain `app.orderpilot.pk` exist | Blocker | Restaurants log in here | Owner | Open the URL | Needs owner |
| Frontend | Storefront production workflow written | Blocker | Customers order here | Engineering | `.github/workflows/deploy-webui-aws.yml` | Done (written, never run) |
| Frontend | Storefront AWS side created (bucket, CloudFront, role, secrets and variables) | Blocker | The workflow cannot run without them | Owner | [Storefront deploy guide](WEBUI_PRODUCTION_DEPLOY.md) sections 2 and 3 | Not started |
| Frontend | Wildcard DNS and certificate for `*.orderpilot.pk` pointing to the storefront | Blocker | Each restaurant is found by its subdomain | Owner | Open `https://<test-slug>.orderpilot.pk` | Not started |
| Frontend | Storefront dry run green, then one real deploy and a test order | Blocker | Proves the whole chain | Both | Dry run, then deploy, then place an order | Not started |
| Frontend | Reserved subdomain names (`app`, `api`, `admin`, `www`, `staging`) cannot be taken as a restaurant slug | Blocker | A restaurant could capture a platform name | Engineering | Not found in code: try to create a restaurant named `www` on staging | Not started |
| Frontend | Custom restaurant domains: decide on or off for launch | After launch | Needs extra AWS and CORS setup | Owner | [Storefront guide section 4](WEBUI_PRODUCTION_DEPLOY.md) | Needs owner |
| WhatsApp and AI | Meta app in live mode, business verified, production WABA and numbers connected | Blocker | Without it no real customer can be served | Owner | Meta dashboard; send a test message | Needs owner |
| WhatsApp and AI | Meta webhook URL and verify token set to production; signature check works | Blocker | Incoming messages arrive only if correct | Both | Send a message, check logs for "authenticated" | Needs owner |
| WhatsApp and AI | Long-lived system user token stored in the secret (expiry Never) | Blocker | An expired token stops every reply (`bot:alert` warns about it) | Owner | Meta business settings; `META_SYSTEM_USER_TOKEN` | Needs owner |
| WhatsApp and AI | Message templates and display names approved for the pilot restaurants | Blocker | Messages outside the 24 hour window need templates | Owner | Meta template manager | Needs owner |
| WhatsApp and AI | Decide whether the non-Meta WhatsApp method (Baileys gateway) is used at all in production | Blocker | Different risk, different privacy wording | Owner | Check which restaurants use it | Needs owner |
| WhatsApp and AI | Assistant rollout mode chosen (`AGENT_ROLLOUT_MODE`: off, opt_in, all); default is off | Blocker | Decides who gets the bot on day one | Owner | Repository variable in GitHub | Needs owner |
| WhatsApp and AI | Bedrock model access and quotas approved in the production region | Blocker | Throttling stops the bot | Both | Test bot reply on production; check Bedrock console | Needs owner |
| WhatsApp and AI | AI cost limits and anomaly email recipients set (`ALERT_EMAILS`) | Blocker | Cost surprise and alert delivery | Owner | `ALERT_EMAILS` variable; receive a test alert | Needs owner |
| WhatsApp and AI | Bot behaviour reviewed on real menus (wrong prices, wrong confirmations) | Blocker | A wrong order costs a restaurant money | Both | Staff test conversations in Urdu, Roman Urdu and English | Not started |
| Security | Superadmin accounts use two-factor authentication | Blocker | Superadmin can see all restaurants and money | Owner | Superadmin login prompts for 2FA | Done (repo: feature exists); enrolment Needs owner |
| Security | No secrets in GitHub or the repository; secrets live in AWS Secrets Manager | Blocker | Leaked secrets mean full access | Engineering | Search repo; task definitions reference secret ARNs | Done (repo: task definitions use secret references); live Needs owner |
| Security | CORS and `FRONTEND_URL` set to the production origins only | Blocker | Prevents other sites using the API | Engineering | `backend/config/cors.php`; call the API from a foreign origin | Needs owner |
| Security | Rate limits on public endpoints (login, storefront orders, webhooks) | Blocker | Abuse and cost protection | Engineering | `throttle` middleware in `backend/routes/api.php`; test | Done (repo: throttles exist); not load tested |
| Security | Penetration or at least a focused security review of auth, tenant isolation and wallet | After launch | Finds what tests miss | Both | External or `/security-review` report | Not started |
| Security | Production database not publicly reachable; security groups reviewed | Blocker | Direct database access is the worst case | Owner | AWS console | Needs owner |
| DevOps | Rollback runbook read by both people and drill done on staging | Blocker | A bad release at launch must be undoable in minutes | Both | [Rollback runbook section 7](ROLLBACK_RUNBOOK.md) | Done (runbook written); drill Not started |
| DevOps | Deploy order written down: backend, then dashboard, then storefront | Blocker | New frontends must not meet an old backend | Engineering | Runbook and launch log | Done (workflow comments say it) |
| DevOps | GitHub branch protection on `main` and OIDC trust limited to `main` | Blocker | Stops accidental production deploys | Owner | GitHub settings; IAM trust policy | Needs owner |
| DevOps | ECR keeps at least the last 10 backend images | Blocker | Needed to roll back | Owner | ECR lifecycle policy | Needs owner |
| DevOps | AWS budget alerts and billing email set | After launch | Cost control | Owner | AWS Budgets | Needs owner |
| DevOps | Infrastructure written as code (Terraform or similar) | After launch | Rebuild after a disaster | Engineering | Repository | Not started |
| Monitoring | Uptime checks with phone alerts on API, dashboard and a storefront | Blocker | Otherwise customers tell you first | Owner | [Monitoring section 3](MONITORING_AND_ALERTS.md) rows 1 to 3 | Not started |
| Monitoring | CloudWatch alarms and SNS to phone for 5xx, task counts, database and Redis | Blocker | Same | Both | Same, rows 4 to 12; send a test alert | Not started |
| Monitoring | Errors reach CloudWatch (`LOG_CHANNEL=stderr` is set in the task definitions); log retention set | Blocker | No logs means no diagnosis | Both | Open the log group, see recent application lines after the first deploy | Done (repo); live and retention Needs owner |
| Monitoring | `bot:alert` emails reach a phone | Blocker | They only reach email today | Owner | Trigger a test or dry run and see the push | Not started |
| Monitoring | On-call person and backup named with phone numbers | Blocker | Alerts need a human | Owner | Written in the launch log | Not started |
| Monitoring | Error tracker (for example Sentry) installed | After launch | Faster bug finding | Engineering | Package and DSN | Not started |
| Monitoring | Scheduler heartbeat and failed-jobs alert | After launch | Silent failure of background work | Engineering | Code change, see monitoring section 6 | Not started |
| Testing | Backend tests, dashboard tests, storefront tests, lint and build run in CI (WebUI tests added) | Blocker | Safety net | Engineering | `.github/workflows/ci.yml` and GitHub Actions result on the release commit | Done (repo: CI exists); green on the release commit Not verified |
| Testing | Full staging rehearsal: restaurant signs up, is approved, connects WhatsApp, receives a bot order and a web order, tops up, is charged | Blocker | Proves the whole product | Both | Written script and a screen recording | Not started |
| Testing | Test on real phones (Android and iPhone browsers) for the storefront | Blocker | Most customers use phones | Both | Manual test | Not started |
| Testing | Load test of the storefront and webhook endpoints at expected peak (lunch and dinner) | After launch | Capacity | Engineering | k6 or similar on staging | Not started |
| Legal and business | Privacy Policy, Terms and Refund policy reviewed by a lawyer and published | Blocker | Required by sign-up and checkout links; trust | Owner | [Legal drafts](legal/); open the live URLs | Not started |
| Legal and business | `https://www.orderpilot.pk/terms` and `/privacy` exist | Blocker | The sign-up and checkout links point there | Owner | Open both URLs | Needs owner |
| Legal and business | Refund page linked from the dashboard wallet and footer | Blocker | Restaurants must see refund terms before paying | Both | [Where to publish](legal/WHERE_TO_PUBLISH.md) | Not started |
| Legal and business | Company registration, tax registration and invoice rules checked for the commission and top-ups | Blocker | Tax exposure | Owner | Accountant sign-off | Needs owner |
| Legal and business | Meta and AI provider terms checked for data use and training | Blocker | Privacy promises depend on them | Owner | Written check | Not started |
| Legal and business | Support channel, hours and first response time decided | Blocker | Launch week will bring questions | Owner | Published contact | Needs owner |
| Legal and business | Pilot restaurant list, onboarding script and a price promise they can rely on | Blocker | Controlled start | Owner | Document | Needs owner |
| Launch day plan | Freeze: no new features after [OWNER TO CONFIRM: date, suggested 21 Nov or earlier] except fixes | Blocker | Fewer surprises | Both | Agreed date | Not started |
| Launch day plan | Order of work written: snapshot, backend dry run, backend deploy, dashboard, storefront, smoke test | Blocker | No improvising | Engineering | Launch log | Not started |
| Launch day plan | Smoke test list after deploy (see [rollback runbook section 6](ROLLBACK_RUNBOOK.md)) | Blocker | Fast proof that it works | Engineering | Run it | Done (list written); run Not started |
| Launch day plan | Watch list for the first day staffed (see [monitoring section 4](MONITORING_AND_ALERTS.md)) | Blocker | Problems are found early | Both | Roster | Done (list written); roster Not started |
| Launch day plan | Go or no-go decision rule: who says no-go and the conditions | Blocker | Prevents launching on hope | Owner | Written | Not started |
| Launch day plan | Saturday is a busy restaurant day: consider launching to a few pilot restaurants first, with a larger opening later in the week | After launch | Limits the damage of an early fault | Owner | Decision | Needs owner |
| Backend | Production `MAIL_MAILER` is not `log` (signup verification, password reset and alerts depend on it) | Blocker | With `log` no email is ever sent | Owner | Read the secret; send a test verification mail | Needs owner |
| Backend | `FILESYSTEM_DISK=s3` in the secret (receipts, payment proofs, voice copies) | Blocker | On task-local disk the worker cannot read what the API stored | Owner | Read the secret; upload a receipt and open it | Needs owner |
| Backend | The real API domain is `APP_URL` (signed verification links are built from it) | Blocker | Broken verification links | Engineering | Task definitions set `https://api.orderpilot.pk`; open a verification link | Done (repo); live Needs owner |
| Backend | `TRUSTED_PROXIES` correct (empty keeps the default private ranges, right behind the ALB) | Blocker | Wrong client addresses break rate limits | Owner | Read the secret | Needs owner |
| Backend | `SUPERADMIN_2FA_REQUIRED` is not false | Blocker | SuperAdmin without a second step | Owner | `PROD_SUPERADMIN_2FA_REQUIRED` unset or `true`; the deploy log prints it | Needs owner |
| Backend | `CORS_ALLOWED_ORIGINS` lists the production origins only | Blocker | Other sites could call the API | Owner | Read the secret | Needs owner |
| Backend | `QUEUE_CONNECTION=redis` and `CACHE_STORE=redis` in the secret | Blocker | Defaults are `database`; locks and queue need Redis | Owner | Read the secret | Needs owner |
| Backend | `META_WEBHOOK_VERIFY_TOKEN` set (the old doc said `META_VERIFY_TOKEN`, which the code never reads) | Blocker | Meta cannot verify the webhook | Owner | Read the secret; Meta webhook verify succeeds | Needs owner |
| Backend | ECS cluster name confirmed (`orderpilot-production` in old docs, `orderpilot-cluster` on staging) | Blocker | The `ECS_CLUSTER` variable must match the real cluster | Owner | Compare the variable with the AWS console | Needs owner |
| Backend | `/api/internal/*` is not reachable from the internet | Blocker | Shared-secret-only route | Engineering | nginx returns 404 for it from the ALB; `curl -i https://api.orderpilot.pk/api/internal/v1/whatsapp/events` gives 404. A gateway deployed later must call from inside the VPC | Done (repo); verify after deploy |
| Testing | PostgreSQL concurrency suites (wallet, ingestion) run manually on the release commit with `scripts/disposable-pg-test.sh`; each known failure gets a written verdict | Blocker | CI uses SQLite until a PostgreSQL CI job exists | Engineering | Run the script, record the output in the launch log | Not started |
| Monitoring | Run `infra/aws/monitoring/create-alarms.sh` (dry run first), confirm the SNS email, receive a test on the phone | Blocker | Nothing else wakes a human | Owner | [Monitoring README](../../infra/aws/monitoring/README.md) | Not started |

## Production feature flags

These are NOT read from the Secrets Manager secret (the ECS task definitions inject only the secret keys they list). They are GitHub repository VARIABLES (Settings, Secrets and variables, Actions, Variables) named `PROD_<NAME>`. `deploy-backend-aws.yml` validates them strictly (a wrong value stops the deploy before anything is built), writes them as plain values into the API, worker and scheduler task definitions on every deploy, and prints names and values in the log. Unset means the application default, so deploying changes nothing until the owner sets a variable.

**The day-one billing mode (prepaid wallet ON for PAYG, or OFF) must be a conscious owner decision.** With `PROD_COMMERCIAL_PREPAID_BILLING_ENABLED` unset (false) no restaurant becomes prepaid and the wallet stays closed, and the weekly billing screen has been removed from the dashboard, so a production restaurant would have neither. Decide, set the variable, deploy, then run `php artisan commercial:payg-readiness` against production.

| GitHub variable | Allowed values | Default | What it does | Value on launch (owner) |
|---|---|---|---|---|
| `PROD_COMMERCIAL_PREPAID_BILLING_ENABLED` | `true` / `false` | `false` | Prepaid wallet for PAYG restaurants | |
| `PROD_COMMERCIAL_PAYG_COMMISSION_V2` | `true` / `false` | `false` | New commission basis (5% of discounted items, no cap); off keeps the launch terms | |
| `PROD_COMMERCIAL_ACCESS_LIFECYCLE_MODE` | `off` / `observe` / `enforce` | `off` | Healthy / grace / paused lifecycle after the trial | |
| `PROD_COMMERCIAL_MONTHLY_ONBOARDING_ENABLED` | `true` / `false` | `false` | Monthly billing control (onboarding). Declared by Phase 1; nothing reads it until a later approved phase | |
| `PROD_COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED` | `true` / `false` | `false` | Monthly billing control (plan publication). Declared by Phase 1; nothing reads it until a later approved phase | |
| `PROD_COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED` | `true` / `false` | `false` | Monthly billing control (model transitions, Phase 4). Gates the SuperAdmin PAYG/monthly switch, scheduling, reschedule and retry, and the `commercial:execute-transitions` job (which also needs `PROD_COMMERCIAL_MONTHLY_SERVICING_ENABLED`). Cancel and reads are never gated. Keep `false` until the transition runbook in `docs/billing/BILLING_MODEL_TRANSITIONS_API.md` is approved | |
| `PROD_COMMERCIAL_MONTHLY_SERVICING_ENABLED` | `true` / `false` | `false` | Monthly billing control (servicing of existing monthly customers). Declared by Phase 1; nothing reads it until a later approved phase | |
| `PROD_COMMERCIAL_MONTHLY_NOTICES_MODE` | `off` / `observe` / `on` | `off` | Monthly billing notices. Declared by Phase 1; nothing reads it yet | |
| `PROD_COMMERCIAL_ACCESS_GRACE_HOURS` | whole hours 1 to 720 | unset | Grace before pausing; `enforce` acts as `observe` without it | |
| `PROD_COMMERCIAL_ACCESS_FREE_CHANNELS_STAY_OPEN` | `true` / `false` | `false` | Free channels are never paused by an empty wallet | |
| `PROD_WALLET_MINIMUM_TOPUP_MINOR` | digits (paisa) | `50000` | Minimum top-up (PKR 500) | |
| `PROD_COMMERCIAL_BILLING_PAYMENT_PROOF_DISK` | disk name | unset (uses `FILESYSTEM_DISK`) | Private disk for payment proofs | |
| `PROD_COMMERCIAL_BILLING_STATEMENT_PDF_DISK` | disk name | unset | Private disk for statement PDFs | |
| `PROD_COMMERCIAL_PAYG_NOTIFICATIONS_MODE` | `off` / `observe` / `on` | `off` | PAYG billing notices | |
| `PROD_SUPERADMIN_2FA_REQUIRED` | `true` / `false` | `true` | SuperAdmin second step; do not set false in production | |
| `PROD_STOREFRONT_BASE_DOMAIN` | host name | `orderpilot.pk` | Restaurants are served at `<slug>.<this>` | |
| `PROD_STOREFRONT_DOMAIN_PROVIDER` | `configured_target` / `standard_cloudfront` | `configured_target` | Custom-domain provider | |
| `PROD_STOREFRONT_CLOUDFRONT_TEMPLATE_DISTRIBUTION_ID` | CloudFront id (`E...`) | unset | Required for `standard_cloudfront` | |
| `PROD_STOREFRONT_CUSTOM_DOMAIN_TARGET` | host name | unset | DNS target for custom domains | |
| `PROD_STOREFRONT_ACM_REGION` | AWS region | `us-east-1` | Region of the custom-domain certificates | |
| `PROD_META_GRAPH_API_VERSION` | `vNN.N` | `v21.0` | Meta Graph API version | |
| `PROD_META_BILLING_CAPTURE_ENABLED` | `true` / `false` | `false` | Records Meta's signed message status webhooks per message (category, billable or free). Without it the dashboard's "WhatsApp message usage" report says "Usage unavailable" (never a zero). Turn it on for the usage report to have figures | |
| `PROD_META_BILLING_CAPTURE_RETENTION_DAYS` | 30 to 3650 | unset (the application keeps 400 days) | How long the per-message records are kept | |
| `PROD_META_FREE_SERVICE_MESSAGES_PER_NUMBER_MONTH` | 0 to 1000000 | unset (the application uses 1000) | Free service messages per WhatsApp number per UTC month, used only for the report's visibility and cross-checks (Meta's own invoice is final) | |
| `AGENT_ROLLOUT_MODE` (no prefix, existing) | `off` / `opt_in` / `all` | `off` | Who gets the assistant | |
| `AI_BEDROCK_PROMPT_CACHING`, `AI_BEDROCK_PRICING_ENABLED` (existing) | `true` / `false` | `false` | Bedrock switches | |
| `ALERT_EMAILS`, `BEDROCK_REGION`, `META_EMBEDDED_SIGNUP_CONFIG_ID` (existing) | text | empty / `ap-south-1` / empty | Alert recipients, Bedrock region, Meta signup config | |

Also required by `deploy-backend-aws.yml` with NO fallback any more (the run stops with a clear error if one is missing): `AWS_REGION`, `AWS_ACCOUNT_ID`, `ECR_REPOSITORY`, `ECS_CLUSTER`, `ECS_API_SERVICE`, `ECS_WORKER_SERVICE`, `ECS_SCHEDULER_SERVICE`, `BACKEND_SECRET_ARN`, the execution and task role ARNs, and the secret `AWS_ROLE_ARN`. The workflow runs only from `main` and `dry_run` is ticked by default.

## Owner-only tasks (cannot be done in code)

| Task | Why | Done? |
|---|---|---|
| ECS API desired count at least 2 and worker at least 3 (or autoscaling), scheduler exactly 1 (WA-002, PERF-003) | One worker serialises every bot turn and send; one API task is a single point of failure | |
| CDN or proxy in front of `/api/v1/media/*` (Cloudflare proxy with a cache rule, or CloudFront) | Dish and logo images are streamed by PHP, 5 workers per task | |
| RDS point-in-time recovery on, a manual snapshot immediately before the deploy, and one real restore rehearsal with the time written down (DB-002) | The only way back from a bad migration | |
| Run `infra/aws/monitoring/create-alarms.sh` (dry run first), confirm the SNS subscription, and add external uptime checks on `https://api.orderpilot.pk/up`, the dashboard and one storefront | Nothing else wakes a human | |
| Record an FX snapshot (USD to PKR) with no end date, then run `php artisan fx:record-rate` / `ai:billing-readiness` (OPS-012) | Without it managed AI turns are refused and customers get the fallback or silence | |
| Meta: live mode, business verified, long-lived token, templates approved; decide `AGENT_ROLLOUT_MODE`; set `ALERT_EMAILS` and test that a phone receives one | The bot and alerts depend on them | |
| ECR lifecycle policy keeping at least the last 10 images | Needed to roll back | |
| GitHub branch protection on `main`, OIDC trust limited to `main`, and consider a GitHub Environment gate | Stops accidental production deploys | |
| Run `composer audit` and `npm audit` (frontend, webui) and decide on Laravel 12 (the audit machine could not run `composer audit`) | Known vulnerabilities | |
| Run the PostgreSQL suites on the release commit with `scripts/disposable-pg-test.sh` and give each known failure a written verdict | CI uses SQLite | |
| Confirm every SuperAdmin is enrolled in 2FA before launch (SEC-003) | A SuperAdmin without it can only reach the setup screen | |
| Decide the production storefront account, bucket (`orderpilot-webui-prod-...`) and distribution; set the `PROD_WEBUI_*` variables | See `WEBUI_PRODUCTION_DEPLOY.md` | |
| Dry-run `deploy-backend-aws.yml` and `deploy-webui-aws.yml` (both default to dry run) from `main` | Neither has ever run | |
| Decide the day-one billing mode and set `PROD_COMMERCIAL_PREPAID_BILLING_ENABLED` accordingly | See Production feature flags | |

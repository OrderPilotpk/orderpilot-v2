# Monitoring and alerts for launch

Written from the repository only. No AWS account, Sentry account or phone service was checked. Anything marked [OWNER TO CONFIRM] is something only the owner can see in AWS or in the secrets.

## 1. What exists today

| Area | What exists | Where |
|---|---|---|
| API health URL | Laravel's built-in `/up` (only says the app boots; it does not check the database, Redis or the queue). Used by the ECS container health check (every 30 s, 3 retries) and by the deploy workflow after a release. | `backend/bootstrap/app.php` (`health: '/up'`), `infra/aws/ecs/backend-api-task-definition.json`, `.github/workflows/deploy-backend-aws.yml` |
| Internal health route | `GET /api/internal/v1/health` returns `healthy` and a timestamp. It checks nothing. | `backend/routes/api.php` (internal group) |
| Superadmin health pages | `system-health` (database, WhatsApp gateway on port 3001, AI model configured) and `bot-health` for logged-in superadmins only. | `backend/routes/api.php`, `SuperAdminController::systemHealth` |
| Bot and WhatsApp alert email | Every 5 minutes the scheduler runs `bot:alert`. It emails the owner (`ALERT_EMAILS`, empty means every superadmin) for: invalid WhatsApp token, 3 or more failed WhatsApp sends in 30 min, bot turns stuck over 10 min, high bot failure rate, Bedrock throttling (3 or more in an hour), queue backlog of 50 or more jobs, queue unreachable, restaurant PAYG notice delivery failing, a restaurant with a negative wallet (finance incident), Meta allowance and AI cost anomaly notices. The same problem is mailed again only after 6 hours. On by default only when `APP_ENV=production`. | `backend/app/Domain/Agent/BotAlertService.php`, `backend/config/alerts.php`, `backend/routes/console.php`, `.github/workflows/deploy-backend-aws.yml` (`ALERT_EMAILS`) |
| Finance incidents | Wallet and billing problems are recorded as finance incidents and appear in the superadmin queue. | `CommercialFinanceIncident` model, `BotAlertService` |
| Scheduler | One ECS service running `schedule:work`; the deploy workflow checks exactly 1 task runs. The real scheduled commands use `withoutOverlapping` and `onOneServer` (only the sample `inspire` command does not). | `infra/aws/ecs/backend-scheduler-task-definition.json`, `backend/routes/console.php` |
| Queue worker | One ECS service running `queue:work --tries=3 --timeout=90 --memory=256`. | `infra/aws/ecs/backend-worker-task-definition.json` |
| Failed jobs table | `failed_jobs` table configured (Laravel default). Nothing reads it or alerts on it. | `backend/config/queue.php` |
| Logs | Container logs go to CloudWatch Logs (`awslogs`, group from `LOG_GROUP`, default `/ecs/orderpilot-backend`; stream prefixes such as `api`). Nginx access log writes a redacted format that hides sensitive query parts. | task definitions, `backend/docker/nginx.conf`, `backend/docker/supervisord.conf` |
| Log redaction helper | `SensitiveDataRedactor` (redact text, mask phone) is used in most AI, WhatsApp and gateway error logs. | `backend/app/Services/SensitiveDataRedactor.php` |
| Message retention job | `messages:scrub-old` runs daily at 03:00; gateway and Meta billing events are pruned daily. | `backend/routes/console.php` |

## 2. What is missing

- No error tracker. `backend/composer.json` has no Sentry, Bugsnag, Flare or similar package, and there is no `config/sentry.php`. Exceptions are only in the logs.
- No CloudWatch alarms, SNS topics, dashboards or any monitoring infrastructure definition in the repository (`infra/aws/` only has the three ECS task definitions). The only alert path coded is the email from `bot:alert`.
- No external uptime check on `api.orderpilot.pk`, the dashboard (`app.orderpilot.pk`) or a restaurant storefront.
- No "dead man's" check: `bot:alert` runs inside the scheduler and sends mail through the queue or mail driver. If the scheduler or mail itself is down, no email is sent. A silent system looks the same as a healthy one.
- `/up` does not check the database or Redis. A broken database still returns 200.
- No alert on `failed_jobs`, on ECS task restarts, on 5xx rates, on RDS disk or CPU, or on Redis memory.
- `LOG_CHANNEL=stderr` and `LOG_LEVEL=info` are now plain `environment` entries in the three ECS task definitions (OPS-001 fix), because the secret cannot supply them: the task definitions only inject the secret keys they list. After the next production deploy, [OWNER TO CONFIRM] open the log group and see recent application lines; until that deploy, application errors are not in CloudWatch.
- The alarm set (ECS task counts, load balancer 5xx, unhealthy hosts and latency, RDS, `CRITICAL` and `ProcessConversationMessage failed` log filters) is scripted in `infra/aws/monitoring/create-alarms.sh`; the owner runs it (see `infra/aws/monitoring/README.md`). Also add external HTTPS uptime checks with phone alerts on `https://api.orderpilot.pk/up`, `https://app.orderpilot.pk/` and one live storefront.
- The alert emails depend on the mail provider working. Mail goes to email only; nothing reaches a phone by itself.
- CloudWatch log retention is not defined (the log group is auto-created). [OWNER TO CONFIRM retention, for example 30 to 90 days.]

## 3. Minimum alert set before launch

On call for the first two weeks: [OWNER TO CONFIRM: primary name and phone, backup name and phone]. Until named, the owner is the only on-call person. Alerts must reach a phone that makes noise at night; email alone is not enough.

| # | What to watch | Threshold | How it reaches a phone | Who |
|---|---|---|---|---|
| 1 | Uptime of `https://api.orderpilot.pk/up` | Fails 2 checks in a row (check every 1 minute) | External uptime service (for example UptimeRobot, Better Stack) with phone push or SMS or call | On call |
| 2 | Uptime of the dashboard `https://app.orderpilot.pk` and one real restaurant storefront URL | Fails 2 checks in a row | Same uptime service | On call |
| 3 | A deeper API check: a URL that touches the database (needs a small code change, see section 6) | Fails 2 in a row | Same uptime service | On call |
| 4 | ALB 5xx responses (CloudWatch metric `HTTPCode_Target_5XX_Count`) | 10 or more in 5 minutes | CloudWatch alarm, then SNS topic, then SMS and email | On call |
| 5 | ECS API service running tasks | Fewer than 1 for 2 minutes | CloudWatch alarm (ECS or Container Insights), SNS to SMS | On call |
| 6 | ECS worker service running tasks | 0 for 3 minutes | Same | On call |
| 7 | ECS scheduler service running tasks | Not exactly 1 for 3 minutes | Same | On call |
| 8 | Queue backlog | `bot:alert` already emails at 50 or more jobs. Add a CloudWatch alarm on Redis or on a metric you create. | Email now; SMS needs a code change or a metric filter | Engineering |
| 9 | Failed jobs | More than 5 rows added to `failed_jobs` in 15 minutes | Needs a small scheduled check (not present); alternatively a CloudWatch Logs metric filter on "failed" job log lines | Engineering |
| 10 | Error log volume | A CloudWatch Logs metric filter on log level `ERROR` or `CRITICAL`: 10 or more in 5 minutes. `CRITICAL` log lines mark wallet commission collection failures (`CommercialOrderBillingService`) and Gemini quota exhaustion | Alarm, SNS, SMS | On call |
| 11 | Database (RDS) | CPU over 80 percent for 10 min, free storage under 20 percent, connections near the limit, and "backup failed" events | CloudWatch alarm, SNS | On call |
| 12 | Redis (ElastiCache) | Memory over 80 percent, or evictions above 0 | CloudWatch alarm, SNS | On call |
| 13 | WhatsApp failures | `bot:alert` emails when 3 or more messages fail in 30 minutes, or a token is refused (this is a serious one: every reply fails) | Email today. Forward those emails to a phone: a mail rule that sends a push or SMS for the subject of the alert mail | On call |
| 14 | Wallet and billing | A finance incident or negative wallet: already in `bot:alert`. In addition, check the superadmin finance queue every morning | Email today | Owner |
| 15 | Scheduler heartbeat (dead man's switch) | No ping for 10 minutes | A scheduled command that pings an external heartbeat URL every 5 minutes (needs a small code change; section 6). Without it, nothing tells you the scheduler stopped | On call |
| 16 | AWS bill and AI cost | AWS Budgets alert at 50 and 80 percent of the monthly amount; AI cost anomaly mail already exists | Budget email, SNS | Owner |
| 17 | Certificates and domains | ACM expiry alarm and a reminder for the domain renewal date | Email | Owner |

How to wire "CloudWatch alarm to phone": create one SNS topic named for example `orderpilot-prod-alerts`, subscribe the on-call phone number (SMS) and email, then point every alarm at it. SMS to Pakistani numbers from SNS may need sender registration or may not deliver reliably. [OWNER TO CONFIRM by sending a test message to the real phone.] A second route is an uptime service with push notifications on the phone app, which does not depend on SMS.

If an error tracker is added (recommended): create a Sentry project, put the DSN in the backend secret, route "new issue" and "regression" alerts to the Sentry mobile app. Needs a code change (package and config), not done here.

## 4. Launch-day watch list (Saturday 28 Nov 2026)

Someone watches these, in this order, from before the first restaurant goes live until the evening, and again next morning:

1. Deploy finished green, `https://api.orderpilot.pk/up` is 200, dashboard login works, one storefront URL loads.
2. ECS: API, worker, scheduler all running; scheduler exactly 1.
3. CloudWatch Logs, search for `ERROR`, `CRITICAL`, `Unauthorized`, `signature` (Meta webhook rejections) every 30 minutes.
4. Send a real WhatsApp message to a test restaurant number: the bot replies within a normal time, an order reaches the dashboard.
5. Place a test order through the storefront; complete it; check the commission appears in the wallet and the balance changes once, not twice.
6. A wallet top-up is recorded and visible to the restaurant (use a small real amount if the process allows; no live money tests without the owner).
7. Queue size, failed jobs, and the superadmin `bot-health` page.
8. RDS CPU and connections, Redis memory.
9. Alert emails inbox: nothing from `bot:alert` is left unread.
10. Meta: token valid, webhook delivering, template and quality status in the Meta dashboard.
11. AI spend today versus expectation.
12. Support inbox and the restaurants' WhatsApp group: write down every complaint with a time.
13. At end of day: note incidents, decide whether to keep or roll back (see `ROLLBACK_RUNBOOK.md`).

## 5. Logging review (secrets, phone numbers, payment details)

Method: read every `Log::` call under `backend/app` (245 calls) and looked at the ones that log request bodies, responses, tokens, receipts, phone numbers or emails. Most calls log ids and short, redacted errors. Nothing logs a full request body, password, bearer token, receipt image or card number. No `dd`, `dump`, `var_dump` or `print_r` calls in the application code.

Findings, worst first. None was changed (this task did not change application code).

| # | File:line | What is logged | Risk | Suggested fix |
|---|---|---|---|---|
| 1 | `backend/app/Domain/AI/Runtime/AgentRuntime.php:158` | Info log of the bot tool name AND the full tool `args`. Tool arguments are what the customer said or chose: for example order details, names, delivery addresses, phone numbers, notes. | Customer personal data in CloudWatch for every tool call | Log only the tool name and the business id, or redact the args with `SensitiveDataRedactor`. Also run production at `LOG_LEVEL=info` or higher |
| 2 | `backend/app/Services/AuthService.php:351` | Error log with the user's email address and the unredacted exception message | Email address (personal data) in logs; the mail library message can contain recipient details | Log the `user_id` and the exception class only |
| 3 | `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:76-79` | Full Meta response body when the sign-in code exchange fails | Response may contain account or token detail | Log status and `error.code` / redacted `error.message` only |
| 4 | `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:183-187` | Full Meta response when the WABA phone numbers call fails or is empty | Can list the restaurant's phone numbers | Same as above |
| 5 | `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:215-219` | Full Meta error response on phone number validation failure | Same | Same |
| 6 | `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:332-336` | Full response of `subscribed_apps` (success case) | Low (normally just `success: true`) | Log status only |
| 7 | `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:373` | Full `debug_token` response on failure. The request itself uses `app_id|app_secret` as the token (line 370), but the response should not echo it. | Low to medium (token metadata, user id) | Log status and error code only |
| 8 | `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php:62-66` | Full response of the connection check failure | Low to medium | Log status and error code |
| 9 | `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php:369-373` and `381-385` | Full response of the media URL lookup (contains a short-lived media download URL) | Low | Log status only |
| 10 | `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php:264-267` | Raw `$e->getMessage()` of a send exception (the Meta send failure at line 238 correctly masks the phone and redacts the message) | Low; HTTP exception messages can include the URL | Wrap in `SensitiveDataRedactor::redact` |
| 11 | `backend/app/Domain/AI/Clients/BedrockLlmClient.php:225` | Raw AWS error message | Low (no customer data expected) | Redact |
| 12 | `backend/app/Services/AuthService.php:120-123` and `backend/app/Http/Controllers/Api/V1/AuthController.php:686-689` | Raw exception message when the verification email fails (id only, no address) | Low | Fine; redact if the mail library echoes the address |
| 13 | `backend/app/Http/Controllers/Api/V1/RestaurantOrderController.php:566-584` | Order and customer ids only, no phone | None | none |
| 14 | `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php:146, 169` | WABA id and `phone_number_id` (Meta identifiers, not customer phone numbers) | None to low | none |

Good practice found: `SensitiveDataRedactor` is used in the AI, gateway and receipt code; Meta send failures mask the phone number; receipts are stored in storage, not logged (`PaymentReceiptIntake.php:159` logs only the order id and exception class); the nginx access log uses a redacted format.

Not checked: the Baileys WhatsApp gateway service (separate Node service, not in `backend/app`), logs written by Nginx error log, and what PHP itself writes on a fatal error with `APP_DEBUG` (the task definitions set it to `false`).

## 6. Small code changes that would close the gaps (not made)

1. A deep health route that checks the database and Redis, for uptime check 3.
2. A scheduled command that pings an external heartbeat URL (dead man's switch for the scheduler).
3. A scheduled check that counts new `failed_jobs` rows and adds a `failed_jobs` problem to `BotAlertService`.
4. Sentry (or similar) package and DSN.
5. Fix the log findings in section 5, at least 1 and 2.

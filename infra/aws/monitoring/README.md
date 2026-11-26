# Production alarms (owner action)

`create-alarms.sh` creates the CloudWatch alarms and the SNS topic that wake a human when production breaks. Nothing in this repository runs it: the owner runs it once, by hand, with credentials for the PRODUCTION AWS account. It is idempotent (every command overwrites by name), so running it again with new thresholds updates the alarms. It never deletes anything.

## Prerequisites

- AWS CLI v2 and credentials for the production account (permissions: `sns:CreateTopic`, `sns:Subscribe`, `cloudwatch:PutMetricAlarm`, `logs:PutMetricFilter`, `ecs:DescribeClusters`).
- The production application log group (default `/ecs/orderpilot-backend`). The two log alarms only see data after `LOG_CHANNEL=stderr` is live in production (the task definitions set it since the OPS-001 fix).
- CloudWatch Container Insights on the ECS cluster: the "tasks below desired" alarms use its `RunningTaskCount` and `DesiredTaskCount`. The script checks and tells you; `ENABLE_CONTAINER_INSIGHTS=1` switches it on (adds a CloudWatch cost).
- The ARN suffixes of the load balancer and the API target group (EC2 console, Load balancers / Target groups; or `aws elbv2 describe-load-balancers` and `describe-target-groups`).

## Dry run first

```
DRY_RUN=1 AWS_REGION=ap-south-1 ECS_CLUSTER=<cluster> ECS_API_SERVICE=<api> ECS_WORKER_SERVICE=<worker> \
ECS_SCHEDULER_SERVICE=<scheduler> ALB_ARN_SUFFIX=app/<name>/<id> TG_ARN_SUFFIX=targetgroup/<name>/<id> \
RDS_INSTANCE_ID=<db-id> ALERT_EMAIL=you@example.com ./create-alarms.sh
```

`DRY_RUN=1` prints every AWS command and calls nothing. Then run again without `DRY_RUN`. Optional: `ALERT_SMS=+92...`, and the thresholds listed at the top of the script (`API_MIN_RUNNING`, `WORKER_MIN_RUNNING`, `RDS_MIN_FREE_GB`, `RDS_MAX_CONNECTIONS`, ...). Set `RDS_MIN_FREE_GB` to about 20 percent of the allocated storage and `RDS_MAX_CONNECTIONS` to about 80 percent of the instance's `max_connections`.

After the first real run: open the confirmation email AWS sends to `ALERT_EMAIL` and confirm the subscription (an unconfirmed subscription receives nothing), then publish a test message (the script prints the command) and check it reaches the phone.

SMS: SNS SMS to Pakistani numbers may need sender registration and an SMS spending limit, and new accounts start in the SMS sandbox. If SMS does not arrive, subscribe a phone-push or on-call service (Opsgenie, PagerDuty, Slack with phone notifications) to the same topic instead. An email alone does not wake anyone at night.

Check that the log filters match your log lines before relying on them:

```
aws logs test-metric-filter --filter-pattern '"CRITICAL"' --log-event-messages '[2026-11-28 10:00:00] production.CRITICAL: wallet commission failed'
```

## What each alarm means (all page the SNS topic: email, and SMS if given)

| Alarm | Fires when | What it means | Who acts |
|---|---|---|---|
| `ecs-api-tasks-below-desired` | running API tasks < max(desired, `API_MIN_RUNNING`) for 3 minutes | Capacity lost or desired count set too low; restaurants and customers may get errors | On-call (owner) first; engineer if tasks keep crashing |
| `ecs-worker-tasks-below-desired` | running worker tasks < max(desired, `WORKER_MIN_RUNNING`) for 3 minutes | Bot replies, WhatsApp sends and billing jobs are slow or stopped | On-call; check the worker log stream |
| `ecs-scheduler-tasks-below-desired` | scheduler running < 1 for 3 minutes | Statements, cleanups and the `bot:alert` emails are stopped (the other alerts also go quiet) | On-call |
| `alb-target-5xx` | `ALB_5XX_THRESHOLD` or more 5xx from the API in 5 minutes | The application is failing requests | Engineer: read the log group |
| `alb-unhealthy-hosts` | any unhealthy API target for 2 minutes | A task fails its `/up` health check | On-call |
| `alb-healthy-hosts-below-floor` | healthy targets < `API_MIN_RUNNING` for 3 minutes | Single point of failure, or the API is down | On-call |
| `alb-p95-latency` | p95 response time above `ALB_P95_SECONDS` for 5 minutes | The API is saturated (the 5 PHP workers per task) | Engineer; consider more tasks |
| `rds-cpu` | CPU above `RDS_CPU_PERCENT` for 10 minutes | Slow queries or too small an instance | Engineer |
| `rds-free-storage` | free storage below `RDS_MIN_FREE_GB` | The database may stop accepting writes | On-call, urgent |
| `rds-connections` | connections above `RDS_MAX_CONNECTIONS` for 10 minutes | More tasks or workers than the database allows | Engineer |
| `log-critical` | any `CRITICAL` log line | For example a wallet commission failure | Engineer, same day |
| `log-bot-turn-failed` | `LOG_ERROR_THRESHOLD` or more `ProcessConversationMessage failed` in 5 minutes | The bot is failing customer messages | Engineer |

Missing data counts as a problem for the task-count and healthy-host alarms (a dead service sends no data) and as fine for the others.

Alarms the script does NOT cover (see `docs/launch/MONITORING_AND_ALERTS.md`): queue depth, `failed_jobs`, wallet integrity, Redis, Meta webhook silence, scheduler heartbeat.

## External uptime checks (also owner action)

CloudWatch cannot see an outage of the load balancer, DNS, Cloudflare or the certificate. Add an external HTTPS check with phone alerts (UptimeRobot, Better Stack, Pingdom or similar), every minute, alerting after 2 failures:

- `https://api.orderpilot.pk/up` (expects 200; note `/up` only proves the app boots, not the database or Redis)
- `https://app.orderpilot.pk/` (the dashboard)
- one live storefront, for example `https://<pilot-restaurant-slug>.orderpilot.pk/`

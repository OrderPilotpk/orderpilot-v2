# OrderPilot AWS MVP Deployment Runbook

This runbook keeps OrderPilot portable while using AWS credits for the heavy backend services.

## Target topology

- `orderpilot.pk`: marketing website on Vercel.
- `app.orderpilot.pk`: restaurant/admin panel on Vercel.
- `*.orderpilot.pk`: tenant storefront Web UI on Vercel.
- `api.orderpilot.pk`: Laravel API on AWS ECS Fargate behind an Application Load Balancer.
- Cloudflare remains DNS authority so existing Email Routing MX/TXT records stay untouched.

## AWS services for MVP

| Need | AWS service | MVP choice |
| --- | --- | --- |
| Container registry | ECR | One repo for `orderpilot-backend` |
| Laravel API runtime | ECS Fargate | API service: desired count at least 2 for launch (one task is a single point of failure and the 5 PHP workers of a task also serve every image request), CPU target tracking later |
| Queue worker | ECS Fargate | Separate worker service using same image, desired count at least 3 for launch (one worker process serialises every bot turn and every WhatsApp send) |
| Database | RDS PostgreSQL | Single-AZ to conserve credits initially |
| Cache/locks/queue | ElastiCache Redis | Required for conversation locks and queue reliability |
| File uploads | S3 | Private bucket, public access blocked |
| TLS | ACM | Certificate for `api.orderpilot.pk` |
| Secrets | Secrets Manager or SSM Parameter Store | No secrets in GitHub/Vercel/frontend |
| Logs | CloudWatch Logs | API and worker log groups |

## Required AWS account setup

1. Region: use `ap-south-1` unless latency tests prove another region is better.
2. Create VPC with at least 2 public and 2 private subnets.
3. Create RDS PostgreSQL in private subnets.
4. Create ElastiCache Redis in private subnets.
5. Create S3 bucket for uploads.
6. Create ECR repository: `orderpilot-backend`.
7. Create the ECS cluster. [OWNER TO CONFIRM the real name: this document used to say `orderpilot-production`, while staging and the deploy workflow comments use `orderpilot-cluster`. The production workflow reads the name from the GitHub variable `ECS_CLUSTER`, so the variable is the source of truth. Check it and fix whichever is wrong.]
8. Create ALB with HTTPS listener and `/up` health check.
9. Create Cloudflare DNS record:
   - `api.orderpilot.pk` CNAME to the ALB DNS name. Dish and logo images are streamed by PHP through `/api/v1/media/*`: turn the Cloudflare proxy ON for this record (with a cache rule for `/api/v1/media/*`) or put CloudFront in front, otherwise every image of every menu is a PHP request. If the proxy is on, set the Cloudflare SSL mode to Full (strict) and keep the ALB certificate valid.

## Backend production env

Use `docs/deployment/backend.production.env.example` as the base. Store real values in AWS Secrets Manager or SSM Parameter Store.

Important production values:

- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://api.orderpilot.pk`
- `LOG_CHANNEL=stderr` and `LOG_LEVEL=info`: these are NOT read from the secret. The ECS task definitions' `secrets` list is a fixed allowlist of keys, so a `LOG_CHANNEL` key in Secrets Manager is never injected. They are set as plain `environment` entries in `infra/aws/ecs/backend-*-task-definition.json` (and therefore also on staging). Do not put them in the secret.
- Feature flags (`COMMERCIAL_PREPAID_BILLING_ENABLED` and the other commercial settings, `SUPERADMIN_2FA_REQUIRED`, `STOREFRONT_*`, `META_GRAPH_API_VERSION`) are also NOT read from the secret. They come from GitHub variables named `PROD_<NAME>` through `deploy-backend-aws.yml`: see the "Production feature flags" section of `docs/launch/LAUNCH_READINESS_CHECKLIST.md`.
- `MAIL_MAILER` must be a real mailer (`smtp` with the SES SMTP host), never `log`: sign-up verification, password reset and alerts depend on it.
- `APP_URL` is a plain value in the task definition (`https://api.orderpilot.pk`); signed verification links are built from it.
- `DB_CONNECTION=pgsql`
- `QUEUE_CONNECTION=redis`
- `CACHE_STORE=redis`
- `SESSION_DRIVER=redis`
- `FILESYSTEM_DISK=s3`
- `META_WEBHOOK_VERIFY_TOKEN` must be set.
- `META_APP_SECRET` must be set for webhook signature verification.
- `GEMINI_API_KEY` must be set only in backend runtime secrets.

## Internal routes are not reachable from the internet

`/api/internal/*` (for example `internal/v1/whatsapp/events`, the hook for a Baileys gateway) is protected only by a shared secret. The backend nginx (`backend/docker/nginx.conf`, copied into the image by `Dockerfile.aws`) therefore answers 404 for every `/api/internal` request unless the TCP peer AND the last `X-Forwarded-For` entry (the address the load balancer saw) are private (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`). A request through the public load balancer or Cloudflare carries a public address and gets 404. If a gateway is deployed later it must run inside the VPC and call the API over the private network (internal load balancer or the task address), never through `https://api.orderpilot.pk`.

## Build backend image locally

From repository root:

```bash
docker build -f backend/Dockerfile.aws -t orderpilot-backend:local backend
```

Run quick container smoke test:

```bash
docker run --rm -p 8080:8080 \
  -e APP_ENV=production \
  -e APP_KEY=base64:REPLACE_ME \
  -e APP_DEBUG=false \
  orderpilot-backend:local
```

Then open:

```text
http://localhost:8080/up
```

## ECS service model

Use the same image with different commands:

- API service command: default container command from `Dockerfile.aws`.
- Worker service command:

```bash
php artisan queue:work redis --sleep=1 --tries=3 --timeout=90 --memory=256
```

- Scheduler service (required for AI billing reconciliation, stale-reservation cleanup, and draft statements):

```bash
php artisan schedule:work
```

The scheduler is required: deploy exactly one dedicated scheduler ECS service per environment. Keep its desired, minimum, and maximum count at one and use the same shared Redis lock store as the API and worker services. Do not run `schedule:work` in the API or worker containers.

## Migration policy

For first production deploy only, set `RUN_MIGRATIONS=true` on exactly one one-off ECS task or temporary API task.

After first deploy:

1. Run migrations as a separate one-off ECS task.
2. Keep `RUN_MIGRATIONS=false` on long-running API and worker services.
3. Never let multiple replicas migrate at the same time.

## Frontend deployment

Deploy `frontend` and `webui` on Vercel as separate projects.

Recommended domains:

- `frontend` project: `app.orderpilot.pk`
- `webui` project: `*.orderpilot.pk` plus custom customer domains later via Vercel Domains API

Frontend env values:

```text
VITE_API_BASE_URL=https://api.orderpilot.pk/api/v1
```

Web UI env values:

```text
VITE_API_BASE_URL=https://api.orderpilot.pk/api/v1
```

## Known follow-up items before production

- Add Laravel S3 adapter dependency if uploads must use S3: `league/flysystem-aws-s3-v3`.
- Restrict CORS to known app/storefront/custom domains rather than `*`.
- Rotate/restrict any frontend-exposed Google Maps key.
- Decide whether Baileys is production fallback only. Meta Cloud API should be primary production transport.
- Add GitHub Actions deploy workflow after AWS OIDC role and ECR/ECS names are finalized.

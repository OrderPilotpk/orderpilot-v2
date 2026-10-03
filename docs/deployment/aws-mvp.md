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
| Laravel API runtime | ECS Fargate | 1 service, desired count 1, autoscale later |
| Queue worker | ECS Fargate | Separate worker service using same image |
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
7. Create ECS cluster: `orderpilot-production`.
8. Create ALB with HTTPS listener and `/up` health check.
9. Create Cloudflare DNS record:
   - `api.orderpilot.pk` CNAME to the ALB DNS name, proxied can stay off until TLS/debug is stable.

## Backend production env

Use `docs/deployment/backend.production.env.example` as the base. Store real values in AWS Secrets Manager or SSM Parameter Store.

Important production values:

- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://api.orderpilot.pk`
- `LOG_CHANNEL=stderr`
- `DB_CONNECTION=pgsql`
- `QUEUE_CONNECTION=redis`
- `CACHE_STORE=redis`
- `SESSION_DRIVER=redis`
- `FILESYSTEM_DISK=s3`
- `META_WEBHOOK_VERIFY_TOKEN` must be set.
- `META_APP_SECRET` must be set for webhook signature verification.
- `GEMINI_API_KEY` must be set only in backend runtime secrets.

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

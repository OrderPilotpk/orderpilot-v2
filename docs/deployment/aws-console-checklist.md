# OrderPilot AWS Console Deployment Checklist

This guide provides an exact, step-by-step checklist for configuring AWS infrastructure and Cloudflare DNS to deploy OrderPilot v2 in production.

---

## 1. IAM OIDC Provider for GitHub Actions
- [ ] Open **IAM Console** -> **Identity Providers** -> **Add Provider**.
- [ ] Select **OpenID Connect**.
- [ ] Set **Provider URL**: `https://token.actions.githubusercontent.com` (Click "Get thumbprint").
- [ ] Set **Audience**: `sts.amazonaws.com`.

---

## 2. IAM Role for GitHub Actions Deployment
- [ ] Create IAM Role `GitHubActionsStagingDeployRole` (or `GitHubActionsECRDeployRole`) with Custom Trust Policy:
  ```json
  {
    "Version": "2012-10-17",
    "Statement": [
      {
        "Effect": "Allow",
        "Principal": {
          "Federated": "arn:aws:iam::YOUR_ACCOUNT_ID:oidc-provider/token.actions.githubusercontent.com"
        },
        "Action": "sts:AssumeRoleWithWebIdentity",
        "Condition": {
          "StringEquals": {
            "token.actions.githubusercontent.com:aud": "sts.amazonaws.com"
          },
          "StringLike": {
            "token.actions.githubusercontent.com:sub": "repo:OrderPilotpk/orderpilot-v2:*"
          }
        }
      }
    ]
  }
  ```
- [ ] Attach Permissions Policy (`GitHubActionsStagingDeployPolicy`):
  ```json
  {
    "Version": "2012-10-17",
    "Statement": [
      {
        "Effect": "Allow",
        "Action": [
          "ecr:GetAuthorizationToken"
        ],
        "Resource": "*"
      },
      {
        "Effect": "Allow",
        "Action": [
          "ecr:DescribeRepositories",
          "ecr:GetDownloadUrlForLayer",
          "ecr:BatchGetImage",
          "ecr:BatchCheckLayerAvailability",
          "ecr:PutImage",
          "ecr:InitiateLayerUpload",
          "ecr:UploadLayerPart",
          "ecr:CompleteLayerUpload"
        ],
        "Resource": "arn:aws:ecr:ap-south-1:074494041605:repository/orderpilot-backend"
      },
      {
        "Effect": "Allow",
        "Action": [
          "logs:GetLogEvents",
          "logs:DescribeLogStreams",
          "logs:CreateLogGroup",
          "logs:CreateLogStream",
          "logs:PutLogEvents"
        ],
        "Resource": "arn:aws:logs:ap-south-1:074494041605:log-group:/ecs/orderpilot-backend-staging:*"
      },
      {
        "Effect": "Allow",
        "Action": [
          "iam:ListAttachedRolePolicies",
          "iam:ListRolePolicies"
        ],
        "Resource": "arn:aws:iam::074494041605:role/GitHubActionsStagingDeployRole"
      },
      {
        "Effect": "Allow",
        "Action": [
          "ecs:RegisterTaskDefinition",
          "ecs:DeregisterTaskDefinition",
          "ecs:DescribeTaskDefinition",
          "ecs:RunTask",
          "ecs:DescribeTasks",
          "ecs:StopTask",
          "ecs:UpdateService",
          "ecs:DescribeServices"
        ],
        "Resource": "*"
      },
      {
        "Effect": "Allow",
        "Action": "iam:PassRole",
        "Resource": [
          "arn:aws:iam::074494041605:role/OrderPilotStagingExecutionRole",
          "arn:aws:iam::074494041605:role/OrderPilotStagingTaskRole"
        ]
      }
    ]
  }
  ```

---

## 3. ECR Repository
- [ ] Open **ECR Console** -> **Create repository**.
- [ ] Name: `orderpilot-backend` (Private).
- [ ] Enable **Tag immutability**.
- [ ] Enable **Scan on push**.

---

## 4. VPC, Subnets & Security Groups
- [ ] Use VPC with Public, Private, and Database Subnets across at least 2 Availability Zones.
- [ ] Create **Security Group 1: `alb-sg`**
  - Inbound: HTTP 80 (`0.0.0.0/0`), HTTPS 443 (`0.0.0.0/0`)
- [ ] Create **Security Group 2: `ecs-tasks-sg`**
  - Inbound: Custom TCP `8080` from `alb-sg`
- [ ] Create **Security Group 3: `rds-sg`**
  - Inbound: PostgreSQL `5432` from `ecs-tasks-sg`
- [ ] Create **Security Group 4: `redis-sg`**
  - Inbound: Redis `6379` from `ecs-tasks-sg`

---

## 5. RDS PostgreSQL Database
- [ ] Create RDS PostgreSQL instance (PostgreSQL 16+).
- [ ] Subnet Group: Isolated DB Subnets.
- [ ] Security Group: `rds-sg`.
- [ ] Publicly Accessible: **No**.
- [ ] Enable Storage Encryption & Automated Backups (7+ days).

---

## 6. ElastiCache Redis Cluster
- [ ] Create ElastiCache Redis cluster (Redis 7.x).
- [ ] Security Group: `redis-sg`.
- [ ] Enable Encryption in-transit & at-rest.

---

## 7. S3 Bucket for Media & Uploads
- [ ] Create S3 Bucket `orderpilot-media-prod`.
- [ ] Block all public access (media served via CloudFront CDN or presigned URLs).
- [ ] Configure CORS Policy:
  ```json
  [
    {
      "AllowedHeaders": ["*"],
      "AllowedMethods": ["GET", "PUT", "POST", "HEAD"],
      "AllowedOrigins": ["https://orderpilot.pk", "https://app.orderpilot.pk"],
      "ExposeHeaders": ["ETag"]
    }
  ]
  ```

---

## 8. Secrets Manager / SSM Parameter Store
- [ ] Create Secret `prod/orderpilot/backend` storing production parameters:
  - `APP_KEY`
  - `DATABASE_URL` (`pgsql://user:pass@rds-endpoint:5432/orderpilot`)
  - `REDIS_URL` (`redis://redis-endpoint:6379`)
  - `FILESYSTEM_DISK` (`s3`)
  - `AWS_BUCKET` (`orderpilot-media-prod`)
  - `AWS_DEFAULT_REGION` (`us-east-1`)
  - `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `GEMINI_API_KEY`

---

## 9. ECS Cluster
- [ ] Open **ECS Console** -> **Create Cluster**.
- [ ] Cluster Name: `orderpilot-cluster`.
- [ ] Infrastructure: **AWS Fargate** (serverless).
- [ ] Turn on **Container Insights**.

---

## 10. ALB & ACM SSL Certificate
- [ ] Request Public SSL Certificate in ACM for `api.orderpilot.pk` (validate via DNS in Cloudflare).
- [ ] Create Application Load Balancer `orderpilot-alb` in Public Subnets with `alb-sg`.
- [ ] Target Group `orderpilot-api-tg`:
  - Target Type: **IP** (Fargate)
  - Protocol: **HTTP**, Port: `8080`
  - Health Check: Path `/up`, Success code `200`
- [ ] Listeners:
  - HTTP 80 -> Redirect to HTTPS 443
  - HTTPS 443 -> Forward to `orderpilot-api-tg` (Attach ACM Cert)

---

## 11. ECS API, Worker, and Scheduler Services
- [ ] Register Task Definitions from `infra/aws/ecs/backend-api-task-definition.json`, `infra/aws/ecs/backend-worker-task-definition.json`, and `infra/aws/ecs/backend-scheduler-task-definition.json`.
- [ ] Create Service `orderpilot-api-service`:
  - Launch Type: FARGATE
  - Desired Tasks: 2+
  - Security Group: `ecs-tasks-sg`
  - Load Balancer: Attach to `orderpilot-alb` / `orderpilot-api-tg` (Port 8080)
- [ ] Create Service `orderpilot-worker-service`:
  - Launch Type: FARGATE
  - Desired Tasks: 1+
  - Security Group: `ecs-tasks-sg`
  - No Load Balancer
- [ ] Create Service `orderpilot-scheduler-service`:
  - Launch Type: FARGATE
  - Command: `php artisan schedule:work` (defined by the scheduler task definition)
  - Desired / Minimum / Maximum Tasks: **exactly 1**
  - Security Group: `ecs-tasks-sg`
  - No Load Balancer
  - Use the same Redis/cache configuration as API and worker tasks. Do not run a scheduler command in either API or worker service.

---

## 12. Cloudflare DNS Record
- [ ] Login to **Cloudflare Dashboard** -> Select domain `orderpilot.pk`.
- [ ] Add CNAME Record:
  - **Name**: `api`
  - **Target**: `orderpilot-alb-123456.us-east-1.elb.amazonaws.com` (ALB DNS Name)
  - **Proxy Status**: DNS only (or Proxied with Full/Strict SSL)

---

## 13. Running One-Off Database Migrations
- [ ] Execute database migrations safely via one-off ECS Fargate Task:
  ```bash
  aws ecs run-task \
    --cluster orderpilot-cluster \
    --task-definition orderpilot-backend-api \
    --launch-type FARGATE \
    --network-configuration "awsvpcConfiguration={subnets=['subnet-xxx'],securityGroups=['sg-xxx'],assignPublicIp='ENABLED'}" \
    --overrides '{"containerOverrides":[{"name":"orderpilot-api","command":["php","artisan","migrate","--force"]}]}'
  ```

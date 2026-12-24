# Baileys (WhatsApp Web) gateway on AWS: setup guide

This is for restaurants that a SuperAdmin has given the "WhatsApp Web (QR)" option. Meta stays the default for everyone.
Do staging first, production later.

Every statement below is marked either VERIFIED (confirmed from the repo or docs) or CHECK IN CONSOLE (it depends on your AWS account and I could not verify it).

## 1. What is true today (VERIFIED from the repo)

| Fact | Consequence |
|---|---|
| There is no Baileys gateway service, task definition or workflow on AWS (`docs/engineering/INFRASTRUCTURE.md`). | A new ECS service has to be created. |
| The gateway is a separate Node.js app: `backend/whatsapp-gateway`, port 3001, Baileys 6.7. | It needs its own Docker image. There is no Dockerfile yet; I will write it. |
| The gateway keeps each restaurant's WhatsApp login (QR session) on local disk, in `SESSIONS_DIR`. | A Fargate task's disk is wiped on every deploy, so **EFS (a persistent disk) is required**. Without it every restaurant must scan the QR again after every deploy. |
| Sessions are also held in the gateway's memory. | **Exactly one task.** Two tasks on the same WhatsApp number knock the number offline. |
| The backend calls the gateway at `BAILEYS_GATEWAY_URL` with the header `X-Gateway-Secret`. | API, worker and scheduler all need these two values. |
| The gateway sends events to the backend at `LARAVEL_WEBHOOK_URL` (`/api/internal/v1/whatsapp/events`). | That route answers 404 to anything from the internet and works only inside the VPC (`backend/docker/nginx.conf`). |
| Without `GATEWAY_SECRET` the gateway refuses to start, and the backend webhook stays closed. | The same secret must be set on both sides. |
| The production task definitions do not contain `GATEWAY_SECRET` or `BAILEYS_GATEWAY_URL`. | They have to be added (I will change the workflows). |
| The gateway's outbox (events not yet delivered to the API) is always written to `./sessions/.outbox`, not to `SESSIONS_DIR`. | The EFS volume must be mounted at `/app/sessions`. |

Staging names (VERIFIED from `.github/workflows/deploy-staging.yml`): region `ap-south-1`, cluster `orderpilot-cluster`, API service `orderpilot-api-staging-service`, worker `orderpilot-worker-staging-service`, secret `staging/orderpilot/backend-*`, account `074494041605`.

## 2. Diagram

```
Restaurant phone  <->  WhatsApp servers (internet)
                              ^
                              | outbound (needs NAT or a public IP)
                     [ Gateway task (Fargate, exactly 1) ] --- EFS (sessions)
                              ^   |
 X-Gateway-Secret, port 3001  |   | events: http://<API private address>:8080/api/internal/...
                              |   v
                    [ API / worker / scheduler tasks ]
```

Nothing from the internet can reach the gateway. Only the backend tasks can.

## 3. New AWS resources

1. ECR repository `orderpilot-whatsapp-gateway`
2. EFS file system (encrypted) for the sessions
3. Security groups `gateway-sg` and `efs-sg`
4. Cloud Map private DNS namespace
5. CloudWatch log group `/ecs/orderpilot-whatsapp-gateway`
6. ECS task definition and service `orderpilot-whatsapp-gateway` (for staging: `orderpilot-whatsapp-gateway-staging`)
7. One new key, `GATEWAY_SECRET`, in the existing Secrets Manager secret
8. A private route from the gateway to the API (Step 9)

No new database or Redis is needed.

## 4. Steps (staging first)

### Step 1: Secret
- Generate a long random value (at least 48 characters).
- Add it as a new key `GATEWAY_SECRET` to the existing app secret (staging: `staging/orderpilot/backend-*`).
- A key that is named in a task definition but missing from the secret stops the task from starting, so **do this before deploying any code**.
- Staging and production use different secrets.

### Step 2: EFS
- Create an EFS file system: encryption on, General Purpose performance mode.
- Create a mount target in every private subnet where the ECS tasks run, with security group `efs-sg`.
- `efs-sg` inbound: TCP 2049, source `gateway-sg` only.
- Create an access point: path `/gateway-sessions`, user and group ID `1000`, permissions `750`.
- Turn on daily AWS Backup. If the sessions are lost, every restaurant must scan the QR again.

### Step 3: Security groups
- `gateway-sg`:
  - inbound: TCP 3001 from the API's `ecs-tasks-sg` (API, worker and scheduler all use it);
  - outbound: all (WhatsApp servers and the API).
- On the API's `ecs-tasks-sg`, add inbound TCP 8080 with source `gateway-sg`, so the gateway can deliver events.

### Step 4: Internet access (CHECK IN CONSOLE)
The gateway must reach WhatsApp's servers.
- If the private subnets have a NAT Gateway, run the gateway in a private subnet.
- If there is no NAT Gateway, run the gateway in a public subnet with "Auto-assign public IP" on. Inbound is still closed, because `gateway-sg` only allows traffic from inside the VPC.
- `aws-console-checklist.md` does not mention a NAT Gateway, so look at the route tables in the console.

### Step 5: Cloud Map
- In Cloud Map, create a private DNS namespace in your VPC, for example `orderpilot.internal`.
- Give the gateway service the discovery name `whatsapp-gateway`.
- Result: `BAILEYS_GATEWAY_URL = http://whatsapp-gateway.orderpilot.internal:3001`

### Step 6: ECR and image
- Create the ECR repository.
- I will write the Dockerfile and the GitHub workflow that builds and pushes the image.

### Step 7: Task definition (I will write it, these are the values)
- Fargate, Linux, awsvpc. Start with CPU 512 and memory 1024. This is a starting point I did not measure; adjust from real usage.
- Container port 3001.
- Environment: `PORT=3001`, `SESSIONS_DIR=./sessions` (container WORKDIR `/app`), `LOG_LEVEL=info`, `LARAVEL_WEBHOOK_URL=<Step 9 address>/api/internal/v1/whatsapp/events`.
- Secret: `GATEWAY_SECRET` from Secrets Manager.
- Volume: the EFS access point from Step 2, mounted at **`/app/sessions`**. The gateway's outbox always goes to `./sessions/.outbox`, not to `SESSIONS_DIR`, so a mount anywhere else loses pending events on restart.
- Health check: `curl -f http://localhost:3001/internal/health`.
- The execution role needs permission to read the new secret.

### Step 8: ECS service
- Fargate service `orderpilot-whatsapp-gateway` (staging: `-staging`).
- **Desired count 1, minimum healthy percent 0, maximum percent 100.** On a deploy the old task stops first and then the new one starts, so two tasks never run together.
- No load balancer. Attach service discovery (Step 5).
- No autoscaling.

### Step 9: Route from the gateway to the API (CHECK IN CONSOLE)
The gateway must deliver events over a private route. The public `api.orderpilot.pk` returns 404 for `/api/internal`.
Two options:
- **A: internal load balancer.** Create an internal ALB that forwards to the API tasks on port 8080 and set `LARAVEL_WEBHOOK_URL = http://<internal ALB DNS>`. Nginx sees the load balancer's private address, so this works.
- **B: register the API service in Cloud Map too.** Then use `http://api.orderpilot.internal:8080`. Nginx allows a direct call without a proxy.
- I could not verify whether an existing ECS service can have a load balancer or service discovery added later, or whether the service must be recreated. Check "Update service" in the console.
- Option A adds a monthly load balancer cost (I do not know the rate). Option B is cheaper.

### Step 10: Tell the backend
The API, worker and scheduler task definitions all need (I will add this to the workflows):
- secret: `GATEWAY_SECRET`
- environment: `BAILEYS_GATEWAY_URL` (from Step 5)

Then run the backend deploy.

### Step 11: Staging test (required)
1. In SuperAdmin, switch on "Direct WhatsApp QR Connection" for one test restaurant.
2. That restaurant's Settings > WhatsApp must now show the QR option.
3. Scan the QR with a spare number. The status must become "connected".
4. Send a message to that number. It must appear in the dashboard inbox (events reach the API).
5. Reply from the dashboard. The customer must receive it (API reaches the gateway).
6. In ECS, stop the gateway task. A new task starts by itself. The restaurant must stay connected **without scanning the QR again**. This proves the EFS setup.
7. Check the gateway log: there must be no `Unauthorized` lines.

Move to production only when all of this passes.

### Step 12: Production
- Repeat Steps 1 to 10 for production (separate secret, separate EFS or access point).
- Switch a production restaurant on only after the staging test passes and the restaurant has agreed in writing (see Risks).

## 5. Rollback
- In SuperAdmin, switch the restaurant's override off. The gateway closes its session.
- To stop everything, set the gateway service's desired count to 0. Baileys restaurants have no WhatsApp until they connect through Meta.
- Removing the backend variables turns the Baileys path off. Everything else (Meta) keeps working.

## 6. Risks
- Baileys is an unofficial method. WhatsApp can ban the number, and we cannot guarantee otherwise.
- Get the restaurant's written agreement that the loss from a ban is theirs, and ask them to use a separate (secondary) number.
- There is a single gateway task. If it stops, every Baileys restaurant's WhatsApp stops until ECS starts a new one (a few minutes).
- Baileys can break when WhatsApp changes its protocol. Updating the package will then be necessary.
- I did not measure memory (512 CPU / 1024 MB is an estimate). Run 2 to 3 sessions on staging and watch CloudWatch.

## 7. What I will do (after your go-ahead)
1. `backend/whatsapp-gateway/Dockerfile` (Node 20, non-root user, curl health check)
2. ECS task definition JSON: `infra/aws/ecs/whatsapp-gateway-task-definition.json`
3. A GitHub workflow that builds and deploys the gateway image
4. `GATEWAY_SECRET` and `BAILEYS_GATEWAY_URL` in the API, worker and scheduler task definitions and workflows
5. Run the staging checklist with you

## 8. What you do
Steps 1 to 5, 8 and 9 in the AWS console, because they happen inside your AWS account.
Send me the private subnet and security group names (staging region and cluster are in Section 1) and I will put the correct values into the task definition and workflow.

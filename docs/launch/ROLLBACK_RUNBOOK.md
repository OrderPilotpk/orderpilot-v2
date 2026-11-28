# Rollback runbook

Written from what the workflows actually do (`.github/workflows/deploy-backend-aws.yml`, `deploy-frontend-aws.yml`, and the new `deploy-webui-aws.yml`). Nothing here was run. AWS commands below use placeholders; fill them from your GitHub variables (`ECS_CLUSTER`, `ECS_API_SERVICE`, `ECS_WORKER_SERVICE`, `ECS_SCHEDULER_SERVICE`, `AWS_REGION`). The AWS console works for every step too.

## 0. The short version

| What | Can it go back? | How fast | Risk |
|---|---|---|---|
| Dashboard (app.orderpilot.pk) | Yes | about 5 to 10 minutes | Low |
| Storefront (restaurant menus) | Yes | about 5 to 10 minutes | Low |
| Backend API, worker, scheduler | Yes, in ECS, by pointing the services at the previous task definition | about 3 to 8 minutes (not measured) | Medium: old code may not match a newer database |
| Database migrations | NO. Forward fix or restore from backup only | forward fix: hours; restore: [OWNER TO CONFIRM] | High, and may lose orders and wallet entries |

Who decides: the owner (the person on call for launch) decides "roll back or forward fix". Engineering recommends. During the first week, one named person must be reachable: [OWNER TO CONFIRM: name and phone].

## 1. Rollback or forward fix?

Roll back when ALL of these are true:
- the problem started with the last release (compare the time with the deploy time in GitHub Actions),
- it affects orders, payments, wallet charges or the bot for many restaurants, or the site is down,
- the last release contained no database migration, or its migration only added things (new tables or nullable columns).

Fix forward when ANY of these is true:
- the release contained a migration that changed or dropped something the old code needs (old code will fail, so rolling back makes it worse),
- the bug is small and cosmetic, or limited to one restaurant,
- a rollback would undo a wallet or billing fix that protects money.

Never roll back by running `php artisan migrate:rollback` against production (section 5).

To know whether a release had a migration: open the release commit range on GitHub and look for new files under `backend/database/migrations/`. Also read the "Run the database migrations" step log of the deploy run: it prints what ran.

## 2. Backend (ECS Fargate: API, worker, scheduler)

### What the workflow does (facts)

- Builds a Docker image and pushes it to ECR with two tags: the git commit SHA (`IMAGE_TAG = github.sha`) and `latest`. The SHA tag is the stable one; `latest` is overwritten at every deploy.
- Runs the database migration as a one-off ECS task BEFORE the new code goes live. If the migration fails, nothing is deployed.
- Registers a new task definition revision for API, worker and scheduler and updates each service (`wait-for-service-stability: false`, then one wait for all three, then it checks the scheduler count is exactly 1, then calls `https://api.orderpilot.pk/up`).
- There is NO input to choose an image tag or an older commit. The workflow always builds the commit of the branch you run it on. There is no automatic rollback step.
- The old image and the old task definition revisions are still in ECR and ECS after a deploy, unless an ECR lifecycle rule removes old images. [OWNER TO CONFIRM: ECR lifecycle policy; keep at least the last 10 SHA-tagged images.]

### Find the previous version

1. GitHub, Actions, "Deploy Backend to AWS ECS Fargate": the run before the bad one. Its commit SHA is the previous image tag. Or: ECR repository, look at the image tags, newest SHA before the bad one.
2. Or in ECS: cluster, service, "Deployments" and the task definition families `orderpilot-backend-api`, `orderpilot-backend-worker`, `orderpilot-backend-scheduler` (family names from `infra/aws/ecs/`).

**Choose the revision by image tag, never by "current minus one".** Revision numbers are not a reliable history: a family can carry revisions that were registered by another deploy (until the staging worker family was renamed to `orderpilot-backend-worker-staging`, staging registered revisions in the production worker family, so "minus one" could be a STAGING definition with the staging secret and `APP_ENV=staging`). Find the revision whose image tag is the last good commit SHA:

```
FAMILY=orderpilot-backend-worker      # repeat for orderpilot-backend-api and orderpilot-backend-scheduler
LAST_GOOD_SHA=<full commit SHA of the last good release>
aws ecs list-task-definitions --family-prefix "$FAMILY" --sort DESC --max-items 40 --region <AWS_REGION> \
  --query 'taskDefinitionArns[]' --output text | tr '\t' '\n' | grep ":task-definition/${FAMILY}:" | while read ARN; do
  echo "$ARN $(aws ecs describe-task-definition --task-definition "$ARN" --region <AWS_REGION> \
    --query 'taskDefinition.containerDefinitions[0].[image, environment[?name==`APP_ENV`].value | [0]]' --output text)"
done | grep "$LAST_GOOD_SHA"
```

(`--family-prefix` also matches other families that start with the same text, such as `orderpilot-backend-worker-staging`; the `grep ":task-definition/${FAMILY}:"` keeps only the exact family.) The matching line shows the revision ARN, the image (ending in `:<LAST_GOOD_SHA>`) and `APP_ENV`. Before using it, confirm all of these: the image tag is the last good SHA, `APP_ENV` is `production`, and the secret ARN is the production one:

```
aws ecs describe-task-definition --task-definition <FAMILY>:<REVISION> --region <AWS_REGION> \
  --query 'taskDefinition.containerDefinitions[0].secrets[0].valueFrom' --output text
```

It must contain `prod/orderpilot` and must NOT contain `staging`. If no revision carries the last good SHA, the ECR lifecycle policy may have removed it or that SHA was never deployed: pick the SHA from the GitHub Actions run history (step 1) and check ECR has an image with that tag (`aws ecr describe-images --repository-name <ECR_REPOSITORY> --image-ids imageTag=<SHA>`); if it does not, roll back by re-running the deploy workflow from that commit instead.

### Roll back (no code change needed)

Do this for the API first, then the worker, then the scheduler. For each service:

1. Console: ECS, cluster, service, Update service, choose "Revision" = the revision found above by image tag, tick "Force new deployment", Update.
2. Or CLI:
   `aws ecs update-service --cluster <ECS_CLUSTER> --service <SERVICE> --task-definition <FAMILY>:<REVISION_FOUND_BY_IMAGE_TAG> --region <AWS_REGION>`
3. Wait: `aws ecs wait services-stable --cluster <ECS_CLUSTER> --services <API> <WORKER> <SCHEDULER>`
4. Check `https://api.orderpilot.pk/up` returns 200, then run the checks in section 6.
5. The scheduler must stay at exactly 1 running task (the deploy workflow enforces this; a manual rollback does not). Check desired = 1 and running = 1 after the roll.

Notes:
- Worker and scheduler services were created with "minimum healthy 0%, maximum 100%", so each update stops the old task before starting the new one: the queue pauses and the scheduler skips for a minute or two. That is expected.
- Jobs already in the queue were written by the newer code. The older worker may fail them if their payload changed. Watch the failed jobs (see `MONITORING_AND_ALERTS.md`) after a roll back.
- A manual rollback in ECS does not change `main`. The next deploy from `main` will put the bad code back unless `main` is also fixed (revert the commit on `main`). Say so in the team chat.
- Do not use `latest` as a rollback target: it points at the newest, possibly bad, image.

### Rollback by redeploying an older commit through GitHub

Not supported today (no `ref` or `image_tag` input). The workaround is to revert the bad commit on `main` and run the workflow again, which builds and migrates (forward only) and takes the whole deploy time (build plus tests, roughly 15 to 25 minutes: estimate, not measured).

### Smallest change that would help (NOT made)

Add optional inputs `image_tag` (default empty) to `deploy-backend-aws.yml`: when set, skip the Docker build and test steps and render the task definitions with `ECR_REGISTRY/ECR_REPOSITORY:<image_tag>`, and skip the migration step. Default empty keeps today's behaviour. It was not made because it changes the production backend workflow in several places (the validation job, the build step, the migration step and the render steps all depend on each other) and deserves its own review.

## 3. Dashboard (frontend, app.orderpilot.pk)

### What the workflow does (facts)

Manual. Builds `frontend/` and uploads to S3: hashed files in `assets/` are NEVER deleted (kept so open tabs keep working), other files are synced with `--delete`, `index.html` is uploaded with no cache, then CloudFront `/*` is invalidated. It does not wait for the invalidation. The deploy role only trusts runs from `main`.

### Roll back

Because `index.html` is the only file that decides which build users get, and old hashed files stay in S3, the previous version's assets are still there.

Option A, through GitHub (recommended, after the optional change below): run the workflow from `main` with `ref` = the previous good commit SHA.

Option B, without any change: revert the bad commit on `main` (a normal pull request or a direct revert commit), then run "Deploy Frontend to AWS S3 + CloudFront" from `main`. It rebuilds, so it takes about 5 to 10 minutes.

Option C, emergency, AWS console only: rebuild an old commit locally with `VITE_API_URL=https://api.orderpilot.pk/api/v1`, and upload its `index.html` and files by hand. Do this only if GitHub is down. Not recommended.

Safe: yes; it never touches data. Check afterwards: hard refresh the dashboard, log in, open Orders and Wallet.

Caution: the dashboard and backend are released together. If the backend was rolled back, the dashboard may need to go back to the matching version and the other way round.

## 4. Storefront (webui)

Same design as the dashboard (new workflow `deploy-webui-aws.yml`, see `WEBUI_PRODUCTION_DEPLOY.md`): hashed assets are never deleted, `index.html` last with no cache, invalidation and wait.

Roll back: Option A or B exactly as in section 3 but with the workflow "Deploy WebUI (Storefront) to AWS S3 + CloudFront (Production)" (untick `dry_run`). Check a restaurant menu URL, add an item, and open checkout.

## 5. Database migrations

Facts:
- The workflow only ever runs `php artisan migrate --force` and `php artisan ai:sync-pricing-catalog`. It never rolls back.
- All 109 migration files have a `down()` method, and 95 of them contain drop calls. Running them in production would drop tables or columns, including data. Do NOT run `migrate:rollback` or `migrate:fresh` in production, ever.
- Migrations run before the new code. During the deploy, the old code runs on the new schema for a few minutes. So every migration must keep working with the previous release (add, do not remove or rename). That rule is a recommendation: nothing in the repository enforces it. [ENGINEERING TO CONFIRM for each launch-week migration]

What to do:
1. Before every production deploy that contains a migration, take a manual database snapshot and note its name. [OWNER TO CONFIRM: which database service is used (not defined in this repository), whether automated backups and point-in-time recovery are on, and the backup retention.]
2. If a migration broke things: fix forward with a new migration (new file) and a new deploy. This is the normal path.
3. Restoring a snapshot is the last resort: it loses everything written since the snapshot (orders, wallet top-ups, messages). It needs the owner's decision, a maintenance window, and a reconciliation of wallet entries and payments afterwards. Estimated time: [OWNER TO CONFIRM after the restore drill].

## 6. Checks after any rollback

- `https://api.orderpilot.pk/up` is 200.
- Dashboard login works; Orders page loads; Wallet balance matches what it was before.
- A test order from a restaurant storefront arrives in the dashboard.
- A test WhatsApp message gets a reply (queue worker is running).
- Scheduler: one task running.
- Failed jobs count is not rising.
- Post a short note in the team chat: what was rolled back, which SHA, why, and who will fix `main`.

## 7. Rollback drill (run on STAGING first)

Goal: prove the team can do sections 2 to 4 without improvising. The staging workflow is `deploy-staging.yml` (backend), `deploy-frontend-staging.yml`, `deploy-webui-staging.yml`; they deploy on every push to `develop`. Staging uses its own names; look them up in those workflow files. I did not check whether staging services are structured exactly like production.

1. Note the current staging backend task definition revision (N) and the current deploy's SHA.
2. Push a harmless change to `develop` so a new deploy happens (N+1). Wait until it is stable.
   Expected: staging health URL answers 200; new revision N+1 visible in ECS.
3. Roll the staging API service back to revision N using the console or CLI in section 2. Time it.
   Expected: service stable within minutes; `/up` is 200; ECS shows revision N running. Record the time taken.
4. Roll back the staging worker. Expected: a queued test job is processed.
5. Frontend: revert the harmless change on `develop` and let the staging frontend workflow run (or run it manually). Expected: the old UI is back after a hard refresh.
6. Write down the actual times and anything that surprised you, and update this document. Fill in the "how long it takes" figures above with real numbers.
7. Do the same once for the "forward fix" path: push a deliberately failing migration to staging in a throwaway branch only if the owner agrees. Expected: the migration task fails and nothing deploys (this is what the workflow promises: "Nothing was deployed").

Do NOT run this drill against production.

## 8. Optional workflow change (dashboard and storefront)

An optional input `ref` (a commit SHA, tag or branch, default empty = today's behaviour) on `deploy-frontend-aws.yml` and `deploy-webui-aws.yml` lets the owner redeploy a previous commit from `main` with one click. The OIDC trust looks at the branch the workflow runs from (`main`), not at the commit checked out, so the role trust does not need to change. See the separate commit "ci(frontend,webui): optional ref input...". If you do not want it, the Option B path still works.

# Production launch (pilot restaurant), step by step

Roman Urdu. Har step ke baad hum rukte hain: pehle wo ho, phir agla. **Production ko haath lagane se pehle aap ki ijazat zaroori.**
Pilot: ek restaurant, pehle 2 hafte, rozana nigrani. Staging par pehle Pizza Max ka menu (bara menu aur deals) final test.

## Step 1. Production workflow tayyar karna (mera kaam) ... DONE (`854c9c4`)
`deploy-backend-aws.yml` ab: bot ki settings GitHub variables se (unset = band), deploy se **pehle** database migration (one-off task),
`dry_run` switch, login ke claims ka debug step hata diya, tez build, ek hi wait, aur akhir mein `https://api.orderpilot.pk/up` ka health check.
Workflow sirf haath se chalta hai (`workflow_dispatch`), is liye koi khud-ba-khud deploy nahi hota.

## Step 2. Production IAM (aap)
1. **ECS console -> Task definitions -> production API task definition (jaise `orderpilot-backend-api`) -> latest revision -> "Task role"** ka naam note karein.
2. **IAM -> Roles -> us task role -> Permissions -> Haiku ki 3 statements jodein** (wohi JSON jo staging ke liye di thi, bas `Sid` `AllowHaiku55...` wali teeno).
3. **GitHub deploy role** (secret `AWS_ROLE_ARN` wala role) ko wo ijazatein chahiye jo staging ke deploy role ko hain: `ecs:RegisterTaskDefinition`, `ecs:RunTask`,
   `ecs:DescribeTasks`, `ecs:DescribeServices`, `ecs:UpdateService`, `iam:PassRole` (execution aur task role par), `logs:DescribeLogStreams`, `logs:GetLogEvents`.
   Staging role (`GitHubActionsStagingDeployRole`) ki policy dekh kar wohi production role mein jodein.

## Step 3. GitHub variables (aap)
Repo -> Settings -> Secrets and variables -> Actions -> Variables. Pehle deploy ke liye:
- `AGENT_ROLLOUT_MODE` = `off` (bot pehle band; phir `opt_in`)
- `AI_BEDROCK_PROMPT_CACHING` = `true`
- `AI_BEDROCK_PRICING_ENABLED` = `true`
Maujooda (pehle se honi chahiye): `AWS_REGION`, `AWS_ACCOUNT_ID`, `ECR_REPOSITORY`, `ECS_CLUSTER`, `ECS_API_SERVICE`, `ECS_WORKER_SERVICE`, `ECS_SCHEDULER_SERVICE`,
`BACKEND_SECRET_ARN`, `ECS_EXECUTION_ROLE_ARN`, `ECS_TASK_ROLE_ARN`, `ECS_LOG_GROUP`.

## Step 4. Production secret ki jaanch (aap + main)
Secrets Manager mein production secret ke **keys ke naam** (values nahi) dekhne hain: `CACHE_STORE` (redis honi chahiye), `META_APP_ID`, `META_APP_SECRET`,
`META_SYSTEM_USER_TOKEN`, `META_WEBHOOK_VERIFY_TOKEN`, `DB_*`, `APP_KEY`, `REDIS_*`. Main ek script dunga jo sirf naam aur "set/khali" batati hai.

## Step 5. Meta app ka faisla (aap)
Meta app ka **webhook callback ek hi jagah** ho sakta hai. Abhi staging par hai. Production ke liye ya to **nayi alag Meta app** (mera mashwara),
ya staging ko WhatsApp se utarna. Pilot restaurant ka WhatsApp number production wali app/WABA mein hoga.

## Step 6. Dry run (aap click karein, main logs dekhunga)
GitHub -> Actions -> "Deploy Backend to AWS ECS Fargate" -> Run workflow -> **dry_run = true**. Ye build, settings aur task definitions check karta hai,
database ya services ko haath nahi lagata.

## Step 7. Database snapshot (aap), phir pehla asli deploy
RDS console -> database -> Actions -> **Take snapshot** (naam `pre-pilot-deploy`). Phir workflow ko **dry_run = false** ke saath chalayein (bot abhi `off`).
Deploy ke baad: `https://api.orderpilot.pk/up` 200, login, dashboard.

## Step 8. Production ka setup (aap, SuperAdmin mein)
1. **FX rate** record karein (dollar-rupay), wohi Cloud Shell script jo staging ke liye thi, production cluster par.
2. **Platform pricing template** (rate, channels, payment terms).
3. **Receiving account**: aap ka apna bank/JazzCash/EasyPaisa (Ebad ka personal number nahi).
4. SuperAdmin ka strong password; faltu SuperAdmin accounts hatayein.

## Step 9. Pilot restaurant (aap + main)
1. Signup, email verify, SuperAdmin se approve (pricing khud lagti hai, trial mein 0%).
2. Menu import/entry, flyers; **pehle staging par Pizza Max ka poora test**.
3. WhatsApp connect (Meta embedded signup) us restaurant ke number se.
4. `AGENT_ROLLOUT_MODE=opt_in` variable, deploy; phir us business ko `ai_kernel` override.
5. Pilot owner ko bata dein: dashboard khula rakhein (awaaz tab hi bajti hai), voice note ka jawab nahi, receipt ko owner khud verify karta hai.

## Step 10. Nigrani aur wapsi
- Rozana `bot:health` (ya superadmin bot-health), failed messages, token ka banner.
- Wapsi: us business ka `ai_kernel` = false, ya `AGENT_ROLLOUT_MODE=off`.

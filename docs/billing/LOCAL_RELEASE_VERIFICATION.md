# Local release verification and staging safety checklist (PR #251)

Release candidate (application code): `71f63c3893405ceea270e112897eecd44dd390cf` on `feat/billing-simplification-team`.
This document is docs-only and sits on top of that SHA; it changes no application code.

**Hosted GitHub Actions are unavailable (account billing). Nothing below is a hosted CI status.** These are local equivalents of the four CI jobs. No merge, deployment, AWS access or production access took place.

## 1. Environment differences from hosted CI

| | Hosted CI | Local evidence |
|---|---|---|
| PHP | 8.3 / Linux | 8.2.12 / Windows 11 (backend suites); 8.3.37 / Alpine Linux (production image and integrated Laravel 12 PostgreSQL run) |
| PostgreSQL | `pgvector/pgvector:pg16` service | the same image, PostgreSQL 16.15, disposable container, recreated per run |
| Extensions | intl, redis | local Windows PHP lacks intl and redis; the Docker image has them |

## 2. Results

| Check | Commit | Command (abridged) | Exit | Result |
|---|---|---|---|---|
| Backend Laravel validation (clean `.env.example` + key, sqlite) | `07eed07b` | `DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test` | 0 | 3959 passed, 27035 assertions |
| Frontend (clean `git archive` export) | `07eed07b` | `npm ci`, `npx tsc --noEmit`, `npm test`, `npm run build` | 0 each | 209 files, 2070 tests passed |
| WebUI | `07eed07b` | `npm ci`, `npm test`, `npm run build`, `npm run lint` | 0 each | passed |
| PostgreSQL financial integration, first run | `07eed07b` | `phpunit -c phpunit.pgsql.xml --filter '<20 classes>'` | 1 | 113 tests, 1 failure: `PostgresMonthlyLifecycleRaceTest::test_the_database_alone_refuses_overlapping_live_periods_under_concurrent_inserts` (SQLSTATE 40P01 deadlock victim; it passed in 5 of 6 isolated re-runs) |
| Raw-insert test, 40 independent rounds | `71f63c38` | filtered phpunit in a loop | 0 each | 40 of 40 passed |
| PostgreSQL financial integration, full suite | `71f63c38` | same filter, fresh database | 0 | 113 tests, 2673 assertions |
| Integrated #249 + #251 + #250, Linux PHP 8.3.37, PostgreSQL | `71f63c38` + #250 `1e3aebb4` (throwaway merge `5ae74414`, composer files from #250) | same filter inside the Docker image | 0 | 113 tests, 2679 assertions. Laravel 12.77.0, PHPUnit 11.5.58, dompdf 3.1.6, smalot/pdfparser 2.15.0 |
| Production-style image (`backend/Dockerfile.aws`, `composer install --no-dev`) | `71f63c38` | `docker build`, then `php artisan migrate --force` (sqlite), `php artisan subscriptions:render-sample-documents` | 0 each | image built; `smalot/pdfparser` absent from vendor; 4 PDFs written (3 invoices, 1 payment receipt), all starting `%PDF-1.7` |

The fix between the first and later PostgreSQL runs changed only the raw-insert test (section 3). The earlier integrated-set sqlite run (commit `6f9ecdcc`, Laravel 12 vendor set) passed with 3919 tests.

## 3. The test change (`71f63c38`)

Only `backend/tests/PostgresConcurrency/PostgresMonthlyLifecycleRaceTest.php` changed. No billing code changed because no application defect was shown.

For the intentional raw overlapping-period insert test only:
- The rejected insert must be SQLSTATE `23P01` (exclusion constraint) or `40P01` (deadlock victim). Any other code fails the test.
- If it was a `40P01` victim, it is retried alone in a clean worker and must now be refused with `23P01`.
- Exactly one insert committed, exactly one was rejected, and exactly one live period exists.
- The strict "no deadlock" assertion in `workers()` stays in force for every application-service race test. The tolerance is a per-call opt-in (`tolerateDbDeadlock: true`) used by this one test.

## 4. Outstanding limitations (recorded, not hidden)

1. **The `40P01` retry branch has not been exercised.** The 40 stress rounds and the full runs all took the `23P01` path. The original deadlock appeared once under full-suite load. The retry logic is therefore untested in practice. It is only reviewed and syntax-checked.
2. **Not rerun on `71f63c38`:** the full sqlite backend suite, frontend and WebUI. Their last passes are at `07eed07b`. `71f63c38` changes one PostgreSQL test file only.
3. **Integrated set:** the full sqlite suite on the final merged tree was not run at `71f63c38`.
4. **Flaky pre-existing test noted:** `PostgresWalletConcurrencyTest::test_the_same_order_cannot_be_both_settled_and_released` failed once on a random Faker email collision (`users_email_unique`). Not touched.
5. **Hosted CI never ran** on `07eed07b` or `71f63c38`. A green hosted CI is not claimed. Branch protection and required status checks are unverified (repository settings).
6. Environment delta: backend suites ran on PHP 8.2.12 / Windows; only the Docker runs used PHP 8.3 / Linux.
7. Native print dialog, Firefox/Safari and screen-reader checks stay in `RELEASE_UAT_CHECKLIST.md`.
8. The `smalot/pdfparser` move to `require-dev` is verified only by the production-style image render. In the integrated set, #250's composer files keep it in `require`.

## 5. Staging safety checklist (for owner verification; nothing here has been executed)

Every box is **NOT VERIFIED** until the owner records who checked it and when. Nothing in this section was executed by the engineering side, and no AWS call was made.

### 5.1 Approval and pinning
- [ ] Owner approval recorded for a staging-only release of `71f63c38` (plus the docs-only commit on top, if any). Because hosted CI is unavailable, record a named approver, this document and the commit SHA. Do not create or imitate CI statuses.
- [ ] Working tree clean and SHA verified (`git rev-parse HEAD`).
- [ ] No other deploy workflow run in flight (the manual path has no `concurrency` lock).

### 5.2 Staging versus production isolation
- [ ] Compare these five values between the staging and production secrets and record only yes/no: `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `REDIS_HOST`, `AWS_BUCKET`. All five must differ.
- [ ] The task definitions use only the staging secret ARN prefix `arn:aws:secretsmanager:ap-south-1:074494041605:secret:staging/orderpilot/backend-`, with no `prod/orderpilot` reference.
- [ ] Account `074494041605`, region `ap-south-1`, cluster `orderpilot-cluster`, services `orderpilot-api-staging-service`, `orderpilot-worker-staging-service` and the staging scheduler (name not in the repo: owner to supply), log group `/ecs/orderpilot-backend-staging`.
- [ ] Frontend targets the staging bucket `orderpilot-frontend-staging-074494041605` and distribution `E2KQAHEQAACCN8` only, never `E1PNRRA64Q2DMU` or any `-prod-` bucket.

### 5.3 Data protection
- [ ] Automated RDS backups are on (at least 7 days) for the staging instance (identifier supplied by the owner).
- [ ] A manual RDS snapshot was taken before the deploy; record its id and that it is `available`.
- [ ] Restore plan: restore only into a new scratch instance, never over the live one. Rolling back the schema is not used (`migrate:rollback` is forbidden).
- [ ] This release adds no migrations (`git diff origin/develop...HEAD -- backend/database` is empty). The one-off migrate task is expected to report "Nothing to migrate".

### 5.4 Flags (no real notification, no real email)
- [ ] `COMMERCIAL_MONTHLY_NOTICES_MODE` and `COMMERCIAL_PAYG_NOTIFICATIONS_MODE` are `off` or `observe`.
- [ ] `COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED` and `COMMERCIAL_PAYG_NOTIFICATIONS_EMAIL_ENABLED` are `false`; `COMMERCIAL_MONTHLY_NOTICES_APPROVED_COPY` is empty.
- [ ] The rendered task-definition environment equals the live one except for the image tag (diff before registering).
- [ ] Expected new defaults after deploy: `COMMERCIAL_UPGRADE_REQUESTS_ENABLED` is false (the old upgrade-request route answers 410); `registration.payg_public_enabled` is true.

### 5.5 Access and controls
- [ ] The operator uses a named human role created by the owner (not the GitHub OIDC roles). Least privilege: `sts:GetCallerIdentity`; ECR push on `orderpilot-backend`; ECS register/describe/run-task/update-service; `iam:PassRole` limited to `OrderPilotStagingExecutionRole` and `OrderPilotStagingTaskRole`; CloudWatch Logs read on the staging log group; RDS snapshot create/describe on the staging instance; S3 and CloudFront rights on the staging frontend only; explicit deny on production resources.
- [ ] Branch protection and rulesets on `main` and `develop`, and which of the four CI checks are marked required: **NOT VERIFIED** (repository settings, unreadable offline). Do not weaken them.
- [ ] OIDC trust conditions for the staging roles, and the repository variable values behind the flags: **NOT VERIFIED**.
- [ ] No CODEOWNERS file and no environment-protection rule exist in the repo; the staging workflows have no approval gate (their only gate is the `develop` push trigger and the OIDC trust).

### 5.6 Rollback readiness (before changing anything)
- [ ] Saved: the live task-definition ARNs of the API, worker and scheduler, and the live environment lists.
- [ ] Saved: the current staging `index.html` (rollback artifact), and whether S3 versioning is enabled on the staging frontend bucket (deleted non-asset files are otherwise only recoverable by rebuilding the previous SHA).
- [ ] Rollback = redeploy the saved previous task-definition revisions (choose by image tag and `APP_ENV=staging`, not "revision minus one"), wait for services stable, scheduler 1/1, `/up` returns 200. Do not use `staging-latest` as a rollback target.

### 5.7 Post-deploy verification (owner, after an approved staging deploy)
- [ ] `/up`, `/` and `/login` return 200.
- [ ] Matrix rows 1 to 8 in `PRELAUNCH_QA_MATRIX.md` (CSRF header, credentialed CORS, SuperAdmin 2FA, tenant isolation, different-SuperAdmin payment verification, entitlement enforcement, scheduler/worker health, no real email).
- [ ] The manual UAT in `RELEASE_UAT_CHECKLIST.md`, including both transition directions, fresh consent and PDF/print.
- [ ] A PAYG or legacy restaurant is unaffected.
- [ ] Needs a staging SuperAdmin with 2FA and two test restaurants (**not available to engineering**).

### 5.8 Known deployment risks to accept or resolve
- The manual path does not hold the workflow's `concurrency` lock.
- `ai:sync-pricing-catalog` runs in the migrate step and writes; it is not proven harmless.
- The staging frontend workflow has no test step; local `tsc` and vitest are the only gate.
- `staging-latest` is a shared mutable tag moved by a deploy.
- Merge order: #249, then #251, then rebase #250 and regenerate its `composer.lock`.

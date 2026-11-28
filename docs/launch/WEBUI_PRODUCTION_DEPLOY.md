# Storefront (webui) production deploy

Status: the workflow `.github/workflows/deploy-webui-aws.yml` is written but has NOT been run. Its YAML parses, nothing more has been verified. Do a dry run first (section 5).

## 1. What the workflow does

It is manual only (`workflow_dispatch`), like the production dashboard and backend workflows. There is no automatic trigger, so a push to `main` never changes the live storefront.

Steps, in order:

1. Checks that the secret and all variables exist and look right. It refuses to continue if the API URL is not exactly `https://api.orderpilot.pk/api/v1/storefront`, if the bucket is not named `orderpilot-webui-prod-...`, if the bucket, role or distribution id contains "staging", or if the bucket, role or distribution equals the staging storefront values that are hard-coded in `deploy-webui-staging.yml`. The AWS account id is NOT used as the isolation rule, because production and staging may share one account (the production dashboard bucket already lives in `074494041605`); isolation is enforced on the resources instead.
2. A real deploy (not a dry run) must run from the `main` branch. Dry runs can run from any branch.
3. Installs, lints, runs the storefront tests and builds with `VITE_API_URL` set to the production API.
4. Checks the build output: `index.html` exists and is not empty, the JavaScript contains the production API URL, and it contains neither the staging API host nor a local `127.0.0.1:8000` / `localhost:8000` address.
5. Dry run stops here. It never logs in to AWS.
6. Otherwise: logs in to AWS through GitHub OIDC, checks the account and that the role is not a staging role, then uploads:
   - `assets/` with a one-year immutable cache. Old hashed files are never deleted, so a customer with an old tab open does not hit a missing file.
   - other static files with a 5 minute cache (`--delete` is applied to these only).
   - `index.html` last, with no cache.
7. Invalidates `/*` on the production CloudFront distribution and waits for it to finish.

Two runs cannot overlap (concurrency group `orderpilot-webui-prod`).

Optional input `ref` (commit SHA, tag or branch): builds and deploys that commit instead of the one the run started from. Used for rollback, see `ROLLBACK_RUNBOOK.md`. Empty means normal behaviour.

Differences from the dashboard workflow: it adds a dry run, identity check and build assertions (modelled on the staging storefront workflow). Unlike the staging storefront workflow it also runs the storefront tests. Unlike the backend and dashboard production workflows it has no separate "type the word to confirm" input, because those do not have one either. The safety is: manual trigger, `main` only, and the role trust (section 3).

## 2. What the owner must create in GitHub

Settings, Secrets and variables, Actions.

Secret:

| Name | Value |
|---|---|
| `AWS_PROD_WEBUI_ROLE_ARN` | `<PROD_WEBUI_DEPLOY_ROLE_ARN>` the IAM role GitHub assumes |

Variables:

| Name | Value |
|---|---|
| `PROD_WEBUI_AWS_REGION` | `<PROD_WEBUI_AWS_REGION>` region of the bucket (staging uses `ap-south-1`; confirm for production) |
| `PROD_WEBUI_S3_BUCKET` | `<PROD_WEBUI_S3_BUCKET>` the bucket name. It MUST start with `orderpilot-webui-prod-` (for example `orderpilot-webui-prod-074494041605`; the workflow rejects any other name) and must not equal the staging bucket `orderpilot-webui-staging-074494041605` |
| `PROD_WEBUI_CF_DISTRIBUTION_ID` | `<PROD_WEBUI_CF_DISTRIBUTION_ID>` starts with `E` |
| `PROD_WEBUI_API_URL` | exactly `https://api.orderpilot.pk/api/v1/storefront` |
| `PROD_WEBUI_AWS_ACCOUNT_ID` | `<PROD_AWS_ACCOUNT_ID>` 12 digits |

Also: if the GitHub repository uses environments with required reviewers, consider an environment such as `production`. Not used today by the other production workflows.

Open questions for the owner:

- Is production in the same AWS account as staging? It may be: the workflow no longer cares (it used to refuse to run when the account id was `074494041605`, which would have failed the first production deploy, even as a dry run). Set `PROD_WEBUI_AWS_ACCOUNT_ID` to whichever account really holds the production bucket. The three isolation rules are: a bucket named `orderpilot-webui-prod-...`, an explicitly provided role and distribution that do not say "staging", and none of the three equal to the staging storefront bucket, distribution `E4VIOQFU5KE7F` or role `GitHubActionsStagingWebUIDeployRole`. The role itself should still be a separate role with a trust condition limited to `main`.
- Which region for the bucket? (CloudFront certificates must be in `us-east-1` regardless.)
- Is the storefront for restaurants served on `*.orderpilot.pk` only, or also on restaurant custom domains in production? See section 4.

## 3. One-time AWS setup (owner, not done by this repository)

Nothing here has been created or checked. This repository has no infrastructure-as-code for the storefront bucket or distribution.

1. S3 bucket (`<PROD_WEBUI_S3_BUCKET>`): private, block all public access, default encryption on. CloudFront reads it through Origin Access Control. Do not enable S3 website hosting.
2. CloudFront distribution (`<PROD_WEBUI_CF_DISTRIBUTION_ID>`):
   - origin: the bucket, with Origin Access Control, and a bucket policy that lets only this distribution read.
   - default root object `index.html`.
   - single page app fallback: custom error responses for 403 and 404 returning `/index.html` with HTTP 200. The storefront uses client side routing (react-router), so deep links such as a menu or checkout page would otherwise return an error.
   - redirect HTTP to HTTPS; compress objects.
   - alternate domain names: the wildcard `*.orderpilot.pk` (see section 4), and an ACM certificate in `us-east-1` that covers it.
3. IAM OIDC provider for GitHub (`token.actions.githubusercontent.com`, audience `sts.amazonaws.com`), if it does not exist already in the production account.
4. IAM role `<PROD_WEBUI_DEPLOY_ROLE_ARN>`:
   - trust policy: the OIDC provider, condition `aud = sts.amazonaws.com`, and `sub = repo:<GITHUB_ORG>/<REPO>:ref:refs/heads/main` (the dashboard workflow comment says its role only trusts runs from `main`; do the same, then dry runs from other branches work only because they never log in to AWS).
   - permissions: `s3:ListBucket` on the bucket; `s3:PutObject`, `s3:GetObject`, `s3:DeleteObject` on the bucket objects; `cloudfront:CreateInvalidation` and `cloudfront:GetInvalidation` on the distribution. Nothing else.
5. Keep the role name free of the word "staging".

## 4. How the storefront finds the restaurant (hostname and DNS)

From `backend/app/Services/StorefrontTenantResolver.php`, `backend/config/storefront.php` and `webui/src/App.tsx`:

- The browser app reads its own hostname. If it ends in `.orderpilot.pk` (or `.staging.orderpilot.pk` on staging) and what is left has no dot, that part is the restaurant slug. Example: `pizza-house.orderpilot.pk` gives slug `pizza-house`.
- On every API call the app sends the hostname in an `X-Storefront-Host` header (`webui/src/lib/api.ts`).
- The backend takes the host from that header (or the request host), and:
  - if it ends with `.` + `STOREFRONT_BASE_DOMAIN` (default `orderpilot.pk`), the part before it is looked up as the restaurant slug, case-insensitive, among active restaurants. Exactly one match is required.
  - otherwise it looks for a verified, active custom domain in the `business_storefront_domains` table.
  - restaurants whose approval status is `pending` or `rejected` get "not found".
- `localhost` / `127.0.0.1` use a slug from the route or from `VITE_STOREFRONT_SLUG` (development only).

What that implies for DNS and AWS:

- A wildcard DNS record `*.orderpilot.pk` pointing to the storefront CloudFront distribution, and a wildcard certificate `*.orderpilot.pk`. Without the wildcard, every new restaurant would need its own DNS record and certificate.
- Reserved names. `app.orderpilot.pk` (dashboard), `api.orderpilot.pk` (API), `admin.orderpilot.pk` and `staging.orderpilot.pk` also end in `.orderpilot.pk`. Explicit DNS records for them take precedence over the wildcard, so they keep working, but `app`, `api`, `admin`, `staging`, `www` would be read as restaurant slugs if they ever reached the storefront. OPEN QUESTION: does the backend stop a restaurant from registering one of these as its slug? Not verified here. [OWNER/ENGINEERING TO CONFIRM]
- The apex `orderpilot.pk` has no slug. [OWNER TO CONFIRM: what should the apex show: a marketing site or the dashboard login?]
- Custom domains (a restaurant using its own domain) are supported by the backend: `config/storefront.php` has `custom_domain_target`, `STOREFRONT_DOMAIN_PROVIDER` (default `configured_target`) and a `standard_cloudfront` mode that uses a template distribution (`STOREFRONT_CLOUDFRONT_TEMPLATE_DISTRIBUTION_ID`) and an ACM region (`us-east-1`). Note that `webui/src/App.tsx` only derives a slug from `*.orderpilot.pk` hostnames, so on a custom domain the slug is empty in the browser and the backend must resolve the restaurant from the `X-Storefront-Host` header. Whether custom domains work end to end was not verified here. [OWNER TO CONFIRM: are custom domains part of the launch? If not, leave them off.]
- CORS: `backend/config/cors.php` allows `https://orderpilot.pk` and any single-level `*.orderpilot.pk` subdomain by pattern, so restaurant subdomains work. Custom domains are not covered by that pattern. [OWNER TO CONFIRM: how custom domains pass CORS]
- Backend settings that must be right in production: `STOREFRONT_BASE_DOMAIN=orderpilot.pk`, `STOREFRONT_SCHEME=https`. These are read from the backend environment, not from this workflow. [OWNER TO CONFIRM they are set in the production secret]

## 5. How to dry-run it

1. Create the secret and variables in section 2 (placeholders replaced with real values, or at least values of the right shape: the checks only look at the shape, the API URL and the "staging" word).
2. GitHub, Actions, "Deploy WebUI (Storefront) to AWS S3 + CloudFront (Production)", Run workflow, choose the branch, leave `dry_run` ticked (it is on by default).
3. Expected result: all steps green up to "Dry run finished"; the AWS and upload steps are skipped. Nothing in AWS changes.
4. If it fails on the build assertion, the API URL variable is wrong. If it fails on an isolation check, the bucket name does not start with `orderpilot-webui-prod-`, or the bucket, role or distribution matches a staging value (see section 2).
5. First real deploy: only after the AWS setup in section 3, from `main`, after the production backend release, with `dry_run` unticked. Then open a restaurant URL and check the menu loads, a deep link reloads without an error, and a hard refresh shows the new `index.html`.

To roll back the storefront, see `ROLLBACK_RUNBOOK.md`.

## 6. Not verified

- The workflow was not run, and the AWS side does not exist as far as this repository shows.
- The action versions (`@v4`) were copied from the production dashboard workflow.
- `npm test` in `webui` is run by this workflow but is not run by the current CI job `webui-ci`. If those tests are failing on `main`, the first dry run will show it.

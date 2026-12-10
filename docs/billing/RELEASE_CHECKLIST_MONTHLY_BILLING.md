# Monthly billing: release checklist (prepared, NOT executed)

Nothing in this document has been run against staging or production. No production query was executed, nothing was merged or deployed.
It is the list the owner (or an operator they name) works through. Inventory SQL stays in [PRODUCTION_INVENTORY_CHECKLIST.md](PRODUCTION_INVENTORY_CHECKLIST.md).

## 0. Facts that decide how to release (verified in the repository)
| Fact | Where | Consequence |
|---|---|---|
| A push to `develop` **auto-deploys staging**: backend (runs `php artisan migrate --force`), dashboard and storefront | `deploy-staging.yml`, `deploy-frontend-staging.yml`, `deploy-webui-staging.yml` (`push: develop`) | Merging to `develop` is NOT free: it migrates the staging database (immutability triggers are one way). Back up staging first. |
| Production deploys are `workflow_dispatch` only (backend, dashboard, storefront) | `deploy-backend-aws.yml`, `deploy-frontend-aws.yml`, `deploy-webui-aws.yml` | Merging does not reach production. A person must start each production workflow. |
| The marketing website is a separate repository and deploys on its own host (Vercel) | `orderpilot-website`, `docs/deployment/aws-mvp.md` | Its pricing change is on a local branch only; pushing `main` there deploys it. |
| Production passes the five monthly controls (default off) to the task definition | `deploy-backend-aws.yml` (`PROD_COMMERCIAL_MONTHLY_*`) | All off unless a repository variable says otherwise. |
| The Phase 6 notice switches are NOT passed by any workflow yet | `commercial_billing.notices.*` read from the environment | They stay at the safe defaults (off, no approved copy). To enable them later a workflow change is needed (section 5). |
| Staging passes none of the monthly controls | `deploy-staging.yml` | Staging cannot exercise the monthly flow until the same pass-through is added there (section 5). |

## 1. Before the first merge to `develop`
- [ ] Owner approves the consolidated-PR route (see [CONSOLIDATED_INTEGRATION_PR_EVALUATION.md](CONSOLIDATED_INTEGRATION_PR_EVALUATION.md)).
- [ ] Staging database backup taken and restore tested.
- [ ] Staging repository variables reviewed: none of the monthly variables is set (they are not read there).
- [ ] CI is green on the consolidated PR (Backend, Backend PostgreSQL financial integration, Frontend, WebUI).
- [ ] 14 new migrations reviewed (all additive; none drops or rewrites existing data; `restaurant_orders.commercial_model` is a nullable column, metadata-only on PostgreSQL).

## 2. Production inventory (owner-run, read-only; blocks any customer activation)
- [ ] Run the inventory SQL in `PRODUCTION_INVENTORY_CHECKLIST.md` against a production read replica or a restored copy and file the results.
- [ ] Historical-order audit signed off (orders without a `commercial_model` resolve from their own financial records).
- [ ] Feature-override impact review: every legacy `{enabled:0}` override listed with the restaurant it affects.
- [ ] Rollback-readiness: restore test done and `php artisan commercial:monthly-rollback-check` run against the copy.
- [ ] Retention decisions recorded: how long monthly financial records are kept (nothing is deleted automatically meanwhile).

## 3. Production deploy (all controls off)
- [ ] Database backup taken immediately before.
- [ ] Deploy backend, dashboard and storefront in ONE release from the merged `develop`; never a prefix of the stack.
- [ ] After migration verify: `PROD_COMMERCIAL_MONTHLY_*` all `false` / `off`; `COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED` unset or `false`; `GET /api/v1/public/subscription-plans` returns `plans: []`; `GET /api/v1/public/onboarding-config` reports onboarding off.
- [ ] PAYG smoke: a PAYG restaurant signs in, wallet and orders behave as before; no monthly screen is visible to it.

## 4. Switching things on, one at a time (each needs its own approval and a rollback note)
Order matters; stop at any step.
1. **Plans**: SuperAdmin creates and publishes at least one plan (draft first). Then `PLAN_PUBLICATION_ENABLED=true` makes `/public/subscription-plans` return it.
2. **Receiving accounts**: SuperAdmin configures the active receiving accounts. Invoices copy them when they are issued, so configure before servicing.
3. **Servicing**: `SERVICING_ENABLED=true` (invoices, payments, reconciliation jobs run).
4. **Onboarding**: `ONBOARDING_ENABLED=true` (signup shows plans and consent; approval creates the subscription). Marketing site: set `ORDERPILOT_API_URL` and deploy the website branch only now, so pricing cards appear when plans exist.
5. **Transitions**: `TRANSITIONS_ENABLED=true` (PAYG ↔ monthly switching and the executor job).
6. **Notifications** (last): see section 5.

## 5. Notifications go-live (actual delivery stays disabled until the owner does all of this)
- [ ] Workflow change approved and merged: pass `COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED`, `..._APPROVED_COPY`, `..._FROM_ADDRESS`, `..._FROM_NAME`, `..._REPLY_TO`, `..._DEFAULT_LOCALE` through the production (and staging) task definition with the safe defaults. Not done in this build.
- [ ] Owner reads every English and Urdu text in `NoticeCopyRegistry` (13 kinds) and approves them (a native Urdu reader checks the Urdu).
- [ ] Sender address verified with the mail provider (SPF/DKIM), and `mail.default` is a real mailer.
- [ ] Staging dry run: `NOTICES_MODE=observe` first (records only), inspect `commercial_notification_events`; then `on` + e-mail switch with ONE test restaurant and approved copy for one kind; check the received mail (English and Urdu).
- [ ] Production: set the approved kinds one by one (`APPROVED_COPY=subscription_invoice_issued,...`), then `NOTICES_MODE=on` and `EMAIL_ENABLED=true`.
- Emergency stop: set `EMAIL_ENABLED=false` (or `NOTICES_MODE=off`); queued rows stay pending and nothing is sent.

## 6. Launch blockers still open (owner decisions or external work)
1. Production inventory, historical-order audit, feature-override review, rollback test (section 2).
2. Notification copy approval and sender setup (section 5), and the workflow pass-through for the new switches.
3. Staging has no monthly pass-through, so the monthly flow has never run on a deployed environment (only in CI, local PostgreSQL and the 28 browser journeys).
4. Marketing website: branch `feat/dynamic-pricing-cards` is committed locally in the website repository and not pushed; the owner decides when it goes live (its repository also has uncommitted changes of its own on `main`).
5. Retention period for monthly financial records; whether PAYG ledger tables should also get database-level immutability triggers (today they are protected from deletion by code only: purge is refused, anonymise keeps them).
6. Payment-instruction text and receiving-account details are entered by SuperAdmin; someone must enter and verify them.
7. Known limits: one model change per business per second; a blocked scheduled transition on a lapsed subscription needs an operator; screen-reader, zoom and forced-colour testing not done; Urdu copy is a draft translation.

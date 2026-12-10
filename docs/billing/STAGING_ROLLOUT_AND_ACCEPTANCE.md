# Monthly billing: staging rollout and acceptance tests

Scope: STAGING only. Production variables (`PROD_*`) and the production workflow are untouched; every control below defaults to off, so merging the integration branch to `develop` (which auto-deploys staging) changes nothing until a staging repository variable is set.

## Controls (GitHub repository variables, staging)

| Variable | Values | Default | Effect |
|---|---|---|---|
| `STAGING_COMMERCIAL_MONTHLY_ONBOARDING_ENABLED` | true/false | false | New sign-ups may choose a monthly plan |
| `STAGING_COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED` | true/false | false | SuperAdmin may publish plan versions; public plan list/recommendations |
| `STAGING_COMMERCIAL_MONTHLY_SERVICING_ENABLED` | true/false | false | Subscription invoices, payments, plan changes, upgrade-request approval |
| `STAGING_COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED` | true/false | false | PAYG <-> monthly transitions |
| `STAGING_COMMERCIAL_MONTHLY_NOTICES_MODE` | off/observe/on | off | Notice engine (observe records, on sends) |
| `STAGING_COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED` | true/false | false | Needs mode `on` (deploy fails otherwise) |
| `STAGING_COMMERCIAL_MONTHLY_NOTICES_APPROVED_COPY` | comma list | empty | Nothing is sent without approved copy |

Invalid values stop the deploy before any task definition is registered. Change a variable, then re-run the staging deploy (push to `develop` or re-run the workflow).

## Enabling order

1. Deploy with everything off. Confirm PAYG/legacy restaurants behave exactly as before (smoke: login, orders, wallet).
2. `PLAN_PUBLICATION_ENABLED=true`: SuperAdmin creates and publishes test plans (WhatsApp-only, QR + Web without WhatsApp, branded menu only, premium).
3. `ONBOARDING_ENABLED=true`: sign up test restaurants on a monthly plan.
4. `SERVICING_ENABLED=true`: invoices, manual payment verification, plan changes, upgrade requests.
5. `TRANSITIONS_ENABLED=true` last, only to test PAYG <-> monthly.
6. Notices: `observe` first; `on` + email only after copy approval and sender SPF/DKIM are confirmed. Leave off if not.

Rollback: set the variable back to `false` (or delete it) and re-deploy staging. No migration needs reverting (all 15 are additive and keep working with controls off).

## Seeding

Use `php artisan dev:seed-monthly-integration --tag=stg` (dev command, local/staging only) for ready-made PAYG, monthly, expired and trial restaurants. Never run against production.

## Acceptance checks

**A. Controls off (baseline).** Monthly endpoints refuse (servicing disabled); PAYG and legacy restaurants see no locks and no subscription page.

**B. Packages (one restaurant each).**
- WhatsApp only: inbox, connection, AI, order placement work; QR/web ordering and website tab show a lock notice with plan recommendations.
- QR + Web, no WhatsApp: storefront and table ordering work; inbox/connection/AI show a lock; WhatsApp settings absent.
- Branded menu only: public menu page works with defaults; web/table ordering and website customization locked.
- Premium: everything above available.

**C. Expired WhatsApp subscription (contract MA-3).** Expire a WhatsApp plan restaurant: login, billing, history and existing orders work; the human inbox lists chats and allows take-over and manual reply; AI bot, new WhatsApp AI orders and new web/QR orders are stopped (web order returns `ONLINE_ORDERING_PAUSED`). A WhatsApp-free expired plan has no inbox. A suspended account has nothing.

**D. Customer upgrade request.** Locked module -> choose a plan (price shown) -> request. Owner sees a pending request and can withdraw. SuperAdmin Subscription Payments > Upgrade requests shows restaurant, current and requested plan, price difference. Approve: the price the owner accepted is recorded as the customer's consent, the change is scheduled at the next renewal boundary (no immediate change, no proration), the owner's plan stays the same until then. If the plan price changed after the request, approval is refused (`UPGRADE_PRICE_CHANGED`) and the request must be rejected so the owner asks again. Reject records the reason.

**E. Regression.** Backend suite, frontend tsc/vitest/build and the 28 real-backend journeys were green on the integration branch before this PR.

## Open items before production (not done here)

Owner decisions: retention, notice copy approval, sender SPF/DKIM, receiving account details. Production inventory, audit and rollback gates (see RELEASE_CHECKLIST_MONTHLY_BILLING.md). Urdu copy review. The marketing site branch is deliberately unpushed.

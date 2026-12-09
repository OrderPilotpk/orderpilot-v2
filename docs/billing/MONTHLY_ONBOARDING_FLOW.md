# Monthly onboarding flow (Phase 4, workstream P4b)

Scope: restaurant sign-up and SuperAdmin approval onto the monthly model. Spec: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` section 4, 11, 19, 25.1.
Rollout control: `commercial_billing.monthly.onboarding_enabled` (env `COMMERCIAL_MONTHLY_ONBOARDING_ENABLED`, default **off**; it also needs
`plan_publication_enabled`, because a plan can only be offered while plans are publishable). Production onboarding stays disabled.

## 1. Current flow (what exists, unchanged when the control is off)

1. **Sign-up** `POST /api/v1/auth/signup` (`AuthController::signup` -> `AuthService::signup`), one transaction: user (email verification required),
   business `approval_status=pending`, `is_active=false`, free-text `requested_plan` (default `trial`), owner membership, default opening hours.
   Then a verification e-mail is queued after commit. No plan, price or consent is recorded.
2. **Approval** `POST /api/v1/superadmin/businesses/{id}/approve` (`SuperAdminController::approveBusiness` -> `BusinessApprovalService::approve`), one
   transaction, business row locked first:
   - only a `pending` business can be approved (409 `BUSINESS_ALREADY_APPROVED` / `BUSINESS_NOT_PENDING`);
   - a genuinely new restaurant is approved onto wallet-funded **PAYG only**; if PAYG onboarding is unavailable the approval is refused
     (`PAYG_ONBOARDING_UNAVAILABLE`), never a silent weekly restaurant;
   - trial: exactly 14 days from the approval instant (`trial_started_at`, `trial_ends_at` on the business); a restored business keeps its dates;
   - commercial pricing (`CommercialPricingProvisioner`): a 0% trial pricing version, then the PAYG terms version, plus the prepaid
     `business_billing_modes` row (source `new`);
   - the legacy compatibility `subscriptions` row (zero amount, status `trialing`, plan from `plan_id`/`requested_plan`);
   - the wallet is created lazily by `WalletService` on first use, not at approval.
   No notification is sent by the approval itself.
3. `storeBusiness` ("activate immediately") creates a pending business and calls the same approval service: it is the SuperAdmin-assigned PAYG path
   and is unchanged by this workstream.

## 2. New flow (control on)

### Sign-up (public)
- `GET /api/v1/public/onboarding-config` -> `{monthly_onboarding_enabled, pricing_terms_version}`. The sign-up page reads it; `false` (and nothing else
  revealed) while the control is off, or plan publication is off. On any read failure the page stays the plain sign-up.
- The page lists the published **public** plans from `GET /api/v1/public/subscription-plans` (only what that API advertises: no unavailable feature,
  no tax wording). The applicant picks one and ticks a consent that names the plan, version and price.
- `POST /auth/signup` additionally accepts `plan_slug, plan_version, price_minor, currency, pricing_consent, pricing_terms_version`
  (read only while the control is on; ignored otherwise). The server validates inside the sign-up transaction (`SignupPlanConsentService`):
  - plan must exist, be `published` and `public` with a published current version, else 422 `PLAN_NOT_AVAILABLE`;
  - consent must be true, else 422 `PRICING_CONSENT_REQUIRED`; missing fields 422 `VALIDATION_ERROR`;
  - **Decision (price or version changed since the applicant saw it): the sign-up is refused with 409 `PLAN_TERMS_CHANGED`** and the current quote
    in `error.details` (`plan_slug, version, price_minor, currency`); a changed consent text is 409 `PRICING_TERMS_CHANGED`. Nothing is created
    (the transaction rolls back), so no account ever holds a consent to terms the applicant did not see. The page refreshes the plans and asks again.
    Reason: accepting a stale consent as "needs re-consent" would create an account whose consent must be collected later, with no channel to do it
    before approval.
  - The price is never taken from the client: the stored price is the server's quote of the version (the client figure is only compared).
  - Stored in `business_signup_pricing_consents` (one row per business): plan id, version id, `price_minor`, currency, terms version, `consented_at`,
    IP. The free-text `requested_plan` is untouched. Sign-up without a plan still works (the SuperAdmin then assigns one).

### Approval (SuperAdmin; `EnsureSuperAdmin` + 2FA)
- `GET /superadmin/businesses/{id}/approval-context`: what the applicant accepted (and whether that version is still published), the assignable
  published plan versions (public and private), the allowed models, the trial length. Read-only.
- `POST /superadmin/businesses/{id}/approve` with the control **on** requires `commercial_model`:
  - `monthly_subscription` (the dialog default) -> `MonthlyBusinessApprovalService`;
  - `payg` -> the existing `BusinessApprovalService`, byte-for-byte as today (an explicit SuperAdmin choice);
  - anything else, including `legacy_weekly`, is 422: legacy weekly is not offered for new restaurants (the existing flow does not offer it either).
  With the control **off** the request body is read exactly as before (`plan_id`, `trial_days`); `commercial_model` is ignored.
- Monthly approval inputs: `plan_version_id` (defaults to the applicant's accepted version), `reason`, `reconsent_required`, `trial_days` (only 14).
  Choosing a version other than the applicant accepted (or approving an applicant who chose none) **requires a reason (>= 3 characters) and an explicit
  `reconsent_required` decision**; both are written to the audit record and the consent row (`confirmed_plan_version_id`, `reconsent_required`).
  The owner pays only after explicitly accepting the invoiced terms anyway (spec 9.6, `SUBSCRIPTION_TERMS_CHANGED`).
- **One transaction** (lock order: business, plan, plan version, subscription):
  1. lock the business; must be `pending`; must be a genuinely new restaurant (resolves to legacy weekly with no billing history, no billing-mode row,
     no subscription) else 409 `MONTHLY_ONBOARDING_NOT_NEW` (no automatic migration of an existing restaurant);
  2. lock the plan and version; both must be published else 409 `PLAN_NOT_AVAILABLE` (an archive that won the race is seen here);
  3. approve + 14-day trial from the one approval instant (a restored business keeps its dates);
  4. append the model history row `monthly_subscription` (source `onboarding_approval`, actor, reason);
  5. subscription through `MonthlyEnrollment::enroll(...)` (production binding forwards to P4a's `MonthlyEnrollmentService::enroll`);
  6. confirm the consent row; 7. audit record `business.approved_monthly`.
  Any failure rolls everything back: the restaurant stays pending with no trial, no history row, no subscription.
  A second approval is 409 `BUSINESS_ALREADY_APPROVED` and changes nothing.

### What a monthly restaurant must NOT receive
- no legacy zero-amount compatibility `subscriptions` row;
- no commission pricing versions (neither the 0% trial version nor PAYG terms) and no billing agreement;
- no `business_billing_modes` prepaid row and no wallet;
- no PAYG order-fee treatment of any kind; no repeated trial or grace (the subscription starts with the existing once-per-restaurant grace rule);
- no weekly/legacy billing; no notification delivery added by this workstream (notices stay a separate release gate).

PAYG approvals and every existing PAYG/legacy restaurant are unchanged and covered by tests.

## 3. Integration note for P4a
`MonthlyBusinessApprovalService` writes the model history row **before** calling `enroll`, because `SubscriptionService::start` requires the restaurant
to already resolve as monthly. If P4a's `enroll` also writes the model row, it must be idempotent when the restaurant is already monthly (or the
approval service must stop writing it). The seam is the interface `Onboarding\MonthlyEnrollment`; tests bind `Tests\Support\TestMonthlyEnrollment`.

## 4. Local seeder and browser journey
`php artisan dev:seed-monthly-onboarding [--slug= --price=]` publishes one public plan; `--verify-email=` marks a sign-up e-mail verified
(stand-in for the e-mail link). Both refuse unless `APP_ENV` is `local` or `testing`. See `frontend/e2e/onboarding/monthly-onboarding-real.spec.ts`.

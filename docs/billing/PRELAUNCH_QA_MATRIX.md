# Pre-launch QA and security acceptance (PR #249)

Status values: **PASS** = verified by an automated test and/or a real-browser run in this pass (named below). **BLOCKED** = needs an authenticated staging account or AWS access that this environment does not have. **NOT RUN** = not executed, reason given. Nothing is marked PASS from CI alone.

Test layers used: backend suites (Laravel, simulated clock via `CarbonImmutable::setTestNow`, disposable sqlite and the CI PostgreSQL job), frontend vitest, 28 real-backend Playwright journeys (own disposable DB and servers), and a local real-browser audit (desktop 1440 and mobile 390) with screenshots in `docs/billing/audit-screenshots/`.

## Signup and onboarding
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 1 | Marketing site plan -> signup | PASS (signup side) / NOT RUN (marketing site) | `?plan=slug` read by sign-up: `monthlySignupPlanStep` (9); the marketing repo is separate and was not run |
| 2 | Direct signup package selection | PASS | `MonthlySignupConsentTest`, journey 06 |
| 3 | Changed price / invalid plan | PASS | `a_changed_price_is_refused_with_the_current_quote`, `private_draft_archived_and_unknown_plans_are_not_available` |
| 4 | Approval with the selected plan | PASS | `MonthlyApprovalTest`, `approveBusinessDialog`, journey 06 |
| 5 | 14-day trial starts | PASS | `the_trial_is_always_fourteen_days` |
| 6 | Duplicate approval keeps the trial | PASS | `approving_twice_is_a_conflict_that_changes_nothing` |

## Subscription lifecycle
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 7 | Purchased features during trial | PASS | `AccessMatrixTest`, `exctrial-*.png` |
| 8 | First invoice on the right date | PASS | `InvoiceIssuanceTest`; new `PreLaunchAcceptanceTest` (7-day lead enforced with a simulated clock) |
| 9 | Early payment during trial | PASS | `PeriodWriterTest::first_payment_during_the_trial_starts_at_the_trial_end` |
| 10 | Pending verification | PASS | `svcpend-billing.png` (payment badge), `SubscriptionPaymentSubmissionTest` |
| 11 | Rejection and resubmission | PASS | `reject_needs_a_reason_keeps_the_invoice_open...`, `one_live_payment_per_invoice...a_rejection_frees_the_invoice` |
| 12 | Trial expiry and 3-day grace | PASS | `StateBoundaryTest`, `setGrace(72)` boundaries |
| 13 | Restrictions after grace | PASS | `after_expiry_every_new_order_channel_and_the_ai_stop`, journey 03, `expired-*.png` |
| 14 | Reactivation | PASS | `a_reactivation_invoice_is_issued_after_expiry`, `a_verified_payment_after_expiry_records_reactivation` |
| 15 | Early and late renewal | PASS | `early_renewal_keeps_the_purchased_days`, `late_renewal_starts_at_verification`, new clock test |
| 16 | Cancellation at period end and resume | PASS | `OwnerCancelTest`, `cancelme-*.png`, journey 07 |

## Package and feature access
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 17 | WhatsApp-only | PASS | `ModularPackagesTest`, `lock-*.png` (desktop + mobile) |
| 18 | QR + Web without WhatsApp | PASS | `ModularPackagesTest`, `svcpend-*.png` |
| 19 | Branded-menu-only | PASS | `ModularPackagesTest`, `svc-*.png` (desktop + mobile) |
| 20 | Premium | PASS (rules) / NOT RUN (browser) | `ModularPackagesTest`; Premium plan exists in the local audit DB but no restaurant was moved onto it, so no Premium screenshot |
| 21 | Locked tabs and upgrade screens | PASS | `lock-website.png`, `m-lock-website.png`, `phase7Modules` |
| 22 | Overview links, settings, quick actions | PASS | `crossProductEntitlements`, `lock-overview.png`, `svc-overview.png` |
| 23 | Direct API and public URL | PASS | `Enforcement/*Test`, `a_plan_without_the_public_page_has_no_public_page`, new test (analytics refused at the API after downgrade) |
| 24 | Downgrade revokes old features | PASS (new) | `PreLaunchAcceptanceTest::a_scheduled_downgrade_takes_effect_only_at_the_renewal_boundary...` |
| 25 | Workspace switch keeps entitlements correct | PASS | `premiumFeatureLocks::switching_restaurants_swaps_the_result_immediately` |

## Plan change and notifications
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 26 | Compare packages | PASS | `lock-change-plan-modal.png`, `billingParity` |
| 27 | Upgrade request | PASS | `UpgradeRequestTest`, `lock-change-plan-requested.png` |
| 28 | Bell, badge, pending count | PASS | `admin-finance-upgrades.png` (badge 1), `AdminVisibilityTest` |
| 29 | Approve and reject | PASS | `UpgradeRequestTest::approval_follows_the_consent_and_renewal_policy`, `rejecting_records_why` |
| 30 | Changed price needs fresh consent | PASS | `UPGRADE_PRICE_CHANGED`; new test: renewal at a new price is refused (409 `SUBSCRIPTION_TERMS_CHANGED`) until explicitly accepted |
| 31 | Scheduled activation at renewal | PASS (new) | `PreLaunchAcceptanceTest` upgrade and downgrade, nothing early, renewal invoiced at the new price |
| 32 | Downgrade shows lost features | PASS | `billingParity` (lose-* rows), `lock-change-plan-modal.png` |

## Financial integrity
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 33 | Invoice amount and payment instructions | PASS | `InvoiceApiTest`, `the_amount_must_equal_the_invoice_exactly`, `PayInvoiceDialog` tests |
| 34 | Duplicate bank reference rejected | PASS | `CrossPathReferenceTest::two_restaurants_cannot_use_one_reference...` |
| 35 | Fake proof does not activate | PASS | `pending_rejected_and_reversed_payments_never_extend_coverage`; only a different SuperAdmin verifies |
| 36 | Concurrent verification, one period | PASS (CI only) | `verifying_a_verified_payment_is_idempotent`, DB overlap trigger; real multi-process PostgreSQL races run in the CI job "Backend PostgreSQL financial integration" (`PostgresMonthlyPaymentRaceTest`, `LifecycleRace`, `ReversalRace`, ...), green on `423fa8d5`. Not runnable locally (no Docker/Postgres here) |
| 37 | Reversal adjusts coverage | PASS | `ReversalScenarioMatrixTest`, `InvoiceReversalTest` |
| 38 | Receipt shows the paid period | PASS | `OwnerPaymentActivatedPeriodTest` |
| 39 | Refund and exception workflow | PASS | `PaymentExceptionAndRefundTest` |
| 40 | Zero PAYG commission on monthly | PASS | `a_monthly_order_is_recorded_excluded_and_never_held_charged_or_put_on_a_statement` |

## Security
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 41 | Tenant A cannot reach tenant B | PASS | `another_restaurants_records_are_404_and_leak_nothing`, `a_restaurant_can_never_read_or_pay_another_restaurants_invoice` |
| 42 | Staff cannot do owner-only actions | PASS | `role_matrix_for_every_monthly_route`, `only_the_owner_submits`, `OwnerCancelTest` (manager 403) |
| 43 | Owner cannot use SuperAdmin endpoints | PASS (code) / PASS (staging anonymous) / BLOCKED (staging authenticated) | `every_superadmin_route_in_the_application_requires_superadmin`; staging returns 401 anonymously on 6 protected routes |
| 44 | SuperAdmin 2FA enforced | PASS | `only_a_superadmin_with_two_factor_reaches_every_endpoint`; code default `true`, staging/production never set it false; local bypass lives only in the gitignored `.env` |
| 45 | Payment proofs private | PASS | `proof_and_receipt_responses_never_leak_storage_paths`, `the_owner_streams_their_own_proof_with_safe_headers` |
| 46 | Disabled feature cannot be bypassed via API | PASS | `Enforcement/*Test`, new downgrade test |
| 47 | Expired and suspended restrictions | PASS | `suspension_wins_at_every_stage`, `after_expiry_*` |
| 48 | Validation and rate limits | PASS | `every_mutating_monthly_route_is_throttled`, `mutation_rate_limits_answer_429`, `receiving_account_proof_and_reference_are_validated`, `request_bodies_cannot_mass_assign_server_controlled_fields` |
| 49 | No secrets in the frontend | PASS | source scan: no key/secret literals; CORS on staging allows only the dashboard origin |

## UI/UX and regression
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 50 | Desktop billing | PASS | `expired-billing.png`, `svcpend-billing.png` |
| 51 | Mobile billing | PASS | `m-expired-billing.png` |
| 52 | Change Plan modal | PASS (desktop) / NOT RUN (mobile modal) | `lock-change-plan-modal.png` |
| 53 | Lifecycle banners and primary actions | PASS (trial, renewal, pending, expired, cancelling) / unit only (grace) | `monthlyShellConsistency` (22), screenshots |
| 54 | Loading, empty, error states | PASS | `monthlyBillingOwnerUi` (45), `billingParity`, `phase7Modules` |
| 55 | PAYG ordering, wallet, commission unchanged | PASS | journey 09, `payg-*.png`, `PaygLegacyRegressionMatrixTest` |
| 56 | Staging deployment smoke | PASS (health, landing, anonymous probes) / BLOCKED (authenticated) | `staging-api/up` 200, dashboard 200; PR #249 itself is not deployed, so cancel returns 404 there by design |

## Defects found and fixed in this pass
| Sev | Defect | Fix |
|---|---|---|
| P2 | PR CI red: a PAYG notification test hard-coded 2026-12-15 and failed once the real clock passed 2026-12-11 10:00 UTC | clock frozen inside the test class |
| P2 | PR CI red (flaky): `subscriptionPaymentsAdmin` read the invoice snapshot before it loaded | the assertion now waits |
| P1/P2 | Upgrade requests were check-then-write without a lock: two simultaneous asks could create two pending requests, and approve racing reject/withdraw could leave a request "declined" while its plan change was scheduled | request and business row locks inside one transaction (`UpgradeRequestController`, `AdminUpgradeRequestController`); sqlite test plus real multi-process PostgreSQL race test `PostgresMonthlyUpgradeRequestRaceTest` (result: see CI on the final commit) |
| P1 (found earlier) | Business 360 said "No active plan" for monthly restaurants; owner could not cancel at all (no endpoint) | Business 360 reads the entitled version; owner cancel/resume at period end added |
No P0 found.

## Dependency scan (production dependencies)
| Scope | Result | Decision |
|---|---|---|
| webui `npm audit --omit=dev` | 0 findings | none |
| frontend `npm audit --omit=dev` | 3: react-router/react-router-dom 6.30.6 (ReDoS in `matchPath`, open-redirect variants; fix needs v7) and zod 3.25.76 (memory exhaustion on oversized collections; fix needs v4) | Both fixes are major-version migrations. Exposure is client-side (a user's own browser tab), not server availability. Not forced into this billing PR; schedule as a separate tested upgrade. |
| backend `composer audit --no-dev` | 64 advisories: 9 high, 45 medium, 10 low. High: `laravel/framework` 11.56.1 (numeric-validation exponent DoS, crafted-JSON DoS, CRLF in email rule), `symfony/http-foundation` (ReDoS in Cache-Control parsing), `symfony/http-kernel`, `symfony/filesystem`, `league/commonmark`, `smalot/pdfparser` | The fixes land in Laravel 12.74+/13.x, i.e. a framework major upgrade, which is out of scope and not safe to do blind. No critical advisories. **Release condition:** schedule the Laravel upgrade before full production; for the pilot keep WAF/request-size limits and rate limits in front of the API. |
No critical finding. No dependency was changed in this PR.

## Remaining risks
- Authenticated staging acceptance (BLOCKED); PR #249 is not deployed to staging.
- The new upgrade-request race test can only be validated by the CI PostgreSQL job (no local Postgres).
- Laravel 11 high-severity DoS advisories (see above) need a framework upgrade.
- Notice delivery was kept at `observe` with email off, so no real e-mail was verified.
- Premium and mobile Change-plan screenshots were not captured.

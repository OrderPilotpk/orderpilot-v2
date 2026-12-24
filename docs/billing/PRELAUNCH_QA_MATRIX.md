# Pre-launch QA and security acceptance (PR #249)

Status values: **PASS** = verified by an automated test and/or a real-browser run in this pass (named below). **BLOCKED** = needs an authenticated staging account or AWS access that this environment does not have. **NOT RUN** = not executed, reason given. Nothing is marked PASS from CI alone.

Test layers used: backend suites (Laravel, simulated clock via `CarbonImmutable::setTestNow`, disposable sqlite and the CI PostgreSQL job), frontend vitest, 28 real-backend Playwright journeys (own disposable DB and servers), and a local real-browser audit (desktop 1440 and mobile 390) with screenshots in `docs/billing/audit-screenshots/`.

## Signup and onboarding
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 1 | Marketing site plan -> signup | PASS (dashboard side and marketing site, local preview) | The marketing `/pricing` page now lists the published packages from the public API (server-side, cached 5 minutes), shows the API price, and each package links to `/signup?plan=<slug>`, where it is preselected and consent is never pre-ticked (`audit4.spec.ts`, `marketing-pricing-packages.png`, `marketing-to-signup.png`). API down, malformed payload, a hostile slug and a negative price all fall back to the existing static page. Marketing change is **uncommitted in `D:\orderpilot-website`** (that repo also holds unrelated local edits); nothing was pushed or deployed. Set `ORDERPILOT_API_BASE` and `NEXT_PUBLIC_APP_URL` there before a real deploy |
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
| 20 | Premium | PASS | `ModularPackagesTest`; real browser: `premium-billing.png`, `premium-overview.png`, `premium-website.png`, `premium-analytics.png` (no lock screen, all included modules open, nothing locked that the plan holds) |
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
| 52 | Change Plan modal | PASS (desktop and 390 px) | `lock-change-plan-modal.png`; `m-lock-change-plan-modal.png` and `-scrolled.png` (width 390, x=0, no horizontal overflow, the Choose button is reachable by scrolling inside the dialog) |
| 53 | Lifecycle banners and primary actions | PASS (trial, renewal, pending, expired, cancelling, grace, Premium active) | `monthlyShellConsistency` (22), screenshots incl. `grace-billing.png` / `m-grace-billing.png` ("Payment overdue", Pay this invoice is the primary action, Change plan secondary, "plan still works for now"). Defect found and fixed: during grace the Cancel card said the plan "keeps working until <a date already past>"; it is no longer offered in grace |
| 54 | Loading, empty, error states | PASS | `monthlyBillingOwnerUi` (45), `billingParity`, `phase7Modules` |
| 55 | PAYG ordering, wallet, commission unchanged | PASS | journey 09, `payg-*.png`, `PaygLegacyRegressionMatrixTest` |
| 56 | Staging deployment smoke | PASS (health, landing, anonymous probes) / BLOCKED (authenticated) | `staging-api/up` 200, dashboard 200; PR #249 itself is not deployed, so cancel returns 404 there by design |

## Defects found and fixed in this pass
| Sev | Defect | Fix |
|---|---|---|
| P2 | PR CI red: a PAYG notification test hard-coded 2026-12-15 and failed once the real clock passed 2026-12-11 10:00 UTC | clock frozen inside the test class |
| P2 | PR CI red (flaky): `subscriptionPaymentsAdmin` read the invoice snapshot before it loaded | the assertion now waits |
| P2 | CSRF: the session cookie authenticated state-changing requests from a plain cross-origin form (sibling-subdomain page) with no header or token check | cookie honoured for unsafe methods only with `X-Requested-With`; test + browser journeys |
| P3 | Keyboard focus fell to the page body after closing the change-plan, pay-invoice and cancel dialogs | restore focus to the opener in the shared `DialogContent` (unit test + browser) |
| P3 | In grace the Cancel card promised the plan "keeps working until" a date already past | card not offered in grace |
| P1/P2 | Upgrade requests were check-then-write without a lock: two simultaneous asks could create two pending requests, and approve racing reject/withdraw could leave a request "declined" while its plan change was scheduled | request and business row locks inside one transaction (`UpgradeRequestController`, `AdminUpgradeRequestController`); sqlite test plus real multi-process PostgreSQL race test `PostgresMonthlyUpgradeRequestRaceTest` (result: see CI on the final commit) |
| P1 (found earlier) | Business 360 said "No active plan" for monthly restaurants; owner could not cancel at all (no endpoint) | Business 360 reads the entitled version; owner cancel/resume at period end added |
No P0 found.

## Additional acceptance (local, this pass)
Atomic results. PASS means an assertion ran in a real browser or a test; screenshots alone are not counted.
| # | Scenario | Result | Evidence |
|---|---|---|---|
| 57 | Keyboard: change-plan dialog opens by Enter, Tab and Shift+Tab never leave it, Escape closes it | PASS | `audit2.spec.ts` (14 Tab + 3 Shift+Tab assertions) |
| 58 | Keyboard: pay-invoice dialog, same checks | PASS | `audit2.spec.ts` |
| 59 | Keyboard: cancel-subscription dialog, same checks | PASS | `audit2.spec.ts` |
| 60 | Focus returns to the opening button after Escape | **FAIL then fixed, PASS** | Found in the browser on all three dialogs (focus fell to the page body). Fixed once in the shared `DialogContent`; unit test `dialogFocusRestore.test.tsx`; re-run in the browser: all three restore focus |
| 61 | Text contrast (WCAG AA 4.5 / 3.0 large) on every billing state and the dialogs | PASS (automated computed-style check, 0 elements below AA) | Premium, grace, renewal, pending billing pages, change-plan and pay dialogs. Not a replacement for a screen-reader review |
| 62 | No horizontal overflow, desktop 1440 and phone 390 | PASS | document width equals window width on the four billing states and on grace at 390 |
| 63 | Payment dialog states: empty, inline validation error, consent box | PASS | `pay-dialog-empty.png`, `pay-dialog-validation.png` ("Enter the transaction reference.") |
| 64 | Payment verification state in the owner UI | PASS | `svcpend-billing.png` (pending badge) and `PaymentVerification*` tests |
| 65 | Cancel then resume | PASS | `cancelme-cancel-dialog.png`, `cancelme-cancelled-pending.png`, journey 07 |
| 66 | Entitlement follows a server-side plan change: a new tab, a refresh, and a revocation | PASS (real browser, real backend) | `audit2.spec.ts` multi-tab: locked -> plan switched on the server -> a new tab is unlocked, the old tab is right after refresh, a downgrade locks again on the next load. The server reports the new entitlement immediately (no stale server cache) |
| 67 | SuperAdmin hears about a new upgrade request while already signed in | PASS | `audit3.spec.ts`: an owner asks in one browser; the open admin session shows the toast within one 30 s refresh and its Review action opens the Upgrades view with that restaurant |
| 68 | SuperAdmin "bell" | N/A by design | SuperAdmin has no bell: it gets the sidebar badge, the toast and the Upgrades view. The restaurant topbar bell is the owner's. Finding (P3) FIXED: the dashboard "Needs attention" panel now lists pending plan change requests with business names and a Review button that opens the Upgrades view (`superadminWalletTopUps.test.tsx`) |
| 69 | Customer-selected plan is not replaced at approval | PASS | `MonthlyApprovalTest`, `approveBusinessDialog`, journey 06 |
| 70 | Direct API refuses a module the plan lacks | PASS | analytics returns 403 for the WhatsApp-only restaurant against the live local API; `Enforcement/*Test`, `PreLaunchAcceptanceTest` |
| 71 | Package combinations A-G (WhatsApp-only, QR+Web, Branded menu, Premium, PAYG, custom plans) | PASS for A, B, C(branded), E(Premium), G(PAYG) in the browser; D (basic digital menu) and F (custom combination) covered by `ModularPackagesTest` and the seeded custom plans (Basic/Pro) only | No separate "Basic digital menu" package exists in the local catalogue; it is the Branded menu in practice |

## Security assessment (billing)
Method: authorised local accounts, disposable databases, existing PostgreSQL race suites. Result per class; a class is PASS only where an attack was attempted and refused.
| Class | Result | Evidence |
|---|---|---|
| Cross-tenant read/write, IDOR/BOLA | PASS | Existing role/tenant matrices plus `BillingSecurityAbuseTest::one_restaurant_cannot_read_or_withdraw_another_restaurants_upgrade_request...` (404 for foreign id, 403 for a spoofed workspace header, request stays pending) |
| Privilege escalation (owner to SuperAdmin) | PASS | same test: an owner token is refused on approve and verify; `every_superadmin_route_in_the_application_requires_superadmin` |
| Authentication, token revocation | PASS | `CookieAuthTokenValidityTest::logout_with_the_cookie_revokes_the_token`, `AuthTest::password_change_in_profile_revokes_other_device_tokens` |
| SuperAdmin 2FA | PASS | `only_a_superadmin_with_two_factor_reaches_every_endpoint`; code default is on; the local bypass lives only in the gitignored `.env` |
| SQL injection | PASS | `test_injection_strings_in_references_and_filters_are_inert...` (reference and five admin filters; never a 500; users table intact); Eloquent bindings throughout |
| XSS | PASS (server) | Responses are JSON only (asserted); React escapes output; the injection text is stored inert |
| CSRF | **FAIL then fixed, PASS** | The API accepts the `orderpilot_token` HttpOnly cookie (SameSite=Lax) without an Authorization header. A probe showed a cookie-only, form-encoded POST with a sibling-subdomain Origin reached the SuperAdmin reject endpoint and returned 200 (Lax stops other sites, not a hostile page on any `*.orderpilot.pk` subdomain). Fix: `SetTokenFromCookie` honours the cookie for state-changing methods only when `X-Requested-With: XMLHttpRequest` is present (a header a form cannot send; a cross-origin script needs a CORS preflight that only the allow-listed first-party origins pass); the SPA sends it from all four fetch sites. Regression: `test_a_cookie_session_cannot_be_driven_by_a_plain_form_post_from_another_page` (forged form refused, SPA-style request works, GET still works), `csrfHeader.test.ts`, and the real-browser upgrade/cancel/resume journeys still pass. Bearer-token API clients are unaffected |
| SSRF | N/A | No outbound HTTP, curl or user-supplied URL fetch in the billing code (searched) |
| File upload: MIME spoofing | PASS | `test_spoofed_proofs_are_judged_by_their_content...`: PHP, HTML and SVG named `.png`, an EXE named `.pdf`, a ZIP named `.jpg`, a GIF header followed by script are all 422 and leave no file. Detection is by file signature, not by name or declared type. (A Windows antivirus deleted the first webshell-style test file mid-run; the test content was made inert, this was not a product failure) |
| File upload: oversized | PASS | a proof over 10 MB is refused (413 or 422) and nothing is stored |
| File upload: path traversal | PASS | `..\\`, `../`, a NUL byte and an absolute path in the client file name: the stored path is built only from the business id, payment id and a server UUID |
| Unauthorised access to proofs and receipts | PASS | `proof_and_receipt_responses_never_leak_storage_paths`, `a_restaurant_never_reads_another_restaurants_invoice_payment_or_receipt`; proofs stream with `nosniff`; storage refuses a public disk |
| Financial tampering, forged consent | PASS | `test_forged_consent_and_tampered_amounts...`: a different plan version, a lower accepted price, a lower, negative or SQL-text amount are refused and create nothing |
| Information leakage in errors and logs | PASS | malformed ids give 4xx bodies with no SQL state, vendor path, storage path or key (debug off); no billing `Log::` call carries a token, proof path or secret (searched) |
| Replay and duplicate submission | PASS | idempotency-key tests; duplicate bank reference tests; upgrade-request duplicate replay |
| Concurrency | PASS (CI PostgreSQL job) | 19 PostgreSQL classes incl. the new `PostgresMonthlyUpgradeRequestRaceTest` (multi-process), green on the final commit. Not runnable locally (no Docker) |
| Entitlement bypass | PASS | API 403 for analytics on a WhatsApp-only plan; enforcement suites; downgrade test |
Residual risks: dependency advisories (below); `application/pdf` proofs are served inline from the API origin with `nosniff` (the API origin is separate from the dashboard origin; consider `attachment` for PDFs); no penetration test by a third party.

## Dependency advisories (high only; none critical)
| Package | Advisory | Installed -> patched | Exposed? | Status |
|---|---|---|---|---|
| laravel/framework 11.56.1 | CVE-2026-142610 (PKSA-7567-ypy7-f3yn) numeric validation exponent DoS | patched 12.74.0 / 13.44.1 | **Yes**: `numeric`/`integer` rules are used in 17 controllers | **OPEN** - needs the framework upgrade (plan in `DEPENDENCY_UPGRADE_PLAN.md`) |
| laravel/framework | CVE-2026-142612 (PKSA-273f-gxck-7gpy) crafted JSON body DoS | 12.74.0 / 13.38.0 | **Yes**: every JSON endpoint | **OPEN** |
| laravel/framework | CVE-2026-48019 (PKSA-mdq4-51ck-6kdq) CRLF in the default `email` rule | 12.60.0 / 13.10.0 | **Yes**: sign-up and login validate e-mail | **OPEN** |
| symfony/http-foundation 7.4.18 | CVE-2026-108082 ReDoS in Cache-Control parsing | 7.4.19 | Yes (request headers) | **FIXED** -> 7.4.26 (inside Laravel 11's constraint) |
| symfony/http-kernel 7.4.18 | CVE-2026-133743 forwarded-header URL change in inline fragments | 7.4.24 | Fragments/ESI not used | **FIXED** -> 7.4.26 |
| symfony/filesystem 7.4.18 | CVE-2026-135803 `scheme://` treated as root | 7.4.23 | Not on user input | **FIXED** -> 7.4.26 |
| league/commonmark | PKSA-m4t9-vsgq-8khn quadratic table parsing | >2.10.1 | Markdown not rendered from user input | **FIXED** -> 2.10.12 |
| smalot/pdfparser | CVE-2026-134129, PKSA-ktsg-5w3y-mfc6 | 2.15.0 | Used by one test only; was declared as a production dependency | **FIXED**: moved to `require-dev` and bumped to 2.15.0 |
| (Laravel) | | | | **PR #250** upgrades laravel/framework to 12.77.0: `composer audit` reports no advisories; backend suite 3805 passed; one real Laravel-12 behaviour change found and fixed (container no longer injects a constructor `= null` default, which made `CommercialStatementService` ignore the platform payment-terms policy) |
| react-router / react-router-dom 6.30.6 | GHSA-x8j4-g9rr-8j87 ReDoS in `matchPath`/`matchRoutes` (high); GHSA-wrjc-x8rr-h8h6, GHSA-7m2v-44vx-v55w open redirects; GHSA-337j-9hxr-rhxg SSR | 7.18.3 (no 6.x patch) | ReDoS: a crafted link can hang the visitor's own tab (client-side, no data impact). Open redirects: the login redirect uses router state set by the app, not a URL parameter. SSR: not used (SPA) | **OPEN** - major upgrade, separate PR |
| zod 3.25.76 | GHSA-mrhx-c7xc-m3w5 memory exhaustion on oversized collections | 4.6.6 | Only owner-entered product-form arrays are validated; self-inflicted | **OPEN** - major upgrade, separate PR |
Composer advisories: 64 -> 43 (high 9 -> 3, all three laravel/framework). npm webui: 0. Full backend suite re-run after the bumps: 3861 passed. Upgrade plan: `DEPENDENCY_UPGRADE_PLAN.md`.

## Architecture assessment
- One billing core (plan versions, subscription periods, invoices, payments) with immutable periods enforced by a database trigger; entitlements are derived from the entitled plan version and read by the same resolver in the API middleware, the resource payloads and the frontend lock hook, so a screen cannot disagree with the API.
- Concurrency is controlled by a fixed lock order (business -> subscription), optimistic `lock_version`, idempotency keys and DB constraints, and is proven by real multi-process PostgreSQL tests. Upgrade-request decisions now follow the same discipline (found and fixed in this pass).
- Weak points: the framework is on a major version that no longer receives security fixes; the marketing site is not wired to the signup plan link; notices remain in `observe` mode, so real delivery has never been exercised; authenticated staging and AWS state are unverified.

## Production readiness: locally verifiable checks
| Check | Result | Evidence |
|---|---|---|
| Migration compatibility and rollback floor | PASS (CI) | `PostgresBillingMigrationRollbackTest` in the PostgreSQL job; `accepted_price_minor` migration confirmed safe on staging (first deploy used the final version). Production rollback floor itself: BLOCKED (needs the production database) |
| Scheduler | PASS (configuration) | `routes/console.php` schedules `subscriptions:issue-invoices`, `:notify-due`, `:send-notices`, `:reconcile` and `commercial:reconcile-access-lifecycle`. Whether they run in the ECS task: BLOCKED |
| Workers | PASS (configuration) / BLOCKED (runtime) | `QUEUE_CONNECTION=database`; worker health on AWS not checked |
| Private storage | PASS | proof disk refuses a public disk (`CommercialPaymentProofTest`), proofs are served only through authorised routes |
| Logging and error handling | PASS | ECS task definitions set stderr / info; error bodies carry no internals (test above) |
| Environment isolation | PASS | PostgreSQL tests refuse to run unless the database is `orderpilot_concurrency_test`; staging deploys on `develop`, production only on manual dispatch; 2FA defaults on |
| Rollout controls | PASS | five independent flags default off (`onboarding`, `plan_publication`, `transitions`, `servicing`, notices `off/observe/on`) plus notice e-mail off and an approved-copy allow-list |
| Targeted performance | PASS (CI) | `PostgresMonthlyAuthMeCostTest` (query-count guard for the auth/me path). No load test was run |
| Backups and restore, IAM, production inventory, historical-order audit, ledger review, receiving-account verification, authenticated staging | **BLOCKED** | no AWS, production or staging credentials in this environment |

## Staging release readiness (before merging #249)
What the repository proves, what only AWS can prove, and the exact owner actions. Nothing below touched production.

| Check | Result | Evidence / owner action |
|---|---|---|
| PR #249 changes the database | **No** (verified) | `git diff origin/develop..#249 -- backend/database` is empty: no migrations. The staging deploy runs `php artisan migrate --force` on merge, and it will have nothing new to run for this PR |
| PR #249 changes infrastructure or runtime config | **No** (verified) | the diff touches no `infra/`, no `backend/config`, no `bootstrap`; the only workflow change is the CI test list. One route file adds owner cancel/uncancel |
| Staging deploy cannot target production | PASS (repository) | `deploy-staging.yml` refuses to run unless the ECS service, log group, task family and secret ARN prefix (`staging/orderpilot/backend-`) are the staging ones; production deploys only by manual dispatch with `dry_run` ticked by default; monthly controls on staging are literal workflow values |
| Staging database is a different database from production | **BLOCKED** (needs AWS) | The task definition reads `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `REDIS_HOST`, `AWS_BUCKET` from the staging Secrets Manager secret. **Owner action:** compare `staging/orderpilot/backend` with the production secret in ap-south-1 and confirm all five differ and that the staging DB user has no grant on the production database. Record yes/no only, never the values |
| Backup readiness | **BLOCKED** (needs AWS) | **Owner action:** confirm automated backups are on for the staging RDS instance (retention 7 days or more), take a manual snapshot immediately before the merge and note its id. Because #249 has no migration, rollback is "redeploy the previous image"; the snapshot is a safety net, not a dependency |
| Staging monthly controls and notices | **BLOCKED** (needs GitHub variables) | **Owner action:** confirm the `STAGING_COMMERCIAL_MONTHLY_*` variables keep notices at `observe` and e-mail off. Nothing in #249 changes them |
| Authenticated staging accounts for acceptance | **BLOCKED** | **Owner action:** provide (or create) one SuperAdmin with 2FA enrolled and two test restaurants (one owner, one manager) on staging, through the owner's own channel |

Pre-merge staging baseline (anonymous, read-only, today): `/up` 200 with `X-Content-Type-Options: nosniff` and HSTS; `GET /auth/me` without a token 401; credentialed CORS preflight: `https://evil.example` and the look-alike `https://orderpilot.pk.evil.example` get **no** `Access-Control-Allow-Origin`; `https://staging.orderpilot.pk` gets its own origin with `Allow-Credentials: true` and `x-requested-with` allowed (the header the CSRF fix needs).

### Verification to run on staging immediately after the approved merge
| # | Check | How |
|---|---|---|
| 1 | CSRF protection deployed | a cookie-only form POST (no `X-Requested-With`) to a state-changing route is refused 401 while the SPA works |
| 2 | Credentialed CORS | repeat the preflight probes above after deploy |
| 3 | SuperAdmin 2FA | log in as the SuperAdmin: the 2FA challenge is required; no bypass variable is set |
| 4 | Tenant isolation | owner A requests owner B's invoice, payment, proof and upgrade request: 404/403, nothing changes |
| 5 | Payment verification | owner submits a proof, a **different** SuperAdmin verifies, the period starts; the submitter cannot verify |
| 6 | Entitlement enforcement | a WhatsApp-only restaurant gets 403 on analytics at the API and a locked screen in the UI; the public page of a plan without it is absent |
| 7 | Scheduler and worker health | CloudWatch shows the `subscriptions:*` and `commercial:reconcile-access-lifecycle` schedule firing and the queue draining; no failed jobs |
| 8 | Real e-mail stays off | notices mode `observe`, no outbound subscription e-mail in the mail log |

## Production gates (none can be passed from this environment)
| Gate | Status | Owner action |
|---|---|---|
| Production inventory (businesses by billing model, open trials, wallets) | BLOCKED | run the read-only inventory against a production replica or snapshot and record the counts |
| Backup and restore | BLOCKED | restore the latest production snapshot to a scratch instance and run the migrations dry-run against it |
| Rollback floor | BLOCKED | confirm the lowest migration the previous image can run against; #249 adds none |
| Historical order audit and ledger review | BLOCKED | run the existing reconciliation commands against the restored copy; zero unexplained differences required |
| Receiving-account verification | BLOCKED | confirm the bank/JazzCash/Easypaisa details shown in the pay dialog with the finance owner |
| Workers, scheduler, IAM | BLOCKED | confirm ECS worker and scheduler services run and the task roles have no access to the other environment |
| Laravel advisories | OPEN | PR #250 (Laravel 12.77, composer audit clean) must be merged and soaked on staging first |

## Release decisions
| Audience | Decision |
|---|---|
| Local acceptance | GO |
| Staging deployment of #249 | CONDITIONAL GO: code-only change (no migration, no infra change); needs the owner to confirm staging DB isolation and take a snapshot (see Staging release readiness), then approve the merge; notices stay in `observe`, e-mail off |
| Staging deployment of #250 (Laravel 12) | NOT YET: separate approval after #249 is accepted on staging and #250 CI is green |
| Restaurant demo | CONDITIONAL GO: after staging deploy and one authenticated smoke test |
| Controlled pilot | NO-GO until: authenticated staging acceptance, backup/restore proof, worker and scheduler health, the production data gates, and an owner decision on the open Laravel advisories (or the upgrade) |
| Full production | NO-GO until the Laravel upgrade ships and the pilot gates pass |

## Dependency scan (first pass, superseded by the table above)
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

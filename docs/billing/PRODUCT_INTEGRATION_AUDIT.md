# Billing product-integration audit (PR #249)

Method: real local backend + real browser (seeded restaurants: trial, active, entitled, expired, renew, PAYG; SuperAdmin), screenshots in `docs/billing/audit-screenshots/`, plus targeted regression tests. The single source of truth for what a restaurant may use is the entitlement resolver; the UI only presents it (`premiumLockFor` / `useFeatureLock`).

## Feature-by-surface matrix

| Surface | Confirmed defect | Expected | Fix | Verified by |
|---|---|---|---|---|
| Overview store-link card | Showed, copied and shared the public URL even when the plan has no public page | Link only with `public_storefront`; if only *website customization* is excluded the link stays | `StoreLinkCard` renders a lock notice (and does not request the address) when `public_storefront` is locked | `crossProductEntitlements.test.tsx`, browser (`excactive-overview.png`) |
| Overview quick actions / "Recent WhatsApp chats" / go-live checklist | Asked to connect WhatsApp and listed chats for plans without WhatsApp; checklist pointed at a store link that does not exist | Only offer what the plan has | `buildHomeActions`, `buildGoLive`, section gated by `useWhatsAppInPlan` / storefront | `crossProductEntitlements.test.tsx`, `goLiveModel` tests |
| Overview Today figures | Revenue/analytics numbers shown without Analytics | Lock notice, in-progress count kept | `ModuleLockNotice feature="analytics"` | browser |
| Sidebar, mobile nav, topbar, reconnect banner, orders header | WhatsApp status dot / chip / "reconnect" warnings with no WhatsApp in plan | Hidden without WhatsApp | `useWhatsAppInPlan` | `crossProductEntitlements.test.tsx` |
| Settings → WhatsApp tab | Configurable with no WhatsApp in plan | Lock notice with Change plan | `ModuleLockNotice feature="meta_cloud_api"` | tsc + settings tests |
| Billing page | Two "Pay" buttons; payment and subscription status mixed; no view of what the plan includes | One primary action per state; payment status separate from subscription status; plan contents visible | single `pay-invoice`, `payment-state` badge, `PlanFeaturesCard` (reads the same entitlements as the locks) | `monthlyBillingOwnerUi` (45), `expired-billing.png` |
| Change plan | Plan list only reachable from a lock | Locked feature → Change plan → all published plans; request only, no immediate charge | `ChangePlanDialog`, `plan_change` recommendation | phase 7 tests, e2e |
| SuperAdmin businesses list | Wrong plan | Real monthly plan | batch `monthly_plan` in `businesses` | `AdminVisibilityTest`, `admin-businesses.png` |
| SuperAdmin Business 360 | "No active plan" for monthly restaurants | Entitled plan name/version, price, status, dates | `showBusiness` overrides `plan_access.active_subscription` | `AdminVisibilityTest` |
| SuperAdmin notifications | Upgrade request produced no notification | Badge, toast, deep link to the waiting queue | `pending_upgrade_requests`, `useAdminNotifications`, sidebar badge | `AdminVisibilityTest`, vitest |
| Approval dialog | Asked SuperAdmin to pick a plan | Applicant's plan is read-only; change only via Change plan (fresh consent) | `ApproveBusinessDialog` | `approveBusinessDialog` tests, e2e |

## Distinctions kept
- Public storefront, web ordering and website customization are separate features. Excluding customization never hides the public menu or its link.
- Dependencies stay in the resolver (web/table ordering need the public page; AI needs the WhatsApp foundation). `UNREPORTED_IS_OPEN` features are never locked on silence, so PAYG and legacy restaurants are untouched (PAYG audit screenshot: no monthly UI).
- Expired plans keep what the contract promises (sign in, billing, inbox, finishing orders, public menu) — MA-3.

## Verification run
- Frontend: `tsc` clean; full vitest 203 files / 2031 tests passed.
- Backend: `MonthlyPhase7` 22 passed; `--filter=SuperAdmin` 177 passed with local monthly flags off (they only fail when a developer's `.env` turns monthly controls on).
- Browser: owner journeys (trial, active, entitled, expired, renew, PAYG) and SuperAdmin screens captured against the real local backend.

## Second pass (reference-parity requirements)

| Requirement | Result | Evidence |
|---|---|---|
| Billing banner under the header, no duplicates, no "Open billing" on Billing | Banner moved below the header; the header chip hides while the banner shows; no banner on `/billing` (the page carries the status) | `exctrial-overview.png`, `svcpend-billing.png`, `monthlyShellConsistency` |
| Billing page | Hero (plan, price, status, dates), separate payment badge, one Pay action, plan contents, current invoice, invoices, payments, cancel/resume, e-mail language; AI usage only when the plan has the AI assistant; mobile tables drop secondary columns | `expired-billing.png`, `m-expired-billing.png` |
| Change plan | Responsive comparison of every published plan: price difference, features gained / lost, recommended, start date, "no immediate charge"; request + consent workflow unchanged | `lock-change-plan-modal.png`, `billingParity.test.tsx` |
| Customer-selected plan kept at approval | Applicant's plan is confirmed, list only via "Change the plan" | `approveBusinessDialog` tests, e2e |
| SuperAdmin upgrade notifications | Owner request in the browser -> Finance badge 1 + request with current/requested plan | `lock-change-plan-requested.png`, `admin-finance-upgrades.png` |
| Subscription cancellation | New owner endpoints: cancel at period end / resume (owner only, servicing gated, never immediate, no refund); UI with confirmation | `cancelme-*.png`, `OwnerCancelTest` |
| Full-page locked feature | Icon hero, benefits, eligible published plans with prices, Change plan, effective-date line; support line removed for plan exclusions | `lock-website.png`, `m-lock-website.png` |
| Basic operational metrics not locked under Analytics | Orders today and in-progress come from the orders themselves; only sales/customer reports are Analytics | `lock-overview.png` |
| Package coverage | WhatsApp-only (`lock-*`), branded-menu-only (`svc-*`), QR+Web (`svcpend-*`), Basic/Pro, premium, PAYG screenshots | `audit-screenshots/` |

Local 2FA bypass: `SUPERADMIN_2FA_REQUIRED=false` exists only in the untracked, gitignored `backend/.env` of this machine (and the audit seed cleared 2FA on a local sqlite user). No tracked file sets it; the staging workflow does not set it (code default `true`) and the production workflow defaults it to `true`.

## Verification (final)
- Frontend: tsc clean; vitest 204 files / 2036 tests. Backend: full suite 3850+ passed (one time-bomb test fixed, see below). CI on `a198464c`: all four jobs pass.
- Real-backend integration journeys: 28 / 28 passed (a first run was invalidated because I moved the local `.env` aside while its `artisan serve` was running; rerun clean).
- Local browser audit (real backend, desktop and 390px mobile): 15 journeys incl. WhatsApp-only, branded-menu-only, QR+Web, trial, active, payment pending, expired, cancel and resume, Change plan request -> SuperAdmin badge.
- `PaygTrialNotificationsTest` hard-coded 2026-12-15 and started failing once the real clock passed 2026-12-11 10:00 UTC; the class now freezes the clock. Unrelated to billing code.

## Remaining blockers / not done
- Staging acceptance needs staging logins or seed access.
- Grace and "cancelled (ended)" states are covered by unit tests and the integration journeys, not by dedicated local screenshots.
- Direct API/URL, cache invalidation and tenant switching rely on the existing middleware and resolver tests.
- The seeded local invoice for the re-pointed QR+Web fixture still names the old plan (invoices are immutable snapshots; a local fixture artifact only).
- Owner decisions still open: retention, notice copy approval, SPF/DKIM, trial-on-login wording.
- Incremental cost: none (no new service); actual spend cannot be read from here.

# Billing simplification: architecture report and acceptance matrix (PR #251)

Baseline: PR #249 (`c3bb3b6c`). Billing engine, ledger, immutable plan versions/periods, locks, idempotency, PAYG engine: **KEEP, untouched**.

## Architecture before / after
| Area | Before | After | Class |
|---|---|---|---|
| Standard plan change | owner request -> SuperAdmin approve/reject -> schedule | owner confirms price+consent -> scheduled at next eligible renewal (`POST/DELETE billing/subscription/plan-change`, `GET .../preview`) | SIMPLIFY |
| Upgrade-request creation | always on | off by default (`COMMERCIAL_UPGRADE_REQUESTS_ENABLED`); list/withdraw/approve/reject of history kept | RETIRE (creation only) |
| Conflicts old/new | n/a | scheduler allows one change; new request refused while one is scheduled; owner change supersedes a pending request | CONSOLIDATE |
| Private/bespoke plans | n/a | never self-service; SuperAdmin schedules with consent | KEEP |
| Signup | monthly only | customer-selected monthly or PAYG from the public plans API; selection+consent recorded; approval honours it, change needs reason + re-consent | EXTEND |
| Public plans API | monthly plans | + `payg` terms from `PaygPricingSettingsService` (no hardcoded figures) | EXTEND |
| Billing page | duplicate payment badge, "Compare plans" + Change plan | one status, one Change plan entry, invoice rows open branded detail (Invoice / Receipt tabs, PDF, print) | CONSOLIDATE |
| Model transition | SuperAdmin only | owner monthly -> PAYG at end of paid period via the same service/readiness/flag; consent bound to PAYG terms version | EXTEND (thin door) |
| SuperAdmin Needs Attention | no subscription payments; counts duplicated | includes payments awaiting verification, legacy requests only while pending | CONSOLIDATE |
Administrative steps removed: SuperAdmin approval for every standard plan change.

## Acceptance matrix (local)
| Item | Status | Evidence |
|---|---|---|
| Backend full suite, clean env | PASS | 3890 passed |
| Frontend tsc + vitest | PASS | 207 files / 2049 tests |
| Signup monthly/PAYG, tamper, consent | PASS | CustomerSelectedModelTest |
| Trial plan switch keeps trial dates | PASS | TrialPlanSwitchTest (usage limits unchanged: not separately asserted) |
| Upgrade + downgrade at renewal, payment untouched | PASS | SelfServicePlanChangeTest |
| Issued invoice before change | PASS | change starts after it; invoice unchanged |
| Old/new workflow conflicts | PASS | SelfServicePlanChangeTest |
| Invoice/PDF/receipt tenant isolation | PASS | MonthlyRouteSecurityTest, InvoiceApiTest |
| Owner PAYG transition | PASS | OwnerTransitionApiTest |
| Desktop + 390px UI | PASS (agent browser run, screenshots `ui-*.png`) | real print dialog NOT seen (headless; `print()` stubbed) |
| Authenticated pricing-link redirect | NOT RUN end to end (unit only) | |
| Wallet/order preservation on transition | NOT RUN (no new assertion) | |
| PostgreSQL race suites | NOT RUN | GitHub Actions blocked (billing) |
| CI on exact commit | BLOCKED | same |
| Staging/production | BLOCKED | no approval/access |

## Independent reviews
Security (two rounds) and code review: fixed private-plan bypass, version-id matching, legacy supersede, issued-invoice start, PAYG terms binding, PDF-only print. Open P3s: owner can withdraw a SuperAdmin-scheduled transition; body idempotency key replay after cancel returns 200; `signup_selection` (incl. consent IP) is in the owner's own auth payload.

## Open financial-policy questions (not decided by engineering)
1. Owner transition pricing: fixed to `payg_terms` (not `keep_current`). OK?
2. A scheduled switch suppresses renewal invoicing (MT-6): intended for owner-initiated requests?
3. Owner PAYG -> monthly is still SuperAdmin-only. OK?
4. Fresh-consent flow: approval onto a different model/terms records `reconsent_required`, but no owner screen consumes it yet.
5. PAYG terms change between signup and approval: flag only, or block?
6. Public PAYG shows global terms; per-restaurant negotiated PAYG pricing is not reflected.
7. A change cannot start inside an issued invoice; the owner may choose only the next eligible renewal (communicated with the real date).

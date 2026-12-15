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


---
## Update: approved final decisions and acceptance evidence (HEAD after this commit)

### Decisions implemented
| Decision | Implementation |
|---|---|
| Monthly->PAYG uses current global PAYG terms, explicitly accepted | consent bound to `payg_terms_version` (409 `PAYG_TERMS_CHANGED`); negotiated/existing PAYG pricing untouched |
| Both directions, one engine | owner door onto `ModelTransitionService` (`scheduleAsOwner`; PAYG->monthly via existing `switchNow` with accepted plan version + price + pricing-terms version, same offered-plan rule as plan changes); readiness blockers refuse (409 `COMMERCIAL_MODEL_NOT_READY`), no owner override |
| Pending request must not suppress invoicing | only status `scheduled` (readiness+consent passed) suppresses; blocked/failed/cancelled/superseded do not; one reactivation invoice at a lapsed boundary, idempotent issue key, nothing voided |
| Preserve wallet, order pins, commissions/holds, paid coverage, trial eligibility | tests: `OwnerBothWaysTransitionTest` (20) |
| Fresh consent blocks approval | `FRESH_CONSENT_REQUIRED` 409; consent card on the existing pending-approval (login) notice; append-only `signup_selection.history`, audit records; SuperAdmin sees "waiting for customer" |
| Owner withdrawal restricted | only owner-door transitions by a non-SuperAdmin owner (403 `COMMERCIAL_MODEL_TRANSITION_NOT_WITHDRAWABLE`) |
| Idempotency replay after cancel | 409 `IDEMPOTENCY_KEY_CONSUMED`; header/body key mismatch 422 |
| Consent IP not in owner payloads | asserted on signup/login/me/consent endpoints; server-side record kept |

### Independent review of this delta (security + SQA)
One **P1 found and fixed**: after the owner accepted PAYG, a SuperAdmin approving `monthly_subscription` with no plan could fall back to the stale earlier monthly consent row. Gate now requires a plan version when the accepted model is not monthly (regression test added). The inverted "no invoice while blocked" test was judged justified. Remaining P3: gate read is outside the propose/accept lock (re-check inside the approval transaction); unknown-email timing on pending-terms; pending-terms accept without `business_id` picks the first owned pending business; a `scheduled` transition that never executes keeps suppressing renewal invoicing (consider a stale-scheduled alarm).

### Evidence
- Backend full suite clean env: 3924 passed (before the P1 fix); frontend 208 files / 2067 tests; `tsc` clean.
- Browser (desktop + 390px): both transition directions incl. blocked/withdraw/arranged-by-OrderPilot (`ui2-*`), fresh-consent card and blocked approval (`ui3-*`), marketing pricing -> signup preselect for plan and PAYG, authenticated pricing link -> Billing with identical business/subscription/user counts.
- Print: invoice and receipt PDFs checked as real PDF output (`%PDF`, 1 page, expected text via pdftotext; blob SHA-256 equals the API PDF) and `printBlob` confirmed to call `print()` on a PDF iframe. **Native print dialog NOT tested.**
- PostgreSQL race tests for transitions written, `php -l` only: **NOT RUN**. CI on the exact final commit: **BLOCKED** (GitHub Actions billing).

### Open decisions
1. A transient block at the boundary gives a lapsed customer one reactivation invoice, which then blocks their PAYG exit until paid/voided: accept, or hold an owner-confirmed request through transient blocks?
2. No SuperAdmin override of readiness blockers (support fixes the blocker): add one?
3. PAYG->monthly is immediate only (no scheduled variant).
4. Unverified-email customers never see the consent card (login stops at verification).
5. A pricing-text version bump blocks every pending approval until each customer re-accepts.


---
## Policy freeze update (final commit: see PR #251 head)

### Historical findings (CLOSED, with evidence)
| Finding | Resolution | Evidence |
|---|---|---|
| P1 stale monthly consent fallback after PAYG accept | gate requires plan version when accepted model is not monthly | FreshConsentTest (executed, passing) |
| P2 PAYG terms binding on owner transition | `payg_terms_version` bound | OwnerTransitionApiTest |
| Consent validation outside lock (P3) | gate + approval inside one transaction under the business row lock; `MonthlyBusinessApprovalService` re-checks | FreshConsentTest; PostgreSQL race tests **NOT RUN** (written) |
| First owned pending business picked silently (P3) | 422 `BUSINESS_SELECTION_REQUIRED` with own owned list after credentials; 403 for non-owner | FreshConsentTest + vitest |
| Unknown-email timing/body (P3) | `AuthService::verifyCredentials` dummy hash for login and pending-terms; identical 401 body and limiter | FreshConsentTest (Hash spy, not wall-clock) |
| Stale scheduled transition suppressing invoices indefinitely | suppression ends at `effective_at + grace_hours`; recovery executes/supersedes/blocks, alarm + audit, invoicing resumes once | ScheduledTransitionRecoveryTest (12) |
| Temporary blockers trapping the customer | in-progress orders / unsettled orders / pending payment defer the scheduled row (intent kept, no invoice, no access added), re-validated every `transitions.retry_minutes` (15) | ScheduledTransitionRecoveryTest |
| Unused unpaid reactivation invoice blocking PAYG exit | closed via the existing audited system void, only if no pending/verified payment or reversal, same savepoint as the switch | ScheduledTransitionRecoveryTest |
| Fresh consent on cosmetic copy | fingerprint = model + plan version + PAYG terms fingerprint; pricing-text version material only if `COMMERCIAL_PRICING_TEXT_CHANGE_IS_MATERIAL` | FreshConsentTest |
| Email verification before consent | pending-terms view/accept refuse unverified owners (403, after the password check) | FreshConsentTest |
| Trial usage counters / quota abuse | repeated switches and plan-change requests in a trial never reset `ai_daily_usage_counters` or limits; trial dates unmoved | TrialQuotaAbuseTest (2) |
| Boundary at exactly `staleAfter` (review P2) | deferral now ends at `<` staleAfter (matches the guard); cadence no longer delays the first recovery | Phase4 suite passes; exact-boundary instant not separately asserted |
| Marketing change | local commit `e367058` in `D:\orderpilot-website` branch `feat/published-plans-pricing`, **not pushed** | |

### Current unresolved findings (genuine, none blocks local acceptance)
1. PostgreSQL race tests (transitions: cancel vs execute, recovery vs issuance, double recovery, deferrals, blocked retry vs cancel; consent: approve vs propose/accept, double accept, ordering) are written and `php -l` checked only: **NOT RUN**. CI on the exact final commit: **BLOCKED** (GitHub Actions billing).
2. P3: if the releasable-invoice count mismatches the void result the row becomes `failed` (SuperAdmin retry) rather than `blocked`.
3. P3: a structural blocker (open payment exception) keeps a customer on monthly with invoicing on after the stale alarm (alarmed, manual resolution).
4. P3: PAYG `BusinessApprovalService::approve` relies on the controller's gate (single caller).
5. Unreviewed: signup and forgot-password enumeration.
6. A text-only change that is genuinely material is only detected when the material flag is set (suggest an alert on version drift).
7. Voiding of the unused reactivation invoice happens only at execution, not on cancel (a cancelled customer remains monthly; voiding would leave nothing billable). Confirmed here as the safe reading of the decision.
8. A withdrawal inside a failed approval now rolls back with it (considered safer).
9. Not tested: native print dialog; choose-restaurant list in a browser; full-suite PostgreSQL run.

Frozen scope: no new features or models after this update.


---
## Final local closure (checkpoint)

### Closed in this round
| Item | Result | Evidence |
|---|---|---|
| PAYG approval entry points | **Real gap fixed**: `BusinessApprovalService::approve` (PAYG) had no consent check, so auto-approve after email verification could put a monthly-consenting customer on PAYG. Now enforced inside the business lock (409 `FRESH_CONSENT_REQUIRED`). Monthly service already enforced. `createBusiness`/legacy have no selection (unaffected); DevSeed commands insert approved rows (local-only, exempt) | FreshConsentTest (+9) |
| Atomicity | **Real bug fixed**: a refused approval committed a same-request withdrawal. Now rolled back (a new proposal is the only retained write, by design) | test fails when rollback disabled |
| Enumeration | forgot/reset-password did not do equal hash work for unknown email/no code: fixed (bodies already identical; Hash-mock tests). Login, pending-terms, resend/verify already uniform. **Signup duplicate email/phone 422 is the existing contract and a tested behaviour: ACCEPTED RISK** (10/min per-IP throttle), owner decision if it should change | AuthTest, FreshConsentTest |
| Invoice-count mismatch | rolls back with no partial void, row `blocked` (auto re-check continues), audit `transition_blocked`, reason `RELEASABLE_INVOICE_MISMATCH` | ScheduledTransitionRecoveryTest (+2) |
| Structural blockers | blocked rows carry `next_action` per code; `recovery_notes` "Blocked by: [CODE] action..."; SuperAdmin history API `pending.recovery.blockers` | ScheduledTransitionRecoveryTest |
| Material pricing text | flag off: cosmetic changes never block, no audit; flag on: approval blocked, pending-terms reason `pricing_text_changed` with both versions, one idempotent `signup.pricing_text_changed` audit per business+version; communicated through the existing pending-terms card (email stays off); card reason text added | FreshConsentTest, pendingTermsCard.test |
| Restaurant-selection consent flow (browser, desktop + 390px) | wrong password: no list; right password: only the owner's own pending restaurants; foreign id 404; manager-only 403; accept only the chosen restaurant (other stays blocked, history `[proposed]`); 0 horizontal overflow; contrast AA (text 7.0-16.6). Three keyboard-focus defects found and fixed in `PendingTermsCard` (focus on list/card headings, Escape/back to list, focus after accept) | `audit7.spec.ts`, `ui4-*.png` |
| Native print dialog | **Manual UAT** (not executable here): `docs/billing/RELEASE_UAT_CHECKLIST.md` | |

### Current unresolved (none blocks local acceptance)
1. PostgreSQL race tests (transitions + consent) written, `php -l` only: **NOT RUN**. CI on the exact release-candidate commit: **BLOCKED** (GitHub Actions billing).
2. P3: the notice above the consent card names the first pending restaurant while the card shows the chosen one (backend message).
3. Not tested: screen readers, Safari/Firefox, native print dialog, focus-ring and disabled-button contrast, multi-tab stale fingerprint with two restaurants.
4. Accepted risk pending owner decision: signup duplicate email/phone enumeration.
5. Releasable-invoice and structural-blocker paths are covered by SQLite tests only.
6. Framework/dependency security remediation stays separate (PR #250).

Local billing development is closed; next step is release acceptance once CI is available.


---
## Release-candidate freeze note

- **Fixed:** the pending-approval notice now follows the restaurant under review. With several pending restaurants the login message names none; with one it names it (backend `AuthService`); the login page replaces the name with the restaurant whose terms are on screen and clears it on going back to the list (`PendingTermsCard` `onSelected`). Regression tests: `pendingNoticeSelectedRestaurant.test.tsx` (choose Alpha, back, choose Bravo) and `FreshConsentTest::test_the_login_notice_names_the_restaurant_only_when_one_is_waiting`.
- **Account enumeration (signup duplicate email/phone) is a KNOWN, UNRESOLVED RISK.** The explicit duplicate-email and phone 422 is retained for now (existing contract and tests). The 10-per-minute per-IP throttle only slows enumeration; it is NOT complete protection (distributed IPs defeat it) and is not claimed as mitigation. To be handled in a separate authentication-security remediation (generic signup response plus verification-email flow, CAPTCHA/cost controls). Login, pending-terms, forgot/reset-password, resend and verify are uniform.
- **Remaining browser compatibility, accessibility and native-print checks** are recorded in `docs/billing/RELEASE_UAT_CHECKLIST.md` (not executed).
- **Billing development is frozen.** Release acceptance remains: (1) GitHub Actions billing restored; (2) final CI + all PostgreSQL concurrency suites on the exact release candidate (transition and consent race tests written, NOT RUN); (3) integrated compatibility of PRs #249, #250 and #251 (see below); (4) manual UAT; (5) explicit owner approval for merge/staging.

### Integrated compatibility of #249 + #251 + #250 (local, SQLite; PostgreSQL NOT RUN)
- #251 (stacked on #249) merged with #250 (`chore/laravel-12-security-upgrade`) in a throwaway worktree: **one conflict class only, `backend/composer.json` and `backend/composer.lock`** (both PRs move `smalot/pdfparser` to dev and bump dependencies). Resolved by taking #250's files (Laravel 12.x, PHPUnit 11). No PHP/TS source conflicts.
- Full backend suite on the merged tree with the Laravel 12 vendor set: **3919 passed, 0 failed, 40 deprecation notices** (PHPUnit 12 `addMethods()`, test-only, pre-existing in #250). Frontend is unaffected by #250 (no frontend changes there); the frontend suite was run on #251 only.
- **Release sequencing consequence:** merge #249 -> #251 first, then rebase #250 onto the result and regenerate `composer.lock` (take #250's `composer.json`, then `composer update` restricted to the lock) before it is merged. Do not merge #250 before rebasing.
- CI for any of the three PRs: **BLOCKED** (GitHub Actions billing). The worktree used for this check was deleted.

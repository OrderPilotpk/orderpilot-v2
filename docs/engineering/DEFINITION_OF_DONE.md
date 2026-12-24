# Definition of Done

A change is done only when every applicable item below has evidence. A green CI result alone is not product acceptance, and local results never stand in for staging or production verification.

1. **Requirement traced.** Each requirement maps to a test or a recorded manual/browser run; approved policy is cited, open questions are listed, nothing invented.
2. **Implementation.** Reuses existing services/components; no duplicate logic, dead code or parallel authorisation; frontend shows backend-provided prices, entitlements and amounts.
3. **Tests.** Positive, negative, boundary and state-transition cases; assertions never weakened; affected suites run, then full backend and frontend suites once on the final commit (clean `.env`; `tsc --noEmit` clean).
4. **Financial integrity** (if money/coverage touched). Transactions, locks (business → subscription), idempotency, immutability, no duplicate payment or overlapping coverage; PostgreSQL race tests reused and green in CI on the final commit.
5. **Security.** Independent review of authz, tenant isolation, IDOR, tampering/consent, CSRF/CORS, injection, uploads, error leakage; dependency advisories triaged; at least one attempted attack per risk, refused.
6. **UI/UX** (if UI touched). Exercised in a real browser on desktop and 390px: loading/empty/error/success states, keyboard and focus, AA contrast, no duplicate cards/banners/statuses. Screenshots are evidence of a check, not the check.
7. **Independent code review.** Material findings fixed or consciously deferred with a reason.
8. **Docs.** Matrix/contract/runbook updated; limitations and BLOCKED items stated.
9. **CI.** All required jobs green on the exact final commit; older-commit CI is not reported as final. If CI cannot run, say so.
10. **Release gates.** Merge, staging deploy, production deploy and activation each need explicit owner approval; unavailable AWS/staging/production checks are BLOCKED, with the exact owner action.
11. **Honest report.** PASS/FAIL/BLOCKED/NOT RUN per item, with evidence.

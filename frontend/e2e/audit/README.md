# Local billing audit specs

Not part of CI and excluded from the normal Playwright run (`testIgnore` in `playwright.config.ts`). They drive a **seeded local** backend and dashboard by hand to capture evidence for `docs/billing/PRELAUNCH_QA_MATRIX.md`. Nothing here talks to staging or production, and the PHP fixtures abort unless `APP_ENV=local`.

## Prerequisites
1. Local backend on `127.0.0.1:8000` (sqlite) with the monthly flags on and `SUPERADMIN_2FA_REQUIRED=false` in your own gitignored `backend/.env`. Never set that bypass anywhere else.
2. Seeded restaurants: `php artisan dev:seed-monthly-integration` (tag `loc`).
3. Local dashboard on `localhost:5173` (`npm run dev`).
4. Chrome: `PW_CHROMIUM="C:/Program Files/Google/Chrome/Application/chrome.exe"` (or let Playwright use its own browser).
5. Export `AUDIT_PASSWORD` = the shared password of the locally seeded accounts (required; there is no default in the repo).

## Fixtures (`fixtures/*.php`, run with `php artisan tinker --execute="include '<path>';"` from `backend/`)
- `local_packages.php` publishes WhatsApp only / QR and Web / Branded menu / Premium and moves three seeded restaurants onto them.
- `grace_premium.php` moves `entitled` onto Premium and puts `excactive` inside its 3-day grace window.
- `grace_invoice.php` issues the open invoice that restaurant would have.
- `switch_plan.php` (env `PLAN_NAME`) moves the `lock` restaurant to a package; `audit2.spec.ts` uses it for the multi-tab test and restores it.
They drop and recreate the sqlite immutability triggers on `subscription_periods` to re-point local periods. That is only possible on the local database.

## Specs (run from `frontend/`)
`npx playwright test -c e2e/audit/playwright.audit.config.ts` (product-wide screenshots, change-plan and cancel flow, SuperAdmin), `playwright.audit2.config.ts` (Premium, grace, mobile modal, keyboard/focus, contrast, overflow, multi-tab), `playwright.audit3.config.ts` (signup `?plan=`, SuperAdmin toast and deep link). Output goes to `docs/billing/audit-screenshots/`.
`playwright.audit4.config.ts`: the marketing site pricing page (run it with `ORDERPILOT_API_BASE=http://127.0.0.1:8000/api/v1 NEXT_PUBLIC_APP_URL=http://localhost:5173` on port 3100; run from `frontend/`) lists the published packages and each opens sign-up with that package selected.

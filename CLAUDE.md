# OrderPilot — project instructions

Solo-founder SaaS for restaurants (Pakistan): orders, KDS, storefront, WhatsApp, wallet/PAYG and Monthly subscriptions. Keep this file short; procedures live in `docs/engineering/`.

## Architecture
- `backend/` Laravel (PHP, PostgreSQL in prod/staging, sqlite in unit tests). Billing domain: `app/Domain/CommercialBilling`, `app/Services/Subscription*`. Routes: `routes/subscription_lifecycle.php`.
- `frontend/` React + TypeScript + Vite dashboard (restaurant owner + SuperAdmin). `webui/` customer storefront. Marketing site is a separate repo (`orderpilot-website`, Next.js): never push or deploy it without approval.
- Infra: AWS ECS (ap-south-1). Push/merge to `develop` auto-deploys STAGING and runs `migrate --force`. Production only by manual `workflow_dispatch`.

## Authoritative specs
`docs/billing/BILLING_POLICY_CONTRACT_V1.md`, `docs/billing/PRELAUNCH_QA_MATRIX.md`, `docs/engineering/FINANCIAL_INVARIANTS.md`, `docs/engineering/DEFINITION_OF_DONE.md`, `docs/engineering/ENGINEERING_WORKFLOW.md`, `00_README.md`..`04_*.md` at repo root. The founder's stated policy beats any doc; never invent commercial policy — raise it as an open question.

## Agents (`.claude/agents/`)
Smallest team that fits; max 2–3 concurrent. Writers get isolated worktrees and exclusive file ownership; reviewers (security, code-reviewer, architect, product-manager, devops) are read-only. Details: `ENGINEERING_WORKFLOW.md`. If agent delegation is unavailable, run the roles sequentially and say so.

## Billing / financial safeguards (never weaken)
Plan versions and subscription periods are immutable; payments verified manually by a different SuperAdmin; idempotency keys, `lock_version`, lock order business → subscription; no proration, no automatic refunds; PAYG/legacy businesses must never be unintentionally restricted; entitlements come from the backend (`EntitlementResolver`), never hardcoded in the frontend; notices stay `observe` with email off until approved.

## Design system
Use existing tokens/components in `frontend/src`. Desktop and 390px, keyboard/focus, AA contrast. UI is accepted only after the real flow is exercised in a browser, not because a screenshot exists.

## Testing
- Backend: `php artisan test` from `backend/` with a clean env (CI-like `.env`: example + APP_KEY; no local monthly-flag overrides). Focused tests for every behaviour change.
- Frontend: from `frontend/` run `npx tsc --noEmit` and `npx vitest run` (tests use cwd-relative paths).
- PostgreSQL race tests (`backend/tests/PostgresConcurrency`) run only in CI; reuse that harness.
- Statuses: PASS / FAIL / BLOCKED / NOT RUN / justified N/A. Never weaken or delete an assertion. A green CI is not acceptance, and CI from an older commit is not final.

## Security
Cookie sessions need `X-Requested-With` on state-changing requests; credentialed CORS allow-list only. Review tenant isolation, IDOR, tampering and injection on every billing/auth change. Security testing only on disposable local or explicitly authorised staging environments; never production.

## Git / PRs
Branch from the verified baseline; one concern per PR; the Laravel/dependency upgrade stays a separate PR. Draft PRs. Plain git from the worktree root. Do not commit secrets, `.env`, or local-only artefacts.

## Production and release
No production access, deploy, activation, or real customer notification without explicit owner approval; approval in one context does not carry to another. Missing AWS/staging/production access is BLOCKED, never PASS. No merge without explicit owner approval.

## Cost
Optimise cost, not quality: prefer the smallest correct change, reuse existing code, targeted tests during work and the full suite once at the end, concise context for agents. Cost never justifies skipping a security or financial-integrity check.

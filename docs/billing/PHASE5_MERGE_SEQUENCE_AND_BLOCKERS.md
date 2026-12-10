# Phase 5 closure: merge sequence and production activation blockers

Status: draft for owner review. SUPERSEDED for the merge route by [CONSOLIDATED_INTEGRATION_PR_EVALUATION.md](CONSOLIDATED_INTEGRATION_PR_EVALUATION.md) (one consolidated PR is recommended; merging to `develop` auto-deploys staging) and [RELEASE_CHECKLIST_MONTHLY_BILLING.md](RELEASE_CHECKLIST_MONTHLY_BILLING.md). Nothing here authorises a merge, a deployment or activating any control.

## 1. Stacked pull requests (checked 2026-12-10, all draft, all mergeable)

| Order | PR | Base ← head | Notes |
|---|---|---|---|
| 1 | #237 | `develop` ← `feat/monthly-billing-phase-1` | Foundation: models, plans, derived state, spec. |
| 2 | #238 | `feat/monthly-billing-phase-1` ← `fix/monthly-phase-1-verification` | Corrective Phase 1 fixes. Its commits are already contained in the Phase 2 branch, so merging it first only keeps history tidy; if it is not merged, close it once #240 lands. |
| 3 | #240 | `feat/monthly-billing-phase-1` ← `feat/monthly-billing-phase-2` | Plan management. **Must not be deployed alone as a complete plan-management release**: its closure fixes are in #242 (spec 25.8). |
| 4 | #242 | `feat/monthly-billing-phase-2` ← `feat/monthly-billing-phase-3` | Invoices, payments, reversal redesign, Phase 2 closure. |
| 5 | #243 | `feat/monthly-billing-phase-3` ← `feat/monthly-billing-phase-4` | Onboarding, transitions, SuperAdmin controls, UI, tenant lifecycle. |
| 6 | Phase 5 PR | `feat/monthly-billing-phase-4` ← `feat/monthly-billing-phase-5` | This closure (step-up, throttle buckets, orphan accounting, docs). |

### Safe procedure
1. Merge strictly in the order above. After each merge GitHub retargets the next PR's base (or retarget it by hand to `develop` once its base branch is merged); do not squash a lower PR in a way that rewrites commits the upper PRs are built on. Use **merge commits** (or rebase the upper branches onto the new `develop` and force-push with lease before merging).
2. After every merge: wait for the four CI jobs (Backend, Backend PostgreSQL financial integration, Frontend, WebUI) on the retargeted PR before merging the next.
3. Merging to `develop` is not deploying. Deploy only after section 2 is complete, and deploy #237 to #243 plus Phase 5 as ONE release, never a prefix of the stack.
4. Migrations are additive; the one-way parts are the immutability triggers. Take a database backup before the first production migration.
5. Every rollout control ships disabled (`onboarding_enabled`, `plan_publication_enabled`, `servicing_enabled`, `transitions_enabled`, `notices_mode=off`). Verify that on the target environment before and after migration.

## 2. Remaining production activation blockers

Mandatory gates (spec 25.7, `PRODUCTION_INVENTORY_CHECKLIST.md`), none of which has been done, because no production access was used:
1. Production inventory of businesses, billing modes, existing subscriptions and add-ons.
2. Historical-order audit (orders, commissions, wallet entries that billing will depend on).
3. Feature-override impact review (legacy `{enabled:0}` overrides behave differently from plan exclusions; documented, not changed).
4. Rollback-readiness: tested restore, `commercial:monthly-rollback-check` run against a production copy.

Owner decisions still open:
5. Retention period for monthly financial records (until decided, nothing financial is deleted automatically or by purge; anonymise is the only closing path).
6. Whether the PAYG ledger joins the retained list (today PAYG tenants without monthly records can still be purged; their append-only commercial-model history rows stay behind and are counted in the purge audit event, see `TENANT_LIFECYCLE_RETENTION.md`).
7. Notification copy, sender and delivery approval (no subscription email is sent; `notices_mode=off`).
8. Payment-instruction text and bank details shown on invoices.
9. Merge sequence approval (this document) and the release window.

Known limits that are not blockers but must be accepted: one model change per business per second; a blocked scheduled transition on a lapsed subscription needs operator action; screen-reader, zoom and forced-colours testing not done; the lock-order recorder does not model foreign-key key-share locks; the two group-level throttles on public auth and public order routes still share a per-IP counter.

## 3. What Phase 5 changed (summary)
- Destructive tenant actions (purge, anonymise; dry runs excluded) require a fresh single-use authenticator or recovery code (`totp_code`). Refusals are recorded in the append-only lifecycle trail; ten wrong codes lock the step-up for 15 minutes.
- Billing routes use their own named throttle bucket instead of one counter per user.
- Purging a tenant records how many immutable model-history rows stay behind.
- No code path deletes or updates retained financial records; no scheduled command touches them.

## 4. Dependency review (2026-12-10, read-only git checks)
- Chain: `phase-1 ⊂ phase-2 ⊂ phase-3 ⊂ phase-4 ⊂ phase-5` are strict ancestors of each other, so each PR contains exactly the next layer and nothing is missing from a prefix merge. `develop` has not moved since `phase-1` was cut (0 commits ahead), and a trial merge of the Phase 5 head into `develop` is conflict-free.
- Migrations: three timestamp prefixes (`2026_12_10_000001`, `_12_000001`, `_13_000001`) are shared by two files each; the names differ and Laravel orders by full filename, so this is only cosmetic. No migration is edited after being merged anywhere.
- The only commit order that matters for behaviour is #240 before #242: #240 alone lacks the Phase 2 closure fixes.
- Phase 5 touches `routes/api.php` (throttle bucket names) and the SuperAdmin purge/anonymise contract (`totp_code`): any client other than the bundled dashboard that calls those two endpoints must send the code.

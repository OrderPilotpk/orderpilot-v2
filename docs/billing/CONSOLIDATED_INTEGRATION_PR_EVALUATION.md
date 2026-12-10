# Consolidated integration PR to `develop`: evaluation

Date: 2026-12-10. Read-only checks; nothing merged, no PR retargeted.

## Question
Merge the stacked PRs one by one (#237 → #238 → #240 → #242 → #243 → #245 → Phase 6), or open ONE PR from the top branch (`feat/monthly-billing-phase-6`) into `develop`?

## Verified facts
| Check | Result |
|---|---|
| Ancestry | `phase-1 ⊂ phase-2 ⊂ phase-3 ⊂ phase-4 ⊂ phase-5 ⊂ phase-6`, each an ancestor of the next. `develop` is 0 commits ahead of the base of `phase-1`. The fix branch of #238 is contained in `phase-2`. |
| Size | 636 files, +45,942 / −348, 90 commits since `develop`. |
| Conflicts | Trial merge of the Phase 5 head into `develop` is conflict-free (re-run for Phase 6 before opening the PR). |
| Migrations | 14 new, 0 modified, 0 deleted. All additive (tables, nullable columns, triggers). Three timestamp prefixes are shared by two or three files with different names; Laravel orders by full file name, so this is cosmetic. `down()` of the one-way parts refuses while monthly records exist. |
| Dependencies | One change: `@axe-core/playwright` (dev dependency of the dashboard, lock file updated). No `composer` change, no storefront change. |
| Workflows changed | `ci.yml` (PR branch filter and PostgreSQL test list) and `deploy-backend-aws.yml` (five `PROD_COMMERCIAL_MONTHLY_*` variables, default off, validated by `require_enum`). No deploy trigger was added or changed. |
| CI on a PR to `develop` | `ci.yml` runs on `pull_request` to `main` and `develop` (four jobs). |
| Deploy triggers | **A push/merge to `develop` auto-deploys STAGING** (backend with `migrate --force`, dashboard, storefront). Production deploys are manual (`workflow_dispatch`). |

## Options
**A. Six sequential merges.** Each merge triggers a staging deploy and a migration run (six times, with intermediate states: e.g. #240 alone is explicitly not a complete plan-management release). Each retarget needs a CI re-run. More review checkpoints, but the intermediate states are never meant to run anywhere.

**B. One consolidated PR (`feat/monthly-billing-phase-6` → `develop`), merged with a merge commit.** One CI run on the final tree, one staging deploy, one migration run, and no unsupported intermediate state. The per-phase history is kept (merge commit, not squash), so each phase stays bisectable. The stacked PRs stay as the review record and are closed with a link, not merged.

## Recommendation: B, with these conditions
1. Open the consolidated PR as DRAFT to `develop`; the owner decides when to mark it ready.
2. Merge commit only (no squash, no rebase): squashing would hide the per-phase structure and rewrite what the stacked PRs reference.
3. Before merging: staging backup, section 1 of [RELEASE_CHECKLIST_MONTHLY_BILLING.md](RELEASE_CHECKLIST_MONTHLY_BILLING.md), CI green on the PR head, and a fresh conflict check against `develop`.
4. The merge deploys staging automatically with every monthly control off (staging passes none). Expect the staging migration to take the new triggers; that is the intended outcome and the reason for the backup.
5. After the merge close #237, #238, #240, #242, #243, #245 with a comment pointing to the consolidated PR; delete nothing until the release is verified.
6. Production stays a separate, manual, owner-started step (checklist sections 2–5).

## Not done
No PR was opened or retargeted, nothing was merged, no workflow was changed to make the new switches deployable (listed as a blocker in the release checklist).

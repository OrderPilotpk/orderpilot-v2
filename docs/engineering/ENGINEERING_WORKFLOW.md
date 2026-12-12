# Engineering workflow and agent team

The Engineering Lead (main session) coordinates ten project subagents defined in `.claude/agents/`.

| Agent | Mode | Use for |
|---|---|---|
| product-manager | read-only | specs, acceptance criteria, policy vs. open question |
| system-architect | read-only | KEEP/SIMPLIFY/CONSOLIDATE/REMOVE/DEFER assessments, state design |
| ui-ux-designer | read-only (+ browser) | hierarchy, states, responsive, accessibility |
| backend-engineer | writes backend files | Laravel implementation and tests |
| frontend-engineer | writes frontend files | React/Next implementation and tests |
| database-engineer | writes migrations/tests | schema, locking, idempotency, concurrency |
| security-engineer | read-only | independent attack-based review |
| sqa-lead | writes tests/docs | independent verification and the QA matrix |
| devops-release | read-only | CI/CD, environments, backups, release gates |
| code-reviewer | read-only | independent diff review |

## Selection and delegation
- Smallest team that covers the risk: a small fix needs one engineer plus a targeted check; a financial change adds database + security + reviewer.
- At most 2–3 specialists run concurrently. Concurrent writers use separate git worktrees and own disjoint files; no two agents edit the same file.
- Reviewers never modify files and never review their own work. The implementer's claims are not evidence.
- Give each agent a concise brief: goal, files, constraints, what is already ruled out, the expected report. Do not paste the whole history.
- Cost control: targeted tests while iterating, the full suite once on the final commit, no repeated re-discovery. Cost never removes a security or financial-integrity check.
- If agent delegation is unavailable (for example new agent files are not yet loaded in the running session), the Lead performs the roles sequentially and reports that limitation.

## Flow
Reconcile baseline → product policy (approved vs. open) → architecture assessment → UI definition → implement (backend/frontend in parallel when disjoint) → SQA + security → database review → code review → fix → final regression → draft PR → owner approval → staging gate → production gate (only when authorised).

See `DEFINITION_OF_DONE.md` for acceptance criteria.

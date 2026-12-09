# Production inventory: execution checklist (owner-run)

Status: prepared, **not executed**. No production query has been run by development. The inventory and the historical-order audit
must pass **before any monthly customer is activated in production** (production-enablement gate). Local implementation proceeds on
disposable databases only.

Script: `docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql` (read-only, counts only, one `BEGIN READ ONLY` transaction that is
rolled back, per-query exception blocks).

## SQL safety and compatibility (verified)
- Re-validated against the schema migrated through **Phase 3** (all migrations up to `2026_12_11_000002`) on a disposable
  PostgreSQL 16: `INVENTORY_SUMMARY|ok=45|errors=0` (empty data, so this proves syntax and schema compatibility, not data results).
- Command: `bash backend/scripts/disposable-pg-test.sh --exec bash scripts/validate-inventory-sql.sh` (refuses to run outside a
  disposable container).
- Read-only by construction: `BEGIN READ ONLY`, `statement_timeout 60s`, `lock_timeout 2s`, no DDL/DML, always `ROLLBACK`.
- No customer-identifying or free-text columns are selected; money appears only as an aggregate (weekly receivables).
- Note: Q8.2 lists Phase 3 tables as "must NOT exist yet". Run the inventory **before** the Phase 1-3 releases (the expected
  pre-release state: none of those tables exist). After a release the list simply reports which exist.

## Steps for the operator
1. Use a read-only database role on a read replica or restored snapshot (never application write credentials).
2. `psql "$READONLY_DATABASE_URL" -X -q -v ON_ERROR_STOP=1 -f docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql 2>&1 | grep '^NOTICE:  INVENTORY' > inventory.txt`
3. Confirm the last line is `INVENTORY_SUMMARY|ok=<n>|errors=0`. Any `INVENTORY_ERROR` line or a missing summary = incomplete: stop and share it.
4. Share `inventory.txt` (counts only) with development.

## Pass criteria (all required before activating any monthly customer)
| Query | Expectation |
|---|---|
| Q5.5, Q5.5b, Q5.5c | all `0` (no order is both wallet-billed and statement-billed) |
| Q5.6 | `0`, or each case reviewed and explained |
| Q5.7 | understood (reconcile backstop work), no unexplained backlog |
| Q5.8 | `0`, or reviewed (history edge, rule c) |
| Q5.2 | in-progress orders per model are known; none block the planned switch |
| Q4.1 | no negative balance or negative available for any restaurant to be switched |
| Q4.4 | no unresolved finance incident for any restaurant to be switched |
| Q6.1 / Q6.2 | every feature override is understood; compare with `docs/billing/PHASE2_OVERRIDE_IMPACT.md` (overrides that start restricting once a restaurant is monthly) |
| Q7.3 | `0` duplicated reference keys |
| Q8.1 | the `restaurant_orders` columns exist as expected |
| Q8.3 | row counts accepted for the migration lock-risk estimate |

## Historical-order audit (separate sign-off)
Q5.1-Q5.10 together prove every historical order resolves to exactly one commercial model (reservation => payg, statement item =>
legacy weekly, otherwise the model at creation time). Sign-off records: date, operator, summary line, the values above, decision.

## After the owner shares results
Development reviews, adds any needed drill-down (own approval, opaque ids only) and records the sign-off in the rollout log. No
monthly customer is activated, no billing-model is switched in production, and no rollout control is enabled until sign-off.

# Legacy weekly billing — decommission plan (PLAN ONLY, nothing below has been run)

Status: the application code that created, read or changed weekly billing records has been removed on branch
`refactor/remove-legacy-weekly-billing-backend`. **No migration has been written and no table has been dropped.** The tables and
their data are untouched. This document is the plan for the one final, reviewed migration. The owner must review and approve it
before any migration file is created.

Context: nothing is launched, staging holds only test data, there are no real restaurants, and every restaurant is
pay-as-you-go. The `prepaid_*` names in the code are the CURRENT pay-as-you-go wallet and are not part of this plan.

## What the application no longer does (already removed in code)

- Weekly statements: generation, finalisation, PDFs, collections, adjustments, reminders.
- Restaurant "statement payments" (verify / reject / reverse, allocations, proofs).
- The weekly pricing template and weekly policy (`setup/policy`), the `COMMERCIAL_PREPAID_BILLING_ENABLED` rollout gate,
  `commercial:payg-readiness` and `commercial:payg-switch`, and the three weekly scheduler entries.
- Reading `business_billing_modes`: every business is treated as pay-as-you-go.

## Tables the final migration would drop, in dependency order

| # | Table | Why it is safe to drop | Depends on |
|---|---|---|---|
| 1 | `commercial_billing_reminder_events` | weekly reminders only | statements, businesses |
| 2 | `commercial_payment_allocations` | statement payment allocations | `commercial_payments`, statements |
| 3 | `commercial_payment_proofs` | statement payment proofs (wallet top-up proofs live on `wallet_top_ups`) | `commercial_payments` |
| 4 | `commercial_payments` | statement payments (wallet top-ups are a different table) | businesses |
| 5 | `commercial_billing_collections` | collections against statements | statements |
| 6 | `billing_adjustments` | adjustments to statements/entries (self-reference via `reversal_of_id`) | statements, `order_billing_entries` |
| 7 | `business_billing_statement_items` | statement lines | statements, `order_billing_entries` (restrict) |
| 8 | `commercial_statement_documents` | statement PDFs | statements |
| 9 | `business_billing_statements` | weekly statements | businesses |
| 10 | `business_billing_modes` | no longer read or written | businesses |

Foreign keys run from legacy tables to shared tables only. No pay-as-you-go table has a foreign key into any table above
(verified in the inventory). `wallet_transactions` / `wallet_reservations` reference orders by `source_type` + a string
`source_id`, with no foreign key to statements.

## Tables and columns that must be KEPT

`order_billing_entries` (the PAYG commission record), `business_billing_pricing_versions`, `commercial_audit_records`,
`commercial_platform_policy_audits`, `commercial_receiving_accounts`, all `wallet_*`, `payg_pricing_settings`, access-lifecycle,
finance-incident, notification, add-on, WhatsApp and AI-cost tables, `businesses.commercial_billing_status`, and the **AI billing
statements** (`business_ai_billing_statements`, `business_ai_statement_collections`), which are a separate, out-of-scope system.

## Kept for now, to be decided separately

- `commercial_billing_account_controls`: the manual restriction (`is_restricted`, `restricted_at`, `restriction_reason`,
  `restricted_by_id`) is still used by the order intake guard and the SuperAdmin `restriction` route. The legacy column
  `account_limit_minor` (and `currency`) is still read and written by the SuperAdmin `account-limit` routes, which the Finance
  frontend still calls (Account limit & collection protection). Drop those columns only after that screen is removed.
- `commercial_billing_platform_settings`: the weekly policy columns are unused now, but an existing migration
  (`2026_10_04_000014_create_commercial_platform_policy_tables`) references the model class
  `App\Models\CommercialBillingPlatformSetting`, so the model file stays until the migrations are squashed or that reference is
  removed. Dropping the table is possible in the same final migration; the model file must then stay or the old migration must be guarded.

## Before the migration is written

1. Owner approves this table list.
2. Export anything worth keeping from staging (it is test data; an export is optional).
3. Decide whether old migrations that create the dropped tables are kept as history (recommended; the new migration drops them
   after they run) and confirm `PostgresBillingMigrationRollbackTest` still passes against the new migration.
4. Decide the `down()` behaviour. Recreating empty tables is possible from the original migrations; the dropped data is not recoverable.
   Take a database snapshot before running it anywhere that holds data worth keeping.

## Frontend follow-ups that unblock more removal

- Restaurant dashboard still calls `GET /billing/reminders`; the restaurant `BillingUsageSettings` still calls `/billing/statements`,
  `/billing/payments` and `/billing/payments/*`. These endpoints now answer "nothing to pay / retired" (410 for writes). Remove the
  frontend callers, then delete the endpoints.
- SuperAdmin Finance still calls `account-limit` (see above) and `overview` / `businesses/{id}` (kept, with the weekly fields removed).

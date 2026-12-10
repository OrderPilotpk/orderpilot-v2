# Tenant lifecycle, retention and deletion (Phase 4, P4d)

Status: implemented on branch `feat/monthly-phase-4-tenant-security`. Applies to monthly (subscription) restaurants. PAYG and legacy
restaurants without monthly records keep the previous purge behaviour (see "What did not change").

## 1. Policy source and decision

The existing policy is silent on deleting a whole tenant. What it does say, and what this document builds on:

- `BILLING_POLICY_CONTRACT_V1` MR-4: "No financial row is ever deleted by a rollback; corrections are reversals, voids or complimentary periods."
- MR-6 and spec section 9: the database refuses update, delete and truncate of `business_commercial_models`, and the Phase 3 tables
  (`subscription_invoices`, `subscription_periods`, `subscription_payments`, `subscription_status_transitions`, `subscription_refunds`)
  carry delete triggers on SQLite and PostgreSQL. Invoices, payments and receipts are "immutable billing records".
- Spec section 5.9: invoices and receipts are generated from the immutable snapshot; no document is ever recomputed.
- `B2_NOTIFICATION_RETENTION` sets the pattern for any purge: dry-run default, written approval, reviewed command.

**Decision (conservative variant, written here because the policy is silent):**

1. A business that owns any retained financial record is **never hard-deleted by application code**.
2. The supported way to end such a tenant is **close and anonymise**: deactivate, archive, remove or scrub personal and operational data,
   keep the immutable ledger and the invoice/receipt snapshots untouched.
3. A tenant with no retained financial record can still be purged exactly as before, after the same authorisation.
4. Hard deletion of retained financial records is an **offline, documented, owner-approved procedure** (section 6). No code path bypasses
   or weakens the database triggers.

## 2. What counts as a retained financial record

`App\Domain\Business\TenantRetentionService::retainedRecords($businessId)` reports, per business, rows in:

| Table | Why retained |
| --- | --- |
| `business_subscriptions` | the contract the invoices refer to |
| `subscription_periods` | coverage actually paid for (access evidence) |
| `subscription_invoices` | immutable invoice and plan snapshot |
| `subscription_payments` | payment facts, proof reference, receipt source |
| `subscription_payment_exceptions` | reconciliation decisions |
| `subscription_refunds` | refund ledger |
| `subscription_status_transitions` | append-only lifecycle history |
| `business_feature_grants` | audit of complimentary access (reason, expiry, actor) |
| `business_commercial_models` with `model = monthly_subscription` | proof the tenant was ever monthly |

`business_commercial_models` rows of PAYG or legacy tenants do **not** block a purge (see findings: they have no foreign key and remain as
orphans after a purge, as before). The list is `TenantRetentionService::RETAINED_TABLES`; a test fails when a table that refuses deletes
and carries `business_id` is not in it (SQLite and PostgreSQL), so a future immutable table cannot be forgotten.

PAYG financial tables (wallet, top-ups, statements, commercial payments) are not in this list: their deletion on purge predates Phase 4
and is governed by the existing wallet rule (`BUSINESS_PURGE_WALLET_NOT_EMPTY` / `force`). Bringing the PAYG ledger under the same
retention rule is an open owner decision (section 7).

## 3. Close and anonymise

`POST /api/v1/superadmin/businesses/{id}/anonymise` (SuperAdmin + 2FA through `EnsureSuperAdmin`, `throttle:10,1`).

Body: `reason` (required, 10-500 chars), `dry_run` (optional boolean), `confirm_name` (the exact business name, required unless `dry_run`).

- `dry_run: true` returns what would be retained, removed and scrubbed and changes nothing (the call is itself audited as `dry_run_anonymise`).
- Real run, in one transaction:
  - every member's API tokens are revoked and the memberships are switched off (rows stay so ledger references remain valid);
  - removed: `messages`, `conversations`, `whatsapp_gateway_events`, `whatsapp_session_secrets`, `whatsapp_connections`, `knowledge_chunks`,
    `knowledge_faqs`, `knowledge_sources`, `business_ai_credentials`, `menu_import_logs`, `menu_flyers`, carts and cart items;
  - scrubbed in place: customers (name, phone replaced by `anon-<id>`, address, notes, email, JID), orders (delivery address, notes, tracking
    tokens) - the rows stay because orders may back PAYG billing entries and are not personal on their own;
  - users who belong to no other business: name, email (`removed-<id>@anonymised.invalid`), phone, avatar, password, 2FA secret cleared;
    users shared with another business are not touched except for losing this membership;
  - the business row: name, phone, payment settings scrubbed, `is_active = false`, `approval_status = archived`, soft-deleted,
    `metadata.anonymised_at` set;
  - files (voice notes, flyers, knowledge files, WhatsApp session directory) are removed **after** the commit.
- Never touched: every table in section 2, invoice and receipt snapshots, payment proof files, `commercial_audit_records`.
- Idempotent: a second call returns `already_anonymised: true` and changes nothing.
- A later purge of the same business stays refused (409).

## 4. Purge

`DELETE /api/v1/superadmin/businesses/{id}/purge` (SuperAdmin + 2FA, `throttle:10,1`). Contract change: `reason` is now **required**
(10-500 chars); `dry_run` is supported; `force` keeps its wallet meaning.

- Business with retained records: `409 BUSINESS_PURGE_RETAINED_FINANCIAL_RECORDS` with `details.retained_records` (table => rows). Nothing is
  touched, not even with `force`. The refusal is audited (`purge_refused`).
- Business without retained records: unchanged behaviour (wallet check, transaction, files after commit), plus an audit row.

`php artisan business:purge-all` (environment and typed-confirmation guards unchanged):

- Evaluates **every** business before touching anything. If any has retained records it prints each business and its table counts, exits **1**
  and deletes nothing. `--skip-retained` purges only the clean tenants (exit 0) and lists the skipped ones.
- `--dry-run` lists what would be purged and what is refused, changes nothing (exit 1 when something would be refused).
- Each business is purged in its own transaction and files are removed after commit, so a database refusal can no longer leave a half-deleted
  tenant. A failed business is reported, left intact, and the run exits 1.
- `--reason=` is optional for the command (recorded as `cli business:purge-all` when omitted); the operator is already authorised by
  server access, the production switch and the typed confirmation.

## 5. Authorisation and audit

- Both endpoints sit behind `auth:sanctum` + `EnsureSuperAdmin` (SuperAdmin flag and a confirmed authenticator while
  `SUPERADMIN_2FA_REQUIRED` is on). Phase 5: every non-dry-run purge and anonymise also needs a **fresh single-use authenticator
  (or recovery) code** in `totp_code`; the code's TOTP step is recorded so it cannot be replayed. Errors: `TWO_FACTOR_SETUP_REQUIRED`
  (403, no 2FA on the account), `STEP_UP_REQUIRED`, `STEP_UP_INVALID` (403), `STEP_UP_LOCKED` (429, ten wrong codes in 15 minutes). Each
  refusal is written to `tenant_lifecycle_events` (`purge_step_up_refused` / `anonymise_step_up_refused`).
- Audit table `tenant_lifecycle_events` (migration `2026_12_13_000001`): append-only by database trigger (SQLite and PostgreSQL), **no foreign
  key to businesses** so a purge cannot delete its own trail, stores actor, reason, action, outcome and counts, and only a SHA-256 of the
  business name (no personal data). Actions: `anonymise`, `purge`, `purge_refused`, `dry_run_anonymise`, `dry_run_purge`.
- `commercial_audit_records` is cascade-deleted with a purged business (unchanged); that is why a business with commercial history cannot be purged.
- Related fix in the same workstream: a SuperAdmin without a confirmed authenticator could use any **tenant** route (member and role checks
  bypass SuperAdmins) because only the SuperAdmin area enforced 2FA. `EnsureBusinessMember` and `EnsureBusinessRole` now refuse such a
  SuperAdmin with `TWO_FACTOR_SETUP_REQUIRED` when the policy is on.

## 6. Exceptional hard deletion of financial records (offline procedure, not code)

Needed only for a court order, a data-protection erasure that overrides the retention period, or a corrupted test tenant in production.

1. Written approval by the owner and the person responsible for data protection, naming the business id, the tables and the legal basis.
2. Anonymise the tenant first (section 3) so personal data is already gone.
3. Take and verify a database backup; export the rows to be deleted to an encrypted, access-controlled archive when the legal basis allows.
4. Perform the deletion by a DBA in a maintenance window, in one transaction, by the database owner role:
   `ALTER TABLE ... DISABLE TRIGGER` (PostgreSQL) for exactly the guard triggers of the tables involved, delete in foreign-key order
   (`subscription_refunds`, `subscription_payment_exceptions`, `subscription_periods`, `subscription_payments`,
   `subscription_status_transitions`, `subscription_invoices`, `business_feature_grants`, `business_subscriptions`), re-enable the triggers,
   verify `SELECT ... FROM pg_trigger` shows them enabled, and only then commit. Never run it from the application role.
5. Insert one `tenant_lifecycle_events` row by hand (`action = purge`, outcome `completed`, reason referencing the approval ticket).
6. Record the ticket, the row counts removed and the verification output. Invoice numbers are sequential: record the numbers that no longer exist.

The application ships no command, endpoint, feature flag or environment switch for this, deliberately.

## 7. Open items for the owner

- Retention period for monthly financial records (no number is encoded; "retain until the offline procedure runs"). Needs legal input.
- PAYG ledgers (Phase 6): `TenantRetentionService::PAYG_LEDGER_TABLES` (wallet transactions, top-ups, per-order billing entries, payments, allocations, statement documents, collections) are retained exactly like the monthly records: a tenant with any of them cannot be purged (409, `force` does not override) and is closed with anonymise, which keeps them. This is enforced in code only; unlike the monthly tables they have no database delete trigger (open owner decision).
- Orphaned `business_commercial_models` rows after purging a PAYG tenant (no foreign key). Resolved in Phase 5 without touching the
  immutability trigger: the rows stay (append-only), and the `purge` lifecycle event records `orphaned_model_history_rows` so they are
  accounted for. Removing them is part of the offline retention procedure, not of code.

## 8. How to extend and verify

- New immutable table with `business_id`: add it to `TenantRetentionService::RETAINED_TABLES`. `TenantRetentionTest::test_every_delete_guarded_business_table_is_registered_as_retained`
  (SQLite) and `PostgresMonthlyTenantLifecycleTest::test_every_delete_guarded_business_table_is_registered_as_retained_on_postgresql` fail otherwise.
- New monthly route: see the class comment of `tests/Feature/MonthlyPhase4/TenantSecurity/MonthlyRouteSecurityTest.php`; unclassified monthly
  routes fail `test_every_monthly_route_has_a_security_rule_and_the_expected_middleware`.
- Tests: `php artisan test tests/Feature/MonthlyPhase4 tests/Feature/PurgeSafetyTest.php`; PostgreSQL:
  `bash scripts/disposable-pg-test.sh phpunit.pgsql.xml --filter PostgresMonthlyTenantLifecycleTest`.

## 9. What did not change

PAYG and legacy tenants without monthly records are purged exactly as before (wallet rule, transaction, files after commit); the only new
requirements are the `reason` field and the audit row. Database triggers are untouched.

# Database architecture (read-only audit)

Scope: roadmap phase 3 (database and data integrity). Static review of `backend/database/migrations` (112 files, 96 `Schema::create` calls),
the models and the services that write to the money, order, wallet and table-session tables. Worktree `orderpilot-eng-wt`, develop at `49fe704d`.
Nothing was executed: no server, test, build, Docker or database access. Test results quoted are the ones supplied for this audit.

Legend: IMPLEMENTED = present in code and covered by a test I located. PARTIAL = present but with a gap. MISSING = absent. UNVERIFIED = cannot be
shown from the repository.

## 1. Engine and conventions

| Item | Finding |
|---|---|
| Engines | PostgreSQL in staging and production, sqlite locally and in the default PHPUnit run. Migrations branch on driver in a few places (pgvector, `users_email_lower_unique`, advisory locks in `ReferenceClaimLock`). `lockForUpdate()` is a no-op on sqlite, so every row-lock based guarantee below is proven only by the PostgreSQL suites (`tests/PostgresConcurrency`, `tests/PostgresFinancialCycle`). |
| Primary keys | UUID strings on every business table (`HasUuid` / `BelongsToBusiness` assign `Str::uuid()` in the `creating` hook). Exceptions: framework tables (`jobs`, `failed_jobs`, `sessions`, `cache`). `restaurant_order_sequences` and `business_wallets` use `business_id` as the natural one-row-per-tenant key (`restaurant_order_sequences.business_id` is the PK; `business_wallets.business_id` is UNIQUE). |
| Money in minor units | All commercial billing, wallet, top-up, add-on and fee columns are integer paisa (`bigInteger` / `unsignedBigInteger`). Order, cart, menu and customer-spend amounts are `decimal(x,2)` rupees. The bridge is `CommercialMoney::toMinor()` (string parse, round half up on the third decimal) and `multiplyBasisPoints()` (integer arithmetic, round half up). No float is used inside the commission calculation. Floats are used when orders are assembled (see section 5). |
| Timestamps | Laravel `timestamps()` = `timestamp(0) without time zone`. `APP_TIMEZONE` defaults to `UTC` (`config/app.php:80`), so storage is UTC. Business-local logic converts explicitly: order list filter (`RestaurantOrderController.php:80-86`), analytics windows (`AnalyticsController.php:37-109`), operating hours (`BusinessOperatingHoursService.php`, default `Asia/Karachi`). IMPLEMENTED. |
| Enum-like columns | Every status/type column is a free `string`. There is no database enum and no CHECK constraint anywhere in the migrations (searched for `CHECK`, `check(`): MISSING. Validity is enforced only by PHP constants and guards. |
| Soft deletes | Only `businesses` (migration `2026_09_20_130000`) and `conversations` / `messages` (`2026_09_27_010000`). Menu items, deals, customers, orders are hard-deleted when deleted at all. |
| Tenant column | `business_id` is present on every tenant table I inspected. Child tables without it rely on the parent FK: `restaurant_order_items`, `cart_items`, `menu_deal_items`, `ai_tool_calls`, `business_ai_statement_collections` (the purge code has to delete these by sub-query, `SuperAdminController.php:927-975`). The Eloquent tenant scope (`BelongsToBusiness`) filters only when `CurrentBusinessResolver::id()` is set (fail-open when it is not; see BIZ-005). There is no row-level security. |

## 2. Tables by domain

Names are exactly as created by the migrations.

| Domain | Tables |
|---|---|
| Identity and tenancy | `users`, `password_reset_tokens`, `sessions`, `personal_access_tokens`, `businesses` (soft delete), `business_members`, `business_hours`, `business_storefront_domains`, `kitchen_stations` |
| Customers and conversations | `customers`, `conversations`, `messages` (soft delete), `whatsapp_connections`, `whatsapp_session_secrets`, `whatsapp_gateway_events` |
| Catalogue | `menu_categories`, `menu_items`, `menu_item_variants`, `menu_item_add_ons`, `menu_deals`, `menu_deal_items`, `menu_deal_groups`, `menu_flyers`, `menu_import_logs` |
| Cart and orders | `carts`, `cart_items`, `restaurant_orders`, `restaurant_order_items`, `restaurant_order_sequences`, `restaurant_order_status_events`, `restaurant_order_change_requests` |
| Dine-in | `restaurant_table_sessions`, `restaurant_table_service_requests` |
| Prepaid wallet (money) | `business_wallets`, `wallet_reservations`, `wallet_transactions`, `wallet_topups`, `business_billing_modes`, `payg_pricing_settings`, `addon_catalog_versions`, `business_addon_purchases` |
| Commission and fee records (money) | `business_billing_pricing_versions`, `order_billing_entries`, `commercial_audit_records`, `billing_adjustments`, `commercial_finance_incidents` |
| Legacy weekly billing (money, retired UI, code still live) | `business_billing_statements`, `business_billing_statement_items`, `commercial_payments`, `commercial_payment_allocations`, `commercial_payment_proofs`, `commercial_billing_collections`, `commercial_receiving_accounts`, `commercial_statement_documents`, `commercial_billing_reminder_events`, `commercial_billing_account_controls`, `commercial_billing_platform_settings`, `commercial_platform_policy_audits` |
| Access lifecycle and notices | `business_commercial_access_states`, `business_commercial_access_transitions`, `commercial_notification_events`, `commercial_notification_deliveries`, `business_incidents` |
| AI cost accounting | `ai_models`, `ai_model_pricing_versions`, `ai_provider_calls`, `ai_provider_invoice_records`, `fx_rate_snapshots`, `business_ai_settings`, `business_ai_credentials`, `business_ai_billing_settings`, `business_ai_budget_entries`, `business_ai_spend_reservations`, `business_ai_billing_events`, `business_ai_statement_sequences`, `business_ai_billing_statements`, `business_ai_statement_collections`, `ai_configuration_audits`, `ai_runs`, `ai_tool_calls` |
| WhatsApp metering | `whatsapp_message_billing_events`, `whatsapp_number_billing_owners`, `whatsapp_rate_versions` |
| Knowledge / RAG | `knowledge_sources`, `knowledge_faqs`, `knowledge_chunks` (pgvector columns, PostgreSQL only) |
| Agent | `agent_transactions`, `agent_confirmation_requests` |
| Platform | `plans`, `subscriptions` (legacy), `system_settings`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` |

## 3. Money, order, wallet and session tables: constraint inventory

### 3.1 Wallet (`2026_11_09_000001_create_prepaid_wallet_tables.php`, `2026_11_10_000001_create_wallet_topups_table.php`)

| Table | PK | FK | Unique constraints | Check | Notes |
|---|---|---|---|---|---|
| `business_wallets` | `id` uuid | none (`business_id` is a bare uuid column) | `business_id` UNIQUE (one wallet per business) | none | `balance_minor bigint` signed (may go negative after a top-up reversal, by design), `reserved_minor bigint` signed (non-negative only by application check `WALLET_RESERVED_NEGATIVE`, `WalletService.php:395-398`). |
| `wallet_reservations` | `id` | none (`wallet_id`, `business_id`, `pricing_version_id` are indexed uuids, no FK) | `wallet_reservations_source_unique (business_id, source_type, source_id)`: one hold per order | none | `status` string (`active`/`settled`/`released`), `revision`, `amount_minor`. Model blocks edits of closed rows (hook at `WalletReservation.php:42`). |
| `wallet_transactions` | `id` | none | `wallet_tx_idempotency_unique (business_id, idempotency_key)`; `wallet_tx_source_unique (business_id, type, source_type, source_id, revision)`: one credit, one debit, one reservation, one release per source and one adjustment per revision; `wallet_tx_reverses_unique (reverses_transaction_id)`: a transaction is reversed at most once | none | Index `(wallet_id, created_at)`. Immutability is an Eloquent hook only (`WalletTransaction.php:48-54`). |
| `wallet_topups` | `id` | none | `reference_key` UNIQUE nullable (method + normalised reference; set to NULL on rejection so a corrected claim can reuse it); `proof_key` UNIQUE nullable (file sha256); `wallet_topups_idempotency_unique (business_id, idempotency_key)` | none | Index `(status, submitted_at)`, `business_id`. The reference is also serialised across restaurants and across the weekly-payment path by a PostgreSQL advisory lock (`ReferenceClaimLock.php`). |
| `business_billing_modes` | `id` | none | `business_id` UNIQUE | none | A row means prepaid; absence means legacy weekly. One-way. |
| `commercial_audit_records` | `id` | (see `2026_09_30_000007`) | partial unique `commercial_audit_refund_idempotency_unique (business_id, idempotency_key) WHERE action='wallet_commission_refunded'` (`2026_11_14_000002`) | none | Plain SQL, works on PostgreSQL and sqlite. |

Gap: the wallet tables deliberately carry no foreign keys to `businesses`, so a hard purge of a business leaves the ledger behind and an orphan
ledger cannot be told apart from live data except by joining to `businesses` (DB-005, DB-009).

### 3.2 Orders (`2026_09_11_020000_create_phase4_carts_and_orders_tables.php` plus later additions)

| Item | Finding |
|---|---|
| FKs | `business_id` and `customer_id` are `ON DELETE CASCADE`; `conversation_id` `SET NULL`; `table_session_id` `SET NULL` (`2026_10_05_000015`). `order_billing_entries.restaurant_order_id` and `business_id` are `CASCADE`; statement items reference orders and entries with `RESTRICT` (`2026_10_01_000011:23-25`). Consequence: deleting a customer would delete their orders and, by cascade, their fee records (no code path deletes customers today: verified by search, see DB-009). |
| Unique | `(business_id, order_number)`, `(business_id, idempotency_key)` (`2026_09_18_220000`; NULL keys are not constrained, which is correct), `order_billing_entries (business_id, restaurant_order_id)` (one fee record per order). |
| Order numbers | `generateOrderNumber()` (`RestaurantOrderService.php:720-739`) locks the `businesses` row, then the `restaurant_order_sequences` row, and increments. Safe under concurrency on PostgreSQL; the unique constraint is the backstop. The sequence update runs inside the order transaction, so it rolls back with the order (no gaps) and orders of one restaurant are serialised by the business row lock. On sqlite the lock is a no-op (single writer), so collisions would surface as a unique violation rather than a duplicate. |
| Indexes | `(business_id, status, created_at)`, `idempotency_key`, `table_session_id`, status events `(order_id, created_at)` and `(business_id, action, created_at)`. Missing: `(business_id, created_at)` for the default newest-first list without a status filter; any index for text search (see 6). |
| Money columns | `subtotal`, `delivery_fee`, `discount`, `total` `decimal(10,2)`; items `unit_price`, `variant_price_adjustment`, `line_total`, `list_price` (nullable, added `2026_11_26_000002`) `decimal(10,2)`. No CHECK for `total = subtotal + delivery_fee - discount`; the equality is checked only when billing runs (`OrderFinancialReconciliationService.php`). |
| Status columns | `status`, `payment_status`, `payment_method`, `fulfillment_type`, `source` all free strings. DB default `status='pending'` and `payment_method='cod'`; code creates orders as `new`. |

### 3.3 Table sessions and change requests

| Table | Constraint | Finding |
|---|---|---|
| `restaurant_table_sessions` | `UNIQUE (business_id, table_number, active_slot)` with `active_slot` = 1 while active and NULL when closed | One active session per table, enforced by the database (NULLs do not collide). IMPLEMENTED. `acquireForOrder` also locks the business row. Sessions have no expiry (BIZ-004). Token stored both hashed (`session_token_hash`) and reversibly encrypted (`encrypted_session_token`), by design for "recover token". |
| `restaurant_order_change_requests` | `UNIQUE (restaurant_order_id, active_slot)` | One open request per order. IMPLEMENTED. |
| `restaurant_table_service_requests` | FK cascade to session | Open-request uniqueness not checked here. |

### 3.4 Customers and conversations

`customers`: `UNIQUE (business_id, phone)` (`2026_09_26_203000`; re-created because an earlier migration lost it), indexes on `phone`, `whatsapp_jid`. `phone` is nullable
(`2026_09_11_030000`), and NULL phones are not constrained, so a customer known only by a WhatsApp JID/LID has no uniqueness at all (DB-006). `conversations`
have only non-unique indexes `(business_id, customer_id)`, `(business_id, status)`, `(business_id, last_message_at)`, `remote_jid`. `messages` has `UNIQUE (business_id, client_message_id)`
(`2026_09_27_000000`) but only a non-unique index on `(business_id, whatsapp_message_id)`; `whatsapp_gateway_events` has `UNIQUE (business_id, event_id)`.

## 4. Money-column map

| Column(s) | Type | Unit | Rounding path |
|---|---|---|---|
| `business_wallets.balance_minor`, `reserved_minor` | bigint signed | paisa | integer only |
| `wallet_transactions.amount_minor`, `*_delta_minor`, `*_after_minor`; `wallet_reservations.amount_minor`, `settled_amount_minor`; `wallet_topups.amount_minor`, `minimum_applied_minor` | bigint | paisa | integer only |
| `order_billing_entries.order_value_minor`, `eligible_value_minor`, `fee_amount_minor`; pricing `minimum_fee_minor`, `maximum_fee_minor` | unsigned bigint | paisa | decimal string -> `toMinor` (half up on 3rd decimal) -> `multiplyBasisPoints` half up |
| `business_billing_pricing_versions.rate_basis_points` | unsigned int | basis points | integer |
| `business_billing_statements.*_minor`, `commercial_payments.amount_minor`, `billing_adjustments.amount_minor` | (un)signed bigint | paisa | integer (legacy weekly) |
| `payg_pricing_settings.max_fee_minor`, `minimum_topup_minor`; `addon_catalog_versions.price_minor`; `business_addon_purchases.amount_minor` | bigint | paisa | integer |
| `restaurant_orders.subtotal/delivery_fee/discount/total`; `restaurant_order_items.unit_price/line_total/list_price/variant_price_adjustment`; carts and cart items | decimal(10,2) | rupees | PHP `float` arithmetic during assembly, then rounded by the database cast; read back for billing as the raw string |
| `menu_items.price`, `menu_item_variants.price_override`, `menu_item_add_ons.price`, `menu_deals.price`, `original_price` | decimal(10,2) | rupees | as above |
| `customers.total_spend` | decimal(12,2) | rupees | `round((float) sum, 2)` (`CustomerMetricsService.php`) |
| `plans.price_monthly`, `price_yearly`, `subscriptions.amount` | decimal(10,2) | rupees | legacy |
| `ai_*` USD amounts, `fx_rate_snapshots`, `whatsapp_rate_versions.rate`, `ai_provider_invoice_records.invoiced_amount_usd` | decimal(24,12) and bigint micro-units | USD | AI accounting, other auditors |

Every float-to-decimal path I found is in order assembly (`StorefrontController.php:560-575, 655-660, 1175-1180`; `RestaurantOrderService.php:514-565`). Inputs are two-decimal
values, so float error stays far below half a paisa and the stored values equal the exact decimal products. The billing side never uses floats, and
`OrderFinancialReconciliationService` (items equal subtotal, `subtotal + delivery - discount = total`, exact in minor units) would refuse a mismatch. I could not make a concrete mismatch from
two-decimal inputs; the risk is residual (BIZ-001).

## 5. Index inventory against the hot queries

| Query (file:line) | Index available | Verdict |
|---|---|---|
| Orders list by business, newest first, optional status (`RestaurantOrderController.php:58-113`) | `(business_id, status, created_at)` | Good with a status filter; without one PostgreSQL sorts all of the tenant's orders. Add `(business_id, created_at)`. The no-parameter path has no LIMIT at all (DB-001). |
| Orders search `order_number LIKE %x%`, `delivery_address LIKE`, customer name/phone `LIKE` (`:69-77`) | none usable | Sequential scan, case-sensitive on PostgreSQL (DB-004). |
| Customers list `ORDER BY last_active_at DESC` plus `LIKE` search and `is_test` filter (`CustomerService.php:15-60`) | `(business_id, phone)` unique, `phone`, `whatsapp_jid` | No index for the sort key or the search; fine at launch scale, degrades with volume (DB-004). |
| Conversation list | `(business_id, status)`, `(business_id, last_message_at)`, pinned/archived indexes | Adequate. |
| Wallet ledger list per wallet | `(wallet_id, created_at)` | Good. |
| Billing entries per business/status | `(business_id, billing_status, created_at)`, `(business_id, exclusion_reason)` | Good. |
| Open table sessions | `(business_id, table_number, status)` and the unique key | Good. |
| `messages:scrub-old` (`whereNull('metadata->retention_scrubbed')` older than cutoff) | `(business_id, deleted_at)` etc. | Daily full scan of old messages, capped at 20 000 rows per run; will lag behind on a large table (DB-011). |
| Active reservation sum per wallet (`mismatchedBusinessIds`, `PrepaidAdminReadService.php:312-330`) | `wallet_reservations.wallet_id`, no `(wallet_id, status)` | Aggregate over the whole table; fine now. |

## 6. Migration review

| Risk | Detail | Verdict |
|---|---|---|
| Destructive `up()` | No `up()` drops a table or a data column. `2026_09_27_000000` drops two non-unique indexes and replaces them with unique ones; `2026_09_29_000002` swaps one FK from cascade to restrict. | Low |
| Destructive `down()` | Many `down()` methods `dropColumn` / `dropIfExists` (97 files mention a drop). The rollback runbook forbids `migrate:rollback` in production. `PostgresBillingMigrationRollbackTest` proves the billing migrations roll back and re-apply without touching existing data. | Acceptable |
| Locks on large tables | Unique and plain index creation on `messages`, `customers`, `restaurant_orders` is not `CONCURRENTLY` and there is no `lock_timeout`. Harmless on a near-empty launch database, a write stall on a large one (DB-008). New migrations in the last two weeks are additive (new tables, nullable columns), including the two of 2026-11-26. | Low now |
| Backfills in migrations | `2026_09_21_230000` (order sequences from existing order numbers), `2026_09_26_200000` (null out delivery addresses copied from notes), `2026_09_26_202000` (recalculates every customer through `CustomerMetricsService` in chunks of 100) and `2026_10_05_000001` (UPDATE `knowledge_chunks`). `2026_09_26_202000` depends on application code, so a later change to that service or the `Customer` model can break a fresh install (DB-008). |
| Ordering / date conflicts | Two files share the prefix `2026_09_15_000000` (`add_ai_details_to_menu_items_table`, `add_is_superadmin_to_users_table`); ordering is deterministic by full filename and they touch different tables. No conflict found. The restore drill document says 109 migrations and 97 tables; the repository has 112 files today, so the drill must be re-run after the last three additions. |
| sqlite vs PostgreSQL | `->change()` on `customers.phone` and `restaurant_order_items.menu_item_id` rebuilds the table on sqlite and alters in place on PostgreSQL; `Schema::hasIndex` guards; `CREATE EXTENSION vector` and vector columns are guarded by driver. Partial unique index and `users_email_lower_unique` use plain SQL valid on both. Advisory locks and `FOR UPDATE` exist only on PostgreSQL. | Known divergence, covered by the PostgreSQL suites |
| Rollback safety of the newest migrations | `2026_11_26_000001` and `000002` only add nullable columns; `down()` drops exactly those. | Good |

## 7. Backups and restore (what the repository proves)

| Claim | Evidence | Status |
|---|---|---|
| Logical dump and restore of a seeded database is faithful | `docs/launch/BACKUP_RESTORE_DRILL.md`, run on 2026-11-24 against a throw-away PostgreSQL 16 container: 97 tables, 635 indexes/constraints, row checksums and money totals identical, a 1 paisa self-test detected | IMPLEMENTED (tooling only, 109 migrations) |
| Production RDS automated backups, retention, encryption | No infrastructure-as-code for the database exists (`infra/aws/ecs` holds three task definitions only). The launch checklist lists "automated backups and PITR on" as Blocker, status "Needs owner" (`docs/launch/LAUNCH_READINESS_CHECKLIST.md:26`) | UNVERIFIED |
| Point-in-time recovery | Same checklist line; the drill document states PITR is not proven | UNVERIFIED |
| A restore of the real database was ever demonstrated | The "Record of the real drill" table in the document is blank; checklist line 27 says "Not started" | MISSING. Do not claim it was done. |
| Recovery of files (receipts, proofs, logos in object storage), queues, secrets, WhatsApp sessions | Declared out of scope by the drill document | UNVERIFIED |
| Rollback of a bad migration | Runbook: forward fix or restore only; restore time "[OWNER TO CONFIRM]" | PARTIAL |

-- ============================================================================================================================
-- OrderPilot Monthly Billing: READ-ONLY production inventory (PostgreSQL 14+)
--
-- STATUS: validated against the migrated schema of a DISPOSABLE PostgreSQL 16 database (see "Validation" below). It has NOT been run
-- against any shared or production database and must not be, until the owner approves running it separately.
-- Companion of docs/superpowers/specs/2026-12-09-monthly-billing-design.md.
--
-- RULES
--   * Counts only (and opaque ids nowhere). No names, phones, e-mails, addresses, free text, message text or per-customer amounts are
--     selected: no column of a customer-identifying or free-text kind appears in any query below. Aggregated money totals appear only
--     where a decision needs them (weekly receivables), never per restaurant.
--   * Every statement is read-only. The script runs in ONE `BEGIN READ ONLY` transaction that is rolled back, with timeouts.
--   * Run as a read-only database role, preferably on a read replica or a restored snapshot, never with the application's write
--     credentials. Development does not need production access: the owner runs this and shares the output.
--
-- ERROR HANDLING (why this is not a plain list of SELECTs)
--   In PostgreSQL a failed statement ABORTS the whole transaction ("current transaction is aborted, commands ignored"), and psql's
--   ON_ERROR_STOP=0 alone does not help: every later statement would fail too. So each query below runs inside its own PL/pgSQL
--   exception block (an implicit savepoint). A failing query (for example a renamed column) reports ONE error line and the rest still
--   run. Results and errors are printed side by side, one line each:
--       INVENTORY|<id>|<description>|<json array of rows>
--       INVENTORY_ERROR|<id>|<description>|<sqlstate>|<message>
--       INVENTORY_SUMMARY|ok=<n>|errors=<n>
--   The error MESSAGE is the database's own text about the statement (a missing column or table), never row data.
--
-- HOW TO RUN (owner or authorised operator)
--   psql "$READONLY_DATABASE_URL" -X -q -v ON_ERROR_STOP=1 -f docs/billing/MONTHLY_BILLING_PRODUCTION_INVENTORY.sql 2>&1 | grep '^NOTICE:  INVENTORY' > inventory.txt
--   (ON_ERROR_STOP=1 is correct here: the only thing that can stop the script is a failure outside the guarded queries, such as a
--   missing connection or role; guarded queries never raise.) The summary line must be present; if it is missing the run is incomplete.
--
-- VALIDATION (done for this version): run on a disposable pgvector/pgvector:pg16 container after `php artisan migrate:fresh`, through
--   scripts/disposable-pg-test.sh --exec. Result: all queries ok, 0 errors on an empty schema; and a deliberately broken query (a
--   nonexistent column) produced exactly one INVENTORY_ERROR line while every other query still returned.
-- ============================================================================================================================

BEGIN READ ONLY;
SET LOCAL statement_timeout = '60s';
SET LOCAL lock_timeout = '2s';
SET LOCAL idle_in_transaction_session_timeout = '120s';

DO $inventory$
DECLARE
    q        record;
    result   jsonb;
    ok_count integer := 0;
    err_count integer := 0;
BEGIN
    FOR q IN
        SELECT * FROM (VALUES
        -- ------------------------------------------------------------------------------------------------------------------------
        -- 0. Environment facts
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q0.1', 'server version',
         $s$ SELECT version() AS value $s$),
        ('Q0.2', 'btree_gist available (needed only for an optional period-overlap exclusion constraint)',
         $s$ SELECT EXISTS (SELECT 1 FROM pg_available_extensions WHERE name = 'btree_gist') AS available,
                    EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist') AS installed $s$),
        ('Q0.3', 'current timestamp (UTC)',
         $s$ SELECT (now() AT TIME ZONE 'UTC') AS value $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 1. Restaurants and billing modes
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q1.1', 'businesses by approval status and active flag',
         $s$ SELECT approval_status, is_active, count(*) AS n FROM businesses GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q1.2', 'business_billing_modes by mode and source',
         $s$ SELECT mode, source, count(*) AS n FROM business_billing_modes GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q1.3', 'approved restaurants with NO billing-mode row (legacy weekly)',
         $s$ SELECT count(*) AS n FROM businesses b
             WHERE b.approval_status = 'approved' AND NOT EXISTS (SELECT 1 FROM business_billing_modes m WHERE m.business_id = b.id) $s$),
        ('Q1.4', 'approved restaurants by trial state (as of now) and model',
         $s$ SELECT CASE WHEN b.trial_ends_at IS NULL THEN 'no_trial' WHEN b.trial_ends_at > now() THEN 'trial_active' ELSE 'trial_ended' END AS trial_state,
                    CASE WHEN EXISTS (SELECT 1 FROM business_billing_modes m WHERE m.business_id = b.id AND m.mode = 'prepaid_payg') THEN 'payg' ELSE 'legacy_weekly' END AS model,
                    count(*) AS n
             FROM businesses b WHERE b.approval_status = 'approved' GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q1.5', 'orders by test flag (is the system really pre-launch?)',
         $s$ SELECT is_test, count(*) AS n FROM restaurant_orders GROUP BY 1 ORDER BY 1 $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 2. Legacy plans and subscriptions (what the monthly design must not disturb)
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q2.1', 'legacy plans (catalog rows: id, flags and list price only)',
         $s$ SELECT id, is_active, is_public, price_monthly FROM plans ORDER BY id $s$),
        ('Q2.2', 'subscriptions by status, billing cycle and zero/non-zero amount',
         $s$ SELECT status, billing_cycle, (amount > 0) AS has_amount, count(*) AS n FROM subscriptions GROUP BY 1, 2, 3 ORDER BY 1, 2, 3 $s$),
        ('Q2.3', 'subscriptions with amount > 0 (any real money-bearing legacy subscription?)',
         $s$ SELECT count(*) AS n FROM subscriptions WHERE amount > 0 $s$),
        ('Q2.4', 'businesses.requested_plan distribution (plan ids only)',
         $s$ SELECT requested_plan, count(*) AS n FROM businesses GROUP BY 1 ORDER BY 2 DESC $s$),
        ('Q2.5', 'add-on purchases: total and still running',
         $s$ SELECT count(*) AS total, count(*) FILTER (WHERE period_ends_at > now()) AS still_running FROM business_addon_purchases $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 3. Legacy weekly billing records (decide the separate legacy-removal question with facts)
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q3.1', 'weekly statements by status and collection status (with the aggregate outstanding total)',
         $s$ SELECT statement_status, collection_status, count(*) AS n, COALESCE(sum(outstanding_minor), 0) AS outstanding_minor_total
             FROM business_billing_statements GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q3.2', 'statement payments by status',
         $s$ SELECT status, count(*) AS n FROM commercial_payments GROUP BY 1 ORDER BY 1 $s$),
        ('Q3.3', 'order billing entries by status and exclusion reason',
         $s$ SELECT billing_status, exclusion_reason, count(*) AS n FROM order_billing_entries GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q3.4', 'statement items (weekly-billed entries)',
         $s$ SELECT count(*) AS n FROM business_billing_statement_items $s$),
        ('Q3.5', 'pricing versions by billing cycle and source',
         $s$ SELECT billing_cycle, pricing_source, count(*) AS n FROM business_billing_pricing_versions GROUP BY 1, 2 ORDER BY 1, 2 $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 4. Wallets (transition blockers)
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q4.1', 'wallets: count, negative balances, with reserved funds, negative available',
         $s$ SELECT count(*) AS wallets,
                    count(*) FILTER (WHERE balance_minor < 0) AS negative_balance,
                    count(*) FILTER (WHERE reserved_minor > 0) AS with_reserved,
                    count(*) FILTER (WHERE balance_minor - reserved_minor < 0) AS negative_available
             FROM business_wallets $s$),
        ('Q4.2', 'wallet reservations by status',
         $s$ SELECT status, count(*) AS n FROM wallet_reservations GROUP BY 1 ORDER BY 1 $s$),
        ('Q4.3', 'wallet top-ups by status',
         $s$ SELECT status, count(*) AS n FROM wallet_topups GROUP BY 1 ORDER BY 1 $s$),
        ('Q4.4', 'unresolved finance incidents by kind',
         $s$ SELECT kind, count(*) AS n FROM commercial_finance_incidents WHERE resolved_at IS NULL GROUP BY 1 ORDER BY 1 $s$),
        ('Q4.5', 'wallet transaction types by source type (confirms no subscription source exists yet)',
         $s$ SELECT type, source_type, count(*) AS n FROM wallet_transactions GROUP BY 1, 2 ORDER BY 1, 2 $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 5. Orders: historical-order safety (design section 4.2). Every query is a COUNT.
        --    They mirror the resolver's rules: (a) wallet reservation, (b) weekly statement item, (c) the model at creation time.
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q5.1', 'non-test orders by status',
         $s$ SELECT status, count(*) AS n FROM restaurant_orders WHERE is_test = false GROUP BY 1 ORDER BY 1 $s$),
        ('Q5.2', 'in-progress non-test orders per restaurant model (a transition blocker)',
         $s$ SELECT CASE WHEN EXISTS (SELECT 1 FROM business_billing_modes m WHERE m.business_id = o.business_id AND m.mode = 'prepaid_payg') THEN 'payg' ELSE 'legacy_weekly' END AS model,
                    count(*) AS n
             FROM restaurant_orders o
             WHERE o.is_test = false AND o.status NOT IN ('completed', 'cancelled', 'rejected') GROUP BY 1 ORDER BY 1 $s$),
        ('Q5.3', 'non-test orders with a wallet reservation (rule a: payg)',
         $s$ SELECT count(DISTINCT o.id) AS n FROM restaurant_orders o
             JOIN wallet_reservations r ON r.business_id = o.business_id AND r.source_type = 'restaurant_order' AND r.source_id = CAST(o.id AS VARCHAR(64))
             WHERE o.is_test = false $s$),
        ('Q5.4', 'non-test orders whose entry is on a weekly statement (rule b: legacy_weekly)',
         $s$ SELECT count(DISTINCT e.restaurant_order_id) AS n FROM order_billing_entries e
             JOIN business_billing_statement_items i ON i.order_billing_entry_id = e.id
             JOIN restaurant_orders o ON o.id = e.restaurant_order_id WHERE o.is_test = false $s$),
        ('Q5.5', 'AMBIGUOUS orders: a wallet reservation AND a statement item (must be 0)',
         $s$ SELECT count(DISTINCT o.id) AS n FROM restaurant_orders o
             JOIN order_billing_entries e ON e.restaurant_order_id = o.id
             JOIN business_billing_statement_items i ON i.order_billing_entry_id = e.id
             JOIN wallet_reservations r ON r.business_id = o.business_id AND r.source_type = 'restaurant_order' AND r.source_id = CAST(o.id AS VARCHAR(64)) $s$),
        ('Q5.5b', 'AMBIGUOUS orders: a wallet TRANSACTION AND a statement item (must be 0)',
         $s$ SELECT count(DISTINCT o.id) AS n FROM restaurant_orders o
             JOIN order_billing_entries e ON e.restaurant_order_id = o.id
             JOIN business_billing_statement_items i ON i.order_billing_entry_id = e.id
             JOIN wallet_transactions t ON t.business_id = o.business_id AND t.source_type = 'restaurant_order' AND t.source_id = CAST(o.id AS VARCHAR(64)) $s$),
        ('Q5.5c', 'AMBIGUOUS orders: a wallet-collection exclusion AND a statement item on the same order (must be 0)',
         $s$ SELECT count(DISTINCT e.restaurant_order_id) AS n FROM order_billing_entries e
             JOIN business_billing_statement_items i ON i.order_billing_entry_id = e.id
             WHERE e.exclusion_reason IN ('prepaid_source_free', 'wallet_hold_closed', 'wallet_hold_missing') $s$),
        ('Q5.6', 'charged entries with no reservation and no statement item (neither collected nor billed; review)',
         $s$ SELECT count(*) AS n FROM order_billing_entries e
             WHERE e.billing_status = 'charged'
               AND NOT EXISTS (SELECT 1 FROM business_billing_statement_items i WHERE i.order_billing_entry_id = e.id)
               AND NOT EXISTS (SELECT 1 FROM wallet_reservations r WHERE r.business_id = e.business_id AND r.source_type = 'restaurant_order' AND r.source_id = CAST(e.restaurant_order_id AS VARCHAR(64))) $s$),
        ('Q5.7', 'completed non-test orders with no billing entry at all (reconcile backstop work)',
         $s$ SELECT count(*) AS n FROM restaurant_orders o
             WHERE o.is_test = false AND o.status = 'completed' AND NOT EXISTS (SELECT 1 FROM order_billing_entries e WHERE e.restaurant_order_id = o.id) $s$),
        ('Q5.8', 'orders created BEFORE their restaurant''s prepaid row effective_from (history edge: rule c)',
         $s$ SELECT count(*) AS n FROM restaurant_orders o
             JOIN business_billing_modes m ON m.business_id = o.business_id AND m.mode = 'prepaid_payg'
             WHERE o.is_test = false AND o.created_at < m.effective_from $s$),
        ('Q5.9', 'non-test orders by source (channels in real use)',
         $s$ SELECT source, count(*) AS n FROM restaurant_orders WHERE is_test = false GROUP BY 1 ORDER BY 2 DESC $s$),
        ('Q5.10', 'orders already carrying a pin (0 before the Phase 1 release), by value',
         $s$ SELECT commercial_model, count(*) AS n FROM restaurant_orders GROUP BY 1 ORDER BY 1 $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 6. Feature overrides and feature-catalog drift (override hardening). metadata is read as jsonb (a json column casts too).
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q6.1', 'feature override keys in use, with enabled/disabled counts (no reasons are read, only whether one exists)',
         $s$ SELECT k.key AS feature_key,
                    count(*) FILTER (WHERE (b.metadata::jsonb -> 'feature_overrides' -> k.key ->> 'enabled') = 'true')  AS enabled_true,
                    count(*) FILTER (WHERE (b.metadata::jsonb -> 'feature_overrides' -> k.key ->> 'enabled') = 'false') AS enabled_false,
                    count(*) FILTER (WHERE COALESCE(b.metadata::jsonb -> 'feature_overrides' -> k.key ->> 'reason', '') = '') AS without_reason
             FROM businesses b
             CROSS JOIN LATERAL jsonb_object_keys(COALESCE(b.metadata::jsonb -> 'feature_overrides', '{}'::jsonb)) AS k(key)
             GROUP BY k.key ORDER BY k.key $s$),
        ('Q6.2', 'override keys NOT in the catalog or the technical allow-list (ignored, never deleted)',
         $s$ SELECT k.key AS feature_key, count(*) AS n
             FROM businesses b
             CROSS JOIN LATERAL jsonb_object_keys(COALESCE(b.metadata::jsonb -> 'feature_overrides', '{}'::jsonb)) AS k(key)
             WHERE k.key NOT IN ('order_placement','catalog_sync','whatsapp_gateway','baileys_gateway','meta_cloud_api','ai_bot','analytics',
                                 'knowledge_faqs','menu_flyer_processing','table_ordering','voice_ordering','broadcast','ai_kernel','ai_efficient_model')
             GROUP BY k.key ORDER BY k.key $s$),
        ('Q6.3', 'owner-controlled switches in use (owner settings, not entitlements)',
         $s$ SELECT count(*) FILTER (WHERE (metadata::jsonb -> 'table_ordering' ->> 'enabled') = 'true') AS table_ordering_on,
                    count(*) FILTER (WHERE (metadata::jsonb ->> 'allow_human_takeover') = 'true') AS human_takeover_on,
                    count(*) FILTER (WHERE (metadata::jsonb ->> 'ai_active') = 'true') AS ai_active_on
             FROM businesses $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 7. Access lifecycle, notifications and payment references
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q7.1', 'commercial access states by state',
         $s$ SELECT state, count(*) AS n FROM business_commercial_access_states GROUP BY 1 ORDER BY 1 $s$),
        ('Q7.2', 'notification events by kind and generation mode',
         $s$ SELECT kind, generation_mode, count(*) AS n FROM commercial_notification_events GROUP BY 1, 2 ORDER BY 1, 2 $s$),
        ('Q7.3', 'duplicate normalized payment references across top-ups (count of duplicated keys)',
         $s$ SELECT count(*) AS n FROM (SELECT reference_key FROM wallet_topups WHERE reference_key IS NOT NULL GROUP BY reference_key HAVING count(*) > 1) d $s$),
        ('Q7.4', 'timezone values in use (period boundaries are business-local)',
         $s$ SELECT COALESCE(timezone, '(null)') AS timezone, count(*) AS n FROM businesses GROUP BY 1 ORDER BY 2 DESC $s$),

        -- ------------------------------------------------------------------------------------------------------------------------
        -- 8. Schema facts the migrations depend on
        -- ------------------------------------------------------------------------------------------------------------------------
        ('Q8.1', 'restaurant_orders columns the pin and resolver rely on',
         $s$ SELECT column_name, data_type, is_nullable FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = 'restaurant_orders'
               AND column_name IN ('id','business_id','status','is_test','created_at','completed_at','commercial_model') ORDER BY column_name $s$),
        ('Q8.2', 'Phase 3+ tables that must NOT exist yet (the Phase 1 history table is expected after the Phase 1 release)',
         $s$ SELECT table_name FROM information_schema.tables
             WHERE table_schema = current_schema()
               AND table_name IN ('business_commercial_models','business_commercial_model_transitions','subscription_plans','subscription_plan_versions',
                                  'business_subscriptions','subscription_periods','subscription_invoices','subscription_payments',
                                  'subscription_payment_exceptions','subscription_refunds','business_feature_grants') ORDER BY 1 $s$),
        ('Q8.3', 'approximate size of the tables the migrations touch (lock-risk estimate for the new restaurant_orders column)',
         $s$ SELECT relname AS table_name, n_live_tup AS approx_rows FROM pg_stat_user_tables
             WHERE relname IN ('restaurant_orders','order_billing_entries','wallet_transactions','wallet_reservations','messages') ORDER BY n_live_tup DESC $s$)
        ) AS queries(id, description, sql)
    LOOP
        BEGIN
            EXECUTE format('SELECT COALESCE(jsonb_agg(to_jsonb(t)), ''[]''::jsonb) FROM (%s) t', q.sql) INTO result;
            RAISE NOTICE 'INVENTORY|%|%|%', q.id, q.description, result;
            ok_count := ok_count + 1;
        EXCEPTION WHEN OTHERS THEN
            -- The block above is an implicit savepoint: the failure is rolled back to it and the transaction stays usable.
            RAISE NOTICE 'INVENTORY_ERROR|%|%|%|%', q.id, q.description, SQLSTATE, SQLERRM;
            err_count := err_count + 1;
        END;
    END LOOP;
    RAISE NOTICE 'INVENTORY_SUMMARY|ok=%|errors=%', ok_count, err_count;
END
$inventory$;

ROLLBACK;

-- ============================================================================================================================
-- OPTIONAL drill-downs (own approval; return opaque ids only; run only if a count above is unexpectedly non-zero)
-- ============================================================================================================================
-- Q5.5 offenders:
--   SELECT DISTINCT o.id AS order_id, o.business_id
--   FROM restaurant_orders o
--   JOIN order_billing_entries e ON e.restaurant_order_id = o.id
--   JOIN business_billing_statement_items i ON i.order_billing_entry_id = e.id
--   JOIN wallet_reservations r ON r.business_id = o.business_id AND r.source_type = 'restaurant_order' AND r.source_id = CAST(o.id AS VARCHAR(64));
--
-- Q5.6 offenders:
--   SELECT e.id AS entry_id, e.business_id, e.restaurant_order_id
--   FROM order_billing_entries e
--   WHERE e.billing_status = 'charged'
--     AND NOT EXISTS (SELECT 1 FROM business_billing_statement_items i WHERE i.order_billing_entry_id = e.id)
--     AND NOT EXISTS (SELECT 1 FROM wallet_reservations r WHERE r.business_id = e.business_id AND r.source_type = 'restaurant_order'
--                     AND r.source_id = CAST(e.restaurant_order_id AS VARCHAR(64)));

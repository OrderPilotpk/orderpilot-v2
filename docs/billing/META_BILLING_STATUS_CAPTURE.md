# Meta billing status capture (Track B, D7) — capture only

**Scope (plan V1.1 §21.2 D7, §21.4 Track B):** keep the billing facts that Meta sends on signed status webhooks, which today are discarded (`GatewayEventProcessor::AUDIT_DROP_KEYS` removes `raw`) or lost (`unknown_message` statuses, 14-day audit pruning). **No charges, no rates, no allowance counting, no customer UI, no scheduler change.**
**Base:** `develop` @ `2e81c9ee76467925e72cc6efbb81e023aebda8a2`. **Status:** draft for review — not merged, not migrated anywhere, not deployed.

## What changes

| File | Change |
|---|---|
| `backend/database/migrations/2026_11_13_000001_create_whatsapp_message_billing_events_table.php` | **new table only** (below) |
| `backend/app/Models/WhatsAppMessageBillingEvent.php` | new model (tenant-scoped `BelongsToBusiness`, write-once) |
| `backend/app/Domain/WhatsApp/Services/MetaBillingStatusRecorder.php` | new: whitelist + normalize + idempotent insert |
| `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php` | +1 call per status, after signature check and tenant resolution, wrapped so a failure can never change processing |
| `backend/config/services.php` | `services.meta.billing_capture_enabled` ← `META_BILLING_CAPTURE_ENABLED`, **default false** |
| `backend/tests/Feature/MetaBillingStatusCaptureTest.php` | 9 tests |

Nothing else is touched: `GatewayEventProcessor`, its sanitizer, message status handling, the prune command and its schedule are unchanged.

## Schema diff (additive)

```
+ whatsapp_message_billing_events
    id                       uuid PK
    business_id              uuid NOT NULL  FK businesses(id) ON DELETE CASCADE   -- tenant
    whatsapp_connection_id   uuid NULL      (index)
    phone_number_id          varchar(64) NOT NULL   -- the Meta BUSINESS number id (allowance is per number)
    provider_message_id      varchar(255) NOT NULL  -- wamid
    status                   varchar(32) NOT NULL   -- sent | delivered | read | failed | …
    provider_status_at       timestamp NULL         -- Meta's status timestamp (UTC)
    billable                 boolean NULL           -- pricing.billable (NULL = Meta did not say)
    pricing_model            varchar(32) NULL       -- pricing.pricing_model (e.g. PMP)
    pricing_category         varchar(64) NULL       -- pricing.category (service, utility, marketing, authentication…)
    pricing_type             varchar(64) NULL       -- pricing.type (regular, free_customer_service, free_entry_point…)
    conversation_id          varchar(255) NULL
    conversation_origin_type varchar(64) NULL
    conversation_expires_at  timestamp NULL
    recipient_hash           char(64) NULL          -- HMAC-SHA256(recipient_id, APP_KEY); never the number
    error_codes              json NULL              -- Meta error codes only (no titles/messages)
    capture_version          varchar(16) NOT NULL   -- 'v1'
    received_at              timestamp NOT NULL
  UNIQUE (business_id, provider_message_id, status)   -- webhook retries / duplicates
  INDEX  (phone_number_id, provider_status_at)        -- per-number monthly reads (Phase 5)
  INDEX  (business_id, received_at)
```

Verified on PostgreSQL 16 (`pgvector/pgvector:pg16`, same image as CI): migrate → rollback `--step=1` → migrate.

## Behaviour

- Captured only for Meta Cloud webhooks that pass `X-Hub-Signature-256` and resolve to exactly one connection (`resolveConnection`), so `business_id` always comes from the platform's own record, never from the payload.
- One row per (business, message, status); the first delivery wins; retries and out-of-order statuses are harmless.
  - **Phase 5 (branch `feat/phase-5-whatsapp-metering`, review fix):** the first row still stands, but a later signed event with the same status that adds evidence (e.g. pricing or a recipient the first lacked) is kept as a further immutable row, unique per (business, message, status, `evidence_hash`), at most 5 per (message, status). Identical retries remain duplicates. See contract M-11.
- Statuses whose `Message` is not stored yet are captured anyway (the processor still returns `unknown_message` as before).
- Baileys events never reach this path.
- Insert runs in its own transaction (savepoint when nested). On PostgreSQL a failed statement would otherwise abort the surrounding transaction and turn the webhook into a 500 — found by running the tests on Postgres.
- On any failure: `Log::warning('META_BILLING_CAPTURE_FAILED: …', {business_id, connection_id, error: class})` — no customer data — and the webhook continues exactly as today.

## Privacy and retention

- Kept: identifiers of the business number, the provider message id, classification, timestamps, a keyed recipient hash, numeric error codes.
- Not kept: message text, captions, media, contact names, recipient phone number, error titles/messages, the raw payload.
- Retention: **not pruned by `whatsapp:prune-gateway-events`** (tested). **PROPOSED:** 400 days (covers a Meta billing year plus reconciliation), pruning job to be added with Phase 5 after privacy sign-off. Until then rows accumulate (one per status; three to four per outbound message).
- Rows are deleted with their business on purge (FK cascade), consistent with other tenant tables.

## Rollout, rollback, alerting (none of this is authorized yet)

1. Merge (needs approval) → deploy with `META_BILLING_CAPTURE_ENABLED` unset (= off) → run the migration (needs approval) → set the variable to `true` (needs approval). Order matters only for noise: if the flag is on before the table exists, every status logs `META_BILLING_CAPTURE_FAILED` and processing is unaffected (tested).
2. Rollback: set the variable to `false` (instant, no deploy of code needed beyond config); optionally `migrate:rollback --step=1` to drop the table. No other data is touched, so no compensation is needed.
3. Alert: a log-based alarm on `META_BILLING_CAPTURE_FAILED` (CloudWatch metric filter, threshold > 0 in 15 min) and a daily check that a business with Meta Cloud traffic has rows for that day. The alarm itself is an ops change for separate approval.

## Explicitly out of scope

Rates, FX, free-allowance counting, pass-through charges, customer/admin usage screens, billing-owner data, backfill (the dropped history cannot be recovered), changes to the gateway-audit sanitizer or prune schedule.

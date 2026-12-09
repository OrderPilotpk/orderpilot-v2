# Phase 3 W4: monthly subscription notices (recording only, delivery OFF)

Code: `backend/app/Domain/CommercialBilling/Subscriptions/Notifications/*`. Tests: `backend/tests/Feature/MonthlyPhase3/Notifications/`.

## How it works
- `SubscriptionLifecycleEvent` (raised by W1/W2/W3 after commit) -> `RecordSubscriptionNoticeListener` (after-commit, swallows and logs every failure) -> `SubscriptionNoticeRecorder` -> the existing outbox (`commercial_notification_events` + `_deliveries`). No new migration.
- Events are stored with `generation_mode = observe` always (also when `notices_mode = on`): delivery is disabled, no channel is wired, and the PAYG dispatcher only picks `on` events. Delivery rows are created per recipient (`pending` or `suppressed`), never due (`next_attempt_at` null), never `sent`.
- `notices_mode` (`commercial_billing.monthly.notices_mode`): `off` records nothing; `observe`/`on` record only.
- Dedupe: unique `(business_id, kind, dedupe_key)`; re-delivery of the same lifecycle event writes nothing new.
- Facts: scalar ids and amounts only; keys containing proof/path/secret/token/password/sha/disk/reference are dropped.
- Stale protection: `SubscriptionNoticeStaleness` re-checks the fact against current rows at record time, in `subscriptions:notify-due` (bulk `reevaluatePending`) and in the delivery gate. A stale notice has its pending deliveries set to `suppressed` with a reason.
- Delivery gate (`SubscriptionNoticeDeliveryGate::prepare`): refuses unapproved/missing copy first, then `mode != on`, then events not recorded for delivery, then stale facts. `NoticeCopyRegistry` holds English and Urdu DRAFT copy, every entry `approved = false` (no tax wording, no coverage promise). Approval is a later, separate change.
- `subscriptions:notify-due` (every 30 min, onOneServer, withoutOverlapping): no-op unless `servicing_enabled` and `notices_mode != off`; raises `INVOICE_DUE_REMINDER` for open invoices at `commercial_billing.subscription.due_reminder_offsets_days` (default `[3, 1]`), only the nearest opened offset, dedupe `invoice-due:<invoice id>:<n>d`.

## Event-kind matrix
| Kind | Audience | Dedupe key (producer supplies, except reminder) | Still true while |
|---|---|---|---|
| invoice_issued | owners + managers | `invoice-issued:<invoice id>` | invoice `open` |
| invoice_due_reminder | owners + managers | `invoice-due:<invoice id>:<n>d` | invoice `open`, same due_at, now < due_at |
| payment_submitted | SuperAdmin (`platform:superadmin`) | `payment-submitted:<payment id>` | payment `pending_verification` |
| payment_verified | owners + managers | per payment | payment `verified` |
| payment_rejected | owners + managers | per payment | payment `rejected` |
| payment_reversed | owners + managers | per payment | payment `reversed` |
| grace_started | owners + managers | per subscription + period end | latest non-voided coverage end unchanged (`covered_until` fact) and now in [end, end + grace_hours) |
| expired | owners + managers | per subscription + period end | coverage end unchanged and now >= end + grace_hours |
| reactivated | owners + managers | per subscription + period | a non-voided period covers now |
| cancelled | owners + managers | per subscription | `cancelled_at` or `cancel_at_period_end` still set |
| plan_change_scheduled | owners + managers | per subscription + target | `scheduled_plan_version_id` still the target (and same effective start) |
| plan_change_cancelled | owners + managers | per subscription + target | no schedule to that target again |

Producers should send facts: `invoice_id`/`payment_id`, `amount_minor`, `currency`, `due_at` (reminders/invoices), `covered_until` (grace/expired), `effective_period_start` (plan change).

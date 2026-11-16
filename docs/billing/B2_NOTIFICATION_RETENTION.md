# B2 notification retention (decision D14)

**Approved target: 400 days** for `commercial_notification_events` and `commercial_notification_deliveries`
(`config('commercial_notifications.retention_days')`, env `COMMERCIAL_PAYG_NOTIFICATIONS_RETENTION_DAYS`).

**Implemented now: reporting only.** `commercial:report-payg-notification-retention` prints how many events/deliveries the policy
would make eligible. The code contains no delete and nothing is scheduled; tests assert both and that the report changes no row.

**Rules a future purge must keep (audit correctness)**
- An event is purged only together with all its deliveries (never one without the other).
- Only events older than the window, and never while any delivery is `pending` or `sending`.
- Immutable events are never edited; the purge is a whole-row delete done by a dedicated, reviewed command.

**Explicit authorization required before any real purge** (not granted by D14 alone): written product-owner approval naming the
environment, a reviewed purge command with a dry-run default, a backup/restore confirmation, and a run executed only by the
owner on the target database. Shared and production databases are never pruned from a development session.

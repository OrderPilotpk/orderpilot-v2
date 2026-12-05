# Onboarding emails (Phase 3): design

Status: draft for approval, 6 Dec 2026. Follows `docs/notifications/EMAIL_AND_NOTIFICATION_PLAN.md`, Phase 3.

## Intent and why
A new restaurant is approved, then often stalls: no menu, WhatsApp not connected, store link never shared. The owner wants **the restaurant's first order to arrive**. Every email in this phase has exactly one job: move the restaurant one step closer to its first order. Once an order exists, the restaurant gets none of these emails.

## Goals
1. A short ladder of four emails after approval: welcome, day 1, day 3, day 7.
2. Each email depends on what the restaurant has actually done (menu, WhatsApp, first order). A restaurant that did the task is skipped. A restaurant with an order gets nothing further.
3. These emails are **optional kinds**: the owner can unsubscribe (a link in the mail, the `List-Unsubscribe` and one-click headers, and a switch in Settings). Billing, access, security and verification emails are never affected.
4. Nothing is sent late, twice, or for a state that is no longer true.
5. Switched off by default; first proven on staging.

## Non-goals
- Security alert emails (plan Phase 3 catalog row `security_alert`): a separate, later slice. They are required (not unsubscribable) and have a different trigger.
- A "first order received" congratulation email: not in this slice (can follow).
- WhatsApp or SMS messages, marketing campaigns, a template editor, translations (English first).
- Changing any billing notice, its wording, or its behaviour.

## Anti-goals (a failure even if it technically works)
- An email that tells a restaurant to do something it already did, or to wait for a first order that already happened.
- An onboarding email appearing in the restaurant's billing notice panel.
- Any change that makes a billing or trial notice late, duplicated or missing.
- An email to an address that unsubscribed, bounced or complained.

## The ladder (proposal; wording is provisional and needs approval)
Clock starts at approval (`trial_started_at`, written by `BusinessApprovalService::approve`).

| Kind | Due | Says | Skipped when |
|---|---|---|---|
| `onboarding_welcome` | at approval | The 3 steps to a first order: add the menu, connect WhatsApp, share the store link. A small progress table (Done / To do). | never skipped (but see backfill below) |
| `onboarding_next_step` | approval + 24 h | Only the first step still open (menu, then WhatsApp, then share link), one button to it. | an order exists, or all steps are done |
| `onboarding_share_link` | approval + 3 days | "Send your store link to customers": the store link, one button. | an order exists |
| `onboarding_checkin` | approval + 7 days | Person-style check-in: where are you stuck? Replies reach `contact@orderpilot.pk` (Reply-To). | an order exists |

Sender stays `OrderPilot <donotreply@orderpilot.pk>` with Reply-To support (my call: a personal sender needs a real mailbox and a verified Brevo sender, which the owner has not provided). Layout: the existing `mail.message` layout, restaurant name and the person's name in bold (like the other mails), subject carries the restaurant name (as the billing notices do).

## Approaches considered
- **A. Inside the existing notification backbone (chosen by the owner).** Add an onboarding detector next to the Trial, Wallet, Access, Meta and Connection detectors. It reuses the unique event key (dedupe), the saved recipient snapshot, the delivery table, the pre-send check that cancels stale notices, retries, the delivery log and retention. Cost: that code was written for billing, so it needs an "optional kind" concept (unsubscribe) and must keep onboarding out of the billing panel.
- **B. A separate small onboarding system.** Own table and command; zero risk to billing code; but dedupe, stale-cancel, retries and logging would be written a second time.
- **C. Send on events only** (for example when a menu item is added). Rejected for this slice: the ladder is time-based by nature.

## Design (approach A)
Integration points found in the code (`backend/app/Domain/CommercialBilling/Notifications/`):
1. **Detector** `OnboardingNoticeDetector` (read only, like the others): for approved, active restaurants whose approval is inside a bounded window, produce one draft per due kind. Dedupe key = the approval instant (so a re-approval cannot repeat the ladder). Registered in `PaygNotificationProcessor::run` like `ConnectionNoticeDetector`, with its own switch.
2. **Switches:** the existing notification mode must be `on` (checked at send time in `preSendAbort`) plus a new `COMMERCIAL_ONBOARDING_NOTICES_ENABLED`, default false, wired into `NoticeKinds::enabled/disabled` so the send-time check, dispatcher and API agree.
3. **Relevance at send time:** `PaygNotificationDeliveryService::staleReason` gets an onboarding branch that re-reads the facts (order exists, step now done) and cancels with a reason. Never sends late: a kind whose window has passed is not produced or is cancelled.
4. **Optional kind, unsubscribe:** a per-user preference row (`email_preferences`: user id, category `onboarding`, opted_out_at). Checked in `preSendAbort` (reason `unsubscribed`) and when the recipient snapshot is built. A signed, non-expiring unsubscribe URL (HTTPS, no login) with a one-click POST endpoint for `List-Unsubscribe=One-Click`; the mail carries `List-Unsubscribe` and `List-Unsubscribe-Post` headers. A switch in Settings lets the owner opt back in. Optional kinds show an unsubscribe line in the footer; required mails keep today's footer ("cannot be switched off").
5. **Not in the billing panel:** `PaygNotificationController::index` excludes onboarding kinds (as it already does for the connection notice). No in-app item is created for them (the snapshot builder's `in_app` row is skipped for these kinds).
6. **Copy:** `NoticeCopy` and `lang/en/payg_notices.php` get the four kinds (heading, paragraphs, button, progress table facts). The mail class `PaygNoticeMail` is reused with a progress table and, for optional kinds, the unsubscribe footer and headers.
7. **Signals (to be confirmed by the builder against the schema):** menu = at least one available `MenuItem` for the business; WhatsApp = a `whatsapp_connections` row that is connected; first order = any non-cancelled `RestaurantOrder` for the business; store link = the storefront URL of the business.

## Decisions I made (owner can change)
- Backfill: restaurants approved before the switch is turned on get **no** ladder (the detector only looks at approvals inside the last 7 days of the switch-on moment).
- Send window: onboarding emails go out only between 09:00 and 20:00 in the restaurant's timezone (due times that fall outside wait for 09:00).
- The welcome email is also optional (unsubscribable), because it is not required for the account to work.
- Production stays off until the owner decides, after a staging pass.

## More calls I made after a builder review (owner can change any)
- **Lateness:** each kind is due at its time (welcome at approval, then +24 h, +3 d, +7 d). It is sent inside the 09:00 to 20:00 restaurant-local window, but never later than **24 hours after its due time**; after that it is cancelled with reason `expired`. A restaurant approved at 21:00 therefore gets its welcome at 09:00 next day (12 h late, allowed); the +24 h email, due 21:00 next day, is sent 09:00 the day after only if still within 24 h (it is, 12 h) and still relevant. Needs a "not before" time and an "expires at" time in the event facts, checked in the send-time relevance check.
- **Share-link step cannot be detected.** The welcome table shows only the two steps the system can see (menu, WhatsApp) as Done / To do; sharing the link is a plain tip below it. `onboarding_next_step` talks about menu first, then WhatsApp, and is skipped when both are done (the +3 d email covers sharing). No link-copied tracking is added.
- **Recipients:** the current active, verified owners of the restaurant, exactly like billing notices. Unsubscribing belongs to the **person** (a row per user), not the restaurant. An owner without a verified email is suppressed, not replaced by another address.
- **Preference:** per user, category `onboarding` (the table is generic by category so future optional kinds can reuse it). One-click and the link opt out of the **whole category** and cancel mails already queued (through the send-time check). Settings switch sits in the user's own account settings.
- **Approval instant:** the builder confirms which stored timestamp is the first approval (billing says approval dates are final; no trial reset). If none is stable, add one. The ladder's dedupe key is that instant.
- **Backfill:** a config date `COMMERCIAL_ONBOARDING_START_AT` (set when the owner switches it on); approvals before it get nothing. The detector window covers approval + 7 d + 24 h grace.
- **"WhatsApp done"** means the restaurant has **connected at least once** (a connected-at timestamp exists). A later disconnect is the separate connection notice, and the onboarding mail never asks to connect again.

## Open for the builder
Exact tables and columns for the signals; the unsubscribe token format; the Settings UI placement; test data for the staging pass.

## Exit (from the plan)
A new test restaurant on staging receives only the emails that apply to it: a restaurant that finished a step skips that email, one with an order gets none after the order, an unsubscribed owner gets none, a duplicate run sends nothing, and billing notices behave exactly as before.

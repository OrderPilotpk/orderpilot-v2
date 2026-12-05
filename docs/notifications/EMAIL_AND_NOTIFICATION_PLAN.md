# OrderPilot email, alert and notification plan

Status: written 5 Dec 2026. Phase 1 starts from this document. Everything under "Current state" was read from the code on `main`
(`e7782415`), the repository variables, DNS and real email headers; anything not verified is marked **unverified**.

## 1. Goal
A restaurant owner is told, at the right time and in one clear email, about everything that changes what their restaurant can do
(trial, money, WhatsApp, ordering), is helped to get their first orders, and is never surprised by the bot pausing. The platform owner
sees problems before restaurants complain. All of it runs by itself, is visible in a log, and can be switched off safely.

## 2. Current state (facts)

### Emails that exist
| Email | Audience | Format | Trigger | Sent |
|---|---|---|---|---|
| Verify your email | New user | HTML (inline styles, built inside `VerifyEmailMail`), text header "OrderPilot", green button, 60 minute link | Sign-up | Inside the request (`Mail::to()->send()`) |
| Reset password | User | HTML (same style, inside `ResetPasswordMail`) | Password reset request | Inside the request |
| Bot alert (`bot:alert`) | Platform owner (`ALERT_EMAILS`, else every superadmin) | Plain text (`mail/plain.blade.php`) | Every 5 min, same problem again after 6 h | Inside the command |
| Business incident | Platform owner | Plain text (same mailable) | At once, same restaurant problem again after 60 min | Inside the request / job |
| PAYG billing notice | Restaurant owners | Plain text | Trial D-4 / D-2 / ended, wallet 50 % / 90 %, insufficient wallet, access grace / paused / recovered, Meta allowance 80 % / 100 % | **OFF in production** (see below) |

No email class implements `ShouldQueue`. There is no SMS, push or WhatsApp-to-owner channel, and no Laravel `Notification` class.
Subjects do not carry the restaurant name. `donotreply@orderpilot.pk` is the sender, so nobody can reply.

### What decides whether owner notices are sent
- `COMMERCIAL_PAYG_NOTIFICATIONS_MODE` = `off` | `observe` | `on`. The deploy workflow reads `PROD_COMMERCIAL_PAYG_NOTIFICATIONS_MODE`; that repository variable is **not set**, so production runs `off`.
- `COMMERCIAL_PAYG_NOTIFICATIONS_EMAIL_ENABLED` (default false) decides whether an email is sent at all; with it off the delivery is recorded as `suppressed`. **No workflow sets it.**
- Separate switches, default false and **not set by any workflow**: `COMMERCIAL_PAYG_WALLET_NOTICES_ENABLED`, `COMMERCIAL_PAYG_ACCESS_NOTICES_ENABLED`, `COMMERCIAL_PAYG_META_NOTICES_ENABLED`. Meta notices also need `COMMERCIAL_PAYG_META_WABA_TIMEZONES` (empty by default: no timezone, no notice).
- `COMMERCIAL_ACCESS_LIFECYCLE_MODE` (grace / pause) is `off` in production (variable not set).
- Recipients: active members with role `owner` and a verified email, plus one in-app item for the restaurant. The address is read again at send time.
- Delivery: events and deliveries are stored, leased, retried up to 6 times (1 min, 5 min, 30 min, 2 h, 6 h), deduplicated, and a notice that is no longer true when it is due is cancelled, never sent late.

### Where an owner sees things today
- Alert strip, sound, tab-title count and desktop notification: new orders, payments to verify, chats (waiting, a customer replied, still with you).
- Bell list: orders and payment verification only (built from the orders list).
- Banner when the trial ended and the wallet cannot cover an order (the bot is paused).
- Billing notices: only inside Settings > Wallet & Billing, and only while the mode is `on`.

### Real enforcement (independent of notices)
After the trial ends a prepaid restaurant's bot is paused unless verified available funds cover an order (`Business::isAiEnabled`). The storefront stays open for a prepaid restaurant. Nothing tells the owner by email before or when this happens.

### Provider and domain
- Sending goes through Brevo (confirmed from a real email header: `mailed-by hb.d.sender-sib.com`, `signed-by orderpilot.pk`, TLS). DNS has the Brevo DKIM records `brevo1` and `brevo2` and a DMARC record (`p=none`, reports to Brevo). SPF record: `v=spf1 include:_spf.mx.cloudflare.net ~all` (Cloudflare email routing; Brevo is not in SPF, DMARC passes through DKIM).
- `*.orderpilot.pk` is a wildcard to CloudFront (storefronts), so any DKIM selector that is not defined explicitly resolves to a CloudFront name, which is not a key. A new provider needs its own explicit records.
- Whether production really uses the Brevo SMTP transport in `MAIL_*` is **unverified** (secret); the header says it does.
- Gmail showed an "Unsubscribe" link on the verification email. The code sets no `List-Unsubscribe` header, so it comes from Brevo or Gmail. A required email should not offer it. **Unverified source.**

### Alerts to the platform owner
`bot:alert` covers: refused WhatsApp token, failed outbound messages (3 in 30 min), stuck bot turn (10 min), failing bot turns, throttled Bedrock, queue backlog (50), unreadable queue, failed jobs (5 in 60 min), unpaid or unconverted AI cost (20 calls and 25 %), cost spike (5 times the busiest comparable hour), run loops (40 calls), and, only when the notification mode is on, undeliverable notices, negative wallets and Meta evidence gaps. A 4 Dec production email reported 51 of 51 managed AI calls with no resolved cost. The usual cause is a missing USD to PKR snapshot (`php artisan fx:record-rate`), which the launch checklist says makes managed AI turns refuse. **Unverified in production.**

## 3. What good products do (from Menuthere and OwnTable inboxes)
- A short ladder from sign-up: verification, welcome with sign-in details, a person-style "need help?" on day 0, one next step on day 1, a tip to share the store link on day 3, a check-in on day 7. Each email has one job and one button.
- Trial emails state the date, what happens next, and the price (Menuthere: "ends on 9 Dec, we'll email the $49 invoice"). A progress table ("Add your menu: Done, Connect WhatsApp: To do") turns a trial reminder into onboarding.
- OwnTable puts the restaurant name in every subject ("Plizza1111: Ordering has been paused") and in the card header.
- A payment ladder where each step says what comes next: payment failed, still unpaid, ordering paused, settings locked. "Nothing has been deleted" is said out loud.
- A footer that explains why you got it. Billing notices say "they cannot be switched off".
- Security and account-change emails always go (password changed, a service was disconnected, the restaurant was paused or turned on).
- Replies reach a person (`support@mail...`).

## 4. Principles
1. One backbone. Extend the existing event and delivery tables; do not build a second system.
2. Every email kind is a row in a catalog: audience, channels, trigger, dedupe key, relevance check, template, required or optional.
3. Required emails (verify, password, security, billing, access) are never unsubscribable. Onboarding and tips are optional.
4. An email is never sent late or twice, and never for a state that is no longer true.
5. Every send is logged, and every provider failure is visible to the platform owner.
6. Nothing is switched on in production without a staging pass and an explicit decision.

## 5. Email catalog
`S` = exists today, `C` = coded but off, `N` = new.

| Id | Audience | Trigger | Required | Status | Phase |
|---|---|---|---|---|---|
| verify_email | User | Sign-up | yes | S (HTML) | 2 (new layout) |
| reset_password, password_changed | User | Reset, change | yes | S reset, N changed | 2 |
| trial_d4, trial_d2, trial_ended | Owner | 96 h, 48 h, 0 h around `trial_ends_at` | yes | C (wording to confirm) | 1 |
| balance_low | Owner | Funds under a safe level (threshold: decision 7.2) | yes | N | 1 |
| wallet_spent_50, wallet_spent_90, wallet_insufficient | Owner | Spend of the funded balance, insufficient after trial | yes | C | 1 or 2 |
| topup_received, topup_rejected | Owner | SuperAdmin decides a top-up | yes | N | 2 |
| bot_paused, bot_resumed | Owner | Funds or trial change the bot state | yes | N | 1 |
| whatsapp_disconnected, whatsapp_token_invalid | Owner | WhatsApp connection error | yes | N (today only the platform owner is told) | 1 |
| meta_allowance_80, meta_allowance_100 | Owner | 800 and 1000 free service messages in a number-month | yes | C (needs WABA timezone) | 2 |
| access_grace, access_paused, access_recovered | Owner | Lifecycle transitions (when lifecycle is enforced) | yes | C | 2 |
| welcome | Owner | Restaurant approved or live | no | N | 3 |
| onboarding_next_step | Owner | Day 1 and a task is still open | no | N | 3 |
| onboarding_share_link | Owner | Day 3 and no order yet | no | N | 3 |
| onboarding_checkin | Owner | Day 7 | no | N | 3 |
| security_alert (service disconnected, owner changed) | Owner | Account change | yes | N | 3 |
| platform_digest | Platform owner | Daily summary of what `bot:alert` found | yes | N | 4 |

## 6. Phases

### Phase 1: owners are told before things stop (small, fast)
Scope:
1. Deploy workflows pass the missing switches (`..._EMAIL_ENABLED`, wallet, access, meta) from repository variables, default off. Production behavior does not change until a variable is set.
2. Billing notices use one shared HTML layout (same look as the verify email) instead of plain text, with a plain-text part, the restaurant name in the subject, and a button to Wallet & Billing.
3. Trial D-4 / D-2 / ended emails ready to switch on, proven on staging first. Wording status, from the code: `NoticeCopy` and `lang/en/payg_notices.php` call the trial wording approved (decision D2) and the wallet, access and Meta wording provisional; `config/commercial_notifications.php` and the old `PaygNoticeMail` comment say every wording is a placeholder. Treat the trial wording as approved and the rest as not approved, and have the owner confirm. `NoticeCopy` also says the email channel stays disabled until decision D13 (sender and transport) is approved, so the owner must approve D13 before the email switch is turned on in production.
4. Owner notices on the same backbone. `bot_paused` needs no new kind: funds running out is already the access notices (`payg_access_grace`, `payg_access_paused`, `payg_access_recovered`, switch `COMMERCIAL_PAYG_ACCESS_NOTICES_ENABLED`) and the end of the trial is the trial `ended` notice. The new kind is `whatsapp_disconnected` (switch `COMMERCIAL_PAYG_CONNECTION_NOTICES_ENABLED`, email only, never listed in the billing panel): a connection that used to work and has stayed disconnected for 30 minutes, one email per disconnect episode, cancelled if it reconnects before the send. Known limit: the stored data cannot tell a deliberate disconnect by the owner from a lost connection, so the wording says to ignore the email if it was on purpose. `whatsapp_token_invalid` is not sent to owners: that token is a platform secret the owner cannot fix, so it stays a platform alert.
5. `balance_low` notice. Decision 7.2 (owner, 5 Dec 2026): a percentage, not a fixed amount, because the minimum top-up is PKR 500 and a fixed PKR 1000 would warn a restaurant that tops up PKR 500 from day one. This is the existing wallet spend notice (switch `COMMERCIAL_PAYG_WALLET_NOTICES_ENABLED`): first at 50 % of the balance after the latest top-up, then at 75 % (config `commercial_notifications.wallet.high_threshold_percent`, default 75; the stored kind keeps its old id `payg_wallet_spent_90`). The insufficient-wallet notice (funds below one order's minimum fee) stays as the last warning. Wording is still provisional.
Progress: items 1 and 2 are built in the first Phase 1 pull request (workflow switches, HTML notice with a button and the restaurant name in the subject, tests). Item 4 is built in the second Phase 1 pull request. Items 3 and 5 follow.
Exit: on staging a test restaurant gets each email once, a duplicate run sends nothing, a stale notice is cancelled, the log shows each delivery; production variables are then set deliberately.

### Phase 2: a solid foundation
HTML layout with the logo (hosted image), preview command, queue every email with retries, email log table and a SuperAdmin screen, Brevo webhooks for bounce and complaint, stop sending to a hard-bounced address, `List-Unsubscribe` only on optional kinds, `Reply-To` support, top-up received / rejected, Meta allowance and access notices once their wording is approved.
Exit: no email is sent inside a web request; a bounce is visible and suppresses the address.

### Phase 3: onboarding and lifecycle
Welcome, day 1, day 3, day 7 emails driven by what the restaurant has actually done (menu added, WhatsApp connected, first order). A restaurant that did the task is skipped; one that placed an order stops receiving tips. Optional kinds have an unsubscribe and a preference setting.
Exit: a new test restaurant receives only the emails that apply to it.

### Phase 4: in-app center and more channels
Notification center in the dashboard (billing and system notices next to orders), SuperAdmin daily digest, DMARC to `p=quarantine` once reports are clean, and an owner WhatsApp message for the few urgent kinds (needs a Meta template and has a per-message cost).

## 7. Decisions needed
Defaults are used until the owner decides.
1. Provider: stay on Brevo (default). SES only if cost or limits force it; it needs its own DNS records.
2. Low balance threshold (default proposal: when available funds fall below the admission floor for an order, with a second notice at zero).
3. Language: English first (default), Roman Urdu or Urdu later.
4. Sender: keep `OrderPilot <donotreply@orderpilot.pk>` for system emails; personal onboarding emails need a real mailbox and a verified Brevo sender (a Cloudflare routing address would receive replies).
5. Unsubscribe: only optional kinds (default).

## 8. Not planned now
SMS, mobile push, marketing campaigns, and an email editor for restaurants.

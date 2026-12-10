# Phase 6: notifications, pricing cards, signup preselection, payment instructions

All delivery stays OFF by default. Nothing here sends an e-mail unless every switch below is set on purpose.

## 1. Monthly notices by e-mail
**Kinds (13, English and Urdu):** invoice issued, invoice due reminder (3 and 1 days), payment submitted (SuperAdmin), payment verified / rejected / reversed, grace started, expired, reactivated, cancelled, plan change scheduled / cancelled, model transition blocked (SuperAdmin). Copy lives in `NoticeCopyRegistry` (plain wording, no tax wording, no promise beyond the verified period).

**A notice is sent only when ALL of these hold, re-checked for every delivery:**
| Gate | Setting | Default |
|---|---|---|
| Notice mode on | `COMMERCIAL_MONTHLY_NOTICES_MODE=on` | `off` |
| Monthly e-mail channel on | `COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED=true` | `false` |
| Copy of that kind approved by the owner | `COMMERCIAL_MONTHLY_NOTICES_APPROVED_COPY=kind1,kind2` (or `*`) | empty |
| A real mailer | `mail.default` not `log`/`array` (outside tests) | n/a |
| The fact is still true | `SubscriptionNoticeStaleness` (paid invoice, verified payment, still in grace, ...) | n/a |
| The person is still an active owner or manager with a verified, non-suppressed address | checked at send time | n/a |

With mode `on` but the channel off, events are stored as `observe` and nothing is ever picked up. An unapproved kind is not even claimed.

**Delivery:** `SubscriptionNoticeDeliveryService` (scheduled `subscriptions:send-notices` every 5 minutes, a no-op while off). One guarded UPDATE claims a delivery before the mailer is called; failures retry with a back-off (`..._RETRY_MINUTES`, default 15) up to `..._MAX_ATTEMPTS` (default 5) and then stay `failed`; only the exception class name is stored. A stable Message-ID per delivery limits duplicates. Monthly deliveries keep `next_attempt_at` null, so the PAYG dispatcher can never pick them (tested).

**Sender:** `COMMERCIAL_MONTHLY_NOTICES_FROM_ADDRESS` / `_FROM_NAME` / `_REPLY_TO` (fall back to `mail.from` and the support address). Existing mail transport and the same logo/layout family as the PAYG notices.

**Language:** per restaurant, `en` or `ur` (platform default `COMMERCIAL_MONTHLY_NOTICES_DEFAULT_LOCALE`). The owner changes it on the subscription billing page (`PUT /api/v1/billing/subscription/notice-language`; a manager can read it). Urdu mails are right-to-left.

**Payment instructions in the mail:** invoice and reminder mails print the receiving accounts the invoice was issued with (`receiving_accounts_snapshot`, copied from the SuperAdmin-configured active accounts at issue time). Changing the accounts later affects new invoices only. The payment dialog lists the live active accounts, and a payment to an account that was deactivated meanwhile is refused.

**Defect found and fixed by the acceptance test:** a subscription that was never covered (assigned without a trial) recorded "grace started" at its start and announced its first payment as "active again". A start is no longer a grace event and a first activation is no longer a reactivation.

## 2. Marketing website (separate repository `orderpilot-website`, branch `feat/dynamic-pricing-cards`, local commit, not pushed)
- `/pricing` fetches `GET {ORDERPILOT_API_URL}/api/v1/public/subscription-plans` on the server (cached 5 minutes, 4 s timeout) and shows one card per published plan: name, description, price ("Rs. 5,000 per month"), included features and limits. Malformed plans are dropped.
- While the API is unset, failing, or has no published plan (its default until plan publication is on), the page is unchanged (quotation-based monthly card).
- Each card links to `{NEXT_PUBLIC_APP_URL}/signup?plan=<slug>`.
- Verified locally against a mock API: cards and links render, an invalid plan is dropped, an API error leaves the quotation page; `next build` passes.

## 3. Pricing → signup
`SignupPage` reads `?plan=<slug>` (slug pattern validated). The plan starts selected when it is in the live published list; an unknown or withdrawn slug selects nothing. The consent box is never pre-ticked: the signup is refused until the person accepts that plan's version and price, and the server still rejects a changed price/version (`PLAN_TERMS_CHANGED`).

## 4. Equal retention protection
PAYG ledgers (wallet transactions, top-ups, order billing entries, payments, allocations, statement documents, collections) join the retained list: purge refused with 409 even with `force`, anonymise keeps them. Code-level only (no delete triggers on those tables, open owner decision).

## 5. Tests added (backend `MonthlyPhase6`, plus retention, route security; frontend)
Switches off/unapproved/mailer failure/stale/removed recipient/superadmin audience/PAYG isolation/scheduling/all 13 kinds render in both languages; full lifecycle acceptance (invoice → payment → verification → renewal → reminder → grace → expiry → reactivation) with exact notice counts; first-activation regression; language API (roles, tenant isolation); PAYG retention; signup preselection and owner language setting.

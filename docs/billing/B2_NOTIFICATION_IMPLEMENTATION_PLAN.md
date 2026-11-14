# B2 — Billing notifications & alerts: implementation plan (read-only review, NOT implemented)

**Branch:** `docs/b2-billing-notifications-plan` (from PR #112 head `a1646ea`) · **Status:** PLAN FOR APPROVAL — no code, no migration, no flag, no notification sent.
**Sources read:** Master Plan V1.1 (§6, §8, Phase 7, §13 T34–T36, §21), `BILLING_POLICY_CONTRACT_V1.md` (§11a L-1…L-11, §15), `PHASE_10_REPORT.md` (blocker B2, §3), `PHASE_9_REPORT.md`, `AI_COST_MONITORING.md`, and the code listed in §1.
**Reading convention:** anything labelled **RECOMMENDATION** is a suggestion for you to approve or change — it is **not** an approved value. The meanings of the wallet 50 % / 90 % thresholds, any grace duration, any Meta charge, and all customer-facing wording are **product decisions** (§4); this document proposes, it does not decide.

---

## 0. Summary

| | |
|---|---|
| What B2 is | Phase 10 blocker **B2**: the notifications of QA scenarios **T34** (wallet 50/90 %), **T35** (trial D-4/D-2) and **T36** (Meta 80/100 %) do not exist, nor do owner notices for the PAYG grace/pause/recovery and negative-wallet states. |
| What exists today | **No** owner/restaurant-facing notification of any PAYG event: no email, no persisted in-app notice, no WhatsApp notice. Only (a) the **legacy weekly** statement reminders (in-app, immutable events), (b) internal **platform-owner** email alerts for the bot (`BotAlertService`, extended by PR #112 with AI-cost notices), (c) SuperAdmin bell counts (pending claims), (d) **derived, on-screen** states in the Phase 8 billing hub (trial countdown, access state, wallet figures). |
| What is missing | An idempotent, durable event record for PAYG; email delivery to owners with retry; an in-app notice list; the five detectors (trial, wallet cycle, Meta allowance, access transitions, top-up outcomes); a SuperAdmin delivery monitor. |
| Smallest design | **Two additive tables** (immutable event + per-channel delivery), **one** read-only detector service, **one** scheduled command + one queued job, **one** Mailable, **one** read API. Everything else is reused (§3). |
| Gate | Nothing is built until you approve §4 (product decisions). The feature ships behind a new flag that is **off** by default, with an `observe` mode that records events and sends nothing (§3.7). |

---

## 1. Current codebase audit (what exists, with references)

### 1.1 Legacy weekly reminders — the closest existing pattern, but **not reusable as-is**
| Item | Reference | Finding |
|---|---|---|
| Reminder rules | `CommercialBillingReminderService::determineEligibleStage` (`app/Domain/CommercialBilling/CommercialBillingReminderService.php:25`) | Statement-based: pre-due −2 days, due, +3, +7, using the **business-local calendar date** (`timezone`). |
| Event write | same file, `createReminderEvent` (~L246) | `insertOrIgnore` against the unique index → **exactly-once event generation**. Good pattern. |
| Table | `database/migrations/2026_10_04_000017_add_commercial_billing_reminder_tables.php:29` | `unique(business_billing_statement_id, event_type)`. **Hard-wired to a weekly statement** → cannot carry a trial, wallet or Meta event without breaking the PAYG/legacy separation. |
| Model | `app/Models/CommercialBillingReminderEvent.php` | **Immutable** (throws on update/delete) — a pattern worth copying. |
| Delivery | — | **None.** Events are only *read* by `CommercialBillingController::reminders` (`:39`) → `RestaurantDashboard.tsx:137`. No email is ever sent. |
| Scheduler | `routes/console.php` — `commercial:process-billing-reminders` hourly (`CommercialProcessBillingRemindersCommand`) | Pattern: chunked, per-business try/catch, `withoutOverlapping` + `onOneServer`. |
| Policy | `CommercialPlatformPolicyService::isRemindersEnabled` (`reminders_enabled`, default true) | Governs **legacy** reminders only. |

### 1.2 PAYG access lifecycle (Phase 7) — **the best event source for grace/pause/recovery**
| Item | Reference | Finding |
|---|---|---|
| State machine | `CommercialAccessLifecycle::reconcile` (`app/Domain/CommercialBilling/Access/CommercialAccessLifecycle.php:86`) | Records each change **once**, as an immutable numbered row in `business_commercial_access_transitions` (unique `business_id, sequence`) under a row lock. A notification event can be keyed by that **transition id** — exactly-once for free. |
| Triggers | `walletChanged` (`:136`, called `afterCommit` from `WalletService.php:373`) and the 5-minute `commercial:reconcile-access-lifecycle` | Already post-commit, never throws, repaired by the scheduler. The same pattern fits notifications. |
| Mode | `COMMERCIAL_ACCESS_LIFECYCLE_MODE` off/observe/enforce; grace length has **no default** (contract L-1) | `off`: nothing recorded. `observe`: recorded, **nothing restricted** → an owner notice saying "orders are paused" would be **false** in observe. |
| Contract | §11a L-10: "**No customer notification is sent by this phase.**" | So everything below is new and needs explicit approval. |
| Incidents | `CommercialFinanceIncidentService::syncNegativeBalance` (`…/Access/CommercialFinanceIncidentService.php:42`), table `commercial_finance_incidents` | Durable open/cleared/resolved record of a negative wallet, with `opened_at`/`cleared_at`. Internal (SuperAdmin) by contract. |

### 1.3 Wallet
| Item | Reference | Finding |
|---|---|---|
| Authoritative figures | `WalletService::summary` / `verifyIntegrity`; immutable `wallet_transactions` (types credit/reservation/reservation_adjustment/release/debit/reversal), `wallet_reservations`, `wallet_topups` | All thresholds can be derived from the ledger; **no new balance store is needed**. |
| Existing thresholds | none | There is **no** wallet "low", 50 % or 90 % notion anywhere in the code. The admission floor (`BusinessAccessPolicy::admissionFloorMinor`) exists and defines "insufficient funds" for the lifecycle/AI orders. |
| Funding-cycle data | `wallet_transactions` credit rows carry `balance_after_minor`, `amount_minor`, `source_type`/`source_id` (the top-up) | A "funding cycle starting at each verified top-up" is **derivable** (plan §8 recommends it) without a new table; only the **alert event** needs persistence. |

### 1.4 WhatsApp / Meta
| Item | Reference | Finding |
|---|---|---|
| Usage ledger | `WhatsAppUsageLedger::summarize` (`app/Domain/WhatsApp/Billing/WhatsAppUsageLedger.php:113`), `month()` (`:209`), `coverage()` (`:84`) | Per business number, per **UTC calendar month**: `service_delivered`, `allowance_limit` (config `services.meta.free_service_messages_per_number_month`, default 1,000), `allowance_remaining`, `evidence_complete`. |
| Honesty built in | class comment, `coverage()` | The **current month is always `period_in_progress`** → `evidence_complete` is **never true** for it; capture is **off by default** (`META_BILLING_CAPTURE_ENABLED`); late statuses can still arrive and can attribute a message to an *earlier* month. |
| Ownership | `WhatsAppBillingOwnershipService` | Who Meta bills per number (`restaurant_direct` / `orderpilot` / `unknown`, default unknown); pass-through is **not implemented** (contract M-3). |
| Alerts | — | None. Phase 5 has **no** allowance alert (T36 confirmed missing). |

### 1.5 Notification & delivery infrastructure
| Item | Reference | Finding / reuse |
|---|---|---|
| Email | `app/Mail/BotAlertMail.php`, `VerifyEmailMail`, `ResetPasswordMail`; `config/mail.php:17` default mailer **`log`** | Mailables + a `mail.plain` view exist. **No restaurant-facing billing email exists.** Production mail transport is an **ops prerequisite** (not evidenced anywhere in the repo). |
| Queue | `config/queue.php:16` default `database`; `docs/deployment/aws-mvp.md:91` and `infra/aws/ecs/backend-worker-task-definition.json` define the `queue:work` worker; jobs with `tries`/`backoff` exist (`GenerateCommercialStatementPdf`, `CommercialOrderBillingJob`, `SendWhatsAppMessage`) | Reusable: a queued job with backoff plus a **recovery sweeper** (the PDF job has `commercial:recover-statement-pdfs`). |
| Scheduler | `routes/console.php`; production runs it as the ECS `backend-scheduler` task (`infra/aws/ecs/backend-scheduler-task-definition.json`) | `everyFiveMinutes` + `withoutOverlapping` + `onOneServer` is the established pattern. |
| Internal alerts | `BotAlertService` (`app/Domain/Agent/BotAlertService.php:35` `problems`, `:95` `notify`) + `bot:alert` every 5 min; PR #112 adds `AiCostAnomalyMonitor` | Reusable for **SuperAdmin-facing** notices. **Not** reusable for owner notices: its cooldown is `Cache::add` (volatile; a cache flush re-sends) and it has no per-recipient record, retries or audit. |
| In-app (SuperAdmin) | `SuperAdminNotificationController::index` (`:20`) + `useAdminNotifications` | Pull-only counts (pending payments/top-ups, open incidents). Reusable surface for SuperAdmin delivery health. |
| In-app (restaurant) | `frontend/src/store/notification.store.ts` | Client-local order/WhatsApp notifications in `localStorage` — **not** a server notification centre, not reusable for billing. The Phase 8 billing hub derives its state live from `GET /billing/summary` (`BillingSummaryController.php:55`); nothing is persisted. |
| Persisted notification table | none (`Notifiable` is on `User` but no `notifications` table exists) | New persistence is required. |
| Preferences | none | There is no notification-preference model. |
| Recipients | `BusinessMember` (role owner/manager), `User.email_verified_at` | The plan says "owner dashboard + **verified owner email**". No separate business contact email is used by billing. |
| Trial | `Business::isTrialExpired` (`app/Models/Business.php:82`), immutable `trial_started_at`/`trial_ends_at` (`:56`) | `trial_ends_at` is an exact instant (approval + 14 days). **No job notifies about it today.** |

### 1.6 Verdict
Reusable as-is: the scheduler pattern, queue + worker, Mailable plumbing, `afterCommit` hooks, lifecycle transitions, incident table, ledger/summary services, the `insertOrIgnore`-on-unique-key idempotency pattern, the immutable-event model pattern, the SuperAdmin bell, `BotAlertService` for internal notices.
Must be new: a PAYG event table (not the statement-bound legacy table), delivery tracking, the detectors, an owner-facing in-app list, and a restaurant email template.

---

## 2. Missing-features matrix

| Req. | Notification | Exists? | Source of truth | Gap |
|---|---|---|---|---|
| **T35** | Trial D-4 | ❌ | `businesses.trial_ends_at` | detector, event, delivery |
| **T35** | Trial D-2 | ❌ | same | same |
| — | Trial ended (funded → active / unfunded → needs top-up) | ❌ (state is derived on screen only) | `trial_ends_at` + wallet summary | detector, event, delivery |
| **T34** | Wallet 50 % of funding cycle spent | ❌ | `wallet_transactions` | cycle reader, event |
| **T34** | Wallet 90 % | ❌ | same | same |
| — | Wallet empty / insufficient (AI orders off) | ❌ owner notice (state shown on screen; internal incident only for negative) | admission floor + `wallet.summary` | detector, event |
| — | Wallet negative | ⚠ SuperAdmin incident exists (`commercial_finance_incidents`); owner notice ❌; internal email ❌ | incident row / ledger | internal alert, optional owner event |
| — | Grace started | ❌ | `business_commercial_access_transitions` | event per transition |
| — | Paused (new QR/web orders closed) | ❌ | same | same |
| — | Recovered (healthy again) | ❌ | same | same |
| **T36** | Meta allowance 80 % (per number, per UTC month) | ❌ | `WhatsAppUsageLedger` | detector, event |
| **T36** | Meta allowance 100 % | ❌ | same | same |
| — | Meta evidence gap / unknown billing owner (internal) | ❌ | ledger `coverage`, ownership | internal alert |
| — | Top-up verified / rejected / reversed (owner) | ❌ (status visible in UI only) | `wallet_topups.status` | optional event |
| — | Top-up pending too long (SuperAdmin) | ⚠ count in bell only | `wallet_topups.submitted_at` | internal alert (age) |
| — | AI cost anomalies (internal) | ✅ **PR #112** | `ai_provider_calls` | none |
| — | Weekly statement reminders (legacy) | ✅ in-app only | statements | **out of scope; unchanged** |
| infra | Owner email transport | ❌ unverified | ops | prerequisite |
| infra | In-app notice list API/UI | ❌ | new events table | build |
| infra | Delivery retry/failure visibility | ❌ | deliveries | build |
| infra | Preferences | ❌ | — | decision (§4) |

---

## 3. Recommended notification architecture

### 3.1 Principles
1. **Events record facts, not prose.** An event stores `kind`, the restaurant, the instant, and a JSON **snapshot of the facts** (amounts in integer paisa, ids, thresholds); wording lives in translation keys so approved copy can change without touching history. No amount is recomputed at render time from anything but the snapshot.
2. **No new financial calculation.** Detectors **read** `WalletService::summary`, ledger rows, `BusinessAccessPolicy`, the lifecycle `decide()/transitions`, and `WhatsAppUsageLedger::summarize`. They never write to a wallet, hold, price, lifecycle or incident row.
3. **PAYG only.** Detectors filter `BusinessAccessPolicy::isPrepaid`; kinds are namespaced `payg_*`; legacy weekly reminders, table and UI stay untouched (contract L-11).
4. **Exactly-once creation, at-least-once delivery.** Creation is `insertOrIgnore` against a unique key; delivery is a retrying job; duplicate *emails* in the rare crash-after-send window are accepted and documented.
5. **After commit, never inside money.** Events are created after the financial transaction commits (the `walletChanged` pattern); a failure is logged and repaired by the scheduler — it can never fail or roll back a payment, order or wallet change.
6. **Estimates stay estimates.** Meta notices say "counted so far from captured delivery statuses"; none says "invoice", "confirmed" or "free guaranteed" (§3.5).

### 3.2 New persistence (two additive tables; no change to any existing table)
**`commercial_notification_events`** — immutable (model pattern of `CommercialBillingReminderEvent`)
`id uuid` · `business_id` FK (cascade) · `kind` string · `dedupe_key` string · `facts` json · `occurred_at` · `created_at` · **unique(`business_id`, `kind`, `dedupe_key`)** · index(`business_id`, `created_at`).
**`commercial_notification_deliveries`**
`id` · `event_id` FK · `channel` (`email` | `in_app`) · `recipient_user_id` nullable · `status` (`pending` | `sent` | `failed` | `suppressed` | `cancelled`) · `attempts` · `next_attempt_at` · `sent_at` · `last_error` (truncated) · `created_at` · **unique(`event_id`, `channel`, `recipient_user_id`)** · index(`status`, `next_attempt_at`).
*Alternative (fewer tables, weaker):* one table with delivery columns — rejected because it makes the event mutable and cannot track several recipients/channels. Rollback = drop both tables (nothing references them).

### 3.3 Components (smallest set)
| Component | Role | Reuses |
|---|---|---|
| `PaygNotificationDetector` (read-only service) | `forBusiness(Business, now): list<EventDraft>` — the five detectors of §3.4 | `WalletService`, `BusinessAccessPolicy`, `CommercialAccessLifecycle`, `WhatsAppUsageLedger`, ledger tables |
| `PaygNotificationRecorder` | `insertOrIgnore` into the events table; creates delivery rows for the resolved recipients | `CommercialBillingReminderService::createReminderEvent` pattern |
| `commercial:process-payg-notifications` (5–15 min, `withoutOverlapping`, `onOneServer`) | chunked per business, per-business try/catch, repairs misses | `CommercialProcessBillingRemindersCommand` pattern |
| `SendPaygNotification` queued job + `commercial:recover-payg-notifications` sweeper | email delivery with backoff, claim via `lockForUpdate skip locked`, retry and terminal failure | `GenerateCommercialStatementPdf` + its recovery command |
| `PaygNoticeMail` (one Mailable, template per `kind`) | owner email | `BotAlertMail` / `mail.plain` |
| `GET /billing/notifications` (owner/manager, tenant-scoped) | in-app list = events with their live "still applies" flag | Phase 8 role split |
| SuperAdmin delivery monitor | failed/stuck deliveries in the existing bell + a `BotAlertService` problem `payg_notice_delivery_failing` | `SuperAdminNotificationController`, PR #112 alert path |

A **hook** on the lifecycle transition (after commit) and on verified top-ups requests an immediate evaluation for promptness; the scheduler remains the safety net (same split as Phase 7).

### 3.4 Per-notification design

Common to all rows: recipients = **owner-role members with a verified email** for email; **owner + manager** (read-only) for in-app (consistent with Phase 8); never another tenant (tenant isolation test). SuperAdmin-only notices go through `BotAlertService`/the bell, never to a restaurant.

#### A. Trial D-4, D-2, ended (T35)
| | |
|---|---|
| Authoritative data | `businesses.trial_ends_at` (immutable instant = approval + 14 days) and, for "ended", the wallet summary / admission floor at that instant |
| Trigger | D-4: first run with `now ≥ trial_ends_at − 96 h` **and** `now < trial_ends_at − 48 h`. D-2: `now ≥ trial_ends_at − 48 h` and `now < trial_ends_at`. Ended: `now ≥ trial_ends_at` (within a catch-up window). **RECOMMENDATION:** instant-based, not calendar-day-based, because the end is an exact instant and PAYG has no weekly cut-off; differs on purpose from the legacy local-date rule. |
| Recipient / channel | owners: email + in-app. In-app also shows the countdown already derived by the billing hub |
| Dedupe | `(business, payg_trial_d4, trial_ends_at epoch)`, `payg_trial_d2`, `payg_trial_ended` — exactly one logical notice each, however often the scheduler retries (T35) |
| Timezone | none needed for firing (instants). **Display** uses the business timezone (`Asia/Karachi` default; no DST). Delivery-hour quiet windows are a decision (§4) |
| Retry / failure | email job backoff; in-app is the event itself, unaffected by email failure |
| Cancellation | D-4/D-2 become `cancelled` if the restaurant is suspended/archived or leaves PAYG before sending; a stale D-4 (already past D-2) is **skipped, never sent late** |
| Content facts | days left, exact end instant, whether the wallet already holds funds (`available_minor`), whether top-up is needed; "ended" variant `funded` vs `needs_top_up`. **No claim that a rate will be charged** beyond what the billing hub already shows |
| Approval | wording; whether D-4/D-2 apply when the wallet is already funded (RECOMMENDATION: yes, shorter variant); quiet hours |

#### B. Wallet funding-cycle 50 % / 90 % (T34)
| | |
|---|---|
| Meaning — **NOT decided** | The plan only *recommends* (§8): a **funding cycle starts at each verified top-up**; the denominator is the **spendable amount right after that credit** (balance after credit); "spent" = settled commission/add-on **debits minus their reversals/refunds** since the cycle start; **open holds are shown separately and never counted as spent**. A new verified top-up closes the current cycle and starts a new one. Exact wording: "50 % of your funded wallet cycle has been spent". **You must approve this definition (§4 D1).** |
| Authoritative data | `wallet_transactions` (credit row = cycle start; debit/reversal rows since), read through a small `WalletFundingCycleReader` that must agree with `WalletService::summary` (parity test) — no stored counters |
| Trigger | After a wallet change (afterCommit) and on the scheduled sweep: the cycle's consumed ÷ denominator crosses 50 % / 90 % |
| Dedupe | `(business, payg_wallet_50 | payg_wallet_90, credit_transaction_id)` — once per cycle per threshold, even when settlements and refunds push it across and back (T34). **RECOMMENDATION:** a refund that drops consumption back below a threshold never re-fires it and never un-sends it |
| Edge cases | denominator ≤ 0 (credit made while negative) → **no percentage notice**; use the empty/negative notices instead. Top-ups during the trial open a cycle but nothing is consumed until the trial ends (commission is 0 %, T04), so no alert can fire in the trial. A 90 % that is crossed in one settlement also emits the 50 % only if not already sent (both recorded, one delivery digest — decision) |
| Recipient / channel | owners: email + in-app; in-app shows live *reserved for orders* separately |
| Cancellation | `cancelled` if a new top-up closes the cycle before delivery |
| Approval | the cycle definition (D1), thresholds (50/90 are the plan's; no other default), wording, whether to send a digest |

#### C. Wallet empty / insufficient (AI orders off) and negative
| | |
|---|---|
| Meaning | **Empty/insufficient** = available funds below the admission floor after the trial (contract L-2/W-2; the state the billing hub and `ai_orders.reason_code` already derive). **Negative** = the wallet below zero after a reversal (incident, contract L-9) |
| Authoritative data | `BusinessAccessPolicy` (works even when the lifecycle mode is `off`) for empty; `commercial_finance_incidents` for negative |
| Trigger | Empty: transition `funded → insufficient` (post-commit hook + sweep); event id = the lifecycle transition when tracking is on, else `(business, payg_wallet_empty, episode start)`. Negative: incident `opened_at` |
| Recipient | Empty: owners (email + in-app). **Negative: SuperAdmin internal** (existing incident queue + a `BotAlertService` problem, durable key = incident id). An **owner** notice about a negative balance is a **separate product decision** (wording about a bank recall is sensitive; plan §8 only mandates the SuperAdmin incident) |
| Dedupe | per episode (transition/incident id) — a wallet oscillating around the floor does not re-notify; recovery is its own notice (§E) |
| Cancellation | superseded when funds are restored before delivery (`cancelled`); the in-app item stops showing as active |
| Approval | owner wording; whether to notify owners of a negative balance at all |

#### D. PAYG grace / pause / recovery
| | |
|---|---|
| Authoritative data | `business_commercial_access_transitions` rows (`from_state`, `to_state`, `grace_ends_at`, `trigger`) |
| Trigger | One event per **new transition row** (hook in `reconcile()` after commit, plus sweep): `healthy→grace`, `grace→paused`, `grace/paused→healthy` |
| Gate | **Only in `enforce` mode.** In `observe` the restaurant is not restricted, so an owner notice would be false; observe produces internal events only. In `off` nothing is recorded, so nothing is sent |
| Dedupe | `(business, payg_access_<to_state>, transition_id)` |
| Content facts | state, `grace_ends_at` (exact instant), which public channels close (from the configured policy, never assumed), what stays available. **No default grace length exists** (L-1): copy never quotes "72 hours" |
| Suspension | If `is_active = false`, **never** send "recovered/restored" — suspension wins (L-3, T16) |
| Cancellation | a pending "paused" notice is cancelled if the restaurant recovers before it is sent; a pending "grace" notice is replaced by "paused" only if both still apply |
| Approval | enable owner notices in `enforce`; wording; whether a **"grace ends soon"** reminder exists and when (requires an approved grace length — otherwise not built); per-channel policy copy |

#### E. Recovery / top-up outcomes
| | |
|---|---|
| Recovery | covered by D (`→ healthy`) and, for funding, by the verified top-up transaction |
| Top-up outcome to owner (verified / rejected / reversed) | `wallet_topups.status` transition; dedupe `(business, payg_topup_<status>, topup_id)`; **optional** (approval). Never include another tenant's reference or proof |
| **Pending claim too old (SuperAdmin)** | `wallet_topups.submitted_at` + status pending; internal alert through `BotAlertService`; dedupe `(topup_id, age bucket)`. Threshold = **product decision, no default** (RECOMMENDATION to propose 24 h for review) |
| Reversal of a verified top-up | internal incident already exists; owner notice optional (as C) |

#### F. Meta allowance 80 % / 100 % (T36)
| | |
|---|---|
| Authoritative data | `WhatsAppUsageLedger::summarize(startOfUtcMonth, endOfUtcMonth, businessId)` → per-number `months[YYYY-MM].service_delivered` vs `allowance_limit` (config, default 1,000: plan §6.1, "externally verified as of 12 Nov 2026" — must be **re-confirmed at launch**) |
| Trigger | scheduled sweep (volume-driven, not time-driven): `service_delivered ≥ 0.8 × limit` and `≥ limit` for the **current UTC month**, **per phone number** (two numbers → separate counters and events, T36) |
| Dedupe | `(business, payg_meta_allowance_80 | _100, phone_number_id, 'YYYY-MM')` |
| Month boundary | UTC calendar month (Phase 5 / contract §15.8 — Meta's billing timezone per WABA is **still open**). **RECOMMENDATION:** emit only for the *current* UTC month; a late status that moves a message into a past month never creates a retroactive notice |
| **Honesty rules (binding)** | The current month is always `period_in_progress` and `evidence_complete = false`. Wording must be "**counted so far** from delivery statuses OrderPilot captured; Meta's own count is authoritative". It must **not** say the allowance is confirmed, used up "for free", or that charges apply. At 100 % the text may say further service conversations **may** be billed by Meta per its terms — never an amount. Nothing is sent when capture is off, coverage is `no_evidence`/`capture_disabled`, or the number's billing owner is unknown (then internal only) |
| Recipient | Owner billed directly by Meta (`restaurant_direct`): owners (email + in-app, informational). Billed to OrderPilot (`orderpilot`): **SuperAdmin internal** cost notice (pass-through is not implemented, M-3; no restaurant charge). `unknown`: internal `meta_billing_evidence_gap` only |
| Cancellation | none within a month (counts only grow); a new month starts new keys |
| Approval | wording; whether owners are told at all; the allowance value re-confirmation; 80/100 are the plan's; billing-owner data source (contract §15.5) |

### 3.5 What is never sent
No notice contains: an invoice claim for any Meta/AI figure; an estimate presented as confirmed; a payment reference, proof or another tenant's data; a price, SKU or grace length that is not approved; a statement that service is paused while the lifecycle is in `observe`.

### 3.6 Failure and retry
| Case | Behaviour |
|---|---|
| Event creation fails | logged; the scheduled sweep re-derives and creates it (idempotent) |
| Mail transport failure | job retries with backoff (**RECOMMENDATION** 1 m, 5 m, 30 m, 2 h, 6 h; `tries` 6) → delivery `failed`, visible to SuperAdmin; the **in-app** notice is unaffected |
| Worker down / delayed | the sweeper (`commercial:recover-payg-notifications`) picks up `pending`/due deliveries; a notice older than its relevance window (e.g. a D-4 after D-2 passed) is `cancelled`, not sent late |
| Recipient has no verified email | `suppressed` (reason recorded); in-app only; SuperAdmin sees the count |
| Crash after SMTP accepts, before `sent` is stored | one duplicate email is possible (documented, accepted) |
| Mail transport misconfigured (`log` mailer in production) | a **startup/readiness check** and a SuperAdmin alert; emails are never marked `sent` for the `log`/`array` mailer in a non-test environment |

### 3.7 Activation and rollout (flags stay OFF)
`COMMERCIAL_PAYG_NOTIFICATIONS_MODE` = `off` (default, nothing runs) · `observe` (detectors run, events recorded and visible to SuperAdmin; **no email, no owner in-app**) · `on` (deliver). Per-kind kill switches are a RECOMMENDATION. Rollout follows the plan: observe → shadow review of the events against staging data → enable per cohort. This task adds none of it.

---

## 4. Product decision matrix

Suggested values are **RECOMMENDATIONS**, not approvals. "Blocks" = must be decided before that notification is built.

| # | Decision | Suggested (RECOMMENDATION) | Blocks |
|---|---|---|---|
| D1 | Meaning of wallet 50 %/90 %: funding-cycle definition (§3.4 B) | Plan §8 v1: cycle starts at each verified top-up; denominator = spendable after the credit; spent = debits − reversals; holds shown separately; new top-up closes the cycle | T34 |
| D2 | Wording of every owner notice (EN + Urdu-ready), including the exact "50 % of your funded wallet cycle has been spent" | Facts-only templates, no jargon, no internal names | all |
| D3 | Recipients: owner only vs owner+manager; multiple owners | Email: every active owner with verified email. In-app: owner + manager (read-only) | all |
| D4 | Preferences / opt-out | None in v1: transactional, mandatory billing notices | all |
| D5 | Trial timing: instant vs local calendar day; quiet hours; send when already funded | Instant-based D-4/D-2; no quiet hours in v1; shorter variant when funded | T35 |
| D6 | Grace length and per-channel policy (open) | **No default**; owner grace notices only in `enforce` with an approved length | grace/pause |
| D7 | "Grace ends soon" reminder (when) | Not built until D6 is approved | grace |
| D8 | Notify owners of a **negative** balance, and wording | SuperAdmin internal only in v1 | negative |
| D9 | Meta allowance value (1,000), month boundary (UTC vs WABA timezone), and whether to tell owners | Re-confirm 1,000 at launch; UTC month; inform direct-billed owners; internal for OrderPilot-billed/unknown | T36 |
| D10 | Wallet "empty/insufficient" meaning for owners | = below the admission floor after trial (what the billing hub already shows) | empty |
| D11 | Top-up outcome notices to owners; age threshold for pending claims | Outcome notices optional (phase 2); claim age alert threshold decided by finance | top-up |
| D12 | Digest vs separate notices when 50 % and 90 % cross together | Record both, deliver one digest | T34 |
| D13 | Production mail transport, sender identity, rate limits | Ops decision; blocks any email | all email |
| D14 | Retention of notification events/deliveries | Match Meta capture retention class or 400 days; no PII beyond ids | all |

---

## 5. Idempotency and concurrency

| Concern | Design |
|---|---|
| Exactly-once events | `insertOrIgnore` on `unique(business_id, kind, dedupe_key)`; detectors are pure functions of authoritative data, so running them twice, in parallel, or after a crash yields the same keys |
| Parallel schedulers / workers | `withoutOverlapping` + `onOneServer` reduce it; correctness never depends on them (the unique key is the guard). Delivery claim: `UPDATE … SET status='sending' WHERE id = ? AND status='pending'` or `SELECT … FOR UPDATE SKIP LOCKED`, so two workers never send one delivery |
| Delayed queue | a delivery re-checks its event's **relevance** at send time (still applicable? cancelled?) — a late "grace started" after recovery is `cancelled` |
| Race with money | hooks run after commit; detectors only read; **no lock is taken on wallet or lifecycle rows** beyond what `reconcile()` already takes (no new lock order → no deadlock risk; verified by the existing lifecycle concurrency tests staying green) |
| Wallet oscillation | cycle and episode keys, not timestamps; no re-fire when balance crosses back and forth (T34) |
| Replay | re-running the whole history creates **zero** new events; a replay tool re-derives and reports differences without sending |
| Two top-ups close together | each credit row is its own cycle key; the earlier cycle's pending notices are `cancelled` |
| Tenant isolation | every query is `business_id`-scoped; the in-app API scopes by the active business; recipients resolved only from that business's members |
| Time | all comparisons on UTC instants; display in the business timezone; Meta months UTC |
| Failure isolation | detector exceptions are caught per business and logged; never propagate into order, wallet or scheduler flows (same as `walletChanged`) |

---

## 6. Test plan

**Unit / SQLite feature (Laravel):** one test class per detector with `Carbon::setTestNow`:
trial D-4/D-2/ended boundaries (exact second, stale D-4 skipped, funded vs unfunded ended, suspended cancelled, legacy weekly never); wallet cycle (50/90 once per cycle, refunds backtrack without re-fire, holds not counted, two top-ups, denominator ≤ 0, trial top-up with zero consumption, parity with `WalletService::summary` and `verifyIntegrity`); access (one event per transition, `observe` produces no owner event, suspension never says restored, grace not reset by oscillation, recovery cancels pending); negative wallet (internal only); Meta (80/100 per number, two numbers independent, current month only, capture off / `no_evidence` / unknown owner → no owner notice, wording never contains "invoice"/"confirmed"); top-up outcome and claim-age alert; recipient resolution (verified email only, multiple owners, no cross-tenant); the idempotent recorder (second call creates nothing); API (tenant isolation, owner/manager read-only, other roles forbidden); flag modes (`off` creates nothing, `observe` sends nothing).
**Delivery tests (Mail::fake / Queue::fake):** success, transport failure → backoff → `failed`, crash-window duplicate documented, suppression without verified email, relevance check at send time, `log` mailer in production refused, sweeper recovery of stuck `sending`.
**PostgreSQL (through the disposable runner):** parallel detector runs → one event per key; parallel workers → one delivery send per row (`SKIP LOCKED`); a wallet change racing a detector run (no deadlock, no false notice); transition hook racing the 5-minute reconcile; migration rollback/re-apply of the two tables (extend `PostgresBillingMigrationRollbackTest`); query-count/index checks at volume (like the PR #112 overhead test: ≤ N statements for 10,000 restaurants, existing indexes).
**Integration / E2E:** seeded flow trial → D-4 → D-2 → ended → top-up → cycle 50/90 → empty → grace → paused → recovery, asserting exactly the expected events and zero for weekly restaurants; one browser pass of the in-app list (UI-led, honestly classified) and the SuperAdmin delivery monitor.
**Regression guards:** AI/bot/ordering/wallet/commission suites unchanged (baseline-vs-after JUnit comparison as in PR #112); a test that fails if notification code references a wallet-mutating service.

---

## 7. Implementation sequence and estimated scope

Each step is its own small PR, flag off, with its tests; none starts before §4 approval of its decisions. Estimates are engineering effort for one developer, excluding review and ops.

| Step | Content | Needs decisions | New/changed files (approx.) | Effort |
|---|---|---|---|---|
| 1 | Foundation: 2 migrations, models, recorder, mode flag, relevance/cancel model, delivery job + sweeper, `PaygNoticeMail` shell, read API, SuperAdmin delivery monitor + `BotAlertService` problem | D3, D4, D13, D14 | ~14 files, ~30 tests | 3–4 days |
| 2 | **Trial** D-4/D-2/ended (no financial calculation — lowest risk first) | D2, D5 | ~4 files, ~14 tests | 1–1.5 days |
| 3 | **Access** grace/pause/recovery from transitions + hooks | D2, D6, D7 | ~4 files, ~16 tests | 1.5–2 days |
| 4 | **Wallet** cycle reader + 50/90, empty, internal negative | D1, D2, D8, D10, D12 | ~5 files, ~22 tests (+PG parity/race) | 3–4 days |
| 5 | **Meta** allowance 80/100 + internal evidence-gap alert | D9 | ~4 files, ~16 tests | 2 days |
| 6 | Frontend: in-app notice list in the billing hub + SuperAdmin delivery panel | D2 | ~8 files, ~18 Vitest | 2–3 days |
| 7 (optional) | Top-up outcome notices + claim-age internal alert | D11 | ~3 files, ~10 tests | 1 day |
| — | Staging evidence: real mail transport, observe-mode shadow review, E2E | D13 | — | Phase 11 |

**Total ≈ 14–19 engineering days** across 6–7 PRs. The fastest useful slice is **1 + 2** (≈ 4–5 days): it closes T35 without touching money or the lifecycle.

**Explicitly out of scope of this plan:** changing any wallet/commission/lifecycle mutation, the AI/bot stack, customer-facing storefront messages, legacy weekly reminders, activating any billing flag, legacy cohort migration.

---

## 8. Confirmation of this task's constraints
Documentation only: no code, migration, flag or notification was changed or sent; no merge, deployment, shared-database operation, inventory, conversion or Phase 11. AI prompts/models/routing, AgentRuntime/AgentKernel/tools, conversation behaviour, rate limits, ordering and wallet/commission logic are untouched.

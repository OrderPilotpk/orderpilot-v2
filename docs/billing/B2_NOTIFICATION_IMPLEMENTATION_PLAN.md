# B2 — Billing notifications & alerts: implementation plan (read-only review, NOT implemented)

**Branch:** `docs/b2-billing-notifications-plan` (from PR #112 head `a1646ea`) · **Status:** PLAN FOR APPROVAL — no code, no migration, no flag, no notification sent. **Revision 2** corrected recipient uniqueness (§3.2.1), observe→on safety (§3.7) and the delivery state machine (§3.8). **Revision 3** makes event + delivery recording atomic (§3.2.2) and permits claim-protected pre-send aborts (§3.8.2, §3.8.3, §3.8.7). **Revision 4** stores an immutable **recipient snapshot** in the event (§3.2.3), and corrects two wording inconsistencies (pre-send cancellation test wording; duplicate emails across several retries, §3.8.4). **Decisions D1–D14 remain UNAPPROVED** (§4).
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
**`commercial_notification_events`** — immutable facts (model pattern of `CommercialBillingReminderEvent`); only the columns below, none ever updated
`id uuid` · `business_id` FK (cascade) · `kind` string · `dedupe_key` string · `facts` json (**includes the reserved `recipient_snapshot`, §3.2.3**) · `occurred_at` · **`generation_mode`** (`observe` | `on`, NOT NULL, fixed at creation — §3.7) · `created_at` · **unique(`business_id`, `kind`, `dedupe_key`)** · index(`business_id`, `created_at`).

**`commercial_notification_deliveries`** — the only mutable table (delivery progress)
`id uuid` · `event_id` FK (cascade) · `channel` (`email` | `in_app`) · **`recipient_key` string NOT NULL** (§3.2.1) · `recipient_user_id` nullable FK (informational only, **not** part of any unique index) · `status` (§3.8) · `attempts` int · `next_attempt_at` · `claim_token` nullable · `lease_expires_at` nullable · `sent_at` · `last_error` (truncated, no PII) · `suppression_reason` nullable · `created_at`/`updated_at` · **unique(`event_id`, `channel`, `recipient_key`)** · index(`status`, `next_attempt_at`) · index(`status`, `lease_expires_at`).

*Alternative (fewer tables, weaker):* one table with delivery columns — rejected because it makes the event mutable and cannot track several recipients/channels. Rollback = drop both tables (nothing references them).

#### 3.2.1 Recipient uniqueness (corrected)
**Problem in revision 1:** `unique(event_id, channel, recipient_user_id)` with a nullable `recipient_user_id` does **not** prevent duplicates: in PostgreSQL (default) and SQLite, `NULL`s are distinct in a unique index, so any number of rows with a `NULL` recipient are accepted — exactly the internal-only and no-recipient cases.

**Design:** every delivery row carries a **non-null, deterministic `recipient_key`**, and uniqueness is on `(event_id, channel, recipient_key)` — all three columns `NOT NULL`, so the constraint behaves identically on PostgreSQL and SQLite and needs no partial/expression index, no `NULLS NOT DISTINCT` (PostgreSQL 15+ only) and no engine-specific syntax.

| Delivery case | `channel` | `recipient_key` | `recipient_user_id` | Initial `status` |
|---|---|---|---|---|
| An owner with a verified email | `email` | `user:<user uuid>` | the user | `pending` |
| An owner **without** a verified email | `email` | `user:<user uuid>` | the user | `suppressed` (`suppression_reason = no_verified_email`) |
| The business has **no** active owner at all | `email` | `no_recipient` | `NULL` | `suppressed` (`no_owner`) — one row, never repeated |
| In-app notice for the restaurant (owners + managers read the same item) | `in_app` | `business` | `NULL` | `pending` → `sent` immediately (it is the stored event; no external call) |
| Internal / SuperAdmin-only notice | `email` (internal) or `in_app` | `internal` | `NULL` | `pending` |

Rules: the key is **derived, never random**; recipients are resolved **once, inside the same transaction that records the event** (§3.2.2) and rows are created with `insertOrIgnore` (a replay inserts nothing new). A user who becomes an owner **after** the event is **not** back-filled (no historical sends — §3.7). If an owner's email later changes, the existing row keeps its key; the send step re-reads the *current verified address* and suppresses if it no longer exists. `recipient_user_id` is a convenience join, never a uniqueness input.

#### 3.2.2 Atomic recording of an event and its deliveries (added in revision 3)
**Problem:** if the event were inserted in one statement and its delivery rows in another, a crash between them would leave an **immutable event that can never get recipients** — the unique key would make every later recorder skip it as "already recorded".

**Design — one short transaction, no external work inside it:**
1. `BEGIN` (default isolation; no table or row locks beyond the inserts themselves).
2. **Look up the event** by `unique(business_id, kind, dedupe_key)`. **If it exists, its saved `recipient_snapshot` is the only recipient source** — go to step 5 without resolving anything (§3.2.3).
3. **Only for a new event:** resolve the recipient set — **reads only** (business members, verified emails, mode) — and build the complete `recipient_snapshot` (every `recipient_key`, §3.2.1).
4. `insertOrIgnore` the **event with its snapshot inside `facts`** (one immutable row), then **re-read the stored row**: if another recorder won the insert, **its** snapshot replaces the one just built (only the first committed snapshot ever exists).
5. `insertOrIgnore` **all** delivery rows **from the stored snapshot** (`pending`/`suppressed` initial states; suppressed rows are created here too). Observe-mode events get the snapshot but **no** delivery rows (§3.7).
6. `COMMIT`. Nothing is visible to any other connection before this point: **an event is never observable without its snapshot and its complete initial delivery set**.
No mail, queue dispatch, HTTP or any other external operation runs inside the transaction; the job/sweeper picks the `pending` rows up **after** commit (dispatch after commit, and the sweeper covers a lost dispatch).

**Properties preserved:** events stay immutable (the transaction only inserts); recipient keys stay deterministic; replays and concurrent recorders are idempotent — a later recorder finds the event, **reads its saved snapshot and resolves no members at all**, and repeats the delivery inserts as no-ops; if two overlap and resolved different member sets, only the first committed snapshot survives and **both** build deliveries from it; if two overlap, PostgreSQL makes the second `insertOrIgnore` wait for the first to commit or roll back, then ignore (or insert, after a rollback). On SQLite (single writer) transactions serialise. **Retry after failure:** a rollback leaves **neither** event, snapshot nor deliveries, and the next scheduler pass re-derives and records all of them, so there is no half-recorded state to repair.
**Defensive completeness check:** the sweeper also verifies, for events in the relevance window and `generation_mode = 'on'`, that every expected recipient key has a delivery row, and re-creates the missing row **from the event's saved snapshot** (step 5) if one is missing. With a correct implementation this never finds work (the transaction makes it impossible); it exists to make a future bug or manual data repair self-healing, and a non-zero count raises a SuperAdmin alert.
**A recipient set is a snapshot:** it is fixed by step 3–4 and stored in the event (§3.2.3); every later step — replay, concurrent recorders, the completeness check — uses **only** that stored snapshot, never today's members, so an old event is never "completed" with owners who joined later (§3.7).

**Required tests for atomic recording (SQLite and PostgreSQL):** (1) **crash between event and delivery creation** — inject a failure after the event insert and before the delivery insert: the transaction rolls back and **no event row exists**; (2) **rollback and retry** — after (1), the next recorder run creates the event and the complete delivery set exactly once; (3) **concurrent recorders** (N workers, same event) — exactly one event, the **complete** recipient set, no duplicate deliveries, no deadlock; (4) **complete set** — two owners (one unverified), the `business` in-app row and an internal row are all present in the single commit, and a second connection polling during the recording never sees an event without its rows; (5) **no external call inside the transaction** — `DB::transactionLevel()` is 0 when mail/queue dispatch occurs, and a mail transport spy is never called by the recorder; (6) replay of the recorder over history inserts nothing; (7) the completeness check finds no work after any of the above, repairs a deliberately deleted delivery row from the event's **saved snapshot** (not today's members), and alerts. The recipient-snapshot tests of §3.2.3 extend these.

#### 3.2.3 Immutable recipient snapshot (added in revision 4)
**Problem:** §3.2.1/§3.7 promise that recipients are frozen when the event is created, but nothing in the schema stored that set, and a replay or repair that "resolves recipients again" would read **today's** members — adding a newly joined owner to an old event, or dropping one who left.

**Design — reuse the existing immutable `facts` JSON (no extra column or table):** a reserved key `recipient_snapshot` is written **in the same insert as the event** (§3.2.2 step 4) and is as immutable as the event (the model forbids updates; there is no code path that edits it).
```
facts.recipient_snapshot = {
  "version": 1,
  "resolved_at": "<UTC instant>",
  "recipients": [                                   // the complete ORIGINAL delivery plan, unique by (channel, recipient_key)
    { "channel": "email",  "recipient_key": "user:<uuid>", "user_id": "<uuid>", "initial_status": "pending" },
    { "channel": "email",  "recipient_key": "user:<uuid>", "user_id": "<uuid>", "initial_status": "suppressed", "reason": "no_verified_email" },
    { "channel": "in_app", "recipient_key": "business",    "user_id": null,     "initial_status": "pending" }
  ]
}
```
It stores **identities and decisions only** — user ids, derived keys, the initial status and a reason code — **never email addresses or other PII** (the address is re-read from the user at send time). `facts` keys other than `recipient_snapshot` drive the notice content; the snapshot never reaches a template and is **stripped from the restaurant-facing API** (other members' ids are not disclosed).

**Rules:**
1. **First creation:** the snapshot is resolved and persisted **atomically with the event and its initial deliveries** (one transaction, §3.2.2).
2. **Event already exists:** replay, concurrent recording and completeness repair use **only the saved snapshot**; no member query is made for an existing event.
3. **A newly joined owner is never added** to an older event — not by replay, not by repair, not by a manual re-run.
4. **A recorded owner who later becomes inactive, loses email verification, is removed or is demoted is suppressed at delivery time** (pre-send check, §3.8.7: `recipient_inactive` / `no_verified_email_at_send` / `no_longer_owner`) and is **never replaced** by another user. The send step re-reads the *current* address and membership of **that recorded user id** only.
5. **Multiple owners:** one snapshot entry each. **No owner:** the single entry `no_recipient` (`initial_status: suppressed`, `no_owner`). **Internal events:** the single entry `internal`.
6. **Observe-mode events:** the snapshot is recorded (so the SuperAdmin shadow view can show who *would* have been notified) but **no delivery rows are created**, and it is **never used to create deliveries after the mode becomes `on`** (§3.7).
7. **Key uniqueness is unchanged:** snapshot entries use the same deterministic `recipient_key`s; the recorder rejects a snapshot with duplicate `(channel, recipient_key)` before insert, and `unique(event_id, channel, recipient_key)` on the deliveries table (all NOT NULL) stays the final guard on both PostgreSQL and SQLite.
8. **In-app is a business-level inbox, not a per-person delivery:** the single `business` entry means "this restaurant's billing notices". Who may *read* it is decided **at read time** by the viewer's current owner/manager role (§3.1 principle on tenant isolation). A person who joins later may therefore see a still-active in-app notice of their own restaurant; they never receive an **email** for an older event. Whether in-app visibility should also be frozen is a wording-level decision to confirm under **D3** (not approved).
9. A stored event without a valid snapshot (impossible after implementation; defensive) is treated as **corrupt**: no repair, **no fallback to current members**, a SuperAdmin alert.

**Required tests for the snapshot (SQLite and PostgreSQL):**
- **Owner changes** — (a) an owner **added after** the event gets no delivery on replay, repair or re-run (snapshot unchanged, row count unchanged); (b) a recorded owner **removed/deactivated after** the event keeps the snapshot entry and the delivery is **suppressed at send time** with **zero transport calls** and no replacement user; (c) email verification lost after the event → suppressed (`no_verified_email_at_send`), zero sends; (d) an owner **demoted** to manager → suppressed (`no_longer_owner`); (e) two owners → two entries; one unverified at creation → `suppressed` from the start; (f) no owner → `no_recipient`; (g) a restaurant whose owner changes between D-4 and D-2 → the D-2 event snapshots the **new** owner, the D-4 event keeps the **old** one.
- **Missing-delivery recovery** — delete a delivery row (any recipient): the sweeper recreates it **from the snapshot**, even though membership has changed since (a left owner's row is recreated and then suppressed at send; a new owner's row is **not** created); a missing/invalid snapshot → alert, **no repair, no fallback**; repeated repair runs change nothing.
- **Concurrent recorders** — N workers record the same event while the member set is changed between their resolutions: exactly **one** event, exactly **one** snapshot (the first committed), every recorder builds deliveries **from that snapshot**, no duplicate delivery, complete set; a recorder arriving later performs **no member query** (query log assertion); the same on SQLite with serial transactions.
- **Observe** — an observe event stores a snapshot and **zero** deliveries; after `observe → on` a recorder/sweeper run still creates none (§3.7).
- **Immutability / privacy** — an attempt to update the event's `facts` (snapshot) is rejected; the snapshot holds no e-mail address; the restaurant API response omits `recipient_snapshot`; a duplicate `(channel, recipient_key)` entry is rejected before insert.

**Required tests for the uniqueness design of §3.2.1 (SQLite and PostgreSQL):** (a) N parallel workers recording the same event deliveries → exactly one row per `(event, channel, recipient_key)`; (b) the same for the `no_recipient`, `business` and `internal` keys (the cases a nullable column would let through); (c) replaying the whole recorder over history creates zero rows; (d) a business with two owners, one unverified → two rows (`pending`, `suppressed`), no more on replay; (e) an owner added after the event gets no row; (f) the unique index rejects a manual duplicate insert on both engines (proving the constraint, not just the application check); (g) no column of the unique index is nullable (schema assertion).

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
| Mail transport failure | transient failure → back to `pending` with the next backoff; at the attempt limit → `failed` (permanent), visible to SuperAdmin; the **in-app** notice is unaffected. Exact transitions: §3.8 |
| Worker down / delayed | the sweeper (`commercial:recover-payg-notifications`) re-releases expired leases and picks up due `pending` deliveries; a notice older than its relevance window (e.g. a D-4 after D-2 passed) is `cancelled`, not sent late (§3.8) |
| Recipient has no verified email | `suppressed` (reason recorded); in-app only; SuperAdmin sees the count |
| Crash after SMTP accepts, before `sent` is stored | **at-least-once** delivery: the lease expires and the delivery is retried, so **a duplicate email is possible — and, if the same crash or expiry recurs on later attempts, several duplicates**, bounded by the attempt limit. Documented and accepted; mitigated, not eliminated (§3.8.4) |
| Mail transport misconfigured (`log` mailer in production) | a **startup/readiness check** and a SuperAdmin alert; emails are never marked `sent` for the `log`/`array` mailer in a non-test environment |

### 3.7 Activation and rollout (flags stay OFF) — observe → on safety (corrected)
`COMMERCIAL_PAYG_NOTIFICATIONS_MODE` = `off` (default, nothing runs) · `observe` (detectors run, events recorded and visible to SuperAdmin; **no delivery rows for owners, no email, no owner in-app**) · `on` (record and deliver). Per-kind kill switches are a RECOMMENDATION. Rollout follows the plan: observe → shadow review against staging data → enable per cohort. This task adds none of it.

**Prohibition (binding):** events created while the mode was `observe` (or `off`) must **never** be delivered after the mode becomes `on`. Switching the flag must not release a backlog of historical notices ("your trial ends in 2 days" about a trial that ended last week; a "paused" notice for a restaurant that recovered).

**Durable eligibility marker — `generation_mode` on every event (§3.2):**
1. The detector stamps each event with the mode **in force at the instant it is recorded** (`observe` or `on`); it is part of the immutable event and is **never updated**. There is **no code path that promotes** an `observe` event to `on` (no "release", no backfill command, no flag-driven re-evaluation).
2. **Only events with `generation_mode = 'on'` ever get delivery rows or in-app visibility to owners.** Observe events appear only in the SuperAdmin shadow view. The delivery creator, the sender job, the sweeper and the in-app API each filter on it independently (defence in depth: a bug in one cannot leak an observe event).
3. Because the dedupe key is unique per `(business, kind, key)`, a condition already recorded in `observe` is **not re-recorded** as `on` later: after activation, **a notice whose moment passed during observe is simply not sent** (the first owner-visible notice of each kind comes from an occurrence that happens while `on`). This is deliberate and is the price of the prohibition; D-4/D-2 for a restaurant already inside the window at activation is therefore **not** sent late unless the product owner explicitly approves a separate, bounded "activation catch-up" rule (not proposed; not built).
4. **Flag transitions:** `off → observe` records observe events only; `observe → on` leaves every existing event as `observe` and starts recording `on` events; `on → observe` or `on → off` makes the sender **stop** — pending `on` deliveries are **not** cancelled but are not sent while the mode is not `on`; when the mode returns to `on` each is re-checked for relevance and expires/cancels if stale (§3.8). `on → off → on` therefore cannot create a burst of stale notices.
5. The sender re-reads the **current** mode before every claim and again before the SMTP call; a mode change mid-run stops further sends within one claim.

---

### 3.8 Delivery state machine (corrected)

#### 3.8.1 States
| State | Meaning | Terminal? |
|---|---|---|
| `pending` | Waiting to be sent: either never attempted, or between retries (`next_attempt_at` says when) | no |
| `sending` | **Leased** by exactly one worker (`claim_token`, `lease_expires_at`). It is **before** the external send until the worker's final pre-send check passes (§3.8.3); only after that is a send possibly in flight | no |
| `sent` | The mail transport accepted it (email), or the stored event is visible (in-app) | **yes** |
| `failed` | Permanent: attempts exhausted or a permanent transport error; kept for SuperAdmin follow-up | **yes** |
| `cancelled` | No longer relevant before it was sent (condition cleared, relevance window passed, superseded, restaurant suspended/left PAYG) | **yes** |
| `suppressed` | Deliberately not sent: no verified email, no owner, internal-only, mailer not a real transport in a non-test environment, recipient lost the address | **yes** |

#### 3.8.2 Transitions (every change is a single compare-and-set `UPDATE`; no row is ever "read then written" without the guard)
| From → To | Trigger | Guard / effect |
|---|---|---|
| (new) → `pending` / `suppressed` | recorder (§3.2.1) | `suppressed` rows are created already terminal |
| `pending` → `sending` | **atomic claim** | see 3.8.3 |
| `sending` → `sent` | transport accepted | `… SET status='sent', sent_at=now() WHERE id=? AND status='sending' AND claim_token=?` (0 rows = lease was lost: do nothing) |
| `sending` → `pending` | transient failure (timeout, 4xx/5xx temporary) | `WHERE id=? AND claim_token=?`; set `next_attempt_at = now + backoff(attempts)`, `last_error`, clear the lease |
| `sending` → `failed` | permanent failure, or `attempts ≥ max` (**RECOMMENDATION** 6, backoff 1 m, 5 m, 30 m, 2 h, 6 h) | `WHERE … claim_token=?`; SuperAdmin-visible |
| `sending` → `pending` | **lease expired** (worker crashed/hung) | sweeper only, §3.8.5 |
| `sending` → `cancelled` | **pre-send abort**: relevance check fails after the claim (stale trial notice, condition cleared, relevance window passed, restaurant suspended/left PAYG) | `WHERE id=? AND status='sending' AND claim_token=?`; clears the lease; **permitted only before the transport call has started** (§3.8.7) |
| `sending` → `suppressed` | **pre-send abort**: recipient no longer eligible (lost verified email, user inactive/removed) or the mail transport is unusable (`log`/`array` mailer or missing configuration in a non-test environment) | same guard; reason recorded; only before the transport call |
| `sending` → `pending` | **pre-send abort**: notification mode is no longer `on` (switched to `off`/`observe` after the claim) | same guard; releases the lease and **refunds the attempt** (`attempts = attempts − 1`, `next_attempt_at = now + re-check interval`); **not** cancelled, so a brief toggle loses nothing (§3.7 point 4); stale ones expire later by relevance |
| `pending` → `cancelled` | relevance check fails before any claim (sweeper/creator side) | `WHERE id=? AND status='pending'` |
| `pending` → `suppressed` | recipient no longer eligible at send time | `WHERE id=? AND status='pending'` |
| any terminal → anything | — | **forbidden** (a terminal row never changes) |

#### 3.8.3 Atomic claim, and no transaction held open during the external call
1. The claim is **one short statement** (or one short transaction that is committed before anything external happens): `UPDATE commercial_notification_deliveries SET status='sending', claim_token=:new_uuid, lease_expires_at=now()+:lease, attempts=attempts+1 WHERE id=:id AND status='pending' AND next_attempt_at <= now() AND (<mode is on>)`. The worker proceeds only if it updated **exactly one row**. To fetch candidates without contention, a worker may first `SELECT … FOR UPDATE SKIP LOCKED` **inside that same short transaction**, claim, and **commit**. PostgreSQL uses `SKIP LOCKED`; SQLite (tests, single-writer) relies on the guarded `UPDATE` alone — the guard, not the lock, is what makes the claim atomic on both engines.
2. **No database transaction and no row lock is held while talking to SMTP/the mail API.** The sequence is: **claim** (short statement, committed) → **pre-send checks** (reads only: relevance and window, current mode, recipient still eligible with the *current* verified address, mail transport usable) → **any check fails → pre-send abort** (a single claim-token-protected compare-and-set to `cancelled`/`suppressed`/`pending`, §3.8.7, **the transport is never called**) → all checks pass → **the transport call (the point of no return)** → record the outcome with a new short compare-and-set `UPDATE`. A test asserts `DB::transactionLevel() === 0` at the moment the mail transport is called.
3. `attempts` is incremented **at claim**, so a crash during the call still counts toward the limit (no infinite crash loop).
4. The **lease** (`lease_expires_at`) must exceed the transport timeout with margin (**RECOMMENDATION:** SMTP/API timeout ≤ 30 s, lease 5 min) so a slow but healthy send is not reclaimed.

#### 3.8.4 At-least-once delivery and the duplicate-email crash window (documented, accepted)
Delivery is **at-least-once**, creation is exactly-once. If a worker crashes — or its lease expires while the send is still in flight — **after** the transport accepted the mail but **before** `sent` is stored, the lease expires, the delivery returns to `pending`, and the next worker **sends the same notice again**. The recipient may receive **a duplicate email**; and because the same crash or lease expiry can happen again on every retry, **several duplicates are possible** — **at most one per attempt, so never more than the attempt limit in total** (`attempts` is incremented at claim, §3.8.3). This cannot be removed without transport-level idempotency; the plan accepts it because the alternative (marking `sent` *before* sending) can silently lose a notice, which is worse for billing warnings. Mitigations (not guarantees): a **stable `Message-ID` derived from the delivery id** (clients and many providers collapse identical IDs), the provider idempotency key where the chosen transport offers one (decision D13), a short window by keeping the lease just above the timeout, and compare-and-set on the outcome so a **late finisher cannot overwrite** a newer state. In-app delivery has no such window (it is the stored event).

#### 3.8.5 Lease expiry and worker-crash recovery (the sweeper)
`commercial:recover-payg-notifications` runs every few minutes and does two idempotent things: (1) `UPDATE … SET status='pending', claim_token=NULL, lease_expires_at=NULL, next_attempt_at=now() WHERE status='sending' AND lease_expires_at < now()` — if `attempts ≥ max` the same statement targets `failed` instead; (2) dispatches due `pending` deliveries whose job was lost. A worker that wakes up after its lease was reclaimed fails its compare-and-set (`claim_token` no longer matches) and **writes nothing**; its email may already have gone out (the duplicate window above).

#### 3.8.6 Cancellation and suppression rules
- **Relevance is checked before the claim (to avoid claiming needlessly) and again after it, immediately before the transport call.** Because the claim (`pending → sending`) precedes the second check, the abort must be possible **from `sending`**: if the condition cleared (funds restored, transition superseded, restaurant suspended/left PAYG) or the relevance window passed (e.g. D-4 after D-2 became due) the delivery goes `sending → cancelled`; if the recipient became ineligible or the transport is unusable it goes `sending → suppressed`; if the mode is no longer `on` it goes back to `pending`. All three are claim-token-protected and **only before the transport call starts** (§3.8.7). The event itself is never changed.
- Once the transport call has **started**, the send **cannot be recalled** (§3.8.7). A cancellation condition that appears during or after the call takes effect only for **retries**: if that attempt then fails transiently, the delivery goes to `cancelled` instead of back to `pending`.
- Suppression is a deliberate, recorded outcome, never silent: it carries `suppression_reason` and appears in the SuperAdmin delivery monitor.
- In non-test environments a delivery is **never marked `sent` through the `log` or `array` mailer**; it becomes `suppressed (mailer_not_configured)` and raises the SuperAdmin alert (§3.6).

#### 3.8.7 Pre-send aborts and the remaining race (added in revision 3)
**Point of no return.** The transport invocation is the only irreversible step. Everything between the claim and that invocation is a read-only check, and a failed check **aborts without any external call**. The abort is a compare-and-set on `claim_token` (`WHERE id=? AND status='sending' AND claim_token=?`), so a worker whose lease was reclaimed cannot cancel or suppress the new owner's delivery.

| Pre-send abort case | Transition | Reason recorded | External sends |
|---|---|---|---|
| **Stale trial notice** (D-4 after D-2 became due; D-2 after `trial_ends_at`; trial changed/ended; restaurant suspended or left PAYG) | `sending → cancelled` | `stale` / `condition_cleared` | **0** |
| **Recipient verification loss** (email no longer verified, user inactive/removed, address gone) | `sending → suppressed` | `no_verified_email_at_send` | **0** |
| **Mode switched off / to observe after the claim** | `sending → pending`, attempt refunded (not cancelled) | `mode_not_on` | **0** |
| **Unusable mail transport** (`log`/`array` mailer or missing configuration outside tests, transport health check failing) | `sending → suppressed` | `mailer_not_configured` (+ SuperAdmin alert) | **0** |

A `suppressed (mailer_not_configured)` row is terminal; after the operator fixes the transport, such notices are **not** re-sent automatically. A bounded, explicit replay tool (relevance window only, `generation_mode = 'on'` only, SuperAdmin-initiated) is the only way — **not built or proposed here; it needs a decision with D13.**

**The remaining race, stated accurately.** The abort checks and the transport call are separated by a small gap, and a notice may be sent even though its condition cleared (or the mode was switched off) **after the final pre-send check**: during that gap, during the call itself (up to the transport timeout), or after the transport accepted the message. This cannot be closed without holding a database lock or transaction across the external call, which this plan prohibits. Consequences, all accepted: (a) at most the deliveries **already past their final check** (at most one per worker) can still go out after a mode switch-off — switching the mode off stops every *later* claim; (b) a notice can be true when decided and stale on arrival (an email in an inbox is never recalled); (c) a late failure then cancels instead of retrying. Short transaction boundaries, lease recovery and at-least-once delivery (§3.8.4–5) are unchanged by this section.

**Required tests for pre-send aborts (SQLite and PostgreSQL):** with a **mail transport spy**, for each case in the table — stale trial notice, recipient verification loss, mode switched off between claim and send, unusable transport — assert the **spy was called zero times**, the delivery ends in the stated state with the stated reason and lease cleared, `attempts` is unchanged for the mode case, and no other delivery is affected; a worker with a **stale `claim_token` cannot** cancel/suppress/release (0 rows updated); aborts happen with `DB::transactionLevel() === 0`; the abort path is repeatable by the sweeper without effect; **after the transport call has started** a condition change does **not** abort (spy called once; outcome CAS only), and a transient failure in that case ends in `cancelled`; a documented-race test (mode flipped after the final check) shows one send and no second one.

**Required tests:** claim concurrency (N workers, one winner) on PostgreSQL and SQLite; claim only when `next_attempt_at ≤ now` and the mode is `on`; `attempts` increments at claim; **no open transaction during the transport call**; success CAS; transient failure → backoff schedule; attempt limit → `failed`; permanent error → `failed` immediately; lease expiry → sweeper re-release; **simulated crash(es) between transport accept and `sent`** → the retry re-sends (one duplicate per crashed attempt), repeated crashes produce **at most `max attempts` sends in total** and then `failed`, and the late finisher's CAS writes nothing; **pre-send abort of a `sending` delivery** (cancelled/suppressed/pending) **with a matching claim token, zero transport calls**, a stale token cannot abort, and **no abort once the transport call has started** (§3.8.7); relevance re-check before the claim and again before the call; suppression reasons; terminal states immutable; replay of the sweeper changes nothing; a stale `on` delivery is cancelled, not sent, after a flag round-trip.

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

### 4.1 Decision checklist for the first slice (foundation + trial D-4/D-2/ended)

**Nothing below is approved by this document.** D1–D14 stay **UNAPPROVED**; the checklist only shows which of them would need your sign-off before the first slice can start, and which keep everything else blocked.

| Decision | Needed for the **first trial slice**? | Status |
|---|---|---|
| D2 Wording — **trial notices only** (D-4, D-2, ended; funded and unfunded variants; EN + Urdu-ready) | **Yes** | ☐ awaiting approval |
| D3 Recipients — owners (verified email) for email; owner + manager read-only for in-app | **Yes** | ☐ awaiting approval |
| D4 Preferences — none in v1 (mandatory billing notices) | **Yes** | ☐ awaiting approval |
| D5 Trial timing — instant-based; quiet hours; shorter variant when funded | **Yes** | ☐ awaiting approval |
| D13 Production mail transport, sender identity, idempotency/`Message-ID` support | **Yes** (any email) — can be approved for *observe* without it | ☐ awaiting approval / ops |
| D14 Retention of events and deliveries | **Yes** | ☐ awaiting approval |
| Technical approvals: the two tables and `recipient_key` uniqueness (§3.2.1), atomic event + delivery recording with an immutable recipient snapshot (§3.2.2–3.2.3), `generation_mode` observe→on prohibition (§3.7), delivery state machine with pre-send aborts and the at-least-once duplicate/late-send windows (§3.8), mode flag default `off` | **Yes** | ☐ awaiting approval |
| D1 Wallet cycle meaning (50/90 %), D12 digest | No — **blocked** | ☒ blocked until decided |
| D6 Grace length / per-channel policy, D7 "grace ends soon" | No — **blocked** | ☒ blocked |
| D8 Owner notice of a negative balance | No — **blocked** | ☒ blocked |
| D9 Meta allowance value, month boundary, owner wording | No — **blocked** | ☒ blocked |
| D10 Wallet "empty" owner wording | No — **blocked** | ☒ blocked |
| D11 Top-up outcome notices, claim-age threshold | No — **blocked** | ☒ blocked |

The first slice touches **no money, no lifecycle and no Meta data**: it reads only `trial_ends_at` (and the wallet summary for the funded/unfunded variant of the "ended" notice), so the blocked decisions do not hold it up. Recommended order after approval: observe-mode run first (events only), review, then enable owner delivery — never the reverse.

---

## 5. Idempotency and concurrency

| Concern | Design |
|---|---|
| Exactly-once events | `insertOrIgnore` on `unique(business_id, kind, dedupe_key)`; detectors are pure functions of authoritative data, so running them twice, in parallel, or after a crash yields the same keys |
| Parallel schedulers / workers | `withoutOverlapping` + `onOneServer` reduce it; correctness never depends on them (the unique key is the guard). Delivery claim: one guarded `UPDATE … SET status='sending', claim_token, lease_expires_at WHERE id=? AND status='pending' AND next_attempt_at<=now()` (optionally with `FOR UPDATE SKIP LOCKED` on PostgreSQL), committed **before** any external call — §3.8.3 |
| Delayed queue | a delivery re-checks its event's **relevance** and the **current mode** before the claim and again after it, before the transport call, with a claim-protected abort (`sending → cancelled/suppressed/pending`, §3.8.7) — a late "grace started" after recovery is `cancelled`; after a flag round-trip a stale `on` delivery is cancelled, an `observe` event is never delivered (§3.7) |
| Event without recipients | event + initial deliveries are inserted in **one short transaction** (§3.2.2): a crash rolls back both; no external call inside; a defensive completeness check repairs from the recorded recipient set |
| Recipients drifting after creation | immutable `recipient_snapshot` in the event (§3.2.3); replay/repair/concurrent recorders read only it; send-time checks suppress, never replace |
| Duplicate deliveries | non-null `recipient_key` + `unique(event_id, channel, recipient_key)` (§3.2.1): replays and parallel recorders insert nothing twice, including the internal / no-recipient / unverified-email rows |
| Worker crash | lease expiry + sweeper + compare-and-set outcome writes; at-least-once with the documented duplicate window (possibly several duplicates, bounded by the attempt limit — §3.8.4–5) |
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
**Uniqueness, mode-transition and state-machine tests (added in revision 2):** the seven uniqueness tests of §3.2.1; the **flag-transition matrix** — `off→observe`, `observe→on`, `on→observe`, `on→off→on` each asserting (i) existing `observe` events never get delivery rows or owner visibility, (ii) the sweeper and the sender ignore `observe` events even when forced, (iii) pending `on` deliveries pause while the mode is not `on` and expire/cancel (not burst-send) when it returns, (iv) a condition recorded in `observe` is not re-recorded as `on`; retry and sweeper tests (backoff schedule, attempt limit, lease expiry, repeated sweeper runs are no-ops); and the state-machine list at the end of §3.8.
**Revision 3 additions:** the atomic-recording tests of §3.2.2 and the pre-send-abort tests of §3.8.7 (transport spy called zero times in every abort case).
**Regression guards:** AI/bot/ordering/wallet/commission suites unchanged (baseline-vs-after JUnit comparison as in PR #112); a test that fails if notification code references a wallet-mutating service.

---

## 7. Implementation sequence and estimated scope

Each step is its own small PR, flag off, with its tests; none starts before §4 approval of its decisions. Estimates are engineering effort for one developer, excluding review and ops.

| Step | Content | Needs decisions | New/changed files (approx.) | Effort |
|---|---|---|---|---|
| 1 | Foundation: 2 migrations (`recipient_key`, `generation_mode`, lease columns), models, recorder, mode flag, relevance/cancel model, delivery state machine (claim/lease/CAS) + job + sweeper, `PaygNoticeMail` shell, read API, SuperAdmin delivery monitor + `BotAlertService` problem | D3, D4, D13, D14 + the technical approvals of §4.1 | ~16 files, ~65 tests (uniqueness, atomic recording, recipient snapshot, mode matrix, state machine and pre-send aborts) | 4.5–6 days |
| 2 | **Trial** D-4/D-2/ended (no financial calculation — lowest risk first) | D2, D5 | ~4 files, ~14 tests | 1–1.5 days |
| 3 | **Access** grace/pause/recovery from transitions + hooks | D2, D6, D7 | ~4 files, ~16 tests | 1.5–2 days |
| 4 | **Wallet** cycle reader + 50/90, empty, internal negative | D1, D2, D8, D10, D12 | ~5 files, ~22 tests (+PG parity/race) | 3–4 days |
| 5 | **Meta** allowance 80/100 + internal evidence-gap alert | D9 | ~4 files, ~16 tests | 2 days |
| 6 | Frontend: in-app notice list in the billing hub + SuperAdmin delivery panel | D2 | ~8 files, ~18 Vitest | 2–3 days |
| 7 (optional) | Top-up outcome notices + claim-age internal alert | D11 | ~3 files, ~10 tests | 1 day |
| — | Staging evidence: real mail transport, observe-mode shadow review, E2E | D13 | — | Phase 11 |

**Total ≈ 15–20 engineering days** across 6–7 PRs. The fastest useful slice is **1 + 2** (≈ 5–6 days): it closes T35 without touching money or the lifecycle.

**Explicitly out of scope of this plan:** changing any wallet/commission/lifecycle mutation, the AI/bot stack, customer-facing storefront messages, legacy weekly reminders, activating any billing flag, legacy cohort migration.

---

## 8. Confirmation of this task's constraints
Documentation only: no code, migration, flag or notification was changed or sent; no merge, deployment, shared-database operation, inventory, conversion or Phase 11. AI prompts/models/routing, AgentRuntime/AgentKernel/tools, conversation behaviour, rate limits, ordering and wallet/commission logic are untouched.

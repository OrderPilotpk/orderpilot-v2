# OrderPilot WhatsApp Bot — Improvement Roadmap and OpenSpec Plan

**Status:** implementation roadmap updated 17 Oct 2026; Stage 0A archived, sequencing prerequisite checkpointed, Stage 0B archived, rehearsal candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`) preserved  
**Baseline:** `01-whatsapp-current-architecture.md` and `02-whatsapp-technical-audit.md`  
**Constraint:** keep a modular Laravel monolith plus gateway adapter; preserve existing ordering/customer workflows  
**Date:** 16 October 2026 (updated 17 October 2026)

## 1. Engineering objective

Make the bot reliable under duplicate events, network ambiguity, rapid conversations, human takeover and incomplete catalog evidence **without replacing the current architecture**. Then reduce maintenance cost with small behavior-preserving refactors.

Success is **measured** by passing correctness/tenant tests and customer-facing outcomes, not by number of prompts, lines rewritten, or claimed hallucination percentage.

### Non-negotiable invariants

1. Every provider event and outbound attempt has traceable identity; retries are not assumed to be exactly-once.
2. Same-conversation turns are ordered; unrelated conversations can execute concurrently.
3. No customer-visible item/variant/price/availability claim without sufficient backend evidence; unrelated chat must not be unnecessarily blocked.
4. LLM never owns cart, totals, fulfillment state, order confirmation or payment verification.
5. Human mode blocks new AI-driven messages; precise in-flight behavior must be specified/tested.
6. Every tenant-scoped read and write is authorized server-side, including AI tools/media.
7. Existing working paths have characterization tests before extraction/refactoring.
8. Every approved change is small, reviewable and reversible where possible.

## 2. Priority and sequencing

| Stage | Proposed OpenSpec change slug | Audit IDs | Depends on | Definition of done |
|---|---|---|---|---|
| **0A — catalog grounding** | `enforce-catalog-factual-grounding` | F04 | **Implemented & Archived** (OpenSpec archived 17 Oct 2026; checkpointed on branch `checkpoint/enforce-catalog-factual-grounding`, commit `b1c0177c0082e39f695af8ec190f1d60bf66afb8`; merged in `6e6dc711`) | 18 scoped regression tests pass (163 assertions); menu items/variants/add-on availability and pricing grounded against DB evidence; mixed inquiries handled; pure amenities bypass; OpenSpec change archived; belongs to integration candidate branch |
| **Prerequisite — turn sequencing** | `serialize-conversation-turns-and-history` | F01 prerequisite | **Implemented & Checkpointed** (checkpointed on branch `checkpoint/serialize-conversation-turns-and-history`, commit `198e00f04ccda352d2e1f97e84b2c6c96e454c20`; merged in `6e6dc711`; OpenSpec active) | Migrations `2026_10_15_000002_add_inbound_turn_sequences.php` and `2026_10_15_000003_add_inbound_turn_processing_cursor.php`; `turn_sequence`, `next_inbound_sequence`, `last_processed_inbound_sequence`; FIFO turn claiming, gap deferral with backoff; `NativeChatbotEngine` history bounding; 4 ordering tests pass; belongs to integration candidate branch |
| **0B — message identity** | `fix-whatsapp-inbound-idempotency` | F01 | **Implemented & Archived** (OpenSpec archived 17 Oct 2026; checkpointed on branch `checkpoint/fix-whatsapp-inbound-idempotency`, commit `a0284fcfdb4f04044a31573f2b3301cf072df456`; merged in `6e6dc711`) | Multi-process PostgreSQL 16 concurrency reproduction and fix verification (four successful runs of the concurrency test); ingestion regression tests pass (12/12 PASS); compound unique constraint `(business_id, whatsapp_message_id)` on `messages` via migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php`; in-lock duplicate suppression and savepoint rollback deduplication; OpenSpec change archived; belongs to integration candidate branch |
| **Integration Candidate** | *All three changes combined* | F04, Seq, F01 | **Rehearsal Validated** (permanent branch `integration/whatsapp-f04-sequencing-f01`, commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`) | Isolated rehearsal worktree resolved minor hunks; combined suite passed; active branch `fix/bot-reliability-p0-transport` remains at parent `edf673d3291e5acaea9d8bb7a41dcc92d28656c1` (candidate not merged, pushed, or deployed) |
| **0C — outbound safety** | `make-whatsapp-outbound-idempotent` | F02 | **Next proposed investigation**; define send attempt lifecycle; choose storage | Same client ID cannot blindly resend after ambiguous ACK |
| **0D — acknowledgment truth** | `reconcile-whatsapp-delivery-status` | F03 | Outbound model agreement | Late read/delivered wins over local attempt error with audit preserved |
| **1A — provider administration** | `separate-meta-disconnect-operations` | F07 | Product decisions on pause/unlink/deregister | Intentional operations clearly separated; partial failure recorded |
| **1B — event persistence** | `harden-baileys-event-outbox` | F06 | Deployment storage choice | Disk failure observable; durable replay tested |
| **1C — session security** | `secure-baileys-auth-persistence` | F05 | Backup/key plan | Existing sessions migrated or recoverable; no plaintext persistence in approved target |
| **1D — media safety** | `harden-whatsapp-media-ingestion` | F08, F09 | Private storage, retention, callback design | Bounded async media path; invalid media rejected; prompt ACK |
| **1E — stalled messages** | `recover-stalled-conversation-turns` | F10 | Queue/worker config audit | Stalled cursors alert/recover without duplicate mutations |
| **1F — reconnection** | `bound-baileys-session-reconnect` | F11 | Gateway session invariants | One owned timer/socket per session; bounded retries |
| **2A — search quality** | `rank-catalog-item-resolution` | F04 (related) | Grounding acceptance contract | Exact/alias/variant scores deterministic; ambiguous matches clarified |
| **2B — measurement** | `evaluate-restaurant-conversation-quality` | F15 | Tracing labels and test data | Measured factual correctness, clarification rate, task completion |
| **2C — inbox hardening** | `secure-inbox-media-and-refresh` | F12, F13, F16 | Auth and realtime topology | No account bearer token in URLs; authorized realtime with bounded fallback polling |
| **3 — complexity reduction** | `extract-conversation-turn-handlers` | F14 | Characterization/integration tests green | Smaller handlers, unchanged precedence, outputs and side effects |

**Parallel work caution:** stages 0A/0B can be analyzed in parallel, but edit overlapping classes only in separate reviewed branches/changes. Do not combine catalog grounding with outbound/inbound transport changes in one patch.

## 3. Stage 0A, Sequencing Prerequisite, Stage 0B Completion and Stage 0C (F02) Handoff

### 3.1 Stage 0A (`enforce-catalog-factual-grounding`) — Completed & Archived

The catalog grounding change was implemented, verified, and archived on 17 October 2026:

1. **OpenSpec Archival:** Strict validation passed (`openspec validate enforce-catalog-factual-grounding --strict`) with 28/28 implementation tasks completed. The change artifacts are preserved under `openspec/changes/archive/2026-10-17-enforce-catalog-factual-grounding/`, and the baseline specification is synchronized at `openspec/specs/catalog-factual-grounding/spec.md`.
2. **Regression Test Verification:** Dedicated suite `backend/tests/Feature/CatalogFactualValidatorRegressionTest.php` has **18 tests passing (163 assertions, 100% pass)**, verifying:
   - Pure amenity inquiries (`WiFi hai?`) bypass catalog validation cleanly (`bypassed_non_menu`).
   - Mixed inquiries (amenities + menu queries) ground food/price claims against tenant DB catalog records.
   - Compound 4-word dishes and modifier prefixes preserve pricing context.
   - Tenant DB evidence authority holds without executed tools; distinguishes missing items from lookup errors.
   - Variant-specific pricing rejects base prices when variants are requested; prevents arbitrary $N \times \text{base price}$ multiplication.
   - Add-on-inclusive totals and multi-addon conjunctions (`aur`, `and`, `+`) validated and repaired.
   - Tool trace schema compliance (`added_item.add_ons` string arrays) resolved against canonical records; duplicate evidence deduplicated; cross-item contamination blocked.
   - Standalone add-on availability scoped across parent items; cross-sentence and multi-item clause segmentation blocks negation shielding.
3. **Branch & Checkpoint State:** Checkpoint commit `b1c0177c0082e39f695af8ec190f1d60bf66afb8` was created using isolated Git plumbing on branch `checkpoint/enforce-catalog-factual-grounding`. Combined into candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`). This implementation behavior belongs strictly to the integration candidate branch, and is **not yet integrated into the active branch (`fix/bot-reliability-p0-transport`) or deployed to production.**
4. **Known Unresolved Issue:** A test failure in `backend/tests/Feature/BotCartFactualIntegrityP0Test.php:2440` (`Failed asserting that null is not null` regarding order status assertion) remains a known unresolved issue (unrelated to catalog grounding and not asserted as pre-existing without independent baseline comparison).

### 3.2 Prerequisite (`serialize-conversation-turns-and-history`) — Completed & Checkpointed (OpenSpec Active)

The turn sequencing implementation provides the prerequisite database columns and FIFO execution logic required by F01. This behavior belongs strictly to integration candidate commit `6e6dc711` (and checkpoint branch `checkpoint/serialize-conversation-turns-and-history`), not the unchanged active branch or production:

1. **Schema & Model:** Migrations `2026_10_15_000002_add_inbound_turn_sequences.php` and `2026_10_15_000003_add_inbound_turn_processing_cursor.php` add `turn_sequence` to `messages`, and `next_inbound_sequence` and `last_processed_inbound_sequence` to `conversations`.
2. **Turn Ordering Machine:** `ProcessConversationMessage` acquires a 600s cache lock (`TURN_LEASE_SECONDS = 600`), row-locks the conversation, and enforces sequential turn processing via `claimInboundTurn()`. Out-of-order turns are deferred (`deferTurn()`) and requeued with exponential release delays; already-handled turns are discarded. Cursor `last_processed_inbound_sequence` is advanced upon turn completion.
3. **History Bounding:** `NativeChatbotEngine` bounds recent message history by `turn_sequence < current->turn_sequence`, preventing uncommitted future turn context leakage.
4. **Verification & Checkpoint:** Verified via `backend/tests/Feature/ConversationTurnOrderingTest.php` (**4 tests passed, 0 failures**). Checkpointed on branch `checkpoint/serialize-conversation-turns-and-history` (commit `198e00f04ccda352d2e1f97e84b2c6c96e454c20`). Note that while its implementation is complete and checkpointed, its OpenSpec change remains **active** (not archived).

### 3.3 Stage 0B (`fix-whatsapp-inbound-idempotency` / F01) — Completed & Archived

The inbound message idempotency change was implemented, verified with multi-process concurrency tests, and archived on 17 October 2026. This behavior belongs strictly to the integration candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`), not the unchanged active branch `fix/bot-reliability-p0-transport` or production:

1. **Multi-Process Concurrency Reproduction & Verification:** Using an isolated PostgreSQL 16 multi-process test harness (`orderpilot_concurrency_test`), the concurrent inbound duplicate race was reproduced, proving that parallel gateway deliveries with the same WhatsApp message ID produced duplicate database rows and duplicate queued AI turns. Following implementation, the suite verified complete race resolution:
   - `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php`: **four successful runs of the test, 0 failures** under parallel processes.
   - `backend/tests/Feature/GatewayEventIngestionTest.php`: **12 tests passed, 0 failures**.
2. **Implementation:**
   - Pre-lock check with `Message::withTrashed()` on `(business_id, whatsapp_message_id)`.
   - Customer row lock (`lockForUpdate()`) serializing ingestion.
   - In-lock duplicate suppression re-check with `Message::withTrashed()`; duplicate gateway events are marked processed and the existing message is returned without allocating a sequence or enqueueing duplicate jobs.
   - Turn sequence allocation (`next_inbound_sequence`) and `Message::create()` isolated inside a nested transaction savepoint.
   - Compound database unique constraint on `(business_id, whatsapp_message_id)` created via migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php`.
   - Catches `UniqueConstraintViolationException`, rolls back to savepoint, queries the winning message (including soft-deleted), marks event processed, and returns cleanly without crashing or enqueueing duplicate turns.
3. **OpenSpec Archival:** Strict validation passed (`openspec validate fix-whatsapp-inbound-idempotency --strict`). Archived to `openspec/changes/archive/2026-10-17-fix-whatsapp-inbound-idempotency/`, and canonical specification synchronized at `openspec/specs/whatsapp-inbound-idempotency/spec.md`.
4. **Branch & Checkpoint State:** Committed via isolated Git plumbing to separate checkpoint branch `checkpoint/fix-whatsapp-inbound-idempotency` (commit `a0284fcfdb4f04044a31573f2b3301cf072df456`). Combined into candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`). **Not yet integrated into active branch (`fix/bot-reliability-p0-transport`).**

### 3.4 Integration Candidate Branch (`integration/whatsapp-f04-sequencing-f01`)

An isolated integration rehearsal was performed combining the three checkpoint branches from common ancestor `edf673d3291e5acaea9d8bb7a41dcc92d28656c1`. All combined implementation behaviors belong strictly to this integration candidate branch, not the unchanged active branch `fix/bot-reliability-p0-transport` or production:
1. **Integration Order:** F04 (`b1c0177c`) -> Sequencing Prerequisite (`198e00f0`) -> F01 (`a0284fcf`).
2. **Conflict Resolution:** Minor adjacent hunks in `GatewayEventProcessor.php` (soft-deleted pre-check vs sequence tracking) and `GatewayEventIngestionTest.php` were reviewed and resolved cleanly, preserving all behaviors.
3. **Validation & Candidate Preservation:** Test suites ran cleanly in the isolated worktree. The combined commit was validated and preserved on dedicated candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`).
4. **Active Branch Status:** The active branch `fix/bot-reliability-p0-transport` remains untouched at `edf673d3291e5acaea9d8bb7a41dcc92d28656c1` (candidate not merged, pushed, or deployed). Full production deployment verification remains pending.

### 3.5 Next proposed investigation: Stage 0C (`make-whatsapp-outbound-idempotent` / F02)

With Stage 0A, Sequencing, and Stage 0B implemented, verified, and combined on the candidate branch, the next proposed engineering investigation is **Stage 0C — outbound safety** (audit finding F02):

- **Finding Status:** Verified static audit finding. In the inspected codebase, `clientMessageId` correlates results but is not used to look up or persist a send attempt before invoking `socket.sendMessage()`; repeated internal POSTs can send again.
- **Protocol:** Do NOT begin implementation or code changes yet. First conduct an `/opsx-explore` phase to:
  1. Define the send attempt lifecycle and choose appropriate storage (e.g., attempt ledger keyed on `(session/connection, clientMessageId)`).
  2. Map provider message-ID reconciliation across Baileys and Meta Cloud.
  3. Specify handling for `not_sent / sending / sent / uncertain / permanent_failure`.
  4. Formulate fault-injection test scenarios for ambiguous ACKs and retry deduplication.

The acceptance scenarios below illustrate the verified contract for catalog claims:

```gherkin
Feature: Evidence-backed catalog statements

  Scenario: Unknown product name with no catalog tool evidence
    Given a tenant has no verified item matching "Zinger Supreme"
    When a customer asks "Zinger Supreme kitne ka hai?"
    And the candidate reply claims "Zinger Supreme Rs 650 hai"
    Then the system must not send that unsupported price
    And it must look up catalog facts or ask a non-invented clarification

  Scenario: Existing item with authoritative variant price
    Given catalog contains an available variant with server-set price
    When the customer asks for that variant's price
    Then the reply must use the authoritative variant price

  Scenario: Ordinary small talk
    When the customer says "Assalamualaikum"
    Then no unnecessary catalog lookup is required
    And the reply can proceed normally

  Scenario: Catalog lookup fails
    When catalog retrieval cannot complete
    Then no invented menu item, price or availability may be sent
    And a safe retry/clarification/handoff response is provided
```

**Design review question:** A "mandatory lookup" rule must apply to **factual claims** without forcing unnecessary tool calls for all messages. Prefer structured provenance/claim validation over a larger regex whitelist. Retain existing direct database evidence where it already exists.

## 4. Proposed acceptance gates by change family

### 4.1 Incoming message and order safety

- Two concurrent distinct gateway event IDs for one WhatsApp ID → one persisted inbound row.
- One inbound message → one durable turn sequence; re-delivery does not re-mutate cart.
- Explicit customer confirmation recorded with server-issued checkout snapshot.
- Repeated `yes` or gateway timeout → no duplicate created restaurant order.
- Identity must be business/connection scoped; test legitimate JID and echo cases before adding DB uniqueness.
- Data backfill/duplicate cleanup is designed before enabling the unique index.

### 4.2 Outbound delivery and provider reliability

- Stable `client_message_id` through Laravel job, provider request and status callback.
- Sender stores a durable attempt state before network send and updates with provider ID afterward.
- Ambiguous outcome is distinguishable from definitively failed/not-sent.
- Success callback after local failure reconciles to delivered/read without discarding prior failure reason.
- Disk failure during event-outbox write is visible and produces an explicit failure mode.
- Baileys reconnect timer cannot create two active sockets for one session.

### 4.3 AI factual integrity and usability

- Product/variant/price/availability claims grounded in canonical catalog records.
- Unknown names, missing tool traces and failed retrieval do not produce fabricated facts.
- Natural Roman Urdu and English conversation still handles typos, short fragments and clarifications.
- Intent recognition is not solely tied to a short hardcoded food-keyword list.
- Server cart/payment/order state is untouched by response-only repairs.
- Numeric `confidence` is not presented as measured certainty until calibrated evaluation exists.

### 4.4 Security, tenancy and media

- Business A cannot access business B messages, tools, sessions or media.
- Gateway auth/session files and backups follow approved encryption and access policy.
- Media file type and decoded size checked before storing; no reusable account bearer token in URLs.
- Meta pause/unlink/deregister have distinct audited effects and truthful failure responses.
- Retention and deletion preserve required customer/privacy behaviors.

## 5. Required SDLC template for each OpenSpec change

Create a proposal with the following, not an open-ended "fix everything" request:

### Investigation before implementation

- Problem statement and customer-visible impact (avoid unverified incident claims).
- Entry point and call-chain evidence: source path, function and lines.
- Current invariant, failing scenario, root cause, state/tenant/queue dependencies.
- Existing tests, missing tests, and **what must not change**.
- Option comparison: smallest safe fix vs alternatives, with trade-offs.

### `proposal.md` content

- **Why now** (severity/customer risk).
- **What will change** (scope; only one coherent concern).
- **Non-goals** (no AI model switch, no unrelated refactor, no new architecture).
- **Impact** (APIs, migrations, background queues, frontend, operations).

### `design.md` content

- Before/after sequence flow and correctness invariants.
- Data identity and state-transition rules; tenant boundaries and locks.
- Failure behavior, retry/backoff, idempotency and observability.
- Schema/backfill/feature-flag/rollback plan when applicable.

### `specs/` acceptance cases

- At least one positive scenario, one negative/error scenario, one concurrency/failure scenario and one backward-compatibility scenario.
- A deterministic expected observable result; not "bot should be smarter".

### `tasks.md` implementation order

1. Add/adjust test reproducing the current failure.
2. Make focused code/config/schema fix; do not rewrite adjacent services.
3. Run lint, typecheck and relevant automated tests.
4. Run targeted integration/fault-injection tests in an isolated environment.
5. Document migration/operational rollout and metrics.
6. Review code diff and archive only after acceptance criteria pass.

## 6. Verification commands (adapt to the actual repository)

These are **candidate commands**, not proof that they have been executed. First inspect `composer.json`, `package.json`, test configuration, app credentials and safe test DB selection. Never run destructive migration or tests on the production database.

```bash
# Laravel backend (run from backend/, after dependencies are installed)
composer validate --no-check-publish
php artisan test --filter=GatewayEventIngestionTest
php artisan test --filter=ConversationTurnOrderingTest
php artisan test --filter=BotCartFactualIntegrityP0Test
php artisan test --filter=BotTransactionalSafetyPhase1Test
php artisan test --filter=MetaCloudGatewayTest

# Gateway (from backend/whatsapp-gateway/, inspect available scripts)
npm run
npm run build

# Frontend (from frontend/, inspect available scripts)
npm run
npm run build
```

**Before running in Antigravity:** verify queue/test DB services and isolated credentials. For concurrency tests, use production-like PostgreSQL/Redis instead of relying on SQLite behavior. Do not claim a gateway test passed merely because TypeScript compiles.

## 7. Reusable regression dataset

Use **synthetic** customer names/phones/menus (not real stored customer data). Keep a versioned test fixture covering:

- Greetings and regular small talk that should not invoke menu tools.
- Real and nonexistent menu items, with/without aliases.
- Variant requests (`2 large`, `regular`, `extra cheese`), missing quantities and ambiguous match.
- Roman Urdu/Urdu/English phrases and realistic spelling variants.
- Bulk cart edits, rapid messages, changed prices after draft confirmation.
- Delivery vs pickup, unsupported delivery addresses, payment status questions.
- Media/voice note, empty transcript, malformed/oversized content.
- Human takeover just before outbound dispatch.
- Delayed provider ACK, duplicate inbound event, gateway outage, expired lock, missing prior turn.

For each fixture, record expected backend side effect **separately** from preferred natural-language reply. This allows natural tone improvements without silently altering business actions.

## 8. Release strategy, metrics and rollbacks

### Rollout principles

- Merge one OpenSpec change per focused PR. Use a feature toggle where feasible for AI routing or provider behavior.
- For new uniqueness indexes, audit/deduplicate rows first; test migration and rollback on a restored staging DB.
- For new delivery attempt ledger, deploy schema before code; preserve compatibility during mixed worker versions.
- For credential store migration, snapshot encrypted backups and prove reconnect on restart before deleting old auth records.
- For controller/handler refactors, retain tests proving exact same message statuses and mutations.

### Metrics to add or validate

| Metric | Meaning |
|---|---|
| `inbound_duplicate_suppressed_total` | Number of provider redeliveries safely deduplicated |
| `outbound_uncertain_total` | Sends with unknown provider acceptance result |
| `outbound_duplicate_prevented_total` | Client-ID replays suppressed/reconciled |
| `conversation_stalled_turn_age_seconds` | Time behind expected turn cursor |
| `catalog_unsupported_claim_total` | Rejected unsupported factual claims |
| `catalog_clarification_rate` | Clarifications due to ambiguous/missing evidence |
| `order_duplicate_prevented_total` | Idempotent order replay handling |
| `handoff_after_failure_total` | Human intervention following unrecoverable AI/transport error |
| `provider_callback_latency_ms` | Inbound gateway/webhook acknowledgment time |
| `end_to_end_reply_latency_ms` | Customer inbound message to outbound provider acceptance |

**Measurement rule:** Don't announce near-zero hallucination without labeled evaluations over representative tenant data and independent adjudication. Watch both factual correctness **and** task completion/customer friction.

### Rollback triggers

- Increased duplicate orders/messages or cross-tenant evidence.
- New stuck conversation turns or a surge in `uncertain` sends without reconciliation.
- Broken historical media access, lost session reconnect, or invalid provider state after migration.
- Significant rise in rejected correct catalog answers or order abandonment.

Each implementation proposal must specify its own toggle/rollback and on-call recovery action; this roadmap alone is not a deploy runbook.

## 9. Suggested repository placement

```text
docs/whatsapp/
  01-whatsapp-current-architecture.md
  02-whatsapp-technical-audit.md
  03-whatsapp-improvement-roadmap.md

openspec/
  specs/                    # authoritative approved current behavior
  changes/                  # one active change per approved concern
```

These three Markdown files are reference documents, **not autogenerated OpenSpec change artifacts**. Do not copy unapproved future requirements into `openspec/specs/`. For OpenSpec Antigravity integration, follow the installed `.agent/workflows/opsx-*.md` files and use `/opsx-explore`, `/opsx-propose`, `/opsx-apply`, `/opsx-archive` only at the appropriate stage.

## 10. Handoff decision checklist

- [x] Current working Git commit recorded (`edf673d` on `fix/bot-reliability-p0-transport`).
- [x] Catalog investigation & fix (F04, `enforce-catalog-factual-grounding`) completed, implemented, verified (18 tests passing, 163 assertions), OpenSpec-archived, and checkpointed (`b1c0177c`).
- [x] Conversation sequencing prerequisite (`serialize-conversation-turns-and-history`) implemented, verified (4 ordering tests passing), and checkpointed (`198e00f0`; OpenSpec change active).
- [x] Inbound WhatsApp idempotency (F01, `fix-whatsapp-inbound-idempotency`) reproduced on multi-process PostgreSQL 16 harness, implemented, verified (four successful runs of the PostgreSQL concurrency test, 12 ingestion tests), OpenSpec-archived, and checkpointed (`a0284fcf`).
- [x] Isolated integration rehearsal successfully combined F04 + Sequencing + F01 into permanent candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`).
- [x] Baseline engineering docs (`01`, `02`, `03`) synchronized with verified implementation, test, and Git integration state.
- [ ] Active branch `fix/bot-reliability-p0-transport` remains at commit `edf673d3291e5acaea9d8bb7a41dcc92d28656c1` (candidate not merged, pushed, or deployed; full production deployment verification remains pending).
- [ ] Failure in `BotCartFactualIntegrityP0Test.php:2440` preserved as a known unresolved issue, without asserting pre-existing status without independent baseline comparison.
- [ ] Next proposed change: Begin `/opsx-explore` for Stage 0C (F02: `make-whatsapp-outbound-idempotent`).

**Next decision:** Stage 0A (`enforce-catalog-factual-grounding`), turn sequencing prerequisite (`serialize-conversation-turns-and-history`), and Stage 0B (`fix-whatsapp-inbound-idempotency`) are implemented, verified in tests, and combined on integration candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`). The next proposed engineering step is an `/opsx-explore` investigation for Stage 0C (F02: `make-whatsapp-outbound-idempotent`) to design durable outbound send ledger mechanics, provider attempt tracking, and replay protection. Do not begin code edits without an approved exploration and proposal.

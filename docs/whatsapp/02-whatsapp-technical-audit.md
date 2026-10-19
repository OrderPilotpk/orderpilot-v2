# OrderPilot WhatsApp Bot — Technical Audit and Risk Register

**Status:** baseline review updated 17 Oct 2026 with verified F04, conversation sequencing, and F01 implementation, checkpoint, and integration candidate status; findings require confirmation against working Git revision  
**Reviewed material:** supplied source snapshots (16 Oct 2026), verified F04 artifacts (17 Oct 2026), verified conversation sequencing artifacts (17 Oct 2026), verified F01 artifacts and PostgreSQL concurrency harness (17 Oct 2026), and integration rehearsal commit `6e6dc711` (17 Oct 2026)  
**No application code changed in this documentation pass.**

## 1. Audit standard and confidence labels

- **Reproduced:** a narrow behavior was directly exercised from extracted source (not an end-to-end application test).
- **Verified static:** implementation/migration path demonstrably contains the specified condition; runtime exploit or frequency is not claimed.
- **Risk / needs integration proof:** concurrency, provider, production-config or UI behavior requires a real integration test before calling it a confirmed incident.
- **P0:** may violate critical messaging/transaction correctness; **P1:** meaningful security, reliability or customer-risk issue; **P2:** maintainability, user experience, operational load.

The complete supplied backend/frontend files were available as textual dumps. No production secrets or deployment access were used. Existing project regression tests are present but were not run in this documentation pass because installed PHP/JS dependencies and infrastructure were not provided. An earlier review of the same snapshot reported PHP syntax validation of 611 backend PHP files and an isolated delivery-state method reproduction; these are **prior-review results**, not a fresh full build claim.

## 2. Executive decision

**Do not approve autonomous production ordering solely on this review.** First resolve outbound uncertain-send semantics (F02) and provider disconnect behavior, and establish representative database/provider integration tests.

Significant implementation and verification progress has occurred:
1. **Catalog Grounding (F04, `enforce-catalog-factual-grounding`):** Implemented, verified across 18 scoped regression tests (163 assertions), OpenSpec-archived, and checkpointed on branch `checkpoint/enforce-catalog-factual-grounding` (`b1c0177c`).
2. **Turn Sequencing Prerequisite (`serialize-conversation-turns-and-history`):** Implemented, verified across 4 ordering tests, and checkpointed on branch `checkpoint/serialize-conversation-turns-and-history` (`198e00f0`); OpenSpec change remains **active** (not archived).
3. **Inbound WhatsApp Idempotency (F01, `fix-whatsapp-inbound-idempotency`):** Implemented, verified via multi-process PostgreSQL 16 concurrency reproduction harness (four successful runs of the concurrency test) and regression suite (12/12 PASS), code-reviewed, OpenSpec-archived, and checkpointed on branch `checkpoint/fix-whatsapp-inbound-idempotency` (`a0284fcf`).
4. **Integration Rehearsal & Candidate Branch:** The three changes were cleanly integrated and verified in a disposable worktree, and preserved on a dedicated candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`). This implementation behavior belongs strictly to the integration candidate branch, not the unchanged active branch or production.
5. **Active Branch & Production Status:** The active branch `fix/bot-reliability-p0-transport` remains at commit `edf673d3291e5acaea9d8bb7a41dcc92d28656c1` (candidate not merged, pushed, or deployed). Full production deployment verification remains pending.
6. **Known Unresolved Issue:** A test failure in `BotCartFactualIntegrityP0Test.php` line 2440 remains a known, unresolved issue (not asserted as pre-existing without independent baseline comparison).
7. **Next Step:** Stage 0C / F02 (outbound idempotency) is the next proposed investigation (unimplemented).

The architecture does **not** need a rewrite. Preserve the Laravel source of truth, provider abstraction, tenant-scoped AI tools, cart/order domain services, confirmation guard, and per-conversation sequence model.

## 3. Critical defects (recommended first wave)

### F01 — P0 — Inbound WhatsApp IDs lack database-enforced uniqueness

- **Classification & Verification Status (17 Oct 2026):** **IMPLEMENTED, VERIFIED, and OpenSpec-ARCHIVED**. Completed under OpenSpec change `fix-whatsapp-inbound-idempotency` (F01). Strict validation passed (`openspec validate fix-whatsapp-inbound-idempotency --strict`), canonical specification synchronized at `openspec/specs/whatsapp-inbound-idempotency/spec.md`, and change archived. This implementation behavior belongs strictly to integration candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`), not the active branch or production.
- **Multi-Process Concurrency Verification:** The concurrent duplicate race was reproduced on a multi-process PostgreSQL 16 test harness (`orderpilot_concurrency_test`), confirming the baseline defect where concurrent deliveries with identical WhatsApp message IDs created duplicate message records and queued multiple AI turns. Following implementation, the suite verified complete race resolution:
  - `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php`: **four successful runs of the test, 0 failures** under parallel processes.
  - `backend/tests/Feature/GatewayEventIngestionTest.php`: **12 tests passed, 0 failures**.
- **Implementation & Architecture:**
  - `GatewayEventProcessor::handleInboundMessage()` pre-checks `Message::withTrashed()` on `(business_id, whatsapp_message_id)`.
  - Serializes ingestion via customer row lock (`lockForUpdate()`).
  - Inside the lock, an in-lock duplicate suppression re-check verifies `Message::withTrashed()`; duplicate gateway events are marked processed and the existing message is returned without allocating a sequence or enqueueing duplicate jobs.
  - Turn sequence allocation (`next_inbound_sequence`) and `Message::create()` are protected inside a nested transaction savepoint.
  - A compound database unique constraint on `(business_id, whatsapp_message_id)` was added via migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php`.
  - Catches `UniqueConstraintViolationException`, rolls back to savepoint, queries the winning message (including soft-deleted), marks the event processed, and returns cleanly.
- **Integration Dependency:** Depends on conversation turn sequencing (`turn_sequence`, `next_inbound_sequence`, and `last_processed_inbound_sequence` introduced by migrations `2026_10_15_000002_add_inbound_turn_sequences.php` and `2026_10_15_000003_add_inbound_turn_processing_cursor.php`).
- **Branch & Checkpoint State:** Committed via isolated Git plumbing to separate checkpoint branch `checkpoint/fix-whatsapp-inbound-idempotency` (commit `a0284fcfdb4f04044a31573f2b3301cf072df456`). Combined with F04 and sequencing on candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`). **Not yet integrated into active branch** `fix/bot-reliability-p0-transport`.
- **Historical Snapshot (16 Oct 2026):** Verified static finding. `(business_id, whatsapp_message_id)` had a non-unique index and the initial existence check preceded acquiring the customer row lock.

### Prerequisite — P0 — Conversation turn sequencing and history bounding

- **Classification & Verification Status (17 Oct 2026):** **IMPLEMENTED, VERIFIED, and CHECKPOINTED; OpenSpec change remains ACTIVE**. Implemented under OpenSpec change `serialize-conversation-turns-and-history`. This behavior belongs to integration candidate commit `6e6dc711`, not the unchanged active branch or production.
- **Implementation & Architecture:**
  - Migrations `2026_10_15_000002_add_inbound_turn_sequences.php` and `2026_10_15_000003_add_inbound_turn_processing_cursor.php` provide `turn_sequence`, `next_inbound_sequence`, and `last_processed_inbound_sequence`.
  - `ProcessConversationMessage`: 600-second cache lock lease (`TURN_LEASE_SECONDS = 600`), row-locked FIFO claiming via `claimInboundTurn()`, gap deferral (`deferTurn()`) with exponential backoff release delay, and cursor advancement (`last_processed_inbound_sequence`).
  - `NativeChatbotEngine`: bounds recent message query context by `turn_sequence < current->turn_sequence` to prevent uncommitted future turn leakage into prompts.
- **Scoped Test Verification:** `backend/tests/Feature/ConversationTurnOrderingTest.php`: **4 tests passed, 0 failures**.
- **Branch & Checkpoint State:** Checkpoint commit `198e00f04ccda352d2e1f97e84b2c6c96e454c20` on branch `checkpoint/serialize-conversation-turns-and-history`. Combined into candidate branch `integration/whatsapp-f04-sequencing-f01` (`6e6dc711`).

### F02 — P0 — Outbound Baileys send is not durably idempotent (NEXT PROPOSED INVESTIGATION)

- **Classification:** verified static; provider timeout scenario needs fault-injection test. **Next proposed investigation** (unimplemented).
- **Source:** `backend/whatsapp-gateway/src/index.ts` lines ~110–125, `src/sessionManager.ts` lines ~466–535; `backend/app/Jobs/SendWhatsAppMessage.php` lines ~140–169.
- **Root cause:** `clientMessageId` correlates results but is not used to look up or persist a send attempt before invoking `socket.sendMessage()`; repeated internal POSTs can send again.
- **Potential failure:** user receives duplicate replies after accepted-send/lost-ack ambiguity, or backend marks already-delivered message failed.
- **Fix:** persistent attempt ledger keyed on `(session/connection, clientMessageId)` with authoritative provider message ID and explicit `not_sent / sending / sent / uncertain / permanent_failure` treatment. Uncertain outcome must be reconciled or escalated; do not claim true exactly-once semantics without provider support.
- **Regression:** inject failure immediately after provider acceptance; retry same client ID; verify no avoidable second provider send and a consistent reconciliation state.

### F03 — P1 — Failure status outranks later delivery/read evidence

- **Classification:** reproduced in prior review; source independently inspected in current document preparation.
- **Source:** `backend/app/Services/GatewayEventProcessor.php` lines ~631–691, `backend/whatsapp-gateway/src/messageStatusTracker.ts` lines ~82–107; `backend/app/Jobs/SendWhatsAppMessage.php` lines ~141–149.
- **Root cause:** current status rank orders `failed` beyond `read`. A late `delivered` or `read` provider signal is seen as a backward transition.
- **Observed narrow result from prior isolated PHP invocation:** `failed → delivered` and `failed → read` blocked, `delivered → read` accepted.
- **Fix:** separate local attempt errors from provider delivery state; permit authoritative later positive evidence while retaining attempt/error audit.
- **Regression:** out-of-order `sent`, `failed`, `delivered`, `read` events, multiple duplicate callbacks, and uncertainty after timeout.

### F04 — P0/P1 — Catalog fact claims can bypass validation classification

- **Classification & Verification Status (17 Oct 2026):** **IMPLEMENTED, VERIFIED, and OpenSpec-ARCHIVED**. Completed under OpenSpec change `enforce-catalog-factual-grounding`. All 28 change tasks completed; canonical specification synchronized at `openspec/specs/catalog-factual-grounding/spec.md`.
- **Branch & Checkpoint State:** Committed via isolated Git plumbing to separate checkpoint branch `checkpoint/enforce-catalog-factual-grounding` (commit `b1c0177c0082e39f695af8ec190f1d60bf66afb8`, tree `d9a0335483b8bf6cf1bcbd016668646c80efe10f`). Combined with sequencing and F01 on candidate branch `integration/whatsapp-f04-sequencing-f01` (commit `6e6dc711b237346263b638e1ad1ee86c7756e66c`). **Not yet integrated into the active branch** (`fix/bot-reliability-p0-transport`).
- **Scoped Test Verification:** 100% passing across 18 dedicated tests (163 assertions) in new test suite `backend/tests/Feature/CatalogFactualValidatorRegressionTest.php`:
  - Pure amenity inquiries (`WiFi hai?`) bypass catalog validation cleanly (`bypassed_non_menu`).
  - Mixed inquiries (amenities + menu queries) are grounded against tenant DB catalog records.
  - Compound 4-word dishes and modifier prefixes preserve pricing context.
  - Tenant DB evidence authority holds without executed tools; distinguishes missing items from lookup errors.
  - Variant-specific pricing rejects base prices when variants are requested; prevents arbitrary $N \times \text{base price}$ multiplication.
  - Add-on-inclusive totals and multi-addon conjunctions (`aur`, `and`, `+`) validated and repaired.
  - Real tool trace schema compliance (string array `added_item.add_ons`) resolved against canonical records; duplicate evidence deduplicated; cross-item contamination blocked.
  - Standalone add-on availability scoped across parent items; cross-sentence and multi-item clause segmentation blocks negation shielding.
- **Known Unresolved Issue:** A test failure in `backend/tests/Feature/BotCartFactualIntegrityP0Test.php:2440` (`Failed asserting that null is not null` regarding order status assertion) remains a known unresolved issue (unrelated to catalog grounding and not asserted as pre-existing without independent baseline comparison).
- **Historical Snapshot (16 Oct 2026):**
  - **Source:** `backend/app/Domain/AI/Services/CatalogFactualValidator.php` lines ~694–704 (bypass) and ~1249 onward (`isMenuRelevant`); `backend/app/Jobs/ProcessConversationMessage.php` lines ~314, ~361 (validator invocation paths).
  - **Reproduction:** input `Zinger Supreme kitne ka hai?`, candidate reply `Zinger Supreme Rs 650 hai.`, tool traces `[]` → `isMenuRelevant() === false`.
  - **Root cause:** menu relevance was inferred from hardcoded item/category/intent keywords and tool presence; unknown product name + price assertion fell outside those patterns. The validation path returned `bypassed_non_menu` when relevance was false.
  - **Impact:** unsupported item price could pass factual gating on affected LLM response paths. This proved a gate-classification defect in the 16 Oct snapshot.
- **Next Step:** Stage 0A (F04), sequencing prerequisite, and Stage 0B (F01) are implemented and combined in integration candidate `6e6dc711`. Outbound send idempotency (F02 / Stage 0C) is the next proposed investigation.

## 4. Reliability and security risk register

### F05 — P1 — Baileys authentication state lacks app-layer encryption

**Evidence:** `backend/whatsapp-gateway/src/sessionManager.ts` uses `useMultiFileAuthState(sessionPath)` around lines ~102–103; session contents are file-persisted. No app-layer encryption wrapper is visible.  
**Risk:** recovery/backups/file-access exposure of linked-device credentials, even if HTTPS endpoints are protected.  
**Action:** check deployment volume encryption, filesystem permissions and backup access; add encrypted state adapter or equivalent secure storage with documented key rotation, migration and restart tests. **Do not destroy existing sessions during migration.**  
**Status:** verified static; production at-rest protection unknown.

### F06 — P1 — Gateway event outbox swallows disk-persist errors

**Evidence:** `backend/whatsapp-gateway/src/webhook.ts` `saveEventToOutbox()` catches write errors and returns `void` (~25–55).  
**Risk:** if file save and callback HTTP both fail, no replayable event remains. Payloads may also include sensitive data.  
**Action:** explicitly fail/signal durability loss; guarantee atomic persistence or replace with a proven durable store; bound retained payload/media and add disk-full tests.  
**Status:** verified static, fault scenario to reproduce.

### F07 — P1 — Meta disconnect conflates several provider operations

**Evidence:** `backend/app/Domain/WhatsApp/Services/MetaCloudGateway.php` lines ~74–163 invokes subscription deletion, deregistration and permission revocation; `backend/app/Services/WhatsAppService.php` lines ~104–138 absorbs provider failure and can mark locally disconnected.  
**Risk:** unexpectedly broad effects, partially disconnected state and lost recovery credentials.  
**Action:** separately specify `pause AI`, `disconnect locally`, `unsubscribe app`, and `deregister number`; document operator-confirmation requirements and per-step errors; never return misleading success.  
**Status:** verified static; actual Meta account effects require staged provider testing.

### F08 — P1 — Voice media Base64 duplicated and validation is weak

**Evidence:** `backend/app/Services/GatewayEventProcessor.php` lines ~434–501 persists decoded file and original `audio_base64` in message metadata; `NativeChatbotEngine.php` consumes `audio_base64`; media controller is `ConversationController.php` lines ~215–274.  
**Risk:** inflated DB, private-media retention issues, unbounded decoding or spoofed types if request size controls are insufficient.  
**Action:** bounded decode, content sniffing, private opaque storage key, error checking, temporary media reference to AI provider and explicit purge policy. Migration must preserve existing historical voice playback.  
**Status:** verified static; exploitability depends on ingress limits.

### F09 — P1 — Meta webhook does media work inline

**Evidence:** `backend/app/Http/Controllers/Api/V1/MetaWebhookController.php` ~52–74 and ~198–291 performs provider media work during webhook handling.  
**Risk:** slow external calls delay webhook acknowledgement and increase retries.  
**Action:** authenticate, persist a minimal idempotent envelope, ACK promptly, process bounded download in queue with retry/dead-letter signals.  
**Status:** verified static; latency requires measurements.

### F10 — P1 — Missing-turn recovery and worker lease alignment

**Evidence:** `backend/app/Jobs/ProcessConversationMessage.php` lines ~56–93 and ~1646–1677 defers a turn unless the preceding cursor has advanced. `TURN_LEASE_SECONDS = 300`; `backend/config/queue.php` default Redis `retry_after = 90`, modifiable by env.  
**Risk:** a permanently failed/lost previous turn can block subsequent turns; poorly aligned live worker timeouts can permit redelivery during active processing.  
**Action:** explicit stalled-turn detection, audited replay/skip policy, dead-letter queue, alerts; align worker `--timeout`, job max duration, `retry_after`, lock expiry and provider timeout from **actual deployment settings**.  
**Status:** verified static / configuration-dependent risk.

### F11 — P1/P2 — Reconnect has competing loops

**Evidence:** `backend/whatsapp-gateway/src/sessionManager.ts` ~149–174 and ~436–445 fixed three-second automatic retry plus manual reconnect.  
**Risk:** repeated reinitialization and competing sockets under sustained outages.  
**Action:** one reconnect controller per session, bounded exponential backoff/jitter, cancellation and generation fencing.  
**Status:** verified static / runtime test required.

### F12 — P2 — Inbox polls despite available backend events

**Evidence:** `frontend/src/hooks/useInbox.ts` lines 27, 208, 223, 238 polls at 5/4/8/10 seconds. `MessageCreated` and `ConversationUpdated` events exist in backend.  
**Risk:** query load scales with open operators/tabs, and UI updates lag polling cycle.  
**Action:** authorized tenant-scoped subscriptions with cache invalidation, slow polling fallback and reconnect catch-up.  
**Status:** verified static; realtime infrastructure deployment unknown.

### F13 — P2 security — Bearer token may be put into media URL

**Evidence:** `frontend/src/features/inbox/WhatsAppInbox.tsx` lines ~69–82 reads `orderpilot_token` from local storage and appends `?token=...`; `ConversationController.php` ~215 onward supports media retrieval.  
**Risk:** credentials in URLs/logs/browser history/telemetry.  
**Action:** protected cookie or authenticated binary request/object URL; alternatively a narrowly scoped short-lived media URL token, never a reusable account bearer token. Test actual route middleware and authorization before deciding implementation.  
**Status:** verified static; browser/auth topology-dependent exposure.

### F14 — P2 — Long orchestration classes and unclear interceptor ownership

**Evidence:** `ProcessConversationMessage.php` approximately 1,858 LOC, `AddToCartTool.php` ~1,181 LOC, `OrderConfirmationGuard.php` ~1,024 LOC, `GatewayEventProcessor.php` ~725 LOC; frontend inbox is also large.  
**Risk:** order-sensitive branches become hard to modify safely; hotfixes accumulate new branches with unclear priority.  
**Action:** only after behavior tests, extract coherent handlers/services without changing control flow; use characterization tests to assert precedence and mutation boundaries.  
**Status:** maintainability finding; large file size alone is not a functional defect.

### F15 — P2 — Constant AI confidence is not calibrated

**Evidence:** `backend/app/Domain/AI/Runtime/AgentRuntime.php` around line ~294: `! empty($usedTools) ? 0.98 : 0.90`.  
**Risk:** operational metrics/reporting can suggest empirical accuracy that has never been measured.  
**Action:** label as heuristic or remove numeric correctness implication; track grounded/tool-used/validated/unknown provenance separately and evaluate with labeled datasets.  
**Status:** verified static.

### F16 — P2 — Message history pagination not clearly surfaced as normal browsing

**Evidence:** `backend/app/Services/ConversationService.php` ~132–150 supports pagination; frontend `useInbox.ts` ~191–210 defaults to first page, while `WhatsAppInbox.tsx` has search/context history access.  
**Risk:** ordinary conversation history navigation may feel incomplete for long chats.  
**Action:** verify real UX first; then implement incremental older-page loading and preserve scroll position.  
**Status:** UI improvement hypothesis; requires manual UI verification.

## 5. Preserved safeguards / avoid regression

1. `AppServiceProvider.php` binds the provider and AI interfaces rather than exposing gateway business logic to the dashboard.
2. Internal Baileys callbacks require a gateway secret; Meta webhook validates cryptographic signature before parsing.
3. `GatewayEventProcessor` checks business feature/transport entitlement, JID types and records WhatsApp events.
4. Per-conversation Redis/cache locking, inbound sequence and after-commit enqueueing are already implemented.
5. AI read-only diagnostics, tenant profile/tool-capability filtering and bounded tool loops are already present.
6. Catalog and cart tool results are server-derived; `OrderConfirmationGuard` and `RestaurantOrderService` enforce structured order creation rather than LLM-generated totals.
7. AI/human state is checked at more than one stage; preserve this during refactoring.

**Do not** replace these with a new generic agent abstraction, rely only on prompt changes, or assume validator regexes are sufficient proof of factual correctness.

## 6. Test inventory and gaps

Representative existing backend tests from the repository:

- `tests/Feature/GatewayEventIngestionTest.php` *(12 tests passed; verifies in-lock duplicate suppression and compound unique constraint exception handling)*
- `tests/Feature/ConversationTurnOrderingTest.php` *(4 tests passed; verifies turn sequencing and history bounding)*
- `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php` *(four successful runs of the test; multi-process PostgreSQL 16 concurrency reproduction and verification)*
- `tests/Feature/CatalogFactualValidatorRegressionTest.php` *(18 tests, 163 assertions, 100% pass; dedicated F04 regression suite)*
- `tests/Feature/WhatsAppTransportFeatureTest.php`
- `tests/Feature/WhatsAppLidAndJidRoutingTest.php`
- `tests/Feature/MetaCloudGatewayTest.php`
- `tests/Feature/AiOrchestrationTest.php`
- `tests/Feature/BotCartFactualIntegrityP0Test.php` *(known unresolved failure at line 2440: `Failed asserting that null is not null` regarding order status assertion; separate open issue, not asserted as pre-existing without independent baseline comparison)*
- `tests/Feature/BotOrchestrationReliabilityPhase3Test.php`
- `tests/Feature/BotTransactionalSafetyPhase1Test.php`
- `tests/Feature/BotV2HardeningAdversarialTest.php`

Specific missing or required-to-verify regression coverage:

| Scenario | Required invariant |
|---|---|
| Two provider events with different event IDs, same WhatsApp ID | One business-scoped message/AI turn *(verified by `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php` and `GatewayEventIngestionTest` on F01 checkpoint and integration candidate)* |
| Provider send accepted but response lost | Replays do not cause avoidable duplicate delivery *(F02 scope — next proposed investigation)* |
| Local `failed`, provider later `read` | Final state reflects read; attempt error retained *(F03 scope)* |
| Unknown menu item + unsupported claimed price, no tool | Rejected, verified lookup or clarification, never fabricated fact *(verified by `CatalogFactualValidatorRegressionTest` on F04 checkpoint and integration candidate)* |
| Common Roman Urdu price/size aliases | Exact item/variant resolution or explicit ambiguity *(verified by `CatalogFactualValidatorRegressionTest` on F04 checkpoint and integration candidate)* |
| Retry before previous inbound turn finishes | Ordered turns; no duplicate cart/order mutation *(verified by `ConversationTurnOrderingTest` on sequencing checkpoint and integration candidate)* |
| Earlier turn is permanently failed | Observable and recoverable cursor, no infinite silent block |
| Takeover between generation and actual provider send | Explicitly defined and tested suppression guarantee |
| Disconnect with partial Meta API failure | Truthful state and safe recovery path |
| Gateway outbox write failure + callback outage | No silent claim of durable delivery |
| Cross-tenant catalog/knowledge/media requests | No cross-business data exposure |
| Voice payload oversized or invalid | Bounded rejection and protected storage |
| Manual reconnect while auto timer active | One live session instance |
| Inbox reconnect and backfill | No lost/duplicate bubbles in UI |

## 7. Verification performed for this audit document

- **16 Oct 2026 baseline:** Confirmed that the source dump contains the referenced PHP, TypeScript, migrations and representative tests; reproduced F04 gate bypass on extracted source with PHP 8.4 reflection (`isMenuRelevant() === false`).
- **17 Oct 2026 verification:**
  - **F04 (Catalog Grounding):** Fully executed `backend/tests/Feature/CatalogFactualValidatorRegressionTest.php` against the scoped validator: **18 tests passed, 163 assertions, 0 failures**. OpenSpec strict validation passed (28/28 tasks completed; archived to `openspec/changes/archive/2026-10-17-enforce-catalog-factual-grounding/`; specs synchronized at `openspec/specs/catalog-factual-grounding/spec.md`). Checkpointed on branch `checkpoint/enforce-catalog-factual-grounding` (`b1c0177c`).
  - **Conversation Sequencing Prerequisite:** Executed `backend/tests/Feature/ConversationTurnOrderingTest.php`: **4 tests passed, 0 failures**. Checkpointed on branch `checkpoint/serialize-conversation-turns-and-history` (`198e00f0`). OpenSpec change remains active.
  - **F01 (Inbound WhatsApp Idempotency):** Executed multi-process PostgreSQL 16 harness `backend/tests/PostgresConcurrency/PostgresInboundIdempotencyConcurrencyTest.php` on isolated database `orderpilot_concurrency_test`: **four successful runs of the test, 0 failures**. Executed `backend/tests/Feature/GatewayEventIngestionTest.php`: **12 tests passed, 0 failures**. OpenSpec strict validation passed, change archived to `openspec/changes/archive/2026-10-17-fix-whatsapp-inbound-idempotency/`, specs synchronized at `openspec/specs/whatsapp-inbound-idempotency/spec.md`. Checkpointed on branch `checkpoint/fix-whatsapp-inbound-idempotency` (`a0284fcf`).
  - **Integration Rehearsal:** Combined all three checkpoints (F04 -> Sequencing -> F01) in an isolated disposable worktree from common parent `edf673d3`, resolved minor overlap conflicts in `GatewayEventProcessor.php` and `GatewayEventIngestionTest.php`, and verified combined suite. Preserved validated commit `6e6dc711b237346263b638e1ad1ee86c7756e66c` on dedicated candidate branch `integration/whatsapp-f04-sequencing-f01`. Implementation behavior belongs strictly to this integration candidate branch, not the unchanged active branch or production.
  - **Active Branch & Production Verification:** Active working branch `fix/bot-reliability-p0-transport` remains at commit `edf673d3291e5acaea9d8bb7a41dcc92d28656c1` (candidate not merged, pushed, or deployed). Full production deployment verification under live traffic remains pending.
  - **Known Unresolved Issue:** Failure in `backend/tests/Feature/BotCartFactualIntegrityP0Test.php:2440` remains a known unresolved issue, isolated as an independent issue without asserting pre-existing status without independent baseline comparison.
- **Still open for testing:** F02 outbound send ledger fault injection, live provider timeout handling, and live delivery metrics.

## 8. Open questions for Antigravity/code-owner confirmation

1. Which exact commit/branch is under review, and does it match this exported snapshot?
2. What are actual deployed Redis retry, worker timeout, lease, queue and concurrency settings?
3. For F01: Confirm rollout schedule for compound database unique constraint migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php` across staging/production.
4. Does the Meta tenant model support multiple phone numbers under one WABA? Are provider disconnect operations intentional and documented?
5. How does the frontend currently authenticate media requests? Are query credentials active in production?
6. What is the production failure rate of catalog/tool calls, AI repairs, outbound sends, and stuck conversations?
7. What is the timeline for merging and deploying candidate branch `integration/whatsapp-f04-sequencing-f01` into active development and staging?

## 9. Approval criteria for moving from audit to implementation

Before approving any `/opsx-apply`:

- A single narrowly scoped OpenSpec proposal names its issue IDs and asserts what **must remain unchanged**.
- Source file/method evidence and an executable failing test are provided when feasible.
- Schema/backfill/rollback decisions are explicit for migrations.
- Provider ambiguity and retry semantics are addressed without false exactly-once promises.
- Tests (unit, feature, integration or gateway) and production verification commands are specified.
- For the upcoming investigation of F02 (`make-whatsapp-outbound-idempotent`), an `/opsx-explore` phase must precede any proposal or code edits.

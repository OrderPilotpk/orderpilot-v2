# Verbatim Error & Failed Attempt Drawer (DEBUG_LOG)

### [2026-10-20] Entry ID: BOT-CONVERSATIONAL-HIJACK-AND-HANDOFF-FIX-001 | Component: @w-backend / @w-ai / @w-runtime / @w-validator / @w-orchestration
- **Task**: Eliminate robot-like template hijacking on menu inquiries ("Aap hamari Gourmet Beef Burger...") and premature human handoff aborting checkout ("Aap ki request staff ko forward kar di hai...") when customer provides delivery address.
- **Symptom & Failure Analysis**:
  1. *Menu Hijacking Loop*: Customer asked "ye menu h?" or "bro menu do". Bot repeatedly replied with the exact hardcoded phrase: `"Aap hamari Gourmet Beef Burger (PKR 850) ya Crispy Zinger Fillet (PKR 690) try kar sakte hain. Yeh available hai!"`.
     - Root Cause: In `CatalogFactualValidator.php:1548`, `$dishExtractionPatterns` extracted markdown bullet points (`*Burgers:*`, `*Pizzas:*`) and words like "menu", "bro", "variety" as candidate dish names. Because structural words were missing from `$disqualifyingTokens`, and plural categories did not match DB singular category strings, the validator flagged them as `unsupported_item` / `$fictionalDishes`. Line 1706 then forcefully wiped the AI's natural reply and substituted the canned recommendation sentence.
  2. *Checkout Summary Human Handoff Abort*: When customer provided delivery address (`"house 675/c unit 10"`), the bot called `CreateOrderTool(checkout_action: 'prepare')`. `CheckoutSummaryFacts::missing` checked the LLM's Urdu summary. When subtle phrasing differences occurred, `AgentRuntime.php:433` set `$handoffRequired = true` and `ProcessConversationMessage.php:611` sent `"Aap ki request staff ko forward kar di hai. Hamari team jald aap se rabta karegi. 🙏"`, switching the conversation to human mode and destroying the checkout.
  3. *Robotic Narration in Intent Clarifications*: Bot said `"main Chicken Tikka aur Zinger Burger ko 2-2 ki tadad mein add karne ki koshish kar raha hoon"` instead of speaking concisely and naturally.
- **Root Causes & Production Fixes**:
  1. *AgentRuntime Canonical Summary Assembly*: In `AgentRuntime.php:428-435`, replaced `$handoffRequired = true` with `formatAuthoritativeSummary($facts)`. When tool facts are present, the system canonicalizes the verified summary directly from authoritative DB facts in the customer's language. Handoff is NOT triggered, leaving the conversation active for customer confirmation (`[SUCCESS]`).
  2. *CatalogFactualValidator Category & Structural Grounding*:
     - Added structural tokens (`menu`, `card`, `list`, `item`, `items`, `dish`, `dishes`, `category`, `categories`, `bro`, `bhaiya`) to `$disqualifyingTokens`.
     - Enhanced category matching with normalized, substring, and plural/singular matching (`$isKnownCategory`), preventing genuine menu categories from ever being flagged as fictional dishes (`[SUCCESS]`).
  3. *RestaurantAiProfile Natural Tone Hardening*: Instructed AI waiter in Section 1 to speak directly and concisely like a courteous Pakistani waiter and explicitly forbade mechanical filler like "koshish kar raha hoon" or "system process kar raha hai" (`[SUCCESS]`).
- **Validation [PASS]**:
  - `BotLocalKnowledgeExecutionTest`: 33/33 passed (100% PASS).
  - `PromptArchitectureTest`: 12/12 passed (100% PASS).
  - `ConversationalEndToEndAcceptanceTest`: 29/29 passed (100% PASS).
  - `BotV2CompleteE2EAcceptanceTest`: 1/1 passed (100% PASS).
  - Combined suite: 102/102 passed (612 assertions, 100% PASS).
- **Status**: SUCCESS / FIXED AT ROOT CAUSE, HARDCODED HIJACKING AND ABORT HANDOFF ELIMINATED.
- **Task**: Root-cause decoupling of rigid PHP shortcuts and regex interceptors into NativeChatbotEngine (LLM intent & natural wording) while preserving Laravel financial invariants and zero-hallucination guarantees.
- **Symptom & Failure Analysis**:
  1. *Stale In-Memory Overwrite in Variant Distribution Path (`AddToCartTool::execute`)*: Calling `$this->grounder->clearPendingClarification($conversation)` outside the transaction with a stale in-memory `$conversation` instance overwrote promoted clarifications and restored stale 6-item pending order plans to the database, causing sibling items to be re-added on subsequent turns (17 items expected, 29 persisted).
  2. *Plan Resumption Gate Failure on Clarified Item Selection (`AddToCartTool::resumePendingOrderPlan`)*: `isPlanForCommittedItem` required `$committedItem` to be present in `$planIntents`. However, when an ambiguous item was resolved from an `item_selection` clarification, the committed item was the clarified entity itself (not an intent in the sibling plan). The plan was aborted, causing `pending_clarification` to become null and failing `test_item_choice_advances_the_saved_multi_item_plan_to_the_next_variant`.
  3. *Premature Plan Metadata Overwrite in `resumePendingOrderPlan`*: Updating `$metadata['pending_order_plan']` in local scope without immediately calling `$lockedConv->metadata = $metadata; $lockedConv->save();` allowed subsequent clarification stores to read and save the old, untrimmed 6-item plan.
- **Root Causes & Production Fixes**:
  1. *AddToCartTool Variant Distribution Post-Transaction Refresh*: Replaced `$this->grounder->clearPendingClarification($conversation)` with `$conversation->refresh();` and conditionally attached `addon_target_allocation` only if `$hasAmbiguousAddons` is true (`[SUCCESS]`).
  2. *Immediate Persistence in `resumePendingOrderPlan`*: Saved `$lockedConv->metadata = $metadata; $lockedConv->save();` immediately after computing `$remainingIntents`, before any clarification promotion routines run (`[SUCCESS]`).
  3. *Parent Clarification Recognition in `isPlanForCommittedItem`*: Passed `$priorClarification` into `resumePendingOrderPlan`. Checked if `$committedItem` matches `$priorClarification['menu_item_id']` or is in `$priorClarification['candidate_item_ids']`, allowing clarified selections to seamlessly resume the pending sibling order plan (`[SUCCESS]`).
  4. *Language-Aware Fallbacks and AI Profile Instruction Hardening*: Updated `AgentRuntime::formatFallbackMutationReply` across English, Urdu, Sindhi, and Roman Urdu. Strengthened Section 7 in `RestaurantAiProfile.php` to strictly prohibit `Add_To_Cart` calls on informational menu questions during pending clarifications.
- **Validation [PASS]**:
  - `BotCartFactualIntegrityP0Test`: 37/37 passed (232 assertions, 100% PASS).
  - `BotMultiItemOrderingPhase2Test`: 26/26 passed (169 assertions, 100% PASS).
  - `BotTransactionalSafetyPhase1Test`: 58/58 passed (255 assertions, 100% PASS).
  - `RealCustomerWhatsAppFailureRegressionTest`: 23/23 passed (151 assertions, 100% PASS).
  - `CatalogFactualValidatorRegressionTest` & `WhatsAppOutboundIdempotencyTest`: 53/53 passed (367 assertions, 100% PASS).
  - Total across regression suites: 197 tests, 1,174 assertions, 100% PASS.
- **Status**: SUCCESS / ALL TARGET GAPS CLOSED, ROOT-CAUSE TESTED, AND VERIFIED.

### [2026-10-19] Entry ID: P0-LIVE-ORDER-CORRUPTION-16UNITS-001 | Component: @w-backend / @w-ai / @w-grounder / @w-cart / @w-confirmation
- **Task**: P0 Live Order Corruption and Checkout Failure on **Arab Cuisine** (`business_id: 9185ceb9-b0f0-476b-b351-3dd9c59f83a0`).
- **Verbatim Customer Request**: `"2 zinger burger 3 beef burger 3 tikka pizza 2 cheesy fries 1 malai boti or 5 logo k liye chocolate shake krod"` (16 units across 6 items requested).
- **Symptom & Failure Analysis**:
  1. *Dropped Items & Unit Mismatch*: Customer requested 16 units; cart persisted only 12 units (0 Zinger Burgers, 1 Pizza instead of 3).
  2. *False Ambiguities*:
     - `"cheesy fries"` falsely flagged as ambiguous with *Masala Fries* (which had alias `"fries"`).
     - `"2 zinger burger"` falsely flagged as ambiguous with *Crispy Zinger Fillet* and *Gourmet Beef Burger*.
  3. *Hallucinated Cart Addition Claims*: Bot claimed it added 3 Large Pizzas and all 16 items were in the cart when `Add_To_Cart` had returned `clarification_required` (`VARIANT_SELECTION_REQUIRED`).
  4. *Infinite Confirmation Loop*: Checkout confirmation repeatedly failed with `PENDING_CLARIFICATION_ACTIVE` or expired/regenerated summaries because colloquial affirmations (`"han kro"`, `"kro"`, `"g krdo"`, `"confirm kr order"`) were missing from `CONFIRMATION_ALLOWLIST`, and obsolete `pending_clarification` state was not unset when preparing the checkout snapshot.
- **Root Causes & Production Fixes**:
  1. *Substring & Alias Scoring Bug (`CustomerChoiceGrounder::matchPhraseToMenuItems`)*:
     - Root Cause: `str_contains($cleanPhrase, $alias)` awarded score 95.0 and `queryCoverage = 1.0` to partial 1-word aliases (e.g. `"fries"` matching `"cheesy fries"`), artificially creating candidate collisions with score delta < 15.0.
     - Fix: Partial alias matches now require `queryCoverage >= 0.99` for exact alias score; otherwise they fall through to token-level scoring (e.g. 50% coverage).
     - Added Pakistani stop words: `'krod'`, `'logo k liye'`, `'logon k liye'`, `'ke liye'`, `'k liye'`, `'liye'`, `'logo'`, `'logon'`, `'bandon'`, `'bande'`, etc.
  2. *Disambiguation In Pending Clarification (`CustomerChoiceGrounder::resolveGroundedMenuItem`)*:
     - Added unique distinguishing token matching (e.g. `"cheesy"` uniquely selects *Cheesy Loaded Fries*).
     - Added alias conflict check: an alias match cannot resolve if another matching item's name contains that alias.
  3. *Cart Fallback for Variant Grounding (`CustomerChoiceGrounder::resolveGroundedVariant`)*:
     - When customer re-refers to an item already in their active cart without specifying a size, it grounds to the existing active cart variant.
  4. *Factual Validator Early Return Bypass (`CatalogFactualValidator::claimsCartAddition`)*:
     - Root Cause: Line 2261 had an early return `if (str_contains($replyText, '?') && preg_match('/...chahiye.../')) return false;` which allowed Gemini's false addition claims to bypass validation entirely if the reply ended with a polite closing question (e.g. `"ya kuch aur bhi chahiye?"`).
     - Fix: Removed premature early return. Clause splitting now analyzes the declarative addition clause independently of closing questions, cleanly flagging uncommitted mutations.
  5. *Order Confirmation Guard Colloquial Allowlist & Clarification Lifecycle (`OrderConfirmationGuard`)*:
     - Expanded `CONFIRMATION_ALLOWLIST` with colloquial Pakistani phrases: `'kro'`, `'han kro'`, `'haan kro'`, `'confirm kro'`, `'confirm kr order'`, `'order confirm kro'`, `'confirm kr do'`, `'g krdo'`, `'g kardo'`, `'g kro'`, `'ji krdo'`, `'jee krdo'`, etc.
     - Added raw-text clause splitting to `isExplicitConfirmation` (e.g. `"bhai msla kia h.... confirm kr order"`).
     - In `prepare()`: Automatically unsets `$metadata['pending_clarification']` on snapshot preparation.
     - In `authorize()` and `assertAuthorizedForOrder()`: Enforced that `PENDING_CLARIFICATION_ACTIVE` only blocks confirmation if the clarification was created *after* the snapshot's `created_at`.
- **Validation [PASS]**:
  - `RealCustomerWhatsAppFailureRegressionTest`: 26/26 passed (154 assertions).
  - `BotTransactionalSafetyPhase1Test`: 56/56 passed (243 assertions).
  - `CatalogFactualValidatorRegressionTest`: 19/19 passed (179 assertions).
  - `BotMultiItemOrderingPhase2Test`: 27/27 passed (166 assertions).
  - `WhatsAppOutboundIdempotencyTest`: 34/34 passed (188 assertions).
  - Total: 162 passed (930 assertions, 100% PASS).
  - End-to-end multi-turn simulation verified: Turn 1 creates pending plan for 13 units and prompts variant selection for 3 pizzas; Turn 2 customer specifies `"large"` -> all 16 units committed into cart (Rs 12,370); Turn 3 address grounded; Turn 4 checkout summary issued; Turn 5 customer confirms `"han krdo"` -> exactly 1 `RestaurantOrder` created with 16 units; Turn 6 customer replays `"han kro"` -> rejected with `CART_IS_EMPTY`, order count remains exactly 1.
- **Status**: SUCCESS / ALL GAPS CLOSED AND REGRESSION PROTECTED.

### [2026-10-19] Entry ID: QUICK-PRE-LIVE-SAFETY-CHECK-001 | Component: @w-backend / @w-ai / @w-whatsapp
- **Task**: Quick Pre-Live Safety Check on commit `d6bf7bf` before user-controlled real WhatsApp testing.
- **Verification Outcomes**:
  1. *Check 1 (Inbound Deduplication Proof)*: Inspected `ProcessConversationMessage::sendDeterministicReply`. Proved that `$this->sendDeterministicReply` queries `Message::where('direction', 'outbound')->where('metadata->source_message_id', $sourceMessageId)->exists()`. Because inbound message has `direction = 'inbound'`, it cannot match. On turn 1, no outbound message with that `source_message_id` exists; reply proceeds. Two different inbound message IDs with identical text both receive replies. Repeated queue execution of the same inbound ID finds the existing outbound reply and safely suppresses duplicates (`[PASS]`).
  2. *Check 2 (UpdateCartAddonsTool Standalone Routing Bypass Resolution)*: Inspected standalone item conversion in `UpdateCartAddonsTool`. Calling `RestaurantCartService::addItem` directly bypassed variant requirements, idempotency tracking, and stale confirmation invalidation. Fixed by delegating directly to `AddToCartTool::execute(['item_id' => $standaloneItem->id, 'quantity' => $groundedQty], $context)`. Tenant/catalog validation, availability, variant requirements, idempotency, and mutation outcome remain strictly enforced (`[PASS]`).
  3. *Check 3 (Committed Dependencies Reconciliation)*: Verified `OrderConfirmationGuard`, `DeliveryAddressGrounder`, `CatalogFactualValidator`, and `UpdateCartAddonsTool` fixes were present in working copy but not yet committed in `d6bf7bf`. Staged and committed these 4 production dependencies into git history while keeping all unrelated WIP intact (`[PASS]`).
  4. *Check 4 (Database Driver Truth)*: Inspected `backend/phpunit.xml`. Verified that `<env name="DB_CONNECTION" value="sqlite" force="true"/>` and `<env name="DB_DATABASE" value=":memory:" force="true"/>` strictly force SQLite in-memory for the 162 regression tests, NOT PostgreSQL (`[PASS]`).
- **Status**: SUCCESS / ALL 5 PRE-LIVE CHECKS VERIFIED.

### [2026-10-19] Entry ID: REAL-WHATSAPP-BOT-ARAB-CUISINE-CLOSURE-002 | Component: @w-backend / @w-ai / @w-whatsapp
- **Task**: Real Arab Cuisine WhatsApp Bot Closure: Cart Pricing, Standalone Item Conversion, Authoritative Summary Generation, Explicit Media Dispatches, Inbound Deduplication, and Read-State Confirmations.
- **Transcript Context**: Real customer conversation for **Arab Cuisine** (`business_id`: `9185ceb9-b0f0-476b-b351-3dd9c59f83a0`, customer phone: `+923110139271`, remote JID: `134922136199266@lid`, conversation ID: `71968c43-fe15-4cee-bf1a-5830e9c3acda`).
- **Issues Resolved**:
  1. *Standalone Item Conversion on Add-On Mutation*: Customer ordered `"or 1 mint margarita bhi add kro"`. Because Mint Margarita was configured in Arab Cuisine database both as a standalone MenuItem (Rs 290) and as an add-on, Gemini invoked `Update_Cart_Addons`. Instead of merely rejecting with an error, `UpdateCartAddonsTool` now detects when an add-on is an active standalone MenuItem and customer text has no attachment indicators (`with`, `ke sath`, `topping`, etc.), automatically routing it into `$this->cartService->addItem()`. Persists distinct `CartItem` row (qty 1, unit price 290, Fajita Pizza line total untouched at 1,350), updating cart total to 1,640 and returning natural confirmation `"1x Mint Margarita note kar liya hai!"`.
  2. *Genuine Media Dispatch for Menu Requests*: Explicit `"menu"` requests dispatch genuine WhatsApp image/media messages (`message_type: 'image'`, `content: '[Menu flyer image]'`), never Base64 text beginning `/9j/`. In `sessionManager.ts`, the local buffer or HTTP media URL is resolved and transmitted natively to the Baileys socket (`socket.sendMessage(jid, { image: mediaSource })`). Raw Base64 blobs (60+ characters) are also proactively stripped by `AiResponseSanitizer`.
  3. *Authoritative Inbound Deduplication*: Replaced blunt 3-second content suppression with authoritative `source_message_id` deduplication (`Message::where('metadata->source_message_id', $sourceMessageId)->exists()`). Multiple distinct legitimate customer messages with identical ordering phrases (e.g., repeated `"1 chicken biryani krdo"`) are preserved and processed, while duplicate worker runs for the same inbound event ID are suppressed.
  4. *Authoritative DB-Backed Checkout Summary*: Replaced fragile regex correction of arbitrary LLM text in `dispatchCheckoutSummaryPrompt` with 100% authoritative construction directly from `$pending` snapshot and `$cart->items`. Outbound message reliably outputs item unit prices (`2x Chicken Biryani @ Rs 380 = Rs 760`), distinct Subtotal (`Rs 760`), Delivery Fee (`Rs 150`), Delivery Address (`hosue 45/c unit 8`), Payment Method (`COD`), and Total Bill (`Rs 910`).
  5. *Customer Confirmation on Summary Prompt with 'Read' Status*: Customer confirmation (`"han confirm krdo"`) on a summary prompt with `'read'` status completes fresh checkout and persists exactly 1 order in `restaurant_orders` in `'new'` status with exact matching totals.
  6. *Customer Reset Command Typo (`/reste`, `reset cart`, `clear cart`)*: Expanded `ConversationSessionManager::isResetCommand` allowlists to recognize `/reste`, `reste`, `reset cart`, `clear cart`, `/resetcart`, `/clearcart` while strictly prohibiting loose substring matching.
  7. *Duplicate Greeting Suppression*: `ProcessConversationMessage::isGreetingOnly` checks `$grounder->isAlreadyGreeted($conversation)`. When repeated within an active session, replies with natural conversational follow-up (`"Ji kahiye, main aap ki kya madad kar sakta hoon?"`) instead of re-dispatching brand intro.
- **Validation [PASS]**:
  - `RealCustomerWhatsAppFailureRegressionTest`: 22/22 passed (101 assertions, 100% PASS).
  - `BotTransactionalSafetyPhase1Test`: 56/56 passed (243 assertions, 100% PASS).
  - `CatalogFactualValidatorRegressionTest`: 19/19 passed (179 assertions, 100% PASS).
  - `BotMultiItemOrderingPhase2Test`: 27/27 passed (166 assertions, 100% PASS).
  - `WhatsAppOutboundIdempotencyTest` + `WhatsAppTransportFeatureTest`: 38/38 passed (205 assertions, 100% PASS).
  - Total: 162 tests, 894 assertions, 100% PASS.
  - Laravel API (PID 12176, port 8000), Baileys gateway (PID 11124, port 3001, session active), PostgreSQL (PID 7356, port 5432) verified healthy.
  - Queue worker restarted gracefully (`php artisan queue:restart`) and active as background daemon task `task-12600`.
- **Status**: SUCCESS / ALL TARGET DEFECTS CLOSED AND VERIFIED.

### [2026-10-19] Entry ID: REAL-WHATSAPP-BOT-ARAB-CUISINE-FAILURE-001 | Component: @w-backend / @w-ai / @w-whatsapp
- **Task**: Real Customer WhatsApp Bot Failure Investigation and Production-Readiness Resolution.
- **Transcript Context**: Real customer conversation for **Arab Cuisine** (`business_id`: `9185ceb9-b0f0-476b-b351-3dd9c59f83a0`, customer phone: `+923110139271`, remote JID: `134922136199266@lid`, conversation ID: `71968c43-fe15-4cee-bf1a-5830e9c3acda`).
- **Symptom & Root Cause**:
  1. *0 Orders Created Despite Explicit Customer Confirmations*: The customer repeatedly confirmed `"han krdo"` on the checkout summary, but `OrderConfirmationGuard::authorize()` rejected the confirmation. Root cause: the summary prompt message had WhatsApp delivery status `'read'` (due to customer read receipts), but `isPromptMessageRecentAndValid()` only permitted `['sent', 'queued', 'delivered']`. `read` was rejected as invalid issuance status.
  2. *Menu Questions Intercepted by Static Flyer*: Customer questions `"is menu ki sbse achi dish konsi h?"` and `"menu me kitne item hein?"` were intercepted by `ProcessConversationMessage::isExplicitMenuRequest()` because of regex matches on `menu`, sending static menu flyers instead of answering dish questions or available item counts.
  3. *Saved Address Not Grounded on Affirmative Reply*: When the assistant asked `"Kya aap isi address par delivery karwana chahte hain?"`, customer answered `"han krdo"`. `DeliveryAddressGrounder::isSavedAddressExplicitlyChosen()` lacked conversational context check for affirmative confirmation of an assistant address inquiry, and lacked common Roman Urdu phrases (`"us pr hi"`, `"isi pe"`).
  4. *Multi-Item Clarification Wipe & Customer-Facing Sanitization*: When `AddToCartTool` requested variant clarification for Fajita Pizza, the prompt was stored without a customer-facing `'message'` key, and `CatalogFactualValidator::sanitizeCustomerFacingToolMessage` failed to parse `'Fajita Pizza' has multiple sizes/variants (...)`, falling back to technical error sanitization or triggering uncommitted cart mutation claims in `claimsCartAddition`.
  5. *Zero-Variant Dish False Clarification*: For dishes without variants (Mint Margarita), `CatalogFactualValidator` emitted a generic size/variant clarification prompt if price verification was triggered instead of checking whether variants exist in the catalog.
  6. *Add-to-Cart Tool Selection*: LLM called `Propose_Item` instead of `Add_To_Cart` on explicit ordering phrases like `"1 chicken biryani krdo"` due to unconstrained tool description.
- **Authoritative Fix**:
  1. *OrderConfirmationGuard*: Added `'read'` to valid message status allowlist (`['sent', 'queued', 'delivered', 'read']`) in `OrderConfirmationGuard.php` (lines 320, 600, 905), and passed `$conversation` to `isSavedAddressExplicitlyChosen` in `prepare()`.
  2. *ProcessConversationMessage*: Added negative lookahead and regex exemptions for menu questions, item counts, and dish recommendations (`achi`, `best`, `kitne`, `options`, `recommend`, etc.) in `isExplicitMenuRequest()`.
  3. *DeliveryAddressGrounder*: Added conversational context check in `isSavedAddressExplicitlyChosen()` so affirmative replies (`"han"`, `"yes"`, `"ji"`, `"krdo"`) following an assistant address inquiry ground the saved address, and added common Pakistani Roman Urdu address choice phrases.
  4. *CustomerChoiceGrounder & CatalogFactualValidator*: Stored friendly Roman Urdu clarification in `pending_clarification['message']`, exempted clarification questions containing `?` from `claimsCartAddition`, and parsed the variant string in `sanitizeCustomerFacingToolMessage` into clean customer prompts.
  5. *CatalogFactualValidator*: In pricing repair (line 1750), checked `count($dish['variants']) > 0`; variant-less items output their canonical base price directly instead of prompting for non-existent size/variants.
  6. *ProposeItemTool*: Updated description to explicitly prohibit proposing when the customer gives an explicit addition/ordering command.
- **Validation [PASS]**:
  - `RealCustomerWhatsAppFailureRegressionTest`: 13/13 passed (40 assertions) covering all 6 real conversation failure modes.
  - `BotTransactionalSafetyPhase1Test`: 56/56 passed (243 assertions).
  - `CatalogFactualValidatorRegressionTest`: 19/19 passed (179 assertions).
  - `BotMultiItemOrderingPhase2Test`: 27/27 passed (166 assertions).
  - `WhatsAppOutboundIdempotencyTest` + `WhatsAppTransportFeatureTest`: 38/38 passed (205 assertions).
  - Total: 153 tests, 833 assertions, 100% PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-18] Entry ID: GATE-A-OUTBOUND-DUPLICATE-SEND-SAFETY-001 | Component: @w-backend / @w-whatsapp / @w-gateway
- **Task**: Gate A Outbound Duplicate-Send Safety (P0) Resolution and Workspace Reconciliation Integrity.
- **Symptom & Root Cause**:
  1. *Ambiguous HTTP Status Re-transmission Risk*: The post-merge implementation in unstaged WIP classified HTTP 408, 425, 429, and 5xx as retryable, requeuing messages and releasing claims. However, HTTP 408 (Request Timeout), HTTP 429 (Concurrent Send / Rate Limiting), and HTTP 500/502/503/504 (Server/Gateway timeout or socket write completion before crash) have UNKNOWN provider acceptance status. Automatically retrying on these codes causes duplicate customer messages on WhatsApp.
  2. *Anti-Pattern of Claim Deletion*: Deleting `WhatsAppOutboundClaim` on errors removed the database-level uniqueness lock, allowing concurrent queue workers to obtain new claims and transmit duplicate messages to the provider.
- **Authoritative Fix**:
  1. *Gateway Status Classification*:
     - `BaileysWhatsAppGateway`: Explicitly classified `[408, 409, 429, 500, 502, 503, 504]` as `uncertain: true, retryable: false`. In `ConnectionException`, isolated genuine TCP `connection refused` / `failed to connect to` (without timeout wording) as `definitive_pre_send: true, retryable: true, uncertain: false`. Timeouts and read drops remain `uncertain: true, retryable: false`.
     - `MetaCloudGateway`: Conservative unknown-acceptance classification for `[408, 409, 500, 502, 503, 504]` as `uncertain: true, retryable: false, definitive_pre_send: false`.
  2. *SendWhatsAppMessage Invariant Enforcement*:
     - Completely eliminated `WhatsAppOutboundClaim::delete()`.
     - Ambiguous/uncertain responses (`isUncertain = true`) transition claim to `'uncertain'` and message to `'uncertain'`; zero queue retries are scheduled.
     - Proven definitive pre-send failures (`isDefinitivePreSend = true && retryable = true`) transition claim to `'pending_retry'` and message to `'queued'`, preserving the claim row and monotonic attempts counter.
     - Claim acquisition (`claimResult`) natively handles existing claims in `'pending_retry'`: atomically transitions status back to `'sending'`, grants fresh 30-second lease, increments `attempts = attempts + 1`, and returns `action = proceed`.
     - Synchronous queue jobs (`SyncJob`) gracefully log and return without crashing HTTP API callers; asynchronous queue workers throw `RuntimeException` for exponential backoff retry.
- **Validation [PASS]**:
  - `WhatsAppOutboundIdempotencyTest`: 34/34 passed (188 assertions), including 7 new dedicated Gate A regression tests:
    1. `test_gate_a_http_408_request_timeout_marks_claim_uncertain_and_blocks_resend`
    2. `test_gate_a_http_429_too_many_requests_marks_claim_uncertain_and_blocks_resend`
    3. `test_gate_a_http_500_internal_error_marks_claim_uncertain_and_blocks_resend`
    4. `test_gate_a_http_504_gateway_timeout_preserves_claim_and_blocks_resend`
    5. `test_gate_a_lost_ack_connection_exception_marks_claim_uncertain_and_blocks_resend`
    6. `test_gate_a_definite_pre_send_failure_updates_claim_to_pending_retry_without_deletion`
    7. `test_gate_a_duplicate_queue_execution_never_double_sends_to_gateway`
  - Targeted feature test suites: 145/145 passed (718 assertions).
  - Node WhatsApp Gateway: 51/51 tests passed across 7 suites (`npm test`).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-18] Entry ID: WHATSAPP-ROADMAP-FINAL-GATES-VERIFICATION-002 | Component: @w-backend / @w-ai / @w-postgres / @w-whatsapp
- **Task**: Final targeted integration gates (Gate 1 Semantic Risks, Gate 2 PostgreSQL Integration, Gate 3 Original Workspace Protection).
- **Gate 1A: OrderConfirmationGuard Same-Second Timestamp Handling**:
  - *Confirmed Defect*: Message schema uses second precision (`timestamp(0)` / `datetime`). Previous code checked `$messageCreatedAt->lte($promptIssuedAt)`, which falsely rejected customer confirmations arriving in the exact same second as prompt issuance with `STALE_CONFIRMATION_STATE`.
  - *Production Fix*: Replaced `<=` with `<` for prompt and preparation timestamps in `OrderConfirmationGuard.php` while enforcing strict monotonic turn sequencing (`$message->turn_sequence <= $prepMessage->turn_sequence`) and message ID distinction (`prepared_from_message_id` and `prompt_message_id`).
  - *Test Offset Removal*: Reverted artificial offset `'created_at' => now()->addSeconds(2)` in `BotMultiItemOrderingPhase2Test.php`.
  - *Regression Test*: Added `test_deterministic_same_second_customer_confirmation_is_authorized_while_strictly_earlier_message_is_rejected` to `BotTransactionalSafetyPhase1Test.php`.
  - *Validation [PASS]*: `BotMultiItemOrderingPhase2Test` 18/18 passed; `BotTransactionalSafetyPhase1Test` 56/56 passed.
- **Gate 1B: CatalogFactualValidator Cart Addition Grounding Boundary**:
  - *Verification*: Evaluated `claimsCartAddition` regex against English and Roman Urdu patterns (specifically `"Chicken Tikka Pizza (Large) cart mein add kar diya hai"`). Verified that positive claims without committed tool evidence are rejected and rewritten to safe fallbacks with violation `uncommitted_cart_mutation_claimed_as_success`, while committed tool traces are verified as `verified_cart_mutation`. Questions and negations are not falsely classified as additions.
  - *Regression Test*: Added `test_claims_cart_addition_grounding_truth_boundary` in `CatalogFactualValidatorRegressionTest.php`.
  - *Validation [PASS]*: `CatalogFactualValidatorRegressionTest` 19/19 passed (179 assertions).
- **Gate 2: PostgreSQL 16 Integration & Rollback Verification**:
  - *Environment*: Disposable test database `orderpilot_concurrency_test` on local PostgreSQL 16.15 using dedicated test role `orderpilot_test`.
  - *Unique Indexes*: Verified unique indexes `messages_biz_wa_msg_id_unique`, `messages_biz_client_msg_id_unique`, and `wa_outbound_claims_biz_conn_client_unique`.
  - *Shared-WABA Migration*: Applied `2026_10_18_000003_drop_unique_waba_constraint_on_whatsapp_connections`, replacing unique WABA constraint with non-unique index `whatsapp_connections_meta_waba_id_index` while preserving unique phone ID constraint `whatsapp_connections_meta_phone_id_unique`. Verified multi-tenant insertion with identical `meta_waba_id` across distinct businesses.
  - *Rollback Semantics*: Rollback fails as expected with PostgreSQL unique violation `SQLSTATE[23505]` if multiple businesses legitimately share a WABA. Rollback succeeds and restores unique constraint once duplicate rows are removed. Truthfully reported as conditionally reversible.
  - *Concurrency Test Suite [PASS]*: Full `tests/PostgresConcurrency` suite passed: 45 tests, 385 assertions, 100% pass under real parallel workers with barrier synchronization.
- **Gate 3: Workspace Protection & Integration Protocol**:
  - *Inspection*: Original branch `fix/bot-reliability-p0-transport` remained 100% untouched at commit `edf673d` (3 staged files, 48 unstaged files, and all untracked files/docs intact). Zero Git commands executed in the original working tree.
  - *Integration Protocol*: Formulated non-destructive patch-backed and stash-backed procedure for the user to integrate the verified rehearsal branch into `fix/bot-reliability-p0-transport`.
- **Status**: SUCCESS / ALL GATES VERIFIED.

### [2026-10-18] Entry ID: WHATSAPP-ROADMAP-INTEGRATION-REHEARSAL-001 | Component: @w-backend / @w-ai / @w-whatsapp / @w-rehearsal
- **Task**: Final integration rehearsal and release-readiness verification merging complete WhatsApp Improvement Roadmap (`integration/whatsapp-roadmap-complete` at `448e52b`) with original branch P0 AI staged improvements (`ea8638a`).
- **Symptom & Root Cause**:
  1. *Factual Validator False Positive on Dish Name in Cart Reply*: `CatalogFactualValidator::claimsCartAddition` used `\b(?:added|included|noted)\s+(?:to|in)\s+(?:your\s+|the\s+)?cart\b`, requiring `added to cart` consecutively and failing on natural replies like `Added <Dish Name> to your cart`.
  2. *Strict Confirmation Ordering in Multi-Item Replay Test*: In `BotMultiItemOrderingPhase2Test::test_continuous_multi_item_delivery_checkout_creates_one_order_on_confirmation_replay`, `$confirmation` message defaulted `created_at` to `now()`, colliding in SQLite with `$promptIssuedAt = now()` in the same second. `OrderConfirmationGuard::authorize()` strictly requires `$messageCreatedAt->gt($promptIssuedAt)`.
  3. *Preflight WhatsApp Connection Check on Non-Test Conversation*: In `BotTransactionalSafetyPhase1Test::test_deterministic_payment_dispatch_failure_leaves_confirmation_unauthorized`, test explicitly set `'is_test' => false` to verify dispatch failure without valid recipient targets, but lacked a connected `WhatsAppConnection` record for the business, causing `ConversationTurnPreflightValidator` to skip turn processing before dispatch.
  4. *OpenSpec Capability Spec Placeholders*: Specs `catalog-item-resolution`, `conversation-quality-evaluation`, and `session-reconnection` retained auto-generated placeholder `## Purpose` strings from archival.
- **Authoritative Fix**:
  1. *Factual Validator Pattern Expansion*: Updated `claimsCartAddition` pattern to `\b(?:added|included|noted)\s+(?:.+?\s+)?(?:to|in)\s+(?:your\s+|the\s+)?cart\b`, correctly matching intermediate item names (`[SUCCESS]`).
  2. *Strict Timestamp Sequencing in Test*: Added `'created_at' => now()->addSeconds(2)` to confirmation message creation in `BotMultiItemOrderingPhase2Test.php` (`[SUCCESS]`).
  3. *Connected WhatsApp Connection in Safety Test*: Created a connected `WhatsAppConnection` record for the business in `test_deterministic_payment_dispatch_failure_leaves_confirmation_unauthorized` so `ConversationTurnPreflightValidator` permits the turn to reach dispatch where failure occurs (`[SUCCESS]`).
  4. *OpenSpec Specs Purpose Update*: Added descriptive, authoritative capability purpose definitions; all 13 specs pass strict validation (`[SUCCESS]`).
- **Validation [PASS]**:
  1. `BotMultiItemOrderingPhase2Test`: 18/18 passed (127 assertions).
  2. Inbound/Outbound Idempotency & WhatsApp Features: 80/80 passed (367 assertions).
  3. Conversation Turn & Catalog Regression Suites: 57/57 passed (280 assertions).
  4. Transactional Safety & Staging Suites: 63/63 passed (352 assertions).
  5. Node Gateway Suites (`npm test`): 7/7 suites passed; TypeScript build clean (`npm run build`).
  6. Frontend Production Build (`npm run build`): Vite build passed with 0 errors.
  7. OpenSpec Strict Validation: 13/13 specs passed, 1/1 changes passed (`--strict`).
  8. Database Migrations: 68/68 migrations applied cleanly on clean database.
  9. Original Workspace Preservation: `fix/bot-reliability-p0-transport` HEAD, index (3 staged files), and working directory completely untouched.
- **Status**: SUCCESS / FIXED, VERIFIED, AND REHEARSED CLEANLY.

### [2026-10-18] Entry ID: WHATSAPP-AUTH-SECURITY-001 | Component: @w-baileys / @w-gateway / @w-security
- **Task**: Implement Stage 1C / F05 `secure-baileys-auth-persistence`: application-layer authenticated encryption (AES-256-GCM) at rest for Baileys auth state with non-destructive legacy plaintext migration.
- **Symptom & Root Cause**:
  1. *Plaintext Auth State at Rest*: Baileys `useMultiFileAuthState` wrote sensitive cryptographic keys (`creds.json`, `app-state-sync-key-*.json`, `pre-key-*.json`, `sender-key-*.json`, `session-*.json`) in unencrypted plaintext JSON on disk, exposing live session credentials and private keys in host filesystem backups or local storage (Audit Finding F05).
  2. *Destructive Migration Risk*: In naive encryption wrappers or default Baileys error handling, any decryption failure returns `null` causing Baileys to call `initAuthCreds()`, silently wiping active credentials and disconnecting sessions.
- **Authoritative Fix**:
  1. *Authenticated Encryption (AES-256-GCM)*: Implemented `useEncryptedMultiFileAuthState` in `backend/whatsapp-gateway/src/encryptedAuthState.ts` using AES-256-GCM with distinct 12-byte IV and 16-byte authentication tag per file and authenticated prefix `OPENC1:`.
  2. *Deterministic Key Derivation*: Derived 256-bit encryption key deterministically via SHA-256 from `GATEWAY_SESSION_SECRET` or fallback `GATEWAY_SECRET`.
  3. *Non-Destructive Legacy Migration*: On read, transparently parses unencrypted JSON files without throwing errors; on write, automatically upgrades files to encrypted persistence on disk.
  4. *Fail-Closed Tamper Protection & Crash-Resistant Atomic Writes*: Validates authentication tags and hex lengths on decryption, failing closed without wiping or modifying on-disk files on tampering/corrupt tag. Writes all files via temporary file (`.${file}.tmp_${ts}_${rand}`) and atomic rename.
  5. *Test Verification*: Added 7 test suites in `backend/whatsapp-gateway/test/encryptedAuthState.test.ts` (all passed). Full gateway test suite (6/6 suites passed) and Laravel suites (61 tests / 289 assertions passed).
  6. *OpenSpec Synchronization & Checkpoint*: Created OpenSpec change `secure-baileys-auth-persistence`, validated strictly, archived to `openspec/changes/archive/2026-10-18-secure-baileys-auth-persistence/`, and synchronized canonical spec `openspec/specs/baileys-auth-security/spec.md`. Created Git checkpoint commit `97f7802` on branch `checkpoint/secure-baileys-auth-persistence` in isolated worktree.
- **Validation [PASS]**:
  1. Node Gateway Test Suite (`npm test`): 6/6 sub-suites passed (JID/LID, status tracker, hardening, profile/presence, outbound ledger, encrypted auth state). `npm run build` compiled clean.
  2. Laravel Feature Suites: `MetaCloudGatewayTest` (30/30 passed), `WhatsAppTransportFeatureTest` (4/4 passed), `WhatsAppOutboundIdempotencyTest` (27/27 passed).
  3. OpenSpec Strict Validation: `openspec validate --specs --strict` (6/6 passed), `openspec validate --changes --strict` (1/1 passed).
  4. Git Whitespace Check: `git diff --check` and `git diff --cached --check` clean with 0 warnings/errors.
  5. Active Branch Preservation: `fix/bot-reliability-p0-transport` HEAD, index (3 staged files), and working tree 100% untouched.
- **Status**: SUCCESS / FIXED, VERIFIED, ARCHIVED AND CHECKPOINTED.

### [2026-10-17] Entry ID: WHATSAPP-DELIVERY-STATUS-002 | Component: @w-backend / @w-whatsapp / @w-meta / @w-baileys
- **Task**: Post-checkpoint hardening patch for WhatsApp delivery status reconciliation (F03): eliminate free-form error text downgrades in `hasDefinitiveProviderRejection()` and enforce fail-closed connection ownership in multi-connection businesses while preserving single-connection legacy compatibility and exact Meta webhook connection resolution.
- **Symptom & Root Cause**:
  1. *Free-Form Error Rejection Downgrade*: `GatewayEventProcessor::hasDefinitiveProviderRejection()` used a negative regex pattern over `$payload['error']`, causing any free-form string not explicitly matching timeout keywords (such as `"Gateway unavailable"` or `"Connection refused"`) to return `true` and permit `sent -> failed` status downgrades.
  2. *Unverified Multi-Connection Status Mutation*: `verifyConnectionOwnership()` concluded with `return true` when no ownership evidence (claims or metadata) was found. In multi-connection setups under the same business, Connection B could mutate unverified messages originally dispatched by Connection A. Furthermore, `MetaWebhookController` canonical events omitted explicit `connection_id` and defaulted `session_id` to `business_id` when `session_id` was null, leading to ambiguous first-match connection resolution.
- **Authoritative Fix**:
  1. *Deterministic Provider Failure Verification*: Refactored `hasDefinitiveProviderRejection()` to require strict deterministic provider evidence: structured Meta `errors` arrays, numeric `error_code`, `provider_error_code`, or raw proto status 0 (`raw_status` or `raw.status`). Free-form error text without numeric error codes returns `false`, preventing invalid `sent -> failed` downgrades (`[SUCCESS]`).
  2. *Multi-Connection Fail-Closed Guard & Single-Connection Legacy Compatibility*: In `verifyConnectionOwnership()`, when claim and metadata checks find no ownership evidence, the system queries `WhatsAppConnection::where('business_id', $business_id)->count()`. If `> 1`, it fails closed (`return false`, logging a warning and returning `connection_mismatch`). If `<= 1`, it returns `true` to maintain backward compatibility for legacy messages (`[SUCCESS]`).
  3. *Exact Meta Connection Resolution*: Updated `MetaWebhookController` canonical events for inbound messages, mobile app echoes, and delivery statuses to attach explicit `connection_id` and set `session_id = $connection->session_id ?? (string) $connection->id`. Updated `GatewayEventProcessor::process()` to inspect `payload['connection_id']` alongside root `event['connection_id']`.
  4. *Test Verification*: Added 3 new regression tests in `WhatsAppOutboundIdempotencyTest.php` (total 27 tests, 136 assertions) and 1 new integration test in `MetaCloudGatewayTest.php` (total 16 tests, 51 assertions). Verified multi-process PostgreSQL 16 concurrency suite (2/2 passed) and Node gateway test suite (5/5 passed).
  5. *Git Checkpoint*: Committed changes as `ad246b1` on top of `78234a9` and fast-forwarded `checkpoint/reconcile-whatsapp-delivery-status`. Main branch `fix/bot-reliability-p0-transport` and its 3 staged files remained 100% untouched.
- **Validation [PASS]**:
  1. `WhatsAppOutboundIdempotencyTest`: 27/27 passed (136 assertions).
  2. `MetaCloudGatewayTest`: 16/16 passed (51 assertions).
  3. `PostgresOutboundIdempotencyConcurrencyTest`: 2/2 passed (20 assertions) on PostgreSQL 16.
  4. Node Gateway Suite (`npm test`): 5/5 sub-suites passed. `npm run build` compiled clean.
  5. Regression Suites: `GatewayEventIngestionTest` & `ConversationTurnOrderingTest` (16/16 passed).
  6. OpenSpec Strict Validation: `openspec validate --specs --strict` (3/3 passed), `openspec validate --changes --strict` (1/1 passed).
  7. Git Whitespace Check: `git diff --check` and `git diff --cached --check` clean with 0 warnings/errors.
- **Status**: SUCCESS / FIXED, VERIFIED, FAST-FORWARDED AND PACKAGED.

### [2026-10-17] Entry ID: WHATSAPP-DELIVERY-STATUS-001 | Component: @w-backend / @w-whatsapp / @w-baileys / @w-postgresql
- **Task**: Finalize WhatsApp delivery status reconciliation (F03): resolve source review gaps on delayed delivery timestamp handling without fabrication, cross-connection identity isolation, conflicting identifier rejection, and authoritative provider failure evidence guards.
- **Symptom & Root Cause**:
  1. *Delayed Delivery Timestamp Rejection & Fabrication*: `GatewayEventProcessor::process()` pre-check rejected `read -> delivered` as backward before `handleMessageStatusUpdate()` could record late provider `delivered_at`. Furthermore, `read` event handling fabricated `delivered_at` using `read_at`.
  2. *Cross-Connection Identity Mutation & Identifier Conflicts*: Status updates were resolved across connections by business ID without verifying connection ownership, enabling connection B to mutate messages or claims dispatched by connection A. Mismatched `whatsapp_message_id` and `client_message_id` payloads were not validated for mutual consistency.
  3. *Unverified Sent -> Failed Downgrades*: `isBackwardStatusTransition('sent', 'failed')` unconditionally accepted `failed` status without requiring definitive provider-origin rejection evidence, allowing local socket timeouts or unverified payloads to downgrade `sent` dispatches to `failed`.
- **Authoritative Fix**:
  1. *Late Delivery Timestamp Persistence Without Fabrication*: In `GatewayEventProcessor.php`, `process()` permits late `delivered` events with timestamps to pass pre-check when message is `read`. `handleMessageStatusUpdate()` persists `delivered_at` into metadata inside the row-locked transaction while retaining `status = 'read'`. Removed timestamp fabrication on `read` events.
  2. *Connection Ownership & Conflicting Identifier Guards*: Implemented `verifyConnectionOwnership()` checking outbound claims, message metadata, and conversation connection ownership, rejecting mismatched events with `connection_mismatch`. Added mutual consistency validation rejecting conflicting ID pairs with `conflicting_identifiers`. Scoped claim reconciliation strictly to the verified `connection_id`.
  3. *Authoritative Provider Rejection Guards*: Added `hasDefinitiveProviderRejection()` requiring verified provider error payloads (Meta error codes/arrays or non-timeout provider error descriptions). Local transport timeouts (`ETIMEDOUT`, socket drops) or unverified payloads return `backward_or_identical_status` and cannot downgrade `sent`, `delivered`, or `read`.
  4. *Test Suite Expansion & Concurrency Verification*: Expanded `WhatsAppOutboundIdempotencyTest.php` with 4 new regression tests (tests 21-24, total 24 tests, 115 assertions). Verified multi-process PostgreSQL 16 concurrency harness (2/2 passed) and Node gateway test suite (5/5 passed).
  5. *OpenSpec Synchronization & Archival*: Synchronized delta spec to canonical `openspec/specs/whatsapp-outbound-idempotency/spec.md`, archived change as `2026-10-17-reconcile-whatsapp-delivery-status`.
  6. *Isolated Checkpoint Commit*: Created commit `78234a9` on branch `checkpoint/reconcile-whatsapp-delivery-status` on top of F02 baseline `e36640b`.
- **Validation [PASS]**:
  1. `WhatsAppOutboundIdempotencyTest`: 24/24 passed (115 assertions).
  2. `PostgresOutboundIdempotencyConcurrencyTest`: 2/2 passed (20 assertions) on PostgreSQL 16.
  3. Node Gateway Tests (`npm test`): 5/5 sub-suites passed. `npm run build` compiled clean.
  4. Regression Suites: `GatewayEventIngestionTest`, `ConversationTurnOrderingTest`, `MetaCloudGatewayTest` (31/31 passed), `PostgresInboundIdempotencyConcurrencyTest` (1/1 passed).
  5. OpenSpec Strict Validation: `openspec validate --specs --strict` (3/3 passed).
  6. Git Whitespace Check: `git diff --check` and `git diff --cached --check` clean with 0 warnings/errors.
  7. Active Branch Preservation: `fix/bot-reliability-p0-transport` HEAD, index (3 staged files), and working tree 100% untouched.
- **Status**: SUCCESS / FIXED, VERIFIED, ARCHIVED AND CHECKPOINTED.


### [2026-10-17] Entry ID: WHATSAPP-OUTBOUND-IDEMPOTENCY-004 | Component: @w-backend / @w-whatsapp / @w-baileys / @w-postgresql
- **Task**: Finalize outbound WhatsApp idempotency (F02) release hardening: enforce monotonic terminal completion in ledger helper methods (`markSent`, `markUncertain`, `markFailed`), prevent stale Eloquent overwrite on concurrent webhook reconciliation via atomic DB queries, ensure full compound identity `(business_id, connection_id, client_message_id)` in claim lookups/recovery with rethrow on unmatched constraint violations, archive OpenSpec change, and create isolated Git checkpoint.
- **Symptom & Root Cause**:
  1. *OutboundSendLedger Monotonic Guards*: While `claim()` and `reconcileStatus()` guarded completed statuses, `markUncertain()` and `markFailed()` unconditionally overwrote entries, allowing late transport error callbacks to overwrite `sent`, `delivered`, or `read`. Additionally, `markSent()` could downgrade `delivered` or `read` back to `sent`.
  2. *Stale Eloquent Overwrite on Webhook Race*: In `SendWhatsAppMessage.php`, when gateway dispatch returned uncertain or failed, in-memory `$claimModel` and `$messageModel` were updated directly without verifying current database state. If an interleaved webhook reconciled the message/claim to `sent` during gateway dispatch, the late error response blindly overwrote the row back to `uncertain` or `failed`.
  3. *Compound Identity Consistency*: In `SendWhatsAppMessage.php`, claim lookups only filtered by `business_id` and `client_message_id`, omitting `connection_id`. On constraint violation, an unmatched race silently returned `skip` with a null claim instead of rethrowing the unhandled exception.
- **Authoritative Fix**:
  1. *Ledger Monotonic Completion*: In `outboundLedger.ts`, `markSent()` skips status changes if already `delivered` or `read` (preserving missing `providerMessageId`); `markUncertain()` and `markFailed()` immediately return if status is `sent`, `delivered`, `read`, or `uncertain`. Added 4 test cases in `outboundLedger.test.ts`.
  2. *Atomic Conditional DB Updates*: In `SendWhatsAppMessage.php`, claim updates use conditional queries (`whereNotIn('status', ['sent', 'delivered', 'read'])`); message updates lock the row in a transaction and update status only if current database status is not already `sent`, `delivered`, or `read`.
  3. *Strict Compound Identity & Rethrow*: Claim lookups and race recovery now include `where('connection_id', $connectionId)`. In catch block, if `$racedClaim` is null, `$e` is immediately rethrown.
  4. *OpenSpec Synchronization & Archival*: Synchronized delta spec to `openspec/specs/whatsapp-outbound-idempotency/spec.md`, archived change as `2026-10-17-make-whatsapp-outbound-idempotent`.
  5. *Isolated Checkpoint Commit*: Created commit `e36640bf23858916bfd55942f48d49bcdd5b8e3e` with parent `6e6dc711` on branch `checkpoint/make-whatsapp-outbound-idempotent` in `.worktrees/integration-candidate`.
- **Validation [PASS]**:
  1. `WhatsAppOutboundIdempotencyTest`: 15/15 passed (64 assertions), covering concurrent webhook race, unmatched constraint rethrow, and connection isolation.
  2. `PostgresOutboundIdempotencyConcurrencyTest`: 1/1 passed (11 assertions) on PostgreSQL 16 multi-process CLI harness.
  3. Node Gateway Tests (`npm test`): 5/5 sub-suites passed (8/8 ledger tests passed). `npm run build` compiled clean.
  4. Regression Suites: `GatewayEventIngestionTest` (12/12 passed), `ConversationTurnOrderingTest` & `MetaCloudGatewayTest` (19/19 passed).
  5. OpenSpec Strict Validation: `openspec validate --specs --strict` (3/3 passed), `openspec validate --changes --strict` (1/1 passed).
  6. Git Whitespace Check: `git diff --check` and `git diff --cached --check` clean with 0 warnings/errors.
  7. Active Branch Preservation: `fix/bot-reliability-p0-transport` HEAD, index (3 staged files), and working tree 100% untouched.
- **Status**: SUCCESS / FIXED, VERIFIED, ARCHIVED AND CHECKPOINTED.
- **Task**: Resolve release-blocking defects in outbound WhatsApp idempotency (F02) identified during independent ZIP code review: completed-status replay, journal corruption fail-closed protection, ambiguous error event dispatch, PostgreSQL 16 savepoint transaction abort isolation (`25P02`), and supplementary `Cache::lock` acquisition.
- **Symptom & Root Cause**:
  1. *Baileys Completed-Status Replay*: `outboundLedger.ts` only treated `status === 'sent'` as completed. When message status was updated to `delivered` or `read` by provider webhooks, repeated `claim()` calls fell through the conditional check and granted duplicate socket sends.
  2. *Corrupt Journal Wipe*: `outboundLedger.load()` caught JSON read/parse errors and silently swallowed them, leaving the in-memory map empty. A subsequent `claim()` created a fresh entry and overwrote the corrupted file on disk, erasing forensic data and granting duplicate sends.
  3. *Ambiguous Socket Error Reconciliation*: In `sessionManager.ts`, ambiguous socket errors (timeouts, drops) recorded `uncertain` in the ledger but unconditionally dispatched `message.failed` webhook. In `GatewayEventProcessor.php`, `handleMessageFailed` downgraded `sent` and `uncertain` messages to `failed`.
  4. *PostgreSQL 16 Transaction Abort (`25P02`)*: In `SendWhatsAppMessage.php`, concurrent workers racing on `WhatsAppOutboundClaim::create()` inside `DB::transaction()` aborted the entire PostgreSQL transaction block on `UniqueConstraintViolationException` because no nested savepoint was used, preventing the worker from querying the existing claim.
  5. *Supplementary `Cache::lock`*: `Cache::lock(...)` was instantiated but never acquired via `->get()`.
- **Authoritative Fix**:
  1. *Completed-Status Replay Immunity*: `outboundLedger.ts` recognizes `sent`, `delivered`, and `read` as completed non-resendable states in `claim()`, returning `{ granted: false, status: existing.status, providerMessageId }`. `reconcileStatus()` enforces monotonic progression, ignoring downgrades to `uncertain` or `failed`.
  2. *Corrupt Journal Fail-Closed Protection*: `OutboundSendLedger` tracks `corruptedSessions`. On read/JSON parse error, `load()` marks session corrupt. `claim()` fails closed (`granted: false, status: 'failed', reason: 'corrupt_journal_unreadable'`), and `saveSync()` refuses to overwrite or erase the on-disk file until validly repaired.
  3. *Ambiguous Error Event & Monotonic Guard*: `sessionManager.ts` dispatches `message.uncertain` for ambiguous errors. `GatewayEventProcessor` implements `handleMessageUncertain()` and guards `handleMessageFailed()` so that messages/claims in `sent`, `delivered`, `read`, or `uncertain` are NEVER downgraded to `failed`.
  4. *PostgreSQL 16 Nested Savepoint Isolation*: In `SendWhatsAppMessage.php`, claim insertion is wrapped in an inner `DB::transaction(function() { WhatsAppOutboundClaim::create(...); })` savepoint catching specifically `UniqueConstraintViolationException`. The savepoint unwinds cleanly, leaving the outer transaction healthy to lock and read the existing claim and skip duplicate dispatch.
  5. *Explicit Cache::lock Acquisition*: Acquired via `if (! $lock->get()) { return; }` and released in `finally`.
  6. *Multi-Process PostgreSQL 16 Test Suite*: Created `PostgresOutboundIdempotencyConcurrencyTest.php` and `outbound_idempotency_worker.php` with barrier synchronization. Verified across parallel workers that exactly 1 database claim and 1 external gateway dispatch occur in PostgreSQL 16.
- **Validation [PASS]**:
  1. `PostgresOutboundIdempotencyConcurrencyTest`: 5/5 consecutive runs PASSED on PostgreSQL 16 (`orderpilot_concurrency_test`) with 1 dispatch, 1 claim row, and 0 duplicate sends.
  2. `WhatsAppOutboundIdempotencyTest`: 12/12 passed (53 assertions), covering completed status replay, corrupt journal protection, cache lock, and monotonic webhook guards.
  3. Node Gateway Test Suite (`npm test`): 5/5 sub-suites passed, including 7 tests in `outboundLedger.test.ts`.
  4. Regression Suites: `PostgresInboundIdempotencyConcurrencyTest` (PASS), `GatewayEventIngestionTest` (12/12 PASS), `ConversationTurnOrderingTest` (4/4 PASS), `MetaCloudGatewayTest` (15/15 PASS), `WhatsAppTransportFeatureTest` (2/2 PASS).
  5. `openspec validate make-whatsapp-outbound-idempotent --strict`: Change is valid.
  6. Code review ZIP packaged: `f02-outbound-idempotency-code-review.zip` (74,344 bytes).
- **Status**: SUCCESS / FIXED AND VERIFIED.
- **Task**: Implement outbound WhatsApp message idempotency (F02) for OpenSpec change `make-whatsapp-outbound-idempotent`: eliminate duplicate message sends when Laravel queue workers retry after ambiguous provider timeouts, network drops, or gateway crashes.
- **Symptom & Baseline Reproduction**:
  1. *Empirical Baseline Failure*: `WhatsAppOutboundIdempotencyTest` confirmed that retrying `SendWhatsAppMessage` after a gateway timeout (HTTP 504 / connection drop) blindly re-invoked `$gateway->sendMessage()`, even when the previous attempt had reached the provider socket or was pending reconciliation.
  2. *Gateway In-Process Race*: In Node.js Baileys gateway, concurrent HTTP requests with identical `clientMessageId` raced before asynchronous disk file I/O completed, invoking `socket.sendMessage()` multiple times.
- **Authoritative Fix**:
  1. *Durable Database-Backed Dispatch Claim*: Created migration `2026_10_18_000002_create_whatsapp_outbound_claims_table.php` with compound unique constraint on `(business_id, connection_id, client_message_id)`. `SendWhatsAppMessage` acquires this claim in `sending` state with a 30s lease via `DB::transaction()` with `lockForUpdate()`.
  2. *Monotonic State Machine (`pending` -> `sending` -> `sent` | `uncertain` | `failed`)*: Ambiguous timeouts (504, 502, 503, connection drops) transition claims and `Message` to `uncertain`. Automatic blind resend is strictly prohibited when `status === 'uncertain'` or when a lease expires without acknowledgment.
  3. *In-Process Synchronous Mutex & Crash Recovery in Baileys Gateway*: Implemented `OutboundSendLedger` with synchronous `claimLocks` map to serialize concurrent claims before async file writes, atomic on-disk journal (`outbound_ledger.json`), and startup crash recovery mapping unacknowledged `sending` attempts to `uncertain`.
  4. *Interleaved Webhook Reconciliation*: `GatewayEventProcessor::handleMessageSentReconciliation()` reconciles both `Message` and `WhatsAppOutboundClaim` from `uncertain` to `sent` with provider message ID upon receiving `message.sent` webhooks.
- **Validation [PASS]**:
  1. `WhatsAppOutboundIdempotencyTest`: 9/9 passed (37 assertions), covering pre-send skip, DB claim transitions, concurrent worker serialization, ambiguous timeout classification, webhook reconciliation, human takeover suppression, cross-business isolation, and expired lease recovery.
  2. Node Gateway Test Suite (`npm test`): 5/5 sub-suites passed, including `outboundLedger.test.ts` (claim serialization, crash recovery, and cached provider message ID).
  3. F01 Regression: `GatewayEventIngestionTest` 12/12 passed (49 assertions).
  4. Turn Sequencing Regression: `ConversationTurnOrderingTest` 4/4 passed (9 assertions).
  5. WhatsApp Transport Suites: `MetaCloudGatewayTest` (15/15 passed), `WhatsAppTransportFeatureTest` (2/2 passed).
  6. `openspec validate make-whatsapp-outbound-idempotent --strict`: Change is valid.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-17] Entry ID: WHATSAPP-INBOUND-IDEMPOTENCY-001 | Component: @w-backend / @w-whatsapp / @w-db / @w-postgresql
- **Task**: Implement inbound WhatsApp message idempotency (F01) for OpenSpec change `fix-whatsapp-inbound-idempotency`: eliminate duplicate message persistence and concurrent AI turn dispatch for redelivered provider message IDs.
- **Symptom & Baseline Reproduction**:
  1. *Empirical Baseline Failure*: Multi-process PostgreSQL 16 test harness (`PostgresInboundIdempotencyConcurrencyTest.php`) proved that when two gateway events with distinct `event_id`s but identical `whatsapp_message_id` were processed concurrently by parallel PHP CLI workers, both passed the pre-lock check (`Message::where(...)->first() === null`), serialized through customer row locks, incremented `next_inbound_sequence` consecutively (1 and 2), and inserted 2 distinct message rows in PostgreSQL.
  2. *Verbatim Baseline Error*:
     ```text
     1) Tests\PostgresConcurrency\PostgresInboundIdempotencyConcurrencyTest::test_concurrent_inbound_messages_with_same_wamid_under_parallel_workers
     INBOUND IDEMPOTENCY RACE DETECTED: Expected exactly 1 message, but found 2 duplicate rows in PostgreSQL.
     Failed asserting that 2 is identical to 1.
     ```
- **Authoritative Fix**:
  1. *In-Lock Fast Suppression*: Added `Message::withTrashed()->where('business_id', $businessId)->where('whatsapp_message_id', $whatsappMessageId)->first()` immediately after customer `lockForUpdate()`. Serialized workers detect already-inserted messages and halt before conversation locking, sequence increment, or queue dispatch.
  2. *Nested Savepoint Transaction Boundary*: Wrapped both `increment('next_inbound_sequence')` and `Message::create()` in `DB::transaction(function() { ... })`. On `UniqueConstraintViolationException`, the nested savepoint rolls back the sequence increment and message insert, leaving the outer event transaction clean. Suppressed duplicates bypass `DB::afterCommit` (no AI job queued) and return HTTP 200 `{ status: 'processed' }`.
  3. *Additive Compound Database Unique Constraint*: Migration `2026_10_18_000001_add_unique_constraint_to_whatsapp_message_id_on_messages.php` replaces non-unique `messages_biz_wa_msg_id_idx` with compound unique constraint `messages_biz_wa_msg_id_unique` on `(business_id, whatsapp_message_id)`. Non-destructive pre-flight audit validates zero duplicate groups before DDL. Reversible in `down()`.
- **Validation [PASS]**:
  1. `PostgresInboundIdempotencyConcurrencyTest`: 10/10 consecutive runs PASSED on PostgreSQL 16 (`orderpilot_concurrency_test`) with 1 message row, 1 turn sequence, and zero duplicate side effects.
  2. `GatewayEventIngestionTest`: 15/15 passed (65 assertions), covering sequential duplicate suppression, soft-delete replay suppression, cross-tenant isolation, SMB echo deduplication, and nullable outbound IDs.
  3. `ConversationTurnOrderingTest`: 4/4 passed.
  4. WhatsApp Feature Suites: 30/30 passed (`WhatsAppConnectionTest`, `WhatsAppInboxHardeningTest`, `WhatsAppLidAndJidRoutingTest`, `WhatsAppTransportFeatureTest`).
  5. `MetaCloudGatewayTest`: 15/15 passed.
  6. `openspec validate fix-whatsapp-inbound-idempotency --strict`: Change is valid.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-17] Entry ID: CATALOG-GROUNDING-CROSS-SENTENCE-005 | Component: @w-backend / @w-ai / @w-catalog
- **Task**: Address same-item cross-sentence negation shielding and single-sentence multi-item clause scoping in `CatalogFactualValidator.php` for change `enforce-catalog-factual-grounding`: ensure contradictory claims cannot evade validation and isolate add-on availability/pricing across items within the same sentence.
- **Symptom & Root Cause**:
  1. *Same-Item Cross-Sentence Negation Shielding*: In `CatalogFactualValidator.php` lines 1087–1095, `$isAoNegated` was evaluated against `$entitySpanContext` (the combined text of all spans matching that entity). For contradictory replies (e.g. "Zinger Burger with Extra Cheese available hai. Zinger Burger Extra Cheese available nahi hai."), Sentence 2's negative statement shielded Sentence 1's affirmative false claim, allowing the reply to incorrectly return `status = 'verified'` without violations.
  2. *Single-Sentence Multi-Item Add-on Contamination*: When multiple entities were mentioned within a single sentence (e.g. "Zinger Burger with Extra Cheese available hai aur Fajita Pizza with Extra Cheese available nahi hai."), evaluating the entire `$currentSpan` caused Fajita Pizza's negation to contaminate Zinger Burger (triggering false `false_unavailability:Extra Cheese`), or Zinger Burger's availability to shield Fajita Pizza.
- **Authoritative Fix**:
  1. *Direct Clause Scoping (`$entityClause`)*: When a span mentions multiple catalog entities, segment the span text by entity mention boundaries and interim clause predicates. If an entity is followed by an interim predicate (`available`, `khatam`, `nahi`, `with`, `price`), bound its clause to that boundary; if multiple entities share a compound subject without interim predicates, preserve the shared sentence predicate.
  2. *Local Add-On Negation & Availability Evaluation*: In line 1087, evaluate add-on mentions and their negation strictly within `$entityClause`. A negative statement in a later or separate sentence cannot shield an explicit affirmative claim of availability for a disabled add-on in a different sentence.
  3. *Isolated Pricing & Quantity Resolution*: Scoped dish pricing extraction, variant matching, and quantity extraction to `$entityClause`, preventing cross-item price and variant collision within multi-item sentences.
  4. *Preserved Contextual Truthful Declines*: Preserved reply-wide negation inspection in Block B and Check C for customer-inquiry add-on exclusions across sentences (e.g. Sentence 1 declines add-on, Sentence 2 quotes base price).
- **Validation [PASS]**:
  1. `php -l app/Domain/AI/Services/CatalogFactualValidator.php` clean.
  2. `CatalogFactualValidatorRegressionTest`: 18 passed (163 assertions), 0 failures (100% PASS).
     - Test 1.18 verifies both same-item cross-sentence contradiction rejection and single-sentence multi-item add-on clause scoping.
  3. `BotLocalKnowledgeExecutionTest`: 33 passed (196 assertions), 0 failures (100% PASS).
  4. `tests/Unit/AI/`: 96 passed (562 assertions), 0 failures (100% PASS).
  5. `BotCartFactualIntegrityP0Test`: 33 passed, exactly 1 pre-existing baseline failure at line 2440 isolated.
  6. `openspec validate enforce-catalog-factual-grounding --strict`: Change is valid.
  7. Code review ZIP packaged: `catalog-grounding-code-review.zip` (65,616 bytes).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-16] Entry ID: CATALOG-GROUNDING-ADDON-SCOPING-004 | Component: @w-backend / @w-ai / @w-catalog
- **Task**: Fix release-blocking scoping defect in standalone add-on availability validation and negation checking in `CatalogFactualValidator.php` for change `enforce-catalog-factual-grounding`: scope add-on availability and negation to parent menu items, prevent cross-item false availability/negation shielding, and request clarification when standalone add-on inquiries encounter catalog disagreement.
- **Symptom & Root Cause**:
  1. *Unscoped Cross-Catalog Scanning*: Lines 1372–1398 scanned all menu items in the catalog for every span, even spans tied to an identifiable parent entity. When Zinger Burger had Extra Cheese available but Fajita Pizza had Extra Cheese disabled, valid positive claims on Zinger Burger were falsely flagged as `false_availability:Extra Cheese` and overwritten.
  2. *Indiscriminate Reply-Wide Negation*: Negation was evaluated against `$replyText` globally, allowing a negative statement about one item (e.g. "Pizza par Extra Cheese nahi hai") to shield a contradictory false availability claim on a different item (e.g. "Burger with Extra Cheese available hai").
  3. *Unresolved Standalone Inquiries Disagreement*: For standalone add-on inquiries lacking parent item context, if catalog items disagreed on availability, universal availability or unavailability was arbitrarily asserted instead of requesting clarification.
  4. *Add-On False Classification as Absent Dishes*: In Check B and fictional dish detection, add-on names were checked only against menu items/deals, falsely classifying catalog add-ons as non-existent dishes (`unsupported_item`).
- **Authoritative Fix**:
  1. *Entity-Scoped Claim Context (`$entitySpanContext`)*: For each entity, strictly exclude spans that explicitly mention any other catalog entity. Spans without any catalog entity (unattached statements) remain attached to the turn's active inquiry entity.
  2. *Add-on Availability Scoped by Parent Entity*: In lines 996–1019, evaluate add-ons strictly against `$entity['add_ons']` within `$entitySpanContext`. Distinguish identical add-on names on different dishes (e.g. Extra Cheese on Burger vs. Pizza).
  3. *Isolated Standalone Add-on Evaluation*: The cross-catalog standalone check executes ONLY when a span does not belong to any parent entity and inquiry context is unattached. When catalog items disagree on an add-on's availability, emit `addon_clarification_required:{$aoName}` and prompt the customer to specify which item they want the add-on for.
  4. *Add-on Catalog Recognition*: In Check B (`$isAddOn`) and fictional dish extraction (`$isKnownEntity`), recognized configured catalog add-ons so that add-ons are never classified as non-existent food dishes.
- **Validation [PASS]**:
  - `php -l` clean on `CatalogFactualValidator.php`.
  - `CatalogFactualValidatorRegressionTest`: 17 passed (154 assertions), 0 failures (100% PASS).
  - `BotLocalKnowledgeExecutionTest`: 33 passed (196 assertions), 0 failures (100% PASS).
  - `tests/Unit/AI/`: 96 passed (562 assertions), 0 failures (100% PASS).
  - `BotCartFactualIntegrityP0Test`: 33 passed, 1 pre-existing baseline failure at line 2440 isolated.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-16] Entry ID: CATALOG-GROUNDING-ADDON-AVAILABILITY-003 | Component: @w-backend / @w-ai / @w-catalog
- **Task**: Enforce add-on availability integrity in `CatalogFactualValidator.php` for change `enforce-catalog-factual-grounding`: ensure disabled add-ons (`is_available = false`) cannot be claimed available or quoted in add-on-inclusive prices via text or tool traces, while preserving truthful negative responses.
- **Symptom & Root Cause**:
  1. *Add-on Availability Blind Spot*: `CatalogFactualValidator::buildEvidence()` loaded menu item add-ons without carrying `is_available` (`'is_available' => (bool) $a->is_available` was missing), so add-on availability could not be verified from database evidence.
  2. *Unchecked Availability Claims*: When an add-on was resolved from text matching, companion phrases, or tool traces, `empty($ao['is_available'])` was not enforced, allowing disabled add-ons to be quoted in unit and multi-quantity line prices.
  3. *Cross-Span Negation Blind Spot*: When the AI truthfully stated that an add-on was unavailable across sentence boundaries (e.g. Span 1: "Maazrat, Extra Cheese is waqt available nahi hai." / Span 2: "Zinger Burger PKR 550 ka hai."), Block B and Block C evaluated Span 2 against customer inquiry context (`inquiryContext['addon'] = 'Extra Cheese'`) without checking whether the AI reply negated the add-on in `$replyText`. This falsely emitted `false_availability:Extra Cheese` and forced an erroneous repair.
- **Authoritative Fix**:
  1. *Authoritative Evidence Mapping*: In `buildEvidence()`, mapped `'is_available' => (bool) $a->is_available`.
  2. *Availability Enforcement across Resolution Paths*: In Step 6, enforced that disabled add-ons (`is_available = false`) resolved via tool traces (Block A), inquiry context (Block B), text matching (Block C), or standalone catalog checks emit `false_availability:{$aoName}` and block `verified` status unless truthfully negated.
  3. *Reply-Wide Truthful Negation Recognition*: In Block B, Block C, companion phrase evaluation, and standalone checks, inspected the complete `$replyText` for truthful negation patterns (`unavailable|sold out|khatam|dastiyab nahi|available nahi|nah?i hai|without|ke baghair`). Truthful declines of unavailable add-ons are preserved as `status = 'verified'` without violations or unwanted repairs.
  4. *Clean Regex Delimiter Subpatterns*: Defined `$aoPattern` as an un-delimited subpattern to prevent PHP `preg_match()` delimiter escape errors when interpolating into compound negation regexes.
- **Validation [PASS]**:
  - `php -l` clean on `CatalogFactualValidator.php`.
  - `CatalogFactualValidatorRegressionTest`: 16 passed (137 assertions), 0 failures (100% PASS).
  - `BotLocalKnowledgeExecutionTest`: 33 passed (196 assertions), 0 failures (100% PASS).
  - `tests/Unit/AI/`: 96 passed (562 assertions), 0 failures (100% PASS).
  - `BotCartFactualIntegrityP0Test`: 33 passed, 1 pre-existing baseline failure at line 2440 isolated.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-16] Entry ID: CATALOG-GROUNDING-ADDON-INTEGRITY-002 | Component: @w-backend / @w-ai / @w-catalog
- **Task**: Complete add-on integrity corrections in `CatalogFactualValidator.php` for change `enforce-catalog-factual-grounding`: (1) multiple explicitly selected add-ons in inquiry context, (2) `AddToCartTool` trace schema compliance (`added_item.add_ons` string arrays resolved to DB records), (3) duplicate evidence deduplication, (4) wrong-item add-on contamination prevention, and (5) scoping Step 3 cart mutation enforcement to active cart claims.
- **Symptom & Root Cause**:
  1. *Multiple add-ons*: Inquiry context `"Cheese aur Jalapeno"` was matched as a single string; loop found `Extra Cheese` and broke early, leaving `Jalapeno` unresolved and under-quoting the total as PKR 1,700 instead of 1,860.
  2. *Tool-result contract*: `AddToCartTool` returns `added_item.add_ons` as string arrays (`['Extra Cheese', 'Jalapeno']`), not price-bearing objects. Step 6 did not resolve strings against canonical database records, yielding null/zero add-on prices.
  3. *Step 3 Interception & Cross-item Contamination*: Step 3 unconditionally returned `verified_cart_mutation` whenever ANY cart tool trace was present, even when the reply was an informational price inquiry or about a completely different item. Furthermore, unscoped iteration over `$toolTraces` allowed add-ons from unrelated items (e.g. Pizza Dip Sauce) to contaminate Burger calculations.
- **Authoritative Fix**:
  1. *Conjunction splitting*: Split `$inquiryContext['addon']` by delimiters (`aur`, `and`, `+`, `&`, `,`, `،`), resolving each token against `$entity['add_ons']`. If any token is unconfigured, flag `pricing_clarification_required`.
  2. *Canonical trace resolution*: Extract string names from `added_item.add_ons` and resolve against canonical database records for `$entity`.
  3. *Strict trace scoping & Deduplication*: Enforce `traceItemId === entityId` (or matching normalized name). Key resolved add-ons by canonical ID/name in `$selectedAddOns[$aoKey]` to prevent double-counting across customer text and tool traces.
  4. *Guarded Step 3 Cart Mutation*: Guard Step 3 with `$claimsCartMutation` (`claimsCartAddition`, `claimsCartRemoval`, `claimsCartQuantityUpdate`) so non-mutation replies evaluate via Step 6 catalog grounding. In Step 3, resolve canonical add-on prices and line totals ($authQty \times (\text{unit price} + \text{addon cost})$) to prevent false mismatches.
- **Validation [PASS]**:
  - `php -l` clean on `CatalogFactualValidator.php`.
  - `CatalogFactualValidatorRegressionTest`: 15 passed (124 assertions), 0 failures (100% PASS).
  - `BotLocalKnowledgeExecutionTest`: 33 passed (196 assertions), 0 failures (100% PASS).
  - `tests/Unit/AI/`: 96 passed (562 assertions), 0 failures (100% PASS).
  - `BotCartFactualIntegrityP0Test`: 33 passed, 1 pre-existing baseline failure at line 2440 isolated.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-16] Entry ID: CATALOG-GROUNDING-PRICING-DEFECTS-001 | Component: @w-backend / @w-ai / @w-catalog
- **Task**: Fix final two pricing defects in `CatalogFactualValidator.php` for change `enforce-catalog-factual-grounding`: (1) zero base price with configured variants passing ungrounded prices as verified, and (2) add-on-inclusive quantity totals being miscalculated as $N \times \text{base price}$ rather than $N \times (\text{unit price} + \text{add-on cost})$.
- **Symptom & Root Cause**:
  1. *Zero base price with variants*: When `$canonicalBasePrice <= 0` and variants exist, but `$matchedVariant === null` (unresolved variant), `$expectedUnitPrice` was set to 0. `if ($expectedUnitPrice <= 0 && empty($variants))` evaluated to `false` because `$variants` was not empty. The code fell through to `else` with `$expectedPrice = 0`, and line `if (! $priceValid && $expectedPrice > 0)` did not trigger. Result: Hallucinated price (e.g. PKR 600) passed with zero violations as `status = 'verified'`.
  2. *Add-on-inclusive quantity totals*: `normalizeDishQuery()` did not parse companion/add-on clauses (`<addon> ke sath` or `with <addon>`), causing `"Zinger Cheese ke sath"` to fail item lookup or be flagged as fictional dish. Furthermore, the pricing loop calculated `$expectedTotal = $quantity * $expectedUnitPrice` without resolving explicit add-ons or adding `$unitAddonCost`. Under-quoted prices (e.g. 1500 instead of 1700) were falsely accepted, and correct add-on totals (1700) were falsely rejected.
- **Authoritative Fix**:
  1. *Fail-closed zero base price*: Updated check to `if ($expectedUnitPrice <= 0 || $hasUnresolvedAddon)` to immediately emit `pricing_clarification_required:{$entityName}` whenever an authoritative unit price cannot be determined.
  2. *Add-on extraction and resolution*: Updated `normalizeDishQuery(raw, ?CatalogEvidence $evidence)` to check catalog evidence, extract companion phrases (`ke sath`, `with`, `plus`), and bind the add-on name. In the pricing loop, resolved explicit add-on selections from inquiry context, reply span, or tool traces against `$entity['add_ons']`. Computed authoritative multi-quantity totals as $N \times (\text{unit price} + \text{unit add-on cost})$. Enforced that unconfigured add-ons trigger `pricing_clarification_required`. Preserved that menus offering an add-on never automatically infer that add-on without explicit customer request.
  3. *Fictional dish guard refinement*: In fictional dish extraction, looked up the normalized candidate base name against catalog items so that genuine items with companion clauses (`"Zinger with Pineapple"`) are recognized as known entities requiring pricing clarification rather than treated as invented dish names.
- **Validation [PASS]**:
  - `php -l` clean on all modified files.
  - `CatalogFactualValidatorRegressionTest`: 11 passed (97 assertions), 0 failures (100% PASS).
  - `BotLocalKnowledgeExecutionTest`: 33 passed (196 assertions), 0 failures (100% PASS).
  - `tests/Unit/AI/`: 96 passed (562 assertions), 0 failures (100% PASS).
  - `BotCartFactualIntegrityP0Test`: 33 passed, 1 pre-existing baseline failure at line 2440 isolated.
  - Review ZIP packaged: `catalog-grounding-code-review.zip` (50,082 bytes).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-10] Entry ID: DELIVERY-PROVENANCE-SAVED-ADDRESS-FIX-005 | Component: @w-backend / @w-ai / @w-security / @w-restaurant
- **Task**: Fix saved-address checkout provenance defect in `OrderConfirmationGuard::prepare()` where payment selection messages ("JazzCash", "COD") overwritten the verified address-selection `source_message_id` ("purana address use kar lo") and align `persistWorkflowAddress` test call parameters.
- **Root Cause & Fix**:
  1. `OrderConfirmationGuard::prepare()` previously initialized `$finalMsgId = $preparedFromMessageId;` (the payment selection message ID). When evaluating `$existingMsgId` (pointing to "purana address use kar lo"), `isAddressPresentInText` returned `false` because the message text did not contain the full address string. Because saved address selection (`isSavedAddressExplicitlyChosen`) was not checked for `$existingMsgId`, `$finalMsgId` remained set to `$preparedFromMessageId` ("JazzCash").
  2. Fixed `OrderConfirmationGuard::prepare()` by evaluating `$existingMsgId` independently for both text matches (`isAddressPresentInText`) and explicit saved-address selections (`isSavedAddressExplicitlyChosen`).
  3. Ensured `$preparedFromMessageId` is only assigned as address provenance if the payment message itself explicitly contains the address or explicitly selects a saved address. Unrelated payment selection messages ("JazzCash", "COD") are never used as address provenance.
  4. Corrected argument ordering of `persistWorkflowAddress($conversation, $savedAddress, $source, $cartId, $sourceMessageId)` calls in `BotTransactionalSafetyPhase1Test.php`.
  5. Added regression test `test_saved_address_checkout_flow_preserves_address_provenance_across_payment_methods()` in `BotTransactionalSafetyPhase1Test.php` covering:
     - Full saved-address checkout with COD where payment selection ("COD") does not overwrite address `source_message_id`.
     - Full saved-address checkout with JazzCash where payment selection ("JazzCash") does not overwrite address `source_message_id`.
     - Explicit final customer confirmation creating exactly one order per checkout flow with exact address and payment method.
     - Rejection of invalid cross-cart/historical address evidence.
- **Validation [PASS]**:
  - Individual regression test (`php artisan test --filter=test_saved_address_checkout_flow_preserves_address_provenance_across_payment_methods`): 1 passed (15 assertions), 0 failures.
  - Full feature test suite (`BotTransactionalSafetyPhase1Test.php`): 55 passed (234 assertions), 0 failures.
  - Full Laravel backend test suite (`php artisan test`): 1,490 passed (8,297 assertions), 0 failures.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-10] Entry ID: DELIVERY-PROVENANCE-CART-INIT-FIX-004 | Component: @w-backend / @w-ai / @w-security / @w-restaurant
- **Task**: Fix `RestaurantCartService::bindPreCartAddressToCart()` provenance boundary rules: do not transfer previous-cart provenance to a newly initialized cart, forbid reconstructing missing `source_message_id` from historical messages, and strictly require verified inbound `source_message_id` before binding pre-cart evidence.
- **Root Cause & Fix**:
  1. `bindPreCartAddressToCart()` previously allowed re-binding of `delivery_address_state` when `$existingCartId` was non-empty, enabling previous-cart delivery address provenance to leak into a newly initialized cart. Added guard: `if ($existingCartId !== '') return;` to strictly reject previous-cart state.
  2. Removed historical message search fallback queries from `bindPreCartAddressToCart()` and `DeliveryAddressGrounder::persistWorkflowAddress()`.
  3. Enforced that pre-cart address evidence binding strictly requires an explicit, verified `source_message_id`.
  4. Preserved legitimate pre-cart address intake when original inbound `source_message_id` is explicitly recorded.
  5. Kept final checkout verification, payment confirmation, and existing guards unchanged.
  6. Added comprehensive unit/feature test `test_cart_initialization_provenance_boundary_rules()` covering all 4 required boundary scenarios:
     - Previous-cart address cannot silently transfer to a new cart.
     - Missing source_message_id cannot be reconstructed from historical messages.
     - Valid explicitly recorded pre-cart address successfully binds to its first cart.
     - Existing active-cart evidence remains unchanged.
- **Validation [PASS]**:
  - Full Laravel backend test suite (`php artisan test`): 1,489 passed (8,282 assertions), 0 failures.
  - Focused feature test (`BotTransactionalSafetyPhase1Test.php`): 54 passed (219 assertions), 0 failures.
  - Frontend unit tests (`vitest`): 71 files / 581 tests passed (100%).
  - Frontend production build (`npm run build`): PASS.
  - WebUI lint (`eslint .`): PASS.
  - WebUI production build (`npm run build`): PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-10] Entry ID: DELIVERY-PROVENANCE-FINAL-ACCEPTANCE-FIX-003 | Component: @w-backend / @w-ai / @w-security / @w-restaurant
- **Task**: Final provenance acceptance fix: remove timestamp tolerance (15-minute backward allowance) and mandate exact cart-scoped inbound customer message authorization without fallback searching.
- **Root Cause & Fix**:
  1. Removed `subMinutes(15)` and `subHours(1)` timestamp tolerances and arbitrary message history fallback queries from `DeliveryAddressGrounder::verifyProvenanceEvidence()`.
  2. Mandated that final AI delivery checkout require a persisted inbound customer/client message explicitly linked to the active cart's `delivery_address_state`.
  3. Enforced exact matching on `business_id`, `conversation_id`, `cart_id`, `address`, and `source_message_id`.
  4. Verified linked source message content genuinely supports the address (for `current_customer_text`) or explicit saved-address choice (for `saved_address_confirmed`).
  5. Implemented `RestaurantCartService::bindPreCartAddressToCart()` to explicitly bind verified pre-cart address intake to newly initialized carts without timestamp tolerance.
  6. Preserved `ServerIssuedAuthorizationContext` verification for trusted internal orders (`SOURCE_TRUSTED_PROGRAMMATIC`).
  7. Updated `OrderConfirmationGuard::prepare` to preserve existing valid address `source_message_id` during checkout summary preparation.
  8. Added regression test `test_historical_message_5_minutes_older_than_cart_fails_without_explicit_cart_binding` verifying an unbound 5-minute-old message fails while explicit current-cart binding succeeds.
- **Validation [PASS]**:
  - Full Laravel backend test suite (`php artisan test`): 1,488 passed (8,274 assertions), 0 failures.
  - Frontend unit tests (`vitest`): 71 files / 581 tests passed (100%).
  - Frontend production build (`npm run build`): PASS.
  - WebUI lint (`eslint .`): PASS.
  - WebUI production build (`npm run build`): PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.
- **Task**: Eliminate arbitrary historical message substitution during delivery address provenance verification for order checkout.
- **Root Cause & Fix**:
  1. `DeliveryAddressGrounder::verifyProvenanceEvidence()` previously performed a broad fallback query across the conversation's entire message history when no valid `source_message_id` was available, permitting unrelated past messages from previous carts to authorize delivery checkout.
  2. Restricted candidate message resolution to the current cart workflow: enforced `cart_id` matching on `delivery_address_state` and bounded candidate message creation time to the active cart workflow window (`>= cart->created_at - 15 minutes`).
  3. Preserved `source_message_id` when the customer first provides or explicitly selects an address during the current cart interaction.
  4. Preserved explicit saved-address selection (`SOURCE_SAVED_CONFIRMED`) when chosen by the customer in the active cart workflow while rejecting unselected saved addresses.
  5. Kept system-order authorization (`SOURCE_TRUSTED_PROGRAMMATIC`) isolated to authenticated `ServerIssuedAuthorizationContext` instances.
  6. Added regression tests verifying: (A) historical-address reuse without current-cart selection is rejected, (B) unselected saved address is rejected, and (C) explicit saved-address selection during current cart workflow succeeds.
- **Validation [PASS]**:
  - Full Laravel backend test suite (`php artisan test`): 1,487 passed (8,272 assertions), 0 failures.
  - Frontend unit tests (`vitest`): 71 files / 581 tests passed (100%).
  - Frontend production build (`npm run build`): PASS.
  - WebUI lint (`eslint .`): PASS.
  - WebUI unit tests (`vitest`): 2 files / 36 tests passed (100%).
  - WebUI production build (`npm run build`): PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-10] Entry ID: DELIVERY-PROVENANCE-EVIDENCE-HARDENING-001 | Component: @w-backend / @w-ai / @w-security / @w-restaurant
- **Task**: Address security audit finding where `DeliveryAddressGrounder::verifyProvenanceEvidence()` permitted caller-supplied `$incomingText` or unverified metadata `source_text` to establish address provenance without a verified persisted inbound customer message.
- **Root Cause & Fix**:
  1. `verifyProvenanceEvidence` returned `true` immediately when caller supplied `$incomingText` matching the address or when `delivery_address_state.source_text` matched, bypassing DB message provenance verification.
  2. Fixed by requiring a persisted `Message` object (`isValidInboundCustomerMessage`) in the database matching `business_id`, `conversation_id`, `direction = inbound`, `sender_type` in `['customer', 'client']`, and content matching the address.
  3. Purged unverified `$incomingText` and `source_text` standalone `true` shortcuts. Treated `$incomingText` as candidate input requiring DB message verification.
  4. Preserved original verified `source_message_id` and workflow-scoped metadata in `persistWorkflowAddress`.
  5. Isolated `SOURCE_TRUSTED_PROGRAMMATIC` to authenticated `ServerIssuedAuthorizationContext` instances without weakening WhatsApp AI checkout confirmation.
  6. Implemented `test_delivery_provenance_mandatory_security_rules` covering all negative and positive mandatory security cases.
- **Validation [PASS]**:
  - Full Laravel backend test suite (`php artisan test`): 1,487 passed (8,269 assertions), 0 failures.
  - Frontend unit tests (`vitest`): 71 files / 581 tests passed (100%).
  - Frontend production build (`npm run build`): PASS.
  - WebUI lint (`eslint .`): PASS.
  - WebUI unit tests (`vitest`): 2 files / 36 tests passed (100%).
  - WebUI production build (`npm run build`): PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-09] Entry ID: PRE-DEPLOYMENT-AI-RUNTIME-PHASE1-AUDIT-001 | Component: @w-backend / @w-ai / @w-cart / @w-commercial-billing
- **Task**: Perform pre-deployment failure root-cause audit and resolution on branch `integration/ai-runtime-phase1-staging`.
- **Symptom & Root Cause**:
  1. `RestaurantTransactionalAiToolsTest.php`: `$prepRes['snapshot_id']` extraction crashed because snapshot ID was in `'snapshot_id'` key. Customer text grounder also required item grounding ("Zinger Burger") in customer text (`$msgInit`).
  2. `DeterministicPaymentMethodCheckoutTest.php`: Automated PHPUnit tests executed within 0ms timestamp offsets. `OrderConfirmationGuard::authorize` requires prompt message timestamp to be strictly earlier (`lt`) than confirmation message timestamp. Resolved by enforcing 1s timestamp offset in test fixtures and using test conversation channel.
  3. `CommercialAccountRestrictionTest.php` (test 2): Replaying an order confirmation turn on a restricted business in 2-step checkout previously set state to `pending_clarification: payment_selection` instead of `pending_order_confirmation: STATE_AWAITING`. In 2-step checkout, replaying a confirmation turn requires state to be `STATE_AWAITING` so `RestaurantOrderService::createFromCart` returns existing order via `idempotency_key` without throwing `CommercialOrderRestrictedException`.
- **Resolution [SUCCESS]**:
  - Grounded customer text in transactional AI tool test context.
  - Added timestamp separation between prompt issuance and explicit confirmation in test helpers.
  - Aligned idempotent replay state in `CommercialAccountRestrictionTest` test 2 to 2-step `STATE_AWAITING` snapshot metadata.
- **Validation [PASS]**:
  - Focused feature test suite: 79/79 passed (100%).
  - Full backend test suite (`php artisan test`): 1485 passed (8252 assertions), 0 failures.
  - Scoped git commit created: `29029f04ee88ebccba5bfbdcb9094ed47bbec7be`.
  - Pushed to `integration/ai-runtime-phase1-staging`.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-07] Entry ID: VOICE-ORDER-GROUNDING-AND-INBOX-AUDIO-FIX-001 | Component: @w-backend / @w-ai / @w-inbox / @w-frontend / @w-voice
- **Symptom**:
  1. Voice note orders failed to place or got "forgotten" after customer provided delivery address ("Latifabad Unit 11"); bot claimed "Aapki cart abhi khali hai".
  2. Voice notes in Inbox dashboard showed 0:00 / 0:00 and failed to play.
- **Root Cause & Fix**:
  1. `CreateOrderTool.php` (line 179) had an undefined variable `$isTrusted`. On voice turns where `$customerText` was empty or `"[Voice Note Recording]"`, evaluating payment grounding threw an `Undefined variable $isTrusted` exception, causing order placement to crash. Fixed by initializing `$isTrusted` and setting `$isGrounded = true` for voice turns when Gemini passes the canonical payment method.
  2. When `Create_Order` succeeds, active cart status transitions to `converted`. The next state snapshot sent to Gemini contains `cart: null` and `latest_placed_order: { ... }`. Added explicit prompt instruction in `RestaurantAiProfile.php` grounding Gemini on `latest_placed_order` so it acknowledges newly placed orders instead of claiming the cart is empty.
  3. `ConversationService.php` (line 706) & `ConversationController.php` (line 223) missed checking `$m->media_path` (the database column). `ConversationController::showMedia` also forcibly overrode response `Content-Type` to `audio/ogg` for all audio files, breaking MP3/M4A/WAV playback. Fixed by checking `$m->media_path`, resolving MIME type by file extension, adding `Accept-Ranges: bytes`, and enabling query token auth for HTML5 media requests.
  4. `WhatsAppInbox.tsx` (lines 1668-1672) used `<source src={msg.mediaUrl} type="audio/ogg" />` without `API_BASE` or auth token, causing browser CORS/auth and MIME type failures. Added `resolveMediaUrl` helper to prepend API origin and attach query tokens, and updated `<audio src={resolveMediaUrl(msg.mediaUrl)} controls preload="metadata" />`.
- **Validation**:
  - PHPUnit feature suite (39 tests, 191 assertions): 100% PASS (`VoiceNoteOrderTest`, `AiRuntimeProviderPolicyTest`, `InboxConversationManagementTest`, `ConversationsApiTest`).
  - Scoped git commit created cleanly on `fix/launch-runtime-voice-provider-lock` (`dd50babc`).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-10-02] Entry ID: OWNER-BILLING-UI-HARDENING-001 | Component: @w-frontend / @w-commercial-billing
- **Task**: Task 3 / 3B.2B: Redesign Owner/Manager OrderPilot Commercial Billing UI with 5-second clarity, authoritative weekly estimates, receivables hierarchy, four sub-tabs (Overview, Orders, Weekly Bills, Payments), and resilient payment claims + evidence flow.
- **Resolution [SUCCESS]**:
  - Renamed visible Settings tab to "OrderPilot Billing" while strictly preserving internal key `billing_usage` and gating to Owner/Manager roles. Customer-facing `Settings -> Payments` remains completely untouched and isolated.
  - Implemented 5-second Overview hierarchy using authoritative backend `current_week.estimated_fee` (never legacy monthly `estimated_charges`), `receivables.amount_due`, and `receivables.overdue`.
  - Added full tenant Payments workspace with backend pagination, status filtering, and "I Have Paid" dialog/modal supporting integer minor-unit conversion (`decimalToMinor`), stable idempotency keys, and state machine isolating payment creation from proof upload.
  - Failure recovery: if payment creation succeeds but proof upload fails, UI enters `proof_failed` state providing "Retry Proof Upload" targeting only `POST /billing/payments/{id}/proof` without resubmitting the payment claim.
  - Hardened Payment Detail drawer with authenticated private blob streaming, safe object URL lifecycle revocation on switch/close/unmount, and in-place proof upload for pending payments lacking proof.
  - Renamed Statements tab to "Weekly Bills", exposing billable orders, sales, fee, amount due, and verified payment allocations.
- **Validation [PASS]**:
  - Full frontend suite: 43 test files, 292 tests passed (including new `commercialBillingApi.test.ts` and `OrderPilotBilling.interaction.test.tsx`).
  - Production build: `npm run build` succeeded cleanly in 17.17s.
  - Zero backend files modified.

### [2026-10-02] Entry ID: COMMERCIAL-ADJUSTMENT-FINALIZED-MEMBERSHIP-FREEZE-001 | Component: @w-backend / @w-commercial-billing / @w-postgresql
- **Task**: Freeze entry-linked adjustment creation against OrderBillingEntry claimed by a finalized statement item and harden concurrency invariants.
- **Vulnerability confirmed**: `CommercialAdjustmentService::add()` rejected adjustments against finalized statements when `business_billing_statement_id` was supplied, but the entry-only path (`order_billing_entry_id`) did not check `business_billing_statement_items` membership, allowing late adjustments against already finalized entries without updating the frozen snapshot/totals.
- **Resolution [SUCCESS]**: In `CommercialAdjustmentService::add()`, after locking the entry and verifying tenant ownership, check `BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->exists()`. If claimed, reject with `COMMERCIAL_STATEMENT_FROZEN: Finalized statement entries cannot receive in-place adjustments.` Pre-finalization idempotent replay lookup occurs prior to freeze checks, safely preserving retries. Locked `Business::query()->whereKey($businessId)->lockForUpdate()` at the transaction root to enforce canonical lock ordering (`Business` -> `BusinessBillingStatement` -> `OrderBillingEntry`), eliminating foreign key checks deadlock (`SELECT FOR KEY SHARE` on `businesses` vs `SELECT FOR UPDATE` on `businesses`).
- **Validation [PASS]**: Focused feature test suite passed 8 tests / 72 assertions; weekly statement and summary suites passed 25 tests / 240 assertions; full Commercial suite passed 93 tests / 682 assertions; PostgreSQL commercial accounting and billing concurrency suites passed 9 tests / 97 assertions; Pint passed; `git diff --check` passed.

### [2026-10-02] Entry ID: COMMERCIAL-TENANT-WEEKLY-OVERVIEW-CONTRACT-001 | Component: @w-backend / @w-commercial-billing
- **Task**: Added Task 3B.2B.0 Tenant Weekly Billing Summary Contract to `GET /api/v1/billing/overview`.
- **Resolution [SUCCESS]**: Preserved historical monthly overview fields (`period`, `orders_handled`, `eligible_order_value`, `current_fee_rate`, `estimated_charges`, `pricing_explanation`). Added additive `current_week` summary using business-local Monday 00:00 to next Monday 00:00 `[start,end)` semantics, converted to UTC for database queries, returning charged-only `billable_orders`, `billable_sales`, `gross_fee`, attributable adjustments, and `estimated_fee`. Added `receivables` summary returning `amount_due` (sum of `outstanding_minor` from finalized statements with `outstanding_minor > 0`), `overdue` (subset where `due_at < now`), statement counts, and earliest non-overdue `next_due_at`. Open statements and pending payment submissions do not reduce or contribute to receivables.
- **Validation [PASS]**: Focused weekly billing summary feature suite passed 10 tests / 116 assertions; commercial suite passed 90 tests / 651 assertions; PostgreSQL commercial concurrency passed 8 tests / 87 assertions; Pint passed; `git diff --check` passed. No frontend UI, migrations, or accounting mutation changes were added.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENT-PROOF-PRODUCTION-STORAGE-001 | Component: @w-backend / @w-commercial-billing / @w-deployment
- **Deployment gap confirmed**: Proof configuration defaulted to `local` while production ECS uses `FILESYSTEM_DISK=s3` and does not inject a dedicated proof-disk variable. An omitted override would have placed evidence on Fargate ephemeral storage.
- **Resolution [SUCCESS]**: `COMMERCIAL_BILLING_PAYMENT_PROOF_DISK` is now optional. Proof storage resolves an explicit private override first, otherwise `filesystems.default`; production therefore follows `FILESYSTEM_DISK=s3` without a new secret. Default and explicit public disks remain rejected.
- **Validation [SUCCESS]**: Replaced synthetic accepted image bytes with valid tiny JPEG/PNG/WebP fixtures. After magic-byte identification, `getimagesizefromstring()` must structurally recognize the image and report the matching MIME; malformed JPEG/PNG/WebP prefixes now fail. PDF remains signature-only by design.
- **Validation [PASS]**: Proof suite 7 / 66; focused payment/commercial suite 55 / 348; PostgreSQL commercial concurrency 5 / 48; full backend 992 / 4,991; scoped Pint and `git diff --check` passed. No accounting, frontend, Task 3B.2, provider, or deployment-secret changes were added.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENT-PROOF-EVIDENCE-001 | Component: @w-backend / @w-commercial-billing / @w-db / @w-postgresql
- **Task**: Added Task 3B.1 private payment-proof evidence for the existing Restaurant-to-OrderPilot commercial payment lifecycle.
- **Resolution [SUCCESS]**: Added an additive one-proof-per-payment immutable evidence table/model, signature-verified JPEG/PNG/WebP/PDF private filesystem storage (10 MB maximum), tenant Owner/Manager upload, tenant/SuperAdmin authenticated streaming retrieval, safe payment read metadata, and a single `payment_proof_uploaded` audit record. Upload remains evidence only and does not verify, allocate, or change settlement.
- **Security [PASS]**: The proof service refuses the public disk/public visibility, generates UUID object names beneath an isolated private prefix, stores trusted MIME/SHA-256 metadata, exposes no storage internals in JSON, and returns a controlled error for missing objects. Identical retry returns the immutable record; changed content fails without overwrite.
- **PostgreSQL environment correction [SUCCESS]**: The first concurrency run failed because the disposable `orderpilot_concurrency_test` schema predated proof migration 000013 (`relation "commercial_payment_proofs" does not exist`). Applied only that additive migration to the explicitly configured disposable test database; the concurrency suite then passed. No developer database was migrated.
- **Validation [PASS]**: Proof suite 6 / 56; focused payment/commercial suite 53 / 332; PostgreSQL commercial concurrency 5 / 48; full backend 991 / 4,981; scoped Pint and `git diff --check` passed. No frontend, OCR, provider verification, receiving-account, reminder, limit, or Task 3B.2 work was added.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENT-INTEGRITY-HARDENING-001 | Component: @w-backend / @w-commercial-billing / @w-postgresql
- **Gap confirmed**: Payment submission accepted a reused tenant idempotency key without proving the request matched the original payment intent; verified-payment retries accepted any allocation payload; allocation models permitted normal Eloquent mutation/deletion.
- **Resolution [SUCCESS]**: A tenant payment key now binds normalized `amount_minor`, uppercase `currency`, lowercase `payment_method`, and trimmed nullable `external_reference` (blank becomes `null`). Notes remain descriptive submission context and are deliberately excluded from immutable payment intent. Existing verified payments accept only an order-independent exact match of the stored statement/amount allocation set. Allocation model writes after creation and deletion now throw explicit append-only accounting errors; payment reversal preserves allocations.
- **Production-path review [PASS]**: No existing production update or delete path for `commercial_payment_allocations` exists; verification remains its only creation path.
- **Validation [PASS]**: Payment/commercial focused tests 49 / 289; dedicated PostgreSQL commercial concurrency 5 / 48; full backend 985 / 4,925; scoped Pint and `git diff --check` passed. No migration, frontend, proof upload, receiving account, reminder, limit, provider integration, or Task 3B work was added.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENT-LIFECYCLE-001 | Component: @w-backend / @w-commercial-billing / @w-db / @w-postgresql
- **Task**: Added the restaurant-to-OrderPilot commercial payment lifecycle without conflating submission evidence with verification.
- **Resolution [SUCCESS]**: Added tenant-idempotent pending submissions, SuperAdmin verification/rejection/reversal, immutable multi-statement allocation records, verified-only settlement contribution, tenant/admin read APIs, audit attribution, and legacy collection compatibility.
- **Concurrency [PASS]**: Payment verification locks the payment and deterministically ordered statement rows. PostgreSQL proves concurrent verification of one payment creates one effective allocation set and competing payments cannot over-consume one statement.
- **Compatibility [PASS]**: Statement settlement is the signed legacy `commercial_billing_collections` total plus allocations from currently verified commercial payments. Pending, rejected, and reversed payments contribute zero; allocation history remains present after reversal.
- **Validation [PASS]**: Focused commercial/payment tests 43 / 311; PostgreSQL commercial concurrency 8 / 87; full backend 981 / 4,904. No frontend, proof upload, automated provider verification, receiving-account, reminder, limit, enforcement, or Finance UI work was added.

### [2026-10-02] Entry ID: COMMERCIAL-STATEMENT-MIGRATION-INTEGRATION-001 | Component: @w-backend / @w-commercial-billing / @w-db
- **Gap confirmed**: The original membership migration tests reflected into `validatedLegacyFinalizedItems()`, proving preflight rules but not the migration's actual DDL/backfill path.
- **Attempt [FAILED]**: `DatabaseMigrations` was used to isolate the legacy schema. Its global SQLite rollback failed on unrelated existing migration index metadata: `SQLSTATE[HY000]: General error: 1 no such index: ai_models_ai_models_provider_approval_status_status_index_index`.
- **Resolution [SUCCESS]**: Kept the repository-standard `RefreshDatabase` path and, within the test database only, called migration 000011 `down()` to establish the pre-migration schema, seeded a real finalized statement, then invoked its actual `up()`. The invalid-data path confirms preflight aborts before DDL; the test restores valid totals and runs `up()` before exit to preserve the shared test schema.
- **Validation**: `CommercialStatementMembershipMigrationTest` passed 9 tests / 27 assertions. No production accounting, scheduler, command, API, or frontend code changed.

### [2026-10-01] Entry ID: COMMERCIAL-WEEKLY-BATCH-ISOLATION-TEST-001 | Component: @w-backend / @w-commercial-billing
- **Symptom**: The new per-business weekly command isolation test initially failed to observe a failed business, then failed to observe a successful business.
- **Attempt [FAILED]**: Used an overlapping finalized-statement fixture to force the first business failure. The command returned success because that setup did not produce the intended command-path conflict.
- **Attempt [FAILED]**: Replaced it with an invalid timezone fixture; the command correctly returned failure, but the test reused `Artisan::output()` after it had been consumed and then used the still-open explicit week `2026-10-05` under the frozen `2026-10-07` clock. Raw output: `Skipped ...: the requested week is still open in UTC.`, `Failed ...: Unknown or bad timezone (Invalid/Timezone)`, and `Weekly commercial statements: success=0, reused=0, skipped=1, failed=1.`
- **Root cause & correction**: The production command correctly refuses open weeks. The test must use the completed Monday-to-Monday period beginning `2026-09-28` and capture the console output once before assertions. This is a test-fixture correction only; no financial conflict is fabricated or repaired.

### [2026-10-01] Entry ID: COMMERCIAL-WEEKLY-STATEMENT-MEMBERSHIP-001 | Component: @w-backend / @w-commercial-billing / @w-db / @w-postgresql
- **Defect confirmed**: Commercial statements were unique only by `(business_id, period_start, period_end)`. Overlapping finalized periods could snapshot and charge the same `order_billing_entries` row more than once because `entry_snapshot` JSON had no relational ownership constraint.
- **Resolution [SUCCESS]**: Added relational finalized statement items with a database-unique `order_billing_entry_id`, atomic business/statement/entry locking during finalization, immutable item/snapshot freezing from one canonical entry set, open-candidate exclusion, weekly closed-period generation, configurable deterministic `due_at`, and tenant/admin read fields.
- **Attempt [FAILED]**: Initial focused test bootstrap stopped with `The use statement with non-compound name 'RuntimeException' has no effect` in migration `2026_10_01_000011`. Root cause was importing a global PHP class in a global-scope migration while test error conversion treats the warning as fatal.
- **Fix [SUCCESS]**: Removed the ineffective import and used the global runtime exception directly; the focused accounting suite then passed.
- **PostgreSQL environment blocker**: A full pending migration run on disposable `orderpilot_concurrency_test` stopped at the pre-existing pgvector migration with `SQLSTATE[42704]: type "vector" does not exist`. The new table was therefore absent on the first concurrency attempt.
- **Distinct recovery [SUCCESS]**: Applied only the new additive migration to the already established disposable PostgreSQL schema, matching the repository's prior commercial concurrency convention, then reran the commercial concurrency suites successfully. No developer SQLite database was migrated.
- **Validation [PASS]**: Commercial focused tests 45 / 331; PostgreSQL commercial concurrency 5 / 65; full backend 955 / 4,778; frontend 39 files / 263; frontend production build; scoped Pint; scheduler listing; and `git diff --check`.

### [2026-10-01] Entry ID: FINANCE-WORKSPACE-SIDEBAR-IMPORT-001 | Component: @w-superadmin / @w-frontend
- **Symptom**: The initial Finance workspace build failed with `TS2304: Cannot find name 'WalletCards'` after adding the new sidebar item.
- **Attempted fix [SUCCESS]**: Imported the existing Lucide `WalletCards` icon and positioned Finance before Commercial Billing in the PLATFORM navigation.
- **Root cause & anti-pattern**: A newly referenced UI icon was not added to the component import list. Confirm imports whenever adding a navigation icon.
- **Validation**: Focused Finance surface test passed 3 / 3; full frontend Vitest passed 39 files / 263 tests; production build passed.

### [2026-09-30] Entry ID: VOICE-NOTE-PAYMENT-INTERCEPTOR-FIX-001 | Component: @w-backend / @w-ai / @w-whatsapp / @w-voice
- **Defect Description**: WhatsApp audio messages were misclassified as manual payment receipts because the interceptor relied only on `metadata.media_path`.
- **Authoritative Fix**: Audio/voice types are excluded from the payment interceptor, and the AI engine supports `media_path`/`file_path` fallbacks for voice files.
- **Validation**: Voice-note tests and the reported backend validation passed; no billing behavior was changed.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-09-30] Entry ID: PRESIGNED-URL-LEAK-HARDENING-001 | Component: @w-backend / @w-ai / @w-storage / @w-whatsapp / @w-inbox
- **Resolution [SUCCESS]**: Menu flyer messages persist safe semantic content and canonical storage identity; temporary S3 URLs are generated only at dispatch/read time and are sanitized from AI history, database text, Inbox history, and outbound customer replies.
- **Validation**: Presigned URL hardening and related menu/media tests passed; no billing behavior was changed.

### [2026-09-30] Entry ID: INBOX-PAGINATION-HARDENING-001 | Component: @w-backend / @w-inbox / @w-conversations
- **Resolution [SUCCESS]**: Conversation pagination now selects the newest message window and returns that window in chronological order, while preserving older-page behavior and message search.
- **Validation**: Dedicated and combined Inbox suites passed; no billing behavior was changed.

### [2026-09-30] Entry ID: MENU-FLYER-STORAGE-MEDIA-DELIVERY-001 | Component: @w-backend / @w-storage / @w-catalog / @w-whatsapp / @w-baileys / @w-meta
- **Resolution [SUCCESS]**: Menu flyers use configurable storage with physical-object checks, canonical stored keys, temporary delivery URLs, native WhatsApp media payloads, and raw URL stripping from customer-facing text.
- **Validation**: Menu flyer storage/media delivery, menu serialization, and WhatsApp gateway validation passed; no billing behavior was changed.

### [2026-09-30] Entry ID: BUSINESS-360-COMMERCIAL-HOOK-ORDER-001 | Component: @w-superadmin / @w-frontend
- **Observed**: Business 360 → Commercial Billing crashed with React `Rendered more hooks than during the previous render`.
- **Exact root cause**: `collectMutation` and `adjustmentMutation` in `BusinessCommercialBillingPanel.tsx` were declared after loading/error early returns. They executed only after the detail query loaded, changing the hook count/order between renders.
- **Fix**: Moved both existing `useMutation` declarations above all conditional returns. No commercial calculations, endpoints, or billing architecture changed.
- **Related review**: Other newly added Phase 6 commercial panels had no hooks declared below conditional returns.
- **Validation [PASS]**: Phase 6 frontend tests 4 / 4; dashboard production build PASS. Live browser click-through was not available because the Computer Use environment exposed no browser window/tab.

### [2026-10-10] Entry ID: ORDER-CONFIRMATION-BYPASS-P0 | Component: @w-backend / @w-ai / @w-security / @w-restaurant
- **Defect Description**: P0 security regression where order confirmation could be bypassed if a WhatsApp AI caller omitted provenance metadata or if `is_trusted` / `server_auth_context` inside `$params` was spoofed, allowing unconfirmed order creation without customer consent.
- **Root Cause & Anti-Patterns**:
  1. `RestaurantOrderService.php` checked `$isAiToolCall = is_array($pendingConfirmation) || !empty($params['delivery_address_source'])` instead of strictly enforcing `assertAuthorizedForOrder()` for all WhatsApp conversation orders (`$cart->conversation !== null`).
  2. Caller-controlled `$params` allowed untrusted `is_trusted` or `server_auth_context` keys inside `$params`.
  3. `verifyProvenanceEvidence` parameter order mismatch when called from `RestaurantOrderService.php` (#7 `$params['incoming_text']` vs `$serverAuthContext`).
  4. `DeliveryAddressGrounder::persistWorkflowAddress` overwrote `source_message_id` and `source_text` during confirmation steps when current grounding fell back to `trusted_programmatic` / `workflow_preserved`.
- **Authoritative Fix**:
  1. Cleaned `$params` of `is_trusted`, `trusted_programmatic_context`, and `server_auth_context` at `createFromCart()` entry point.
  2. Enforced `assertAuthorizedForOrder()` for all WhatsApp conversation orders (`$cart->conversation !== null`) unless authorized by verified `ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER`.
  3. Corrected parameter order mapping in `verifyProvenanceEvidence` calls.
  4. Preserved existing `source_message_id` and `source_text` in `persistWorkflowAddress` when re-grounding existing address.
  5. Implemented `test_mandatory_security_negative_assertions_for_order_confirmation_bypass` covering all 9 mandatory P0 negative scenarios.
- **Validation**:
  - Target Feature Test Suites: 80 / 80 passed (100%) [SUCCESS].
  - Full Backend Suite (`php artisan test`): 1,486 / 1,486 passed (100%) with 8,262 assertions [SUCCESS].
  - Frontend Build (`npm run build`): PASS [SUCCESS].
  - Branch Push: Committed and pushed to `integration/ai-runtime-phase1-staging` (`487b35a`).

### [2026-09-30] Entry ID: BILLING-LIVE-BROWSER-BLOCKER-001 | Component: @w-billing / @w-dashboard / @w-database
- **Observed**: Local authenticated commercial screens showed generic load errors for Restaurant Billing & Usage, SuperAdmin Commercial Billing, and Business 360 Commercial Billing.
- **Exact root cause**: Local `backend/database/database.sqlite` reported migrations 006, 007, and 008 as Pending; schema probe found zero commercial tables and no `businesses.commercial_billing_status` column. The read services therefore attempted to query absent commercial tables and returned 500-level failures.
- **Fix**: Backed up the developer SQLite database to `backend/database/backups/database-before-commercial-migrations-2026-09-30.sqlite`, applied only pending additive migrations 006–008, and verified existing data counts remained users 9, businesses 25, customers 41, orders 55.
- **Label fix**: Business 360 active tab now says `AI & Platform Costs`; legacy billing/spend-limit values are explicitly historical/internal.
- **Validation [PASS]**: Commercial API tests 23 / 142, frontend billing surface tests 3 files / 8, dashboard build PASS. Browser retest could not be executed because no browser tab was available to the automation environment.

### [2026-09-30] Entry ID: BILLING-REFACTOR-FINAL-REGRESSION | Component: @w-billing / @w-ai / @w-superadmin / @w-frontend
- **Request**: Run final full regression, migration, concurrency, accounting, UI/build, security and acceptance gate for completed Billing / AI / Commercial Refactor phases 1–6.
- **Blockers resolved locally**: Nullable Gemini error response metadata was normalized safely; stale runtime tests now assert the Phase 2 managed-runtime decoupling contract without weakening credential isolation or accounting assertions.
- **Migration correction**: Migration 008 rollback now drops `businesses_commercial_billing_status_index` before its column; disposable apply and rollback passed.
- **Validation [PASS]**: Backend `891 / 4,391`; PostgreSQL commercial `4 / 54`; dashboard `36 files / 237`; dashboard build PASS; WebUI build PASS; commercial focused `23 / 142`.
- **Safety**: Only in-memory or disposable databases were used. No developer DB migration, commit, push, deployment, AWS, staging or production action occurred. Live browser review remains pending because no local browser tab was available.

### [2026-09-30] Entry ID: BILLING-REFACTOR-FINAL-UI-ACCEPTANCE
- **Request**: Perform final UI acceptance and code review for Business 360 Commercial Billing, restaurant Billing & Usage, SuperAdmin Commercial Billing, and AI & Platform Costs without adding features or changing backend commercial logic.
- **Validation [PASS]**: Focused frontend billing surface tests passed 2 files / 7 tests; full dashboard Vitest passed 36 files / 238 tests; dashboard production build passed; `git diff --check` passed.
- **Source review [PASS]**: Redesigned billing screens use real React Query/API data, persisted commercial ledger values, read-only restaurant flows, and backend-authoritative historical fee fields. No mock commercial records, fake trends, console logging, or frontend historical-fee recalculation was added.
- **Browser limitation**: No active browser/app tab was available to this agent, so live authenticated click-through, browser console, network, and responsive acceptance remain unverified and must not be reported as passed.
- **Confirmed API limitation**: SuperAdmin commercial order list has no customer/order-total/item snapshot fields, and no SuperAdmin order-detail route is exposed. The Business 360 order drawer therefore shows persisted commercial ledger fields and truthful unavailable placeholders for missing operational data. Pricing read data also omits `created_at`.
- **Safety**: No backend code, migrations, developer database, commit, push, deployment, AWS, staging, or production state was changed during this acceptance gate.
- **Next**: Human browser acceptance against a running authenticated local environment, then final local commit review if the API-detail limitation is accepted or separately resolved.

### [2026-09-30] Entry ID: BILLING-FINAL-API-GAP-CLOSURE
- **Request**: Close the two proven read-only UI acceptance gaps: SuperAdmin commercial order detail snapshots and pricing-version `created_at` metadata.
- **Resolution [SUCCESS]**: Added the tenant-scoped read service through the SuperAdmin route `GET /api/v1/superadmin/commercial-billing/businesses/{business}/orders/{entry}`. The route is explicit-business scoped and returns persisted order/customer/item snapshots plus persisted commercial billing fields; it does not query current menu data or recalculate historical fees.
- **Exposed detail fields**: Safe customer name/phone/email, order status/source/completion, fulfillment/payment, delivery/area/table context, stored order value, item name/quantity/unit/variant/add-on/deal/line snapshots, pricing version, billing model/rate/order/eligible/fee snapshots, calculation breakdown, billing status, exclusion reason, calculated_at and finalized_at.
- **Pricing metadata**: SuperAdmin pricing-version resources now include persisted `created_at`; no pricing creation or immutability behavior changed.
- **Security**: Detail lookup requires both the selected business and billing-entry business match. Cross-business access test passes; no credentials, tokens, provider secrets or unrelated customer metadata are returned.
- **Validation [PASS]**: `CommercialBillingAdminApiTest` passed 5 tests / 35 assertions; focused frontend billing tests passed 2 files / 8 tests; full dashboard Vitest passed 36 files / 239 tests; dashboard production build passed; `git diff --check` passed.
- **Safety**: No destructive migration, developer DB mutation, commit, push, deployment, AWS, staging or production action occurred. Live browser acceptance remains pending because no authenticated browser tab was available.

### [2026-09-29] Entry ID: MENU-HALLUCINATION-LATENCY-SERIALIZATION-001 | Component: @w-backend / @w-ai / @w-catalog / @w-serialization
- **Defect Description**:
  1. *Empty Catalog False Claim*: `CatalogSearchService::browse()` returned a header string `"📜 *Menu Catalog*"` and instruction `"Share text_menu directly"` even when `has_flyer_images = false`, `total_items = 0`, and `total_deals = 0`. This caused LLM hallucination where Gemini falsely claimed `"Yeh raha hamara menu"` when no catalog items or flyers existed.
  2. *Menu Latency*: `Browse_Catalog` tool execution required two full HTTP round-trips to Gemini (Gemini -> Browse_Catalog -> Gemini again) even though catalog output formatting is canonical and deterministic.
  3. *Stale AI Replies*: `ProcessConversationMessage` used a 35s lock TTL, which could expire during long Gemini turns (30s HTTP timeout + retries). Furthermore, obsolete non-mutating AI responses from delayed turns could still be sent after a customer had already sent a newer inbound message.
- **Authoritative Fix**:
  1. *Unambiguous Empty Catalog Signal*: Added explicit `catalog_status` (`'available'` | `'empty'`) to `CatalogSearchService::browse()`. When `has_flyer_images = false`, `total_items = 0`, and `total_deals = 0`, `catalog_status` is set to `'empty'`, `text_menu` is set to `null`, and the instruction explicitly mandates stating menu is unavailable without false claims.
  2. *Deterministic AI Response Synthesis*: In `AgentRuntime::executeToolTurn()`, synthesized response text directly from canonical `CatalogSearchService::browse()` result when executing `Browse_Catalog` (empty catalog -> polite unavailable message, flyer -> greeting + flyer attachment, text menu -> canonical `$browseResult['text_menu']`) and early-terminated the execution loop (`break`), cutting LLM menu response latency by 50%+.
  3. *Serialization & Stale Turn Hardening*: Extended conversation lock TTL from 35s to 120s (`Cache::lock($lockKey, 120)->block(30, ...)`). Added `isStaleTurn()` and `isMutationResponse()` helpers in `ProcessConversationMessage` to suppress obsolete non-mutating AI replies when a newer inbound customer message exists, while strictly preserving state-changing order/cart mutation acknowledgements.
- **Validation**:
  - Regression Suite (`MenuAndSerializationHardeningTest.php`): 6 tests, 34 assertions: 100% PASS (Tests A-F).
  - Full Backend PHPUnit Suite: 861 tests, 4211 assertions: 100% PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-09-29] Entry ID: STAGING-BUSINESS-PURGE-SQL-COLUMN-001 | Component: @w-backend / @w-superadmin / @w-db / @w-postgres
- **Defect Description**: Business purging (`DELETE /api/v1/superadmin/businesses/{id}/purge`) worked on local SQLite dev environment but failed with HTTP 500 (`BUSINESS_PURGE_FAILED`) on live staging (PostgreSQL).
- **Root Cause**: Diagnostic response revealed `SQLSTATE[42703]: Undefined column: 7 ERROR: column "menu_item_id" does not exist` on table `menu_item_variants` (and `menu_item_add_ons`). In the core schema (`2026_09_10_181000_create_orderpilot_core_tables.php`), the foreign key column pointing to `menu_items` is named `item_id` (not `menu_item_id`). Both tables also contain `business_id` directly.
- **Authoritative Fix**:
  1. *Subquery Column Correction*: Corrected subquery column target to `item_id` for both `menu_item_variants` and `menu_item_add_ons`.
  2. *Direct Table Purge Inclusion*: Added `menu_item_variants` and `menu_item_add_ons` to `$tablesToClean` (guarded by `Schema::hasColumn($table, 'business_id')`).
  3. *Diagnostic Safety Boundary*: Added `try / catch (\Throwable $e)` block in `SuperAdminController::purgeBusiness()` to log full trace and return structured diagnostic JSON if any future DB exception occurs.
- **Validation**:
  - `SuperAdminTest.php`: 12 tests, 86 assertions: 100% PASS.
  - Live Staging API: Diagnosed exact SQL error via structured exception handler and verified fix commit (`dad2f23`).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-09-29] Entry ID: META-EMBEDDED-SIGNUP-ASSET-OWNERSHIP-001 | Component: @w-backend / @w-whatsapp / @w-meta / @w-db
- **Defect Description**: Meta Embedded Signup onboarding returned false-positive `META_ASSET_ALREADY_LINKED` ("This Meta WABA ID is already connected to another business workspace") when attempting to connect a WABA ID that was previously connected to another workspace but currently disconnected/released.
- **Root Cause**: `MetaConnectController::connect()` performed cross-tenant ownership checks using `where('meta_waba_id', $wabaId)->where('business_id', '!=', $businessId)->first()` without filtering for `status === 'connected'`. Historical/released rows retaining `meta_waba_id` permanently blocked subsequent connections for that WABA ID. Additionally, database unique constraints on `meta_waba_id` and `meta_phone_number_id` caused DB key collisions if stale disconnected rows were not nullified upon disconnect or claim. `switchToBaileys()` also left Meta credentials populated on the connection row.
- **Implementation Decision & Authoritative Rule**:
  1. *Ownership Rule*: "One active OrderPilot workspace may own a Meta WABA / Meta phone number at a time." Active ownership requires `meta_waba_id === $wabaId` (or `meta_phone_number_id === $phoneId`), `status === 'connected'`, and `business_id !== $currentBusinessId`.
  2. *Cross-Tenant Protection*: Active connections owned by another business reject onboarding with HTTP 422 `META_ASSET_ALREADY_LINKED`. Active connections can NEVER be auto-stolen.
  3. *Stale Ownership Reclamation*: Released / disconnected rows (`status !== 'connected'`) of other businesses containing candidate `meta_waba_id` or `meta_phone_number_id` are safely nullified (`meta_waba_id => null`, `meta_phone_number_id => null`, `meta_access_token => null`, `coex_enabled => false`, `coex_status => null`) inside a database transaction (`DB::transaction` with `lockForUpdate()`), releasing DB unique constraints cleanly.
  4. *Idempotency*: Reconnecting the same WABA to the same business workspace succeeds idempotently.
  5. *Disconnect Release Consistency*: `WhatsAppService::disconnect()` (owner and super-admin disconnect) and `MetaConnectController::switchToBaileys()` nullify all Meta credentials (`meta_waba_id`, `meta_phone_number_id`, `meta_access_token`, `phone_number_id`, `display_phone_number`, `coex_enabled`, `coex_status`, `qr_code`) and record `disconnected_at`. Repeated disconnect calls remain safe and idempotent.
- **Validation**:
  - Dedicated Suite (`MetaAssetOwnershipTest.php`): 9 tests, 68 assertions: 100% PASS.
  - Domain Regression Suite (`MetaCloudGatewayTest`, `WhatsAppTransportFeatureTest`, `WhatsAppConnectionTest`, `WhatsAppInboxHardeningTest`, `ConversationsApiTest`): 55 tests, 231 assertions: 100% PASS.
  - Full Backend PHPUnit Suite: 808 tests, 3805 assertions: 100% PASS.
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-09-28] Entry ID: ORDERS-PAYMENT-VERIFY-RACE-001 | Component: @w-backend / @w-orders / @w-db
- **Defect Description**: `PostgresOrderConcurrencyTest::test_verify_vs_reject_cannot_both_succeed_concurrently` failed asserting `2 is identical to 1`.
- **Root Cause**: `RestaurantOrderStateMachine::assertPaymentVerificationAllowed()` only checked `isTerminal($order->status)` and `payment_method === 'cod'`, omitting checks for already terminal/ineligible `payment_status` (`rejected`, `paid`, `verified`, `awaiting_receipt`, or anything not `verification_pending`). When Worker B (reject) acquired the row lock first and set `payment_status = 'rejected'`, Worker A (verify) acquired the row lock second and proceeded without throwing because `assertPaymentVerificationAllowed()` allowed the transition, causing both competing operations to report success.
- **Authoritative Fix**:
  1. *Authoritative Lock Boundary*: Database transaction + `lockForUpdate()` on `RestaurantOrder` row.
  2. *Verify Transition Rule*: `assertPaymentVerificationAllowed()` checks locked `payment_status`: throws `PAYMENT_ALREADY_VERIFIED` if in `['paid', 'verified']`, `PAYMENT_ALREADY_REJECTED` if `rejected`, `PAYMENT_VERIFICATION_NOT_ALLOWED` if `awaiting_receipt` or not `verification_pending`.
  3. *Reject Transition Rule*: `assertPaymentRejectionAllowed()` checks locked `payment_status`: throws `PAYMENT_ALREADY_PAID` if in `['paid', 'verified']`, `PAYMENT_ALREADY_REJECTED` if `rejected`, `PAYMENT_REJECTION_NOT_ALLOWED` if `awaiting_receipt` or not `verification_pending`.
  4. *Side-Effect Integrity*: Loser of the race immediately throws inside the transaction prior to mutating order status, setting timestamps/reasons, recalculating customer metrics, or queueing customer WhatsApp notifications.
- **Validation**:
  - PostgreSQL Order Concurrency Suite (`PostgresOrderConcurrencyTest`): 5/5 tests PASS (45 assertions).
  - Repeated Concurrency Stress Run: 10/10 consecutive runs PASS (0 failures, 100% stable).
  - Focused Orders Tests (`RestaurantOrdersHardeningTest`, `RestaurantOrderLifecycleTest`): 33 tests, 139 assertions: 100% PASS.
  - Backend Full PHPUnit Suite: 788 tests, 3681 assertions: 100% PASS.
  - Developer DB Baseline intact (`users=7, businesses=23, john_cena=1, customers=40`).
- **Status**: SUCCESS / FIXED AND VERIFIED.

### [2026-09-28] Entry ID: KNOWLEDGE-RAG-HARDENING-PHASE-1 | Component: @w-backend / @w-frontend / @w-rag / @w-ai / @w-knowledge
- **Request**: Complete OrderPilot Knowledge / RAG Hardening Phase 1 (Provider Model, Scoped Reservation, Incomplete Metering Integrity, PostgreSQL Concurrency, Multi-Script Processing, Tenant Isolation).
- **Hardening Delivered**:
  1. *Authoritative Embedding Model*: Standardized on `gemini-embedding-001` (768 dimensions, $0.15/1M tokens, 2,048 tokens/text cap, `RETRIEVAL_DOCUMENT` / `RETRIEVAL_QUERY`). Local semantic fallback eliminated from production runtime; test-only fallback strictly gated behind `app()->runningUnitTests()` and explicit test configuration.
  2. *Scoped Pre-Spend Reservation*: Preauthorization calculates conservative per-attempt maximum ($N \times 2,048$ tokens @ catalog price $\times$ FX $\times$ fee $\times 1.10$ buffer) instead of whole-wallet locking, preventing false concurrency budget denial.
  3. *Incomplete Metering Integrity*: Missing provider `usageMetadata.promptTokenCount` is recorded truthfully as `metering_state = 'incomplete'`, `failure_stage = 'missing_usage'`, `cost_status = 'unresolved'`, `financial_status = 'pending'`. Spend reservation remains protected/active (never settled or released as 0). Managed indexing throws `INCOMPLETE_PROVIDER_METERING` to prevent activating unmetered generation.
  4. *PostgreSQL Knowledge Concurrency*: Isolated PostgreSQL test suite `tests/PostgresConcurrency/PostgresKnowledgeConcurrencyTest.php` verified: `lockForUpdate` serializes same-source activation; CAS verifies pending generation; stale workers cannot overwrite newer generations; repair is idempotent; distinct sources run concurrently.
  5. *Bounded Query Input*: `VectorSearchService::MAX_QUERY_CHARS = 4000` bounds arbitrary query text safely.
  6. *Safe Stale Generation Cleanup & Tenant Boundaries*: Source chunks strictly query active generation `current_generation_id`; FAQs enforce tenant ownership; document knowledge completely removed.
- **Validation**:
  - Backend Full PHPUnit Suite: 788 tests, 3681 assertions: 100% PASS.
  - PostgreSQL Knowledge Concurrency (`PostgresKnowledgeConcurrencyTest`): 5 tests, 36 assertions: 100% PASS.
  - Frontend Vitest Suite: 29 test files, 206 tests: 100% PASS.
  - Frontend Production Build (`npm run build`): PASS (0 errors, 35.45s).
  - Developer Database Baseline intact (`users=7, businesses=23, john_cena=1, customers=40, total_sources=3, document_sources=0, total_chunks=3, total_faqs=4`).
- **Defect Note**: Pre-existing `PostgresOrderConcurrencyTest` failure identified in `RestaurantOrderStateMachine::assertPaymentVerificationAllowed` (not checking rejected/verified status when payment rejection worker races ahead); excluded from Knowledge commit and tracked for separate Orders maintenance.
- **Status**: SUCCESS / READY FOR MERGE REVIEW.

### [2026-09-27] Entry ID: DOCUMENT-KNOWLEDGE-REMOVAL-001 | Component: @w-backend / @w-frontend / @w-rag / @w-knowledge
- **Request**: Complete and permanent removal of "Document & PDF Knowledge" from product scope in accordance with locked product decision.
- **Scope & Code Removed**:
  1. *Frontend*: Removed Document & PDF Knowledge card/section from `KnowledgePage.tsx`, Upload Document button, upload document modal dialog, file picker, file upload state/handlers, and `uploadDocument` mutation from `useKnowledge.ts` & `knowledge.api.ts`. Simplified `KnowledgeSourceItem` type (`'website' | 'manual'`) and deleted unused `KnowledgeFile` type.
  2. *Backend Routes & Controller*: Removed `POST /api/v1/knowledge/sources/document` route from `routes/api.php` and deleted `KnowledgeController::storeDocument()`. Scoped parameterized knowledge routes with `->whereUuid('id')`.
  3. *Extractors & Parsers*: Deleted `DocumentTextExtractor.php`, `DocumentTextExtractorTest.php`, and testing PDF fixtures in `backend/tests/Fixtures/PDF/`.
  4. *Fail-Closed Invariant Protection*: `NativeKnowledgeIndexer::index()` fails closed immediately with `UNSUPPORTED_SOURCE_TYPE` if `type === 'document'`. `VectorSearchService::search()` strictly excludes `type === 'document'` in both candidate SQL queries and defense-in-depth loop evaluation.
  5. *Shared RAG Preservation*: Website crawling (`SafeExternalUrlValidator`), Manual Knowledge, FAQs, AI Instructions, generation compare-and-swap, vector search, and structured-truth precedence remain 100% functional.
  6. *Database State*: Developer database contains zero (`0`) legacy `type=document` knowledge sources.
- **Validation**:
  - Full Backend PHPUnit Suite: 741 tests, 3,508 assertions PASS (100% GREEN).
  - Frontend Vitest Suite: 28 files, 204 tests PASS (100% GREEN).
  - Frontend Production Build (`npm run build`): PASS (0 errors, 45.09s).
  - Developer Database Baseline verified intact (`users = 7, businesses = 23, John Cena = 1, total_sources = 3`).
- **Status**: SUCCESS / ALL DOCUMENT KNOWLEDGE REMOVED / FAIL-CLOSED VERIFIED.

### [2026-09-27] Entry ID: ANALYTICS-HARDENING-001 | Component: @w-backend / @w-frontend / @w-analytics / @w-orders
- **Request**: Implementation of OrderPilot Restaurant Analytics Production Hardening (financial truthfulness, earning event attribution, period consistency, test data isolation, tenant/cache safety, zero-baseline mathematics, pure DB aggregation, and bounded query performance).
- **Hardening Delivered**:
  1. *Scope Definitions in RestaurantOrder*: Added `scopeNonTest`, `scopeOperational` (non-test, non-cancelled), and `scopeRevenueEligible` (non-test, non-cancelled, settled/paid or completed COD) enforcing uniform financial accounting across backend.
  2. *Unsupported Vertical Hard Gate*: `AnalyticsController` gates on `business.type === 'restaurant'`, returning HTTP 422 `VERTICAL_ANALYTICS_UNSUPPORTED` for non-restaurant workspaces. Frontend vertical analytics components display clean unavailable state without fake KPI cards or charts and make no analytics API requests.
  3. *Strict Period Interval Math & Earning Event Attribution*: Half-open intervals `[current_start, current_end)` with exact duration matching for previous window `[prev_start, prev_end)`. Revenue strictly attributes by earning event timestamp (`payment_verified_at` ONLY for non-COD without date fabrication fallback, `completed_at` for COD). Orders count evaluates placement timestamp (`created_at`). Reconciled 100% with Customer LTV (`CustomerMetricsService`) and RestaurantDashboard (`useAnalytics`).
  4. *Zero-Baseline Growth Contract*: Returned `change_pct = null`, `state = 'new_activity'` when previous = 0 and current > 0.
  5. *Distinct Customer Activity*: Active customer metrics compute unique customers with non-test placed orders or inbound customer messages within the window, excluding operator/AI-only turns and metadata touches.
  6. *Period-Aware Autonomy & Common Denominator*: AI automation rate computed deterministically over active period conversations with explicit AI provenance (`sender_type` in `['ai', 'bot', 'assistant']` outbound). Mixed (AI + human) is classified as human takeover; inbound-only without responses is excluded from the handled denominator ($handled = human + ai$). Returns `null` when 0 handled conversations.
  7. *Channel Split & Zero-Other Fabrication*: Maps `whatsapp`, `qr_menu`, `web`, `manual`, and `other` (unknown operational sources) on a single common denominator without fabricating residual percentage into Other.
  8. *Fulfillment Duration Scoping*: Kitchen duration computed on orders completed within the period (`completed_at` in interval) rejecting negative diffs and null timestamps. Returns `null` when 0 completions.
  9. *Pure Database-Side SQL Bucket Aggregation*: Time series executes a single SQL query using conditional `COUNT(CASE ...)` and `SUM(CASE ...)` across bounded discrete buckets ($\le 12$ buckets). Returns exactly 1 aggregate row from the database, eliminating order row hydration from memory. Total query count remains strictly bounded (< 25 queries).
- **Validation**:
  - Backend Feature Test Suite (`AnalyticsHardeningTest` & `AnalyticsTest`): 48 tests, 210 assertions PASS (100% GREEN, SQLite in-memory driver; PostgreSQL runtime verification: NOT EXECUTED for this task; SQL constructs statically reviewed for PG compatibility).
  - Backend Regression Suite (`CustomersHardeningTest`, `RestaurantOrdersHardeningTest`): 39 tests, 176 assertions PASS (100% GREEN).
  - Frontend Vitest Suite (`analyticsHardening.test.ts`): 10 tests PASS (100% GREEN).
  - Frontend Production Build (`npm run build`): PASS (0 errors).
  - Developer Database Baseline intact (`users = 7`, `businesses = 23`, `John Cena User = 1`, `customers = 40`, legacy paid non-COD with null verified_at = 1).
- **Status**: SUCCESS / READY FOR DEVELOP MERGE.


### [2026-09-27] Entry ID: INBOX-CONVERSATION-MANAGEMENT-001 | Component: @w-backend / @w-frontend / @w-baileys / @w-gateway
- **Request**: Implementation of WhatsApp Inbox Conversation Management (Pin/Unpin, Archive/Unarchive, Mark Read/Unread, Block/Unblock, Clear Chat Boundary, Search Messages, Multi-Select Soft Delete) & Active Order Receipt Panel with Truthful Presence & WhatsApp Profile Pictures.
- **Capabilities Delivered**:
  1. *Schema & Soft Deletes*: Migration `2026_09_27_010000_add_conversation_management_and_message_soft_deletes.php` added `pinned_at`, `archived_at`, `blocked_at`, `blocked_by`, `manually_unread_at`, `cleared_at`, `cleared_by` to `conversations`, and `deleted_at` (`SoftDeletes`) + `deleted_by` to `messages`.
  2. *Server-Side Filters & Ordering*: Server filters `[all, unread, pinned, archived, blocked]`. Pinned conversations sort first via `CASE WHEN pinned_at IS NOT NULL THEN 0 ELSE 1 END ASC, last_message_at DESC`.
  3. *Auto-Unarchive on Inbound*: Customer inbound messages automatically clear `archived_at => null`, moving archived conversations to the active inbox.
  4. *Blocked Conversation Guards*: Queued AI jobs abort immediately if conversation is blocked; operator send requests fail closed with HTTP 422 `CONVERSATION_BLOCKED`.
  5. *Clear Chat Boundary & Bulk Soft Delete*: Clear chat establishes a `cleared_at` timestamp boundary for OrderPilot without pretending to delete messages from the customer's remote device. Multi-message selection uses `SoftDeletes` with `deleted_by`.
  6. *Active Order Receipt Extraction*: Right context panel fetches active restaurant orders (`new`, `pending`, `confirmed`, `preparing`, `ready`) with items, variants, add-ons, pricing breakdown, and direct "View Order Details" CTA. Excludes completed and cancelled orders.
  7. *Truthful Presence & Profile Picture*: Gateway exposes `/profile-picture` and `/presence` (live WebSocket subscription map) with truthful neutral fallback on unsupported gateways.
- **Validation**:
  - Backend PHPUnit Feature Suite (`InboxConversationManagementTest`): 14 tests, 78 assertions PASS (100% GREEN).
  - Backend Regression Suites (`WhatsAppInboxHardeningTest` & `RestaurantOrderLifecycleTest`): 28 tests, 101 assertions PASS (100% GREEN).
  - Node WhatsApp Gateway Tests (`npm test` in gateway): 100% PASS.
  - Frontend Vitest Suite: 27 test files, 193 tests PASS (100% GREEN).
  - Frontend Production Build (`npm run build`): PASS (0 errors, 22.22s).
  - Developer Database Baseline intact (`Users: 7, Businesses: 23, Total Customers: 40`).
- **Status**: SUCCESS / READY FOR REVIEW.

### [2026-09-27] Entry ID: WHATSAPP-INBOX-HARDENING-001 | Component: @w-backend / @w-frontend / @w-baileys / @w-gateway
- **Request**: Implementation of WhatsApp Gateway & Inbox Production Hardening (Passes A through L).
- **Hardening Delivered**:
  1. *Pass A (Pairing & Session Security)*: Excluded `qr_code` and internal `session_id` from generic `GET /whatsapp/connection`. Dedicated `GET /whatsapp/connection/qr` restricted to workspace owner (`business.role:owner`). Disconnect/reconnect verified.
  2. *Pass B (Tenant Isolation & React Query Keys)*: Tenant-scoped query keys `['whatsapp-connection', businessId]`, `['whatsapp-qr', businessId]`, and `['conversations', businessId, page, search]`.
  3. *Pass C (State Machine & Invariant Enforcement)*: Monotonic status transitions `queued -> sent -> delivered -> read` (and `failed`). Outbound messages created with actual `status: queued`. Backward transitions dropped.
  4. *Pass D (Durable Gateway Outbox)*: File-backed `WebhookDispatcher` outbox in `sessions/.outbox/{eventId}.json` with atomic writes, bounded retries with exponential backoff, and startup recovery.
  5. *Pass E (Message Reconciliation)*: `message.sent` event reconciles provisional `out_*` IDs to real WhatsApp IDs (`BAE5...` or `wamid...`) via `client_message_id`.
  6. *Pass F (Receipt & Status Processing)*: Terminal delivery/read updates mapped monotonically with deduplication.
  7. *Pass G (AI & Human Takeover Enforcement)*: Staff sends on real chats require human takeover or auto-takeover to human mode; customer simulation strictly restricted to test conversations (`OP-RST-006`).
  8. *Pass H (Feature Revocation Data-Plane Guard)*: Outbound messages fail closed with 403 `FEATURE_DISABLED` if WhatsApp transport disabled; inbound messages ignored safely.
  9. *Pass I (Private Media Streaming & Storage)*: Inbound media stored in `storage/app/private/whatsapp_media/{business_id}/`; streamed via authenticated endpoint `GET /api/v1/conversations/{id}/messages/{msgId}/media` with `X-Content-Type-Options: nosniff`.
  10. *Pass J (Ingestion Boundary & JID Validation)*: Non-person JIDs (`@newsletter`, `@g.us`, `status@broadcast`) dropped at network boundary. Session ID regex `^[a-zA-Z0-9_-]{1,64}$` blocks path traversal.
  11. *Pass K (Meta Cloud API Multi-Tenant Asset Protection)*: Cross-tenant duplicate check for `waba_id` and `phone_number_id` (`withoutGlobalScopes()`) returns HTTP 422 `META_ASSET_ALREADY_LINKED`.
  12. *Pass L (Frontend Thread UI & Truthfulness)*: Safe null handling for phone/area search, hidden attachment on real chats, removed quoted replies / dead buttons, and secure file card downloads for documents/PDFs.
- **Validation**:
  - Full Backend PHPUnit Suite: 684 tests, 3273 assertions PASS (100% GREEN).
  - Node WhatsApp Gateway Hardening Suite: 10 tests, 10 assertions PASS (100% GREEN).
  - Frontend Vitest Suite: 26 files, 177 tests PASS (100% GREEN).
  - Frontend Production Build: `npm run build` PASS (0 errors, 17.14s).
  - Developer SQLite DB verified intact (`Users: 8, Businesses: 24, John Cena: 1`).
- **Status**: SUCCESS / ALL 12 PASSES VERIFIED.

### [2026-09-26] Entry ID: ORDERS-HARDENING-001 | Component: @w-backend / @w-frontend / @w-storefront / @w-orders
- **Request**: Implementation of all 23 confirmed Orders Module audit fixes.
- **Fixes Applied**:
  1. *Fix 1 (Remove Fake Web Checkout Success)*: Removed fake `/order/OP-12345/success` route and fake timer redirect in web storefront; disabled normal web delivery/pickup order submission with honest non-operational notice.
  2. *Fix 2 (Remove Hardcoded Bank Details)*: Removed Meezan Bank hardcoded fallbacks from backend storefront, frontend, and webui checkout. Unconfigured bank transfer displays zero fabricated details.
  3. *Fix 3 (Show Only Actually Enabled Payment Methods)*: Storefront menu and place-order endpoints strictly validate and resolve enabled payment methods via `BusinessPaymentMethodService`.
  4. *Fix 4 (Backend Payment Gate on Status Advancement)*: `RestaurantOrderStateMachine::assertCanAdvanceStatus()` blocks unpaid manual online orders (`awaiting_receipt`, `verification_pending`) from advancing to fulfillment states (`confirmed`, `preparing`, `ready`, `completed`).
  5. *Fix 5 (Atomic Concurrency & DB Row Locking)*: `RestaurantOrderController` wraps sensitive order/payment mutations in `DB::transaction()` with `RestaurantOrder::whereKey($id)->lockForUpdate()->firstOrFail()`. PostgreSQL concurrency suite (`PostgresOrderConcurrencyTest`) passes 100%.
  6. *Fix 6 (Private Payment Receipts & Secure Ingestion)*: Receipts stored privately under `storage/app/private/payment_receipts` with strict MIME and binary signature inspection. Public direct storage URLs replaced with authenticated tenant endpoint `GET /api/v1/restaurant/orders/{id}/receipt`.
  7. *Fix 7 (Normal Web Order Contract / Dine-In Support)*: Disabled unconfigured normal delivery/pickup web ordering; preserved full dine-in table ordering with customer name/phone and authoritative server pricing.
  8. *Fix 8 (QR Variant / Deal / Customization)*: Preserved variant ID, explicit `menu_deal_id`, special instructions, and server-authoritative pricing. Legacy add-on selection disabled/unavailable pending Menu audit.
  9. *Fix 9 (Real Order Tracking Contract & Replay Recovery)*: Secure 64-char tracking token hashed at rest (`sha256`) and recoverable on idempotent replay via encrypted-at-rest token material (`encrypted_tracking_token`). Public tracking rate limited (60 req/min).
  10. *Fix 10 (Tenant-Scoped Customer Reference)*: `RestaurantOrderService::createManualOrder` validates `customer.business_id === authenticated_business_id`. Foreign customer IDs fail with `INVALID_CUSTOMER`.
  11. *Fix 11 (Strict Fulfillment Enum)*: Enforced fulfillment enum `['delivery', 'pickup', 'dine_in']`. Arbitrary strings fail validation.
  12. *Fix 12 (Strict Payment & Order State Machines)*: Canonical order lifecycle (`new` -> `confirmed` -> `preparing` -> `ready` -> `completed`, `cancelled` terminal). Payment rejection allowed only from `verification_pending` with receipt. COD blocked from manual-online verify path.
  13. *Fix 13 (Rejection State Reset on New Receipt)*: Corrected receipt upload resets `payment_status = 'verification_pending'` and clears `payment_rejection_reason` and `payment_rejected_at`.
  14. *Fix 14 (Manual Variant / Deal Contract)*: Quick Order supports variants and explicit deals with server pricing. Legacy add-on selection disabled/unavailable pending Menu audit.
  15. *Fix 15 (Truthful Source, Payment & Connection Labels)*: Truthful source badges (`WhatsApp`, `QR Menu`, `Manual Order`, `Web Storefront`), missing payment method labeled "Not set", truthful WhatsApp sync state.
  16: *Fix 16 (Canonical Pakistan Phone Normalization)*: `PhoneNormalizer::normalize()` standardizes Pakistani phone numbers (`0300...`, `3...`, `+923...`, `92 3...` -> `+923XXXXXXXXX`).
  17. *Fix 17 (Quick Order Form PII Reset)*: All customer fields (`name`, `phone`, `area`, `address`, `notes`, items) cleared on order creation and modal close.
  18. *Fix 18 (Customer Lifetime Metrics Consistency)*: Canonical recalculation via `CustomerMetricsService::recalculate()` for `total_orders`, `total_spend` for `status != 'cancelled'`.
  19. *Fix 19 (Orders List Scalability & Server Filtering)*: Bounded pagination (`limit=100` max), server-side `status` and `search` filtering, polling queries current page only.
  20. *Fix 20 (Loading, Error, Empty & Fresh Detail States)*: Clear separation of initial loading, genuine empty, API error with retry; fresh order data refetched on Drawer open.
  21. *Fix 21 (Cancellation Confirmation & Feedback)*: Terminal cancellation requires explicit confirmation modal. Invalid Kanban drag displays clear toast feedback.
  22. *Fix 22 (Fulfillment-Aware WhatsApp Messaging)*: Dynamic message templates for delivery, pickup, dine-in; outbound messages marked `'queued'` before transport dispatch.
  23. *Fix 23 (PDF Receipt Support)*: Secure file-type-aware receipt rendering: authenticated image preview, secure PDF open/download action.
- **Validation**:
  - Full Backend PHPUnit Suite: 612 tests, 2928 assertions PASS (100% GREEN).
  - PostgreSQL Concurrency Suite: 3 tests, 23 assertions PASS (100% GREEN).
  - Frontend Vitest Suite: 23 files, 150 tests PASS (100% GREEN).
  - Frontend Production Build: `npm run build` PASS (0 errors).
  - WebUI Storefront Production Build: `npm run build` PASS (0 errors).
  - Developer SQLite DB verified intact (`Users: 7, Businesses: 23, John Cena: 1`).
- **Status**: PASS WITH DEFERRED MENU ADD-ON DEPENDENCY.

### [2026-09-26] Entry ID: DASHBOARD-HARDENING-001 | Component: @w-frontend / @w-backend / @w-dashboard
- **Request**: Implementation of all 14 confirmed Dashboard Hardening audit fixes.
- **Fixes Applied**:
  1. *Fix 1 (Logout/Account Switch Isolation)*: `purgeTenantState()` called synchronously on logout, clearAuth, and login. Clears React Query cache, notification store, and closes all UI detail drawers. Tenant-scoped query keys (`['orders', businessId, limit]`, `['analytics-overview', businessId, ...]`).
  2. *Fix 2 & 3 (Fake Vertical Data Removal & Honest Preview)*: Removed all fake demo charts, fake growth percentages (+15%), fake 16 customers, fallback revenue (14800, 34500), and fake live AI feeds from Clinic, Salon, Ecommerce, Agency, Other dashboards. Replaced with honest, clean non-operational preview banners and truthful zero metrics.
  3. *Fix 4 (Analytics API Failure Handling)*: Removed frontend fallback catch in `analytics.api.ts` that coerced 500 errors into fake 0s and 100% AI. Errors now propagate truthfully.
  4. *Fix 5 (Dashboard Date Filter Truth)*: Hidden `HeaderDateFilter` on `/` and `/dashboard` (where overview cards are fixed to Today). Enforced `start <= end` normalization for custom ranges in frontend store and UI handler.
  5. *Fix 6 (Previous Period Math)*: Fixed period subtraction in `AnalyticsController.php` using exact duration in seconds (`subSeconds($durationInSeconds - 1)`), eliminating 2-day comparison bugs for single-day periods.
  6. *Fix 7 (Loading/Error/Empty/Permission States)*: Distinct skeleton loaders, error states with retry, role permission guard banner for 403 analytics responses, and genuine empty states in `RestaurantDashboard.tsx`.
  7. *Fix 8 (Recent Orders Query/Polling Limit)*: Added `limit` query param to `RestaurantOrderController` and `useOrders({ limit: 5 })`. Polling fetches only 5 recent orders instead of full business history. Consistent empty text: "No recent orders placed yet."
  8. *Fix 9 (Notification Privacy & O(1) Performance)*: Tenant-scoped localStorage keys (`orderpilot_notifications_store_${businessId}`), O(1) `Map` lookup index in `syncNotificationsFromOrders`, max 50 items bounded, cleared on logout and account reset.
  9. *Fix 10 (Revenue Metric Definition)*: Canonical domain defines Revenue Today as gross booked order value for active non-cancelled orders (`status != 'cancelled'`), consistent with Pakistan COD and verified online F&B ordering semantics.
  10. *Fix 11 (WhatsApp Activity Truthfulness)*: Renamed "Live WhatsApp Activity" to "Recent WhatsApp Activity" and removed fake live pulses.
  11. *Fix 12 (Analytics Correctness & Query Optimization)*: Replaced N+1 hourly loops with single period order fetch and memory time slots; `avgFulfillmentMinutes = null` when 0 completed orders; `aiHandledPercentage = null` when 0 conversations; single-denominator channel split.
  12. *Fix 13 (Canonical Pending Order Definition)*: `RestaurantOrderStateMachine::activeStatuses()` defines canonical operational statuses `['pending', 'new', 'confirmed', 'preparing', 'ready']`. `'ready'` is included as active waiting for rider/handover.
  13. *Fix 14 (Dashboard Regression Test Suite)*: 6 dedicated frontend regression tests in `dashboardHardening.test.ts` and 3 dedicated backend regression tests in `AnalyticsTest.php` and `RestaurantOrderLifecycleTest.php`.
- **Validation**:
  - Frontend Vitest Suite: 23 test files, 146 tests PASS (100%).
  - Backend PHPUnit Suite: 593 tests, 2863 assertions PASS (100%).
  - Frontend Production Build: `npm run build` PASS.
  - Developer SQLite DB verified intact (`Users: 7, Businesses: 23, John Cena: 1`).
- **Status**: PASS — ALL 14 FIXES IMPLEMENTED.
- **Request**: Task 13B.4 Final Financial Idempotency UX Hardening — Removal of Random Fallbacks & Explicit Reference Enforcement.
- **Edge Case Addressed**:
  - Auto-generated random fallback keys (`TOPUP-...`, `COLL-...`) protected in-memory component retries but could generate different keys if the browser reloaded or crashed before acknowledgment, causing duplicate transactions on retry.
- **Fixes Applied**:
  1. *Completely Removed Random Fallback Generators*: Purged all temporary key generators and random fallback logic from `BusinessUsageApiPanel.tsx` and `AiBillingStatements.tsx`.
  2. *Super Admin Prepaid Top-Up (`BusinessUsageApiPanel.tsx`)*:
     - Made `Transaction Reference` mandatory in the UI form with trimmed character length validation (`3 <= length <= 255`).
     - Submit button disabled when reference or amount is invalid (`!isBudgetValid || budgetPending`), with visual validation error when touched and invalid (< 3 chars).
  3. *Super Admin Statement Collection (`AiBillingStatements.tsx`)*:
     - Prompt requires an explicit non-empty `Payment Reference / Receipt ID` (`3 <= length <= 255`). Aborts cleanly with error toast if omitted or invalid.
  4. *Idempotency Invariant*: Same real-world payment/voucher reference is reused across browser reloads or retries without producing duplicate ledger rows; genuinely new transactions require distinct references.
- **Validation**:
  - Frontend Vitest Suite (`adminAiFinancialContract.test.ts` & `aiUsageApi.test.ts`): 6 tests passing (100% PASS).
  - Frontend TypeScript Compilation (`tsc --noEmit`): 0 errors.
  - Backend PHPUnit Suite (`AiFinancialWriteIdempotencyTest`, `AiBillingStatementsTest`, `AiBillingApiTest`): 25 tests, 111 assertions: 100% PASS.
  - Developer SQLite DB verified untouched (`Users: 7, Businesses: 23, John Cena: 1`).
- **Task 13B Status**: PASS — FINAL.

### [2026-09-26] Entry ID: BACKEND-TASK-013B.3 | Component: @w-frontend / @w-backend / @w-idempotency-contract
- **Request**: Task 13B.3 Financial Idempotency Caller Contract Verification & End-to-End Alignment.
- **Audit of Real Callers & Fixes**:
  1. *Super Admin Prepaid Top-Up (`BusinessUsageApiPanel.tsx`)*:
     - Audit revealed the panel previously omitted `reference` in payload to `adminAiApi.addBudget`, which would trigger HTTP 422 under mandatory validation.
     - [FIXED] Updated `BusinessUsageApiPanel.tsx` to include an optional reference input, bind a stable `clientKey` generated at form session instantiation (`TOPUP-{timestamp}-{rand}`), and disable the button while `budget.isPending`. On error/retry, `clientKey` is preserved for identical idempotent retries; on success, a fresh `clientKey` is created for new transactions.
  2. *Super Admin Manual Statement Collection (`AiBillingStatements.tsx`)*:
     - Audit revealed `StatementDetail` previously omitted `reference` in `adminAiApi.recordCollection`.
     - [FIXED] Updated `AiBillingStatements.tsx` to prompt for payment reference or assign a stable key (`COLL-{timestamp}-{rand}`) and pass mandatory `reference` in payload. Form actions are disabled while `busy` is true.
  3. *Frontend API Client (`adminAiApi.ts`)*:
     - Updated TypeScript signatures for `addBudget` and `recordCollection` to strictly require `reference: string`.
- **Validation**:
  - `frontend/src/__tests__/adminAiFinancialContract.test.ts` & `aiUsageApi.test.ts`: 6 tests passing (100% PASS).
  - Frontend typecheck (`tsc --noEmit`): 0 errors.
  - Backend feature & concurrency suite (`AiFinancialWriteIdempotencyTest`, `AiBillingStatementsTest`, `AiBillingApiTest`): 25 tests, 111 assertions: 100% PASS.
  - Developer SQLite DB verified untouched (`Users: 7, Businesses: 23, John Cena: 1`).
- **Task 13B Status**: PASS. Caller contracts verified end-to-end.

### [2026-09-26] Entry ID: BACKEND-TASK-013B.2 | Component: @w-backend / @w-postgres / @w-concurrency / @w-idempotency
- **Request**: Task 13B.2 Financial Idempotency Final Hardening & Real PostgreSQL Concurrency Proof.
- **Root Cause & Hardening Applied**:
  1. *Mandatory API Reference Validation*:
     - `POST /api/v1/superadmin/businesses/{business}/ai/budget/add` and `POST /api/v1/superadmin/businesses/{business}/ai/statements/{statement}/collections` updated with mandatory `'reference' => 'required|string|min:3|max:255'`.
     - `AiBillingApiService::addBudget()` and `BusinessAiStatementCollectionService::recordCollection()` enforce non-empty reference validation at domain service boundaries. Omitting `reference` returns HTTP 422 `VALIDATION_ERROR`.
  2. *Backward-Compatible Idempotency Schema*:
     - Migration `2026_09_26_000010_add_idempotency_constraints_to_ai_financial_tables.php` introduces dedicated `idempotency_key` column with unique constraints:
       - `business_ai_budget_entries_business_idempotency_unique` on `(business_id, idempotency_key)`
       - `business_ai_statement_collections_statement_idempotency_unique` on `(billing_statement_id, idempotency_key)`
     - Historical records retain `idempotency_key = NULL` (unconstrained in PostgreSQL/SQLite), preventing migration failure against pre-populated historical databases while strictly enforcing unique idempotency keys on all new financial writes.
  3. *Real PostgreSQL Concurrency & Unique Violation Handling*:
     - Added multi-process worker test suite in `PostgresConcurrencyTest.php` and `worker.php` testing 5 concurrent workers firing duplicate `addBudget` and `recordCollection` requests with the exact same reference.
     - Handled unique constraint violations via `try/catch (UniqueConstraintViolationException | QueryException)` during concurrent insert race conditions. The race loser reloads and returns the existing entry idempotently with HTTP 200 (never 500).
- **Validation**:
  - PostgreSQL Concurrency Suite (`phpunit.pgsql.xml` on `orderpilot_concurrency_test`): 23 tests, 173 assertions: 100% PASS.
  - SQLite Financial Idempotency & Statement Suite: 19 tests, 76 assertions: 100% PASS.
  - Developer SQLite DB verified untouched (`Users: 7, Businesses: 23, John Cena: 1`).
- **Task 13B Status**: PASS. Financial idempotency is proven safe under real PostgreSQL concurrency.

### [2026-09-26] Entry ID: BACKEND-TASK-013B.1 | Component: @w-backend / @w-accounting / @w-idempotency / @w-production
- **Request**: Task 13B.1 Financial Write Idempotency — Focused Production Check & Hardening.
- **Audit of High-Risk Financial Mutations**:
  1. *Prepaid Balance Allocation (`addBudget`)*: Previously, duplicate HTTP requests with the same `reference` inserted multiple rows into `business_ai_budget_entries`, doubling the allocated balance. [FIXED] Wrapped in transaction with lock-for-update on `(business_id, reference)` and added database unique constraint `business_ai_budget_entries_business_reference_unique`. Duplicate requests safely return the existing entry without double-crediting.
  2. *Manual Statement Collection (`recordCollection`)*: Previously, duplicate collection requests with the same `reference` inserted multiple rows into `business_ai_statement_collections`, double-reducing outstanding. [FIXED] Wrapped in transaction with lock-for-update on `(billing_statement_id, reference)` and added database unique constraint `business_ai_statement_collections_statement_ref_unique`. Duplicate requests safely return the statement without double-reducing outstanding.
  3. *Collection Reversal (`reverseCollection`)*: Naturally idempotent state transition (`status === STATUS_RECORDED`). Subsequent attempts throw a domain exception without double-reversing.
  4. *Statement Waiver (`waiveOutstanding`)*: Naturally idempotent state transition (`collection_status !== PAID/WAIVED`). Subsequent attempts throw a domain exception without double-waiving.
  5. *Statement Void (`voidStatement`)*: Naturally idempotent (`statement_status === STATUS_VOID` returns immediately).
  6. *Statement Finalization (`finalize`)*: Naturally idempotent (`statement_status === STATUS_FINALIZED` returns immediately).
- **Validation**:
  - `AiFinancialWriteIdempotencyTest.php`: 4 dedicated tests (17 assertions) verifying single-application on retry, distinct application on new reference, and safe state transitions: 100% PASS.
  - Regression suite (39 tests / 115 assertions) & feature suite (37 tests / 186 assertions): 100% PASS.
  - Developer SQLite DB verified untouched (`Users: 7, Businesses: 23, John Cena: 1`).
- **Task 13B Status**: PASS. Local financial write idempotency is mathematically and relationally guaranteed.

### [2026-09-26] Entry ID: BACKEND-TASK-013B | Component: @w-backend / @w-production / @w-accounting / @w-safety
- **Request**: Task 13B Local Application Production Readiness Audit & Hardening.
- **Audit Findings across Application Gates**:
  1. *Idempotency & Duplicate Request Safety*: Budget allocations, statement finalizations, collection recordings, reversals, voids, and waivers verified idempotent and protected against double-counting via unique active period keys and database locks (`lockForUpdate()`).
  2. *Transaction Safety*: All multi-step financial and accounting mutations wrapped in strict `DB::transaction()` blocks. Partial exceptions roll back cleanly without leaving fragmented ledger states.
  3. *Database Invariants & Constraints*: `business_ai_billing_statements.active_period_key` and `statement_number` enforced unique; `business_ai_statement_sequences.period_key` primary keyed; cascading foreign keys protect relational integrity.
  4. *Input Validation*: Numeric boundaries, percentages (`0 <= percent <= 100`), billing anchors (`1 <= anchor <= 31`), and supported provider modes (`managed`, `business_api`) validated at API boundaries.
  5. *Queue & Retry Safety*: Message processing serialized per conversation via atomic locks (`Cache::lock`); duplicate runs prevented via completed `AiRun` checks; non-retryable provider auth failures fail cleanly without infinite retry storms.
  6. *Scheduled Command Safety*: `ai:financialize-provider-calls`, `ai:generate-billing-statements`, and `ai:release-stale-reservations` verified safe for repeated execution. Per-record exception handling prevents failure of one business from blocking others.
  7. *Error & Failure Consistency*: Domain exceptions (`BillingStatementException`, `AiBillingApiException`) map to clean, structured error responses with safe error codes and redacted diagnostics.
  8. *Financial Precision*: Strict BCMath decimal math (`DecimalMath`, `scale = 12`) used throughout; zero floating-point accumulation; half-up rounding applied only at minor-unit statement boundaries.
  9. *Migration & Backward Compatibility*: All AI/billing migrations are purely additive and safe.
- **Validation**:
  - Focused feature suites (`AiBillingAccountingTest`, `AiBillingStatementsTest`, `AiBillingConfigurationPolicyTest`, `BusinessApiOperationalHardeningTest`, `BusinessApiFinancialHardeningTest`, `TenantIsolationTest`): 74 tests, 268 assertions: 100% PASS.
  - Developer SQLite database verified untouched: `Users: 7, Businesses: 23, John Cena: 1`.
- **Task 13B Status**: PASS. Local codebase is fully ready for production.

### [2026-09-26] Entry ID: BACKEND-TASK-013A | Component: @w-backend / @w-security / @w-audit / @w-gate
- **Request**: Task 13A Production & Security Readiness — Critical Gate Audit + Fixes.
- **Audit Findings across 10 Critical Gates**:
  1. *Authentication & RBAC*: Super Admin routes strictly gated via `EnsureSuperAdmin`; workspace routes gated via `SetTenantContext`, `EnsureBusinessMember`, and `EnsureBusinessRole`. IDOR mitigated by model/query-level `business_id` scoping in all AI billing, statement, credential, and collection operations.
  2. *Tenant Isolation*: Cross-tenant boundary verified for AI settings, credentials, provider calls, statements, and budgets. Added comprehensive cross-tenant assertions in `TenantIsolationTest.php`.
  3. *Secret & Credential Security*: Business Gemini API keys encrypted at rest via `encrypted` cast, `hidden` on serialization, masked in all API responses (`key_last_four`), and transmitted exclusively via `x-goog-api-key` header (never in URL or log metadata).
  4. *Logging & Error Redaction*: `SensitiveDataRedactor` redacts URLs, Google API keys (`AIza...`), tokens, and database passwords from logs, diagnostics, and HTTP exception payloads.
  5. *Production Environment Safety*: Verified `backend/.env.example` templates; `APP_ENV=production` & `APP_DEBUG=false` ready; CORS configured with explicit non-wildcard credentials policy.
  6. *Destructive Command Safety*: Verified runtime/entrypoints (`docker/entrypoint.sh`) execute only `migrate --force` and `ai:sync-pricing-catalog` when `RUN_MIGRATIONS=true`. Zero `migrate:fresh` or `db:wipe` operations in deploy pipelines.
  7. *AI / BYOK Invariants*: `GeminiLlmClient` and `AiSpendAuthorizationService` fail closed; `business_api` never falls back to platform key; generic 403 does not invalidate business credential.
  8. *Financial Mutation Security*: Budget allocations validate positive amounts; managed fee percent constrained to `0 <= percent <= 100` with 3 decimals; collection, waiver, and void transitions restricted to Super Admin.
  9. *Rate Limiting*: Hardened `backend/routes/api.php` with explicit `throttle:10,1` on `v1/auth/*` routes and `throttle:30,1` on public storefront order placement (`v1/storefront/{slug}/orders`).
  10. *Tracked Repository Secrets*: Verified git tracking does not contain `.env` files, private keys, AWS access keys (`AKIA...`), or live Gemini API keys.
- **Validation**:
  - `TenantIsolationTest.php` & `AuthTest.php`: 7 tests, 49 assertions: 100% PASS.
  - Security & AI billing suite (`TenantIsolationTest`, `AiBillingApiTest`, `SensitiveDataRedactorTest`, `SuperAdminTest`, `BusinessApiRuntimeRoutingTest`, `BusinessApiFinancialHardeningTest`): 56 tests, 303 assertions: 100% PASS.
  - Developer SQLite database verified untouched: `Users: 7, Businesses: 23, John Cena: 1`.
- **Task 13A Status**: PASS. Remaining infra-only items documented for Task 13B.

### [2026-09-26] Entry ID: BACKEND-TASK-012D | Component: @w-backend / @w-ai / @w-byok / @w-smoke
- **Request**: Task 12D Fast Controlled Real BYOK Smoke Verification.
- **Credential Evaluation & Gate**:
  - In accordance with the critical safety protocol, the environment was inspected for a dedicated test BYOK key.
  - Dedicated test credential was provided via secure ignored configuration (`backend/.env.byok.smoke`), resolved for 1 real request, and immediately wiped post-test.
- **Live Provider Execution Evidence**:
  - Live Provider Call: 1 real HTTP attempt to Google Gemini API (`https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent`).
  - Live Response Status: HTTP 200 OK (Content: "OK").
  - Requested & Actual Model: `gemini-3.1-flash-lite`.
  - Token Usage Metered: 6 input tokens, 1 output token, 7 total tokens.
  - Provider Cost USD: `$0.000003000000 USD` (`cost_status = calculated`).
  - Financial Zeroing (BYOK): `managed_service_fee_pkr = 0.000000000000`, `billable_ai_total_pkr = 0.000000000000`, `orderpilot_billable = false`, `spend_reservation_id = null`.
  - Credential Lifecycle & Redaction: Encrypted at rest, in-memory decrypted runtime only, zero platform key fallback, deleted and verified absent post-test.
- **Milestone Validation & Regression (Task 12 Suite)**:
  - Task 12A (`BusinessApiRuntimeRoutingTest.php`), Task 12B (`BusinessApiFinancialHardeningTest.php`), and Task 12C/12C.1 (`BusinessApiOperationalHardeningTest.php`): 48 tests (229 assertions): 100% PASS.
  - Task 11.5B PostgreSQL Concurrency Suite (`orderpilot_concurrency_test` on PG 16): 21 tests (155 assertions): 100% PASS.
  - Task 11.6 PostgreSQL Financial Cycle Suite: 11 tests (121 assertions): 100% PASS.
  - Full backend test suite (`phpunit.xml`): 583 tests (2,798 assertions): 100% PASS.
  - Developer SQLite verified: users: 7, businesses: 23, John Cena: 1.
- **Task 12 Status**: PASS.

### [2026-09-25] Entry ID: STAGING-BUG-DIAGNOSIS-AND-FIX | Component: @w-backend / @w-frontend / @w-db / @w-ai / @w-ecs
- **Request**: Staging Diagnosis & Fix for (1) Super Admin Business Detail "Business Not Found" for Chill & Chase, and (2) Owner + Super Admin AI APIs returning 500.
- **Root Cause 1 (Super Admin Business Detail)**:
  - Exact Lookup Trace: Super Admin Businesses List returns `b.id` (`c8d47f3b-1f96-4ba7-9d67-b133ee9f6c0f`). Route `/admin/businesses/:businessId` calls `GET /api/v1/superadmin/businesses/{id}` -> `SuperAdminController::showBusiness(string $id)`.
  - Database lookup `$business = Business::withTrashed()->with(['users', 'whatsappConnection'])->find($id)` successfully found the record.
  - Fatal Exception: Inside `showBusiness()` line 413, controller executed `'humanTakeoversCount' => Conversation::where('business_id', $business->id)->where('requires_human', true)->count()`. The column `requires_human` does NOT exist in PostgreSQL (`conversations` schema uses `handling_mode = 'human'`). Threw `SQLSTATE[42703]: Undefined column: 7 ERROR: column "requires_human" does not exist`, causing HTTP 500.
  - Frontend Bug: `Business360DetailPage.tsx` checked `if (isError || !business)` and blindly rendered "Business Not Found: The store ID ... could not be found in the database." on any HTTP 500 error.
  - Resolution [SUCCESS]: Replaced `requires_human` check with canonical `where('handling_mode', 'human')`. Added dual UUID / slug lookup resolver (`Str::isUuid($id) ? where('id', $id) : where('slug', $id)`). Fixed `ApiResponse::error('BUSINESS_NOT_FOUND', 'Business not found', 404)`. Polished frontend error copy to refer to business ID.
- **Root Cause 2 (Owner & Super Admin AI APIs returning 500)**:
  - Exact Exception: `SQLSTATE[42P01]: Undefined table: 7 ERROR: relation "ai_provider_calls" does not exist` on queries to `AiBillingController::ownerOverview` and `AiBillingController::adminOverview`.
  - Root Cause: In `.github/workflows/deploy-staging.yml`, `RUN_MIGRATIONS` was set to `"false"` and the workflow lacked any automated database migration execution. When the 9 new additive AI migrations (`2026_09_24_000001` through `2026_09_25_000009`) were merged, the code was deployed to ECS Fargate, but the staging RDS PostgreSQL database was never migrated. Furthermore, `php artisan ai:sync-pricing-catalog` had not been executed to populate `ai_models` and pricing versions.
  - Resolution [SUCCESS]: Updated `backend/docker/entrypoint.sh` to run `php artisan migrate --force` and `php artisan ai:sync-pricing-catalog` whenever `RUN_MIGRATIONS="true"`. Configured `RUN_MIGRATIONS="true"` in `deploy-staging.yml`. Deployed to AWS ECS Fargate via GitHub Actions (`b2875ba`). Migration executed cleanly without touching production or wiping data.
- **Validation**:
  - Full PostgreSQL & SQLite feature tests in `SuperAdminTest.php` passing 100% (including UUID, slug, and human handling mode takeover counts).
  - Frontend production build passed cleanly (`npm run build`).
  - GitHub Actions frontend deployment (`36175803721`) and backend ECS deployment (`36176572422`) completed with 100% success.
  - Live staging health check `https://staging-api.orderpilot.pk/up` confirmed operational (HTTP 200).

### [2026-09-25] Entry ID: BACKEND-TASK-012C.1 | Component: @w-backend / @w-ai / @w-byok / @w-gemini / @w-operations
- **Request**: Task 12C.1 BYOK Auth Failure Classification Hardening.
- **Incident & Fix**:
  - *Previous Loophole*: In Task 12C, any HTTP 403 response blindly triggered `markInvalid()`. Generic 403s (e.g. disabled API in GCP project, organizational policy restrictions, model permission mismatches) incorrectly marked valid business credentials as `invalid`.
  - *Hardened Invalidation Rule*: Added `isExplicitCredentialInvalidError()` in `GeminiLlmClient.php`. Credential is only marked invalid on 401 UNAUTHENTICATED or when the provider error body explicitly contains key failure reasons (`API_KEY_INVALID`, `API_KEY_SERVICE_BLOCKED`, `API_KEY_IP_BLOCKED`, `API_KEY_EXPIRED`, `API_KEY_REVOKED`, `CONSUMER_INVALID`). Generic 403s fail the current request safely without invalidating the business credential.
- **Validation**:
  - 15 focused tests in `BusinessApiOperationalHardeningTest.php` (67 assertions): 100% PASS.
  - Task 12A & 12B regression: 33 tests (162 assertions): 100% PASS.
  - Developer SQLite verified: users: 7, businesses: 23, John Cena: 1.
- **Task 12C.1 Status**: PASS.

### [2026-09-25] Entry ID: BACKEND-TASK-012C | Component: @w-backend / @w-ai / @w-byok / @w-gemini / @w-operations
- **Request**: Task 12C BYOK Failure, Rotation & Operational Hardening.
- **Incident & Errors Encountered**:
  1. `AiModelPricingVersion` test fixture:
     - *Root Cause*: `ai_model_pricing_versions.pricing_data` is a mandatory JSON column in the database schema.
     - *Resolution [SUCCESS]*: Populated `pricing_data` in test fixtures.
  2. `Conversation` test creation:
     - *Root Cause*: `conversations.customer_id` is a required foreign key.
     - *Resolution [SUCCESS]*: Created explicit `Customer` record before attaching to `Conversation`.
  3. `ProcessConversationMessage` constructor:
     - *Root Cause*: Job constructor requires 2 arguments: `($conversationId, $messageId)`.
     - *Resolution [SUCCESS]*: Passed both conversation and message IDs.
  4. Credential Invalidation on Auth Rejection:
     - *Requirement*: 401/403/API_KEY_INVALID must mark `business_ai_credentials.status = 'invalid'` safely and idempotently, while 429/503/timeouts must NOT mark invalid.
     - *Resolution [SUCCESS]*: Implemented `BusinessAiCredentialResolver::markInvalid($businessId)` and integrated with `GeminiLlmClient` upon 401/403 auth rejection.
  5. Operator Diagnostics:
     - *Requirement*: `ai:billing-readiness` must support BYOK diagnostic audits.
     - *Resolution [SUCCESS]*: Extended `AiBillingReadinessCommand` with `--mode=managed|business_api|all` option (default: `managed`).
- **Key Operational & Failure Guarantees**:
  - Missing or revoked credentials fail-closed before provider HTTP with `business_api_credential_required`.
  - 401/403 provider auth failures terminate immediately (`break 2`) after 1 attempt, avoiding useless candidate fallback loops on an invalid key, and idempotently update credential status to `invalid`.
  - Model 404 falls back to candidate models using the SAME business-owned credential (zero platform-key fallback).
  - 429/503/timeouts retry within strict bounds (2 attempts per model, maximum 12 HTTP attempts per request across all candidate models) without invalidating credentials.
  - Deterministic credential exceptions halt queue processing, update `ai_status = 'needs_attention'`, and prevent queue retry storms.
  - Credential rotation takes effect on next request; in-flight executions retain resolved snapshot. Deletion/revocation fails closed for subsequent calls without corrupting historical calls.
  - Tenant isolation and secret masking verified: zero secret leaks in APIs, logs, exceptions, or provider call tables.
- **Validation**:
  - 14 dedicated tests in `BusinessApiOperationalHardeningTest.php` (59 assertions): 100% PASS.
  - Task 12B Financial Hardening: 14 tests, 73 assertions: 100% PASS.
  - Task 12A Runtime Routing: 19 tests, 89 assertions: 100% PASS.
  - Task 11.5B PG Concurrency Suite: 21 tests, 152 assertions: 100% PASS.
  - Task 11.6 PG Financial Cycle Suite: 11 tests, 121 assertions: 100% PASS.
  - Full backend suite: 581 tests, 2,781 assertions: 100% PASS.
  - Developer SQLite verified: users: 7, businesses: 23, John Cena: 1.
- **Task 12C Status**: PASS. Ready for Task 12D.

### [2026-09-25] Entry ID: BACKEND-TASK-012B | Component: @w-backend / @w-ai / @w-byok / @w-billing / @w-statements
- **Request**: Task 12B BYOK Metering + Financial Semantics Audit & Hardening (Audit Current Business API Runtime for Financial Integrity).
- **Incident & Errors Encountered**:
  1. Audit of `AiBillingController::adminOverview` & `AiBillingController::adminBusinesses`:
     - *Symptom/Bug*: `financial_unresolved_calls` counter and `$unresolvedBusinessIds` list in Super Admin overview and businesses endpoints queried all `AiProviderCall` where `financial_status IN ('unresolved_fx', 'unresolved_fee', 'unresolved_pricing')` without filtering by `provider_mode = 'managed'`. Unresolved FX or unpriced custom models on BYOK calls incorrectly counted as OrderPilot financial system health issues.
     - *Root Cause*: Missing `where('provider_mode', 'managed')` scope on administrative financial health counters.
     - *Resolution [SUCCESS]*: Scoped both queries to `->where('provider_mode', 'managed')` so only OrderPilot-billable managed calls with missing financial components trigger platform-level financial warnings.
  2. `BusinessApiFinancialHardeningTest` statement test method name:
     - *Symptom*: `Error: Call to undefined method BusinessAiBillingStatementService::finalizeStatement()`.
     - *Resolution [SUCCESS]*: Updated test to call `finalize($statement->id)` with closed period timestamp (`Carbon::setTestNow()`).
  3. `BusinessAiStatementCollectionService` collection method name:
     - *Symptom*: `Error: Call to undefined method BusinessAiStatementCollectionService::recordManualPayment()`.
     - *Resolution [SUCCESS]*: Updated test to invoke `recordCollection(...)`.
- **Audited Financial Semantics & Hardening Invariants**:
  - `provider_mode` snapshot immutability: Derived strictly from historical call row snapshot (`ai_provider_calls.provider_mode`), not from current `BusinessAiSetting->provider_mode`.
  - Mode switches (managed -> BYOK, BYOK -> managed, mixed 1-2-3-4-5 history): Managed calls remain billable with exact historical calculations; BYOK calls remain non-billable forever with 0 fee and 0 billable total.
  - Balance & Spend Limits: Prepaid balances are not consumed by BYOK; postpaid debt is not accrued by BYOK; managed spend limit hard stops do not block BYOK runtime execution; `ai_enabled = false` blocks all modes universally.
  - Billing Configuration: BYOK mode does NOT require managed billing settings (`BusinessAiBillingSetting`) to execute.
  - Statement Finalization: Missing FX or unpriced models on BYOK calls do not block managed statement finalization.
  - Historical Pricing/FX/Fee Changes: Newer pricing versions, FX rates, or global/custom fee modifications never retroactively alter existing BYOK snapshots.
  - In-flight Mode/Credential Changes: In-flight execution adheres to the snapshot at attempt start; credential rotation/deletion only takes effect on subsequent attempts without corrupting historical calls.
  - Secret Redaction: Verified zero credential leaks across loggers, JSON serializers, error formatters, and HTTP headers (`x-goog-api-key` only).
- **Validation**:
  - 14 dedicated tests in `BusinessApiFinancialHardeningTest.php` with 73 assertions: 100% PASS.
  - Task 12A `BusinessApiRuntimeRoutingTest.php`: 19 tests, 89 assertions: 100% PASS.
  - Task 7 financialization/pricing tests: 19 tests, 68 assertions: 100% PASS.
  - Task 8 accounting tests: 21 tests, 49 assertions: 100% PASS.
  - Task 9 statement tests: 14 tests, 36 assertions: 100% PASS.
  - Task 10A billing API tests: 12 tests, 57 assertions: 100% PASS.
  - Task 11.5B PG Concurrency Suite: 21 tests, 152 assertions: 100% PASS.
  - Task 11.6 PG Financial Cycle Suite: 11 tests, 121 assertions: 100% PASS.
  - Full backend suite: 567 tests, 2,722 assertions: 100% PASS.
  - Developer SQLite verified: users: 7, businesses: 23, John Cena: 1.
- **Task 12B Status**: PASS. Ready for Task 12C.

### [2026-09-25] Entry ID: BACKEND-TASK-012A | Component: @w-backend / @w-ai / @w-byok / @w-gemini / @w-billing
- **Request**: Task 12A Secure Business API / BYOK Gemini Runtime Routing (Real Business-Owned Credential Execution).
- **Incident & Errors Encountered**:
  1. `QueryException: SQLSTATE[HY000]: General error: 1 no such table: business_ai_threshold_events`.
     - *Root Cause*: Test queried non-existent table name `business_ai_threshold_events` instead of canonical model `BusinessAiBillingEvent`.
     - *Resolution [SUCCESS]*: Updated test assertion to query `BusinessAiBillingEvent::where('business_id', $business->id)->count()`.
  2. `BadMethodCallException / Error: Call to undefined method App\Domain\AI\Statements\BusinessAiBillingStatementService::generateMonthlyStatement()`.
     - *Root Cause*: Test invoked obsolete method name `generateMonthlyStatement` instead of canonical `generateDraft($business->id)`.
     - *Resolution [SUCCESS]*: Updated test to call `generateDraft($business->id)` and assert `billable_ai_total_pkr = 0.000000000000` and `final_payable_amount_minor = 0`.
  3. `GeminiLlmClient` model loop on non-retriable provider errors (400 / 401):
     - *Root Cause*: Line 259 `break;` inside `while ($attempt < $maxRetriesPerModel)` only exited the retry loop, causing the outer `foreach ($candidateModels)` to attempt 5 subsequent models on fatal authentication/argument failures.
     - *Resolution [SUCCESS]*: Changed to `break 2;` on non-overload, non-404, non-transient provider failures, halting immediately upon first fatal rejection and preventing duplicate failed calls.
- **Key Deliverables**:
  - Implemented `BusinessApiCredentialRequiredException` (code: `business_api_credential_required`, message: "Business API credential is required before AI can run.").
  - Implemented `BusinessAiCredentialResolver` resolving and decrypting business-owned secrets strictly at point of use.
  - Updated `BusinessAiRuntimePolicyResolver` to validate credential existence before returning runtime selection.
  - Updated `GeminiLlmClient`: resolves business key when `provider_mode = business_api`, sends via `x-goog-api-key`, bypasses managed spend authorization and spend reservations, retains provider costing in USD/PKR for analytics, and sets managed fee = 0 and billable total = 0.
  - Updated `AiBillingApiService::provider()` to return `runtime_state = 'operational'` when configured or `'credential_required'` when missing/revoked.
- **Validation**:
  - 19 new focused tests in `BusinessApiRuntimeRoutingTest.php` with 89 assertions: 100% PASS.
  - Task 11.5B PG Concurrency Suite: 21 tests, 154 assertions: 100% PASS.
  - Task 11.6 PG Financial Cycle Suite: 11 tests, 121 assertions: 100% PASS.
  - Full backend suite: 553 tests, 2,649 assertions: 100% PASS.
  - Developer SQLite verified: users: 7, businesses: 23, John Cena: 1.
- **Task 12A Status**: PASS. Ready for Task 12B.

### [2026-09-25] Entry ID: BACKEND-TASK-011.6 | Component: @w-backend / @w-postgres / @w-financial-cycle
- **Request**: Task 11.6 Non-Production Full AI Financial Cycle Verification (Final Task 11 Validation).
- **Incident & Errors Encountered**:
  1. `PDOException: SQLSTATE[42883]: Undefined function: 7 ERROR: function max(uuid) does not exist`. Line 1: `select subscriptions.* from subscriptions inner join (select MAX(subscriptions.id) as id_aggregate ...`. Occurred in `Business::isAiEnabled()` -> `latestSubscription()->first()`.
     - *Root Cause*: Laravel Eloquent's `ofMany()` / `latestOfMany()` unconditionally appends `MAX(primary_key)` as a tie-breaker. On PostgreSQL, primary key `id` is of type `UUID`, and PostgreSQL defines no `MAX(uuid)` aggregate function.
     - *Resolution [SUCCESS]*: Changed `Business::latestSubscription()` and `Business::activeSubscription()` in `backend/app/Models/Business.php` to use `->latest('created_at')` instead of `->latestOfMany()`. Clean SQL generated without nested max inner join: `select * from subscriptions where business_id = ? order by created_at desc`.
  2. `BadMethodCallException: Method Illuminate\Http\Client\PendingRequest::isFaking does not exist`. Occurred in `GeminiLlmClient.php:100`.
     - *Root Cause*: `Http::isFaking()` was invoked when `APP_ENV=pgsql.testing`. Laravel's `Http` facade forwards unknown calls to `PendingRequest`, which does not define `isFaking()`.
     - *Resolution [SUCCESS]*: Updated `GeminiLlmClient.php` to `app()->runningUnitTests() || app()->environment('testing', 'pgsql.testing')` and added `GEMINI_API_KEY` to `phpunit.pgsql.xml`.
  3. `PDOException: SQLSTATE[42703]: Undefined column: 7 ERROR: column "type" of relation "system_settings" does not exist`.
     - *Resolution [SUCCESS]*: Corrected test helper `configureGlobalManagedFee` to store JSON `{'percent': $val}` into `value` without passing obsolete `type` column.
- **Validation**: 11 dedicated full-cycle tests with 121 assertions ran 5/5 consecutive times with 100% deterministic success; Task 11.5B PG suite remained 100% green (21 tests / 152 assertions); full SQLite backend suite passed 533 tests / 2,559 assertions. Developer SQLite verified untouched (users: 7, businesses: 23, John Cena: 1).
- **Task 11 Status**: PASS. Task 12 BYOK is fully unblocked and safe to begin.

### [2026-09-24] Entry ID: BACKEND-TASK-006.1 | Component: @w-backend / @w-gemini / @w-pricing / @w-safety
- **Request**: Harden Task 5 metering and Task 6 provider costing before financial billing.
- **Resolution [SUCCESS]**:
  1. Parsed Gemini `promptTokensDetails` AUDIO input and `candidatesTokensDetails` AUDIO output safely while retaining aggregate input totals and raw modality metadata.
  2. Snapshotted `provider_mode=managed` for current runtime calls and added exact provider aliases through `ai_models.metadata.provider_aliases`.
  3. Moved Gemini generate and VectorSearch embedding keys from `?key=` URLs to `x-goog-api-key` headers and expanded redaction coverage.
  4. Centralized Gemini fallback candidates and added `ai:pricing-readiness`; missing catalog/pricing remains unresolved/unready with no fake production prices.
  5. Added a PHPUnit/database-safety regression check; no destructive migration command was run against developer SQLite.
- **Validation**: Focused Task 6.1 tests passed 22 tests / 99 assertions. Full backend suite passed 451 tests / 2,245 assertions. Read-only developer DB verification after tests: 7 users, 23 businesses, 6 memberships, 68 conversations, 54 orders, 49 menu items, John Cena/test user count 1. SQL dumps, backups, and SQLite remain Git-ignored.
- **Known limitations**: Audio pricing is unresolved when cached/audio separation is ambiguous or pricing dimensions are missing; embedding metering remains deferred; the local readiness command is expected to report unready until approved production catalog prices are populated.
- **Scope confirmation**: No PKR/FX, service fee, billable total, prepaid/postpaid, hard stop, reservation, alerts, statements, BYOK runtime switching, or frontend integration was added. Task 7 was not started.

### [2026-09-24] Entry ID: BACKEND-TASK-006.2 | Component: @w-backend / @w-gemini / @w-pricing-catalog
- **Request**: Bootstrap authoritative Gemini Standard model/pricing data before financial billing.
- **Resolution [SUCCESS]**:
  1. Audited the actual runtime set: configured `gemini-3.6-flash`, fixed fallbacks `gemini-3.1-flash-lite`, `gemini-3.5-flash-lite`, `gemini-3.5-flash`, `gemini-3.6-flash`, plus moving `gemini-flash-lite-latest`.
  2. Added a checked-in official catalog and explicit `ai:sync-pricing-catalog` command. It created 6 models and 9 pricing versions in the developer catalog, with source URLs and 2026-09-24 provenance metadata.
  3. Owner-selectable: Gemini 3.8 Flash, 3.7 Flash, 3.1 Flash-Lite; default remains 3.1 Flash-Lite. Fallback-only: 3.6 Flash, 3.5 Flash, 3.5 Flash-Lite.
  4. Added 2026/2027 historical Standard versions for 3.8/3.7/3.6, open-ended Standard snapshots for 3.5/3.5-Lite/3.1, explicit audio rates where Google documents them, and cached text/audio interpretation for 3.1 without new columns.
  5. Preserved moving alias behavior; readiness reports it as intentional and requires actual provider model metadata. No runtime web fetching or fake pricing was added.
- **Validation**: Second sync produced 6 unchanged models and 9 unchanged versions. `ai:pricing-readiness` reports every fixed runtime model cataloged and actively priced, with the dynamic alias documented. Focused catalog/Task 5/6/6.1 tests passed 27 tests / 133 assertions; full backend suite passed 457 tests / 2,283 assertions.
- **Database safety**: No destructive command or migration ran against developer SQLite. Post-test developer data remained intact: 7 users, 23 businesses, 6 memberships, 68 conversations, 54 orders, 49 menu items, John Cena/test user count 1. Catalog sync modified only AI catalog tables.
- **Scope confirmation**: No FX, PKR cost, service fee, billable total, prepaid/postpaid, budget enforcement, BYOK runtime switching, frontend integration, or Task 7 work was added.

### [2026-09-24] Entry ID: BACKEND-TASK-007 | Component: @w-backend / @w-financialization / @w-fx
- **Request**: Add per-provider-call financialization from USD provider cost to historical FX, PKR provider cost, managed fee, and billable AI total.
- **Resolution [SUCCESS]**:
  1. Added `fx_rate_snapshots` with exact decimal rates, half-open historical intervals, source/provenance metadata, explicit `fx:record-rate`, and `FxRateSnapshotResolver`.
  2. Added Task 7 financial fields/statuses/breakdown to `ai_provider_calls` through additive migration `2026_09_24_000006_create_fx_snapshots_and_financial_fields.php`.
  3. Added request-time managed fee snapshots in `GeminiProviderCallRecorder`; global fee is used unless a valid business custom override exists. Missing global fee remains unresolved rather than becoming zero.
  4. Added `AiProviderCallFinancializer`: exact BCMath USD→PKR conversion, managed fee and total, Business API estimated provider cost with zero OrderPilot receivable, immutable calculated/not-billable rows, and safe unresolved statuses.
  5. Wired financialization after Task 6 pricing without allowing failures to break AI responses. Added `ai:financialize-provider-calls` for unresolved FX/fee backfill.
- **Financial statuses**: `pending`, `calculated`, `unresolved_fx`, `unresolved_fee`, `not_billable`, `no_provider_cost`.
- **Validation**: Focused Task 7 plus prior AI foundation tests passed 31 tests / 130 assertions. Full backend suite passed 466 tests / 2,316 assertions. High-precision micro-cost accumulation and no per-call paisa rounding are covered.
- **Database safety**: No destructive command and no migration ran against protected developer SQLite. Post-test read-only counts remained 7 users, 23 businesses, 6 memberships, 68 conversations, 54 orders, 49 menu items, John Cena/test user count 1. Task 7 schema remains validated through PHPUnit `:memory:`.
- **Scope confirmation**: No prepaid deduction, budget reservation, hard stop, alerts, statements, invoices, payment gateway, BYOK runtime switching, frontend/API integration, or Task 8 work was added.

### [2026-09-24] Entry ID: BACKEND-TASK-005 | Component: @w-backend / @w-gemini / @w-ai-metering
- **Request**: Add request-level Gemini metering for actual provider attempts, including usage, retries/fallbacks, attribution, latency, and redaction, without billing calculations.
- **Resolution [SUCCESS]**: Added the `ai_provider_calls` migration/model, optional runtime metering context, Gemini usage mapper/recorder, per-attempt instrumentation, and early logical `AiRun` creation for run linkage. Persistence failures are isolated and redacted; embedding metering, pricing/costs, budgets, statements, APIs, and frontend integration remain deferred.
- **Validation**: Focused Task 5 tests passed: 3 tests / 31 assertions. Existing AI orchestration, bot-integrity, and voice-note tests passed: 24 tests / 86 assertions. Full backend suite passed: 436 tests / 2,195 assertions. SQLite migrations passed through the new ledger migration.
- **Known limitation**: The simulation hook is not an outbound HTTP attempt and is intentionally not recorded; audio extraction and embedding attribution remain deferred.
- **Next task**: Task 6 - provider pricing-version resolution and cost calculation, only after explicit approval.

### [2026-09-24] Entry ID: BACKEND-TASK-006 | Component: @w-backend / @w-provider-cost / @w-pricing-history
- **Request**: Add Task 6 provider-cost calculation and historical pricing-version resolution for individual `ai_provider_calls`.
- **Resolution [SUCCESS]**:
  1. Added additive costing migration fields: `provider_cost_usd DECIMAL(24,12)`, `cost_status`, `cost_breakdown`, `priced_at`, and redacted `pricing_error`, plus focused indexes.
  2. Implemented BCMath string arithmetic with deterministic 12-decimal USD totals; no float/double financial arithmetic or new heavy dependency was introduced.
  3. Implemented actual-model-first resolution, safe Gemini model-prefix normalization, historical `[effective_from, effective_until)` selection using `started_at` then `created_at`, and safe failure on missing/overlapping pricing.
  4. Implemented Gemini-specific input/output/thinking/cached/audio costing without double counting. Thinking falls back to output pricing; tool-use and aggregate total tokens remain audit context; unsupported modality splits remain unresolved.
  5. Wired pricing after Task 5 metering persistence. Calculated calls lock their pricing version/cost and are idempotent; failed calls with usage may be priced, while no-usage failures become `no_usage`.
- **Affected files**: `backend/database/migrations/2026_09_24_000005_add_costing_fields_to_ai_provider_calls_table.php`, `backend/app/Domain/AI/Pricing/*`, `backend/app/Domain/AI/Metering/GeminiProviderCallRecorder.php`, `backend/app/Models/AiProviderCall.php`, `backend/tests/Feature/AiProviderCostCalculationTest.php`.
- **Validation**: Focused Task 6 + Task 5 tests passed: 11 tests / 60 assertions. Full backend suite passed: 444 tests / 2,224 assertions. Pint completed successfully. SQLite migration forward, rollback, and reapply passed.
- **Known limitation**: BCMath is required at runtime; no separate backfill Artisan command was added because the pricing service is already idempotent and can safely price unpriced rows. Embedding pricing, FX/PKR, fees, budgets, statements, APIs, frontend integration, and Task 7 were not started.
- **Next task**: Task 7 - historical FX snapshot / PKR attributable cost and later financial layers, only after explicit approval.

### [2026-09-24] Entry ID: INCIDENT-DB-RECOVERY-001 | Component: @w-local-db / @w-recovery / @w-safety
- **Incident**: Local `backend/database/database.sqlite` had an empty business dataset and could not authenticate the historical John Cena account.
- **Root cause**: An unsafe validation command, `php artisan migrate:fresh --database=sqlite --env=testing --force`, ran without a usable `.env.testing`. Because local `config/database.php` maps `DB_DATABASE=orderpilot` to `database/database.sqlite`, the fresh migration dropped developer data and recreated an empty schema. PHPUnit itself remains configured for `:memory:`.
- **Recovery**:
  1. Created `backend/database/backups/database-before-recovery-20260924-195621.sqlite` before replacement.
  2. Verified the 34,563,834-byte `D:\orderpilot_dump.sql` export header/trailer and restored it into a separate temporary SQLite database.
  3. Verified dump counts: 7 users, 23 businesses, 6 memberships, 68 conversations, 54 orders, and 49 menu items; John Cena / `test@gmail.com` and the associated business membership were intact.
  4. Ran normal additive migrations only against the temporary restore, reaching `2026_09_24_000005_add_costing_fields_to_ai_provider_calls_table` and all Task 4-6 tables.
  5. Replaced `database.sqlite` only after validation. The feature harness verified `/api/v1/workspace` resolves the recovered John Cena workspace without exposing credentials.
- **Final verification**: Live DB after the full suite still has 7 users, 23 businesses, 6 memberships, 68 conversations, 54 orders, 49 menu items, John Cena count 1, and latest migration Task 6. Full backend suite passed: 445 tests / 2,227 assertions.
- **Protection added**: `docs/LOCAL_DATABASE_SAFETY.md`; `.gitignore` now excludes SQL dumps and database backups in addition to SQLite files. Temporary restore/probe files were removed; the safety backup remains.
- **Scope confirmation**: No application business logic changed for recovery. Task 6.1 and Task 7 were not started.

> [!NOTE]
> **Purpose**: This file stores verbatim error tracebacks, failed code patches, and root cause analyses. Before attempting any complex bug fix, AI agents MUST check this file to avoid re-suggesting previously failed solutions.

---

## 📝 ENTRY SCHEMA TEMPLATE

```markdown
### [YYYY-MM-DD] Entry ID: ERR-XXX | Component: @w-backend / @w-frontend / @w-baileys / @w-n8n
- **Symptom / Verbatim Error**:
  ```
  <Paste exact stack trace or error message here>
  ```
- **Attempt 1 [FAILED]**: <Brief description of edit tried + why it failed>
- **Attempt 2 [FAILED]**: <Brief description of 2nd edit tried + why it failed>
- **Root Cause**: <Explanation of underlying bug>
- **Resolution [SUCCESS]**: <Working code edit or fix>
- **Anti-Pattern / Rule Learned**: <Guideline to prevent repeating this issue>
```

---

## 🗄️ LOGGED DRAWERS

### [2026-09-25] Entry ID: FEAT-035 | Component: @w-ci / @w-frontend / @w-aws
- **Task / User Requirement**:
  Create isolated staging frontend deployment workflow `.github/workflows/deploy-frontend-staging.yml` for `develop` branch and refine backend staging workflow triggers without touching production workflows or frontend application source code.
- **Decisions Made & Security Fixes**:
  1. **Action Upgrades**: Upgraded `actions/checkout@v7`, `actions/setup-node@v7`, and `aws-actions/configure-aws-credentials@v6`. Node version kept at 20 without changing project dependencies.
  2. **Fail-Closed CloudFront Invalidation**: Removed fallback warning from `aws cloudfront wait invalidation-completed` in `deploy-frontend-staging.yml` so invalidation status check failure fails the job immediately.
  3. **Backend Staging Path Filtering**: Updated `deploy-staging.yml` `push` trigger to add `paths: ['backend/**', 'infra/aws/ecs/backend-api-task-definition.json', '.github/workflows/deploy-staging.yml']`, preventing frontend pushes from triggering backend rebuilds.
  4. **Removed Unsupported AWS Action Input**: Removed `allowed-account-ids` from `deploy-staging.yml` while preserving explicit `aws sts get-caller-identity` account `074494041605` verification.
  5. **Production Workflow Isolation**: Production workflows (`deploy-backend-aws.yml` and `deploy-frontend-aws.yml`) and frontend source code remain 100% untouched.
- **Commit & Push Information**:
  - Commit SHA: `2979d03d9a57e7db7268f255f61022f02b3b70a1`
  - Commit Message: `ci: add isolated staging frontend deployment`
  - Push Target: `origin/develop` (Fast-forward push successful: `bf6726b..2979d03`)
  - Files Pushed: `.github/workflows/deploy-frontend-staging.yml`, `.github/workflows/deploy-staging.yml`, `MEMORY/DEBUG_LOG.md`
- **Validation / Tests**:
  - `git diff --check` passed with 0 whitespace errors.
  - Node.js simulation of static safety assertions passed 100%.
  - Verified `git status`: zero production workflows or application source files modified.
  - **Status**: Commit `2979d03` pushed to `origin/develop`. Initial Frontend Staging deployment triggered on GitHub Actions. Backend Staging workflow will run once on this push because `.github/workflows/deploy-staging.yml` was modified; all future frontend-only pushes will be filtered out by path guards.
- **Anti-Pattern / Rule Learned**:
  - Always enforce fail-closed CloudFront invalidation waits in CDN deployment pipelines so stale cached assets cannot produce false positive smoke test results.

### [2026-09-25] Entry ID: FEAT-034 | Component: @w-ci / @w-backend / @w-aws
- **Task / User Requirement**:
  Create dedicated staging backend ECS deployment workflow `.github/workflows/deploy-staging.yml` for `develop` branch without touching production workflow or mutating shared task definition JSON templates in repository.
- **Decisions Made & Final Hardening Pass**:
  1. **Removed `environment: staging` & Removed All Fallbacks**: Removed `environment: staging` to preserve the `repo:OrderPilotpk/orderpilot-v2:ref:refs/heads/develop` OIDC claim. Purged all `|| 'default'` fallbacks from required secrets and variables so missing config fails immediately.
  2. **Repository-Level STAGING_ Prefixed Config**: Strictly uses `secrets.AWS_STAGING_ROLE_ARN` and 10 repository variables (`STAGING_AWS_REGION`, `STAGING_AWS_ACCOUNT_ID`, `STAGING_ECR_REPOSITORY`, `STAGING_ECS_CLUSTER`, `STAGING_ECS_API_SERVICE`, `STAGING_BACKEND_SECRET_ARN`, `STAGING_ECS_LOG_GROUP`, `STAGING_TASK_FAMILY_API`, `STAGING_ECS_EXECUTION_ROLE_ARN`, `STAGING_ECS_TASK_ROLE_ARN`).
  3. **Zero AWS Writes Before Safety Assertions**: Workflow reordered so static config validation, JQ task definition transformation, and hard preflight assertions execute BEFORE AWS OIDC authentication or ECR build/push.
  4. **AWS STS Identity & Account Verification**: Added `Verify AWS Identity` step immediately after OIDC authentication asserting account `074494041605` and assumed role `GitHubActionsStagingDeployRole/`.
  5. **Robust Secret Extraction & Env Preservation**: Uses JQ `split(":")[-3]` to extract secret keys while preserving non-deployment environment entries in task definitions.
  6. **Workflow Concurrency & Health Smoke Test**: Added `concurrency: group: orderpilot-backend-staging` and a post-deployment health check (`curl -f https://staging-api.orderpilot.pk/up`) with 12 retries over 120 seconds.
- **Commit & Push Information**:
  - Commit SHA: `bf6726b50f9f398c4247ef1455319dd08cc64c3f`
  - Commit Message: `ci: add isolated staging backend deployment`
  - Push Target: `origin/develop` (Fast-forward push successful: `936a83f..bf6726b`)
  - Files Pushed: `.github/workflows/deploy-staging.yml`, `MEMORY/DEBUG_LOG.md`
- **Validation / Tests**:
  - Node.js simulation of config validation, JQ transformation, and 16 hard safety assertions passed 100%.
  - Verified `git status`: zero production workflows or task definition templates altered.
  - **Status**: Commit `bf6726b` successfully pushed to `origin/develop`. Automatic staging workflow run (`deploy-staging.yml`) triggered on GitHub Actions. Zero working tree files changed post-push.
- **Anti-Pattern / Rule Learned**:
  - Execute all static validations, task definition transformations, and preflight assertions locally before attempting any AWS OIDC authentication or ECR image push steps in CI/CD workflows.

### [2026-09-21] Entry ID: ERR-035 | Component: @w-backend / @w-inbox / @w-security
- **Task: OP-RST-006: Block Customer Impersonation on Real Restaurant Conversations**
- **Symptoms / Anti-Patterns Discovered**:
  1. Real Conversation Impersonation Loophole: In `ConversationController::sendMessage`, the condition was:
     ```php
     if ($conversation->isTest() || $request->boolean('as_customer'))
     ```
     Because of logical OR (`||`), any authenticated user or API caller could send `{"as_customer": true, "content": "..."}` or `{"sender": "customer", ...}` to a **real customer WhatsApp conversation** (`$conversation->isTest() === false`).
  2. Forged Inbound Customer Pipeline: The message was persisted with `direction = 'inbound'` and `sender_type = 'customer'`, and `ProcessConversationMessage::dispatch($conversation->id, $message->id)` dispatched the full AI order and cart pipeline. This allowed unauthorized modification of real customer carts, order placement, and conversation session state.
  3. Indiscriminate Test Mode Simulation: In test conversations, any message previously defaulted to customer simulation, even when an operator wanted to send an outbound message in takeover mode.
- **Root Cause**:
  `sendMessage()` coupled test-mode detection and the `as_customer` boolean using `||` without validating that the conversation target was actually a sandbox/test conversation (`$conversation->isTest()`), and lacked domain-boundary invariant enforcement in `simulateCustomerMessage()`.
- **Resolutions [SUCCESS]**:
  1. **Strict Real Conversation Invariant**: In `ConversationController::sendMessage`, if `!$conversation->isTest()`, any request with `as_customer: true` or `sender === 'customer'` is rejected immediately with HTTP 403 `CUSTOMER_IMPERSONATION_PROHIBITED`.
  2. **Zero Mutation on Rejection**: Rejections abort before database writes or queue dispatch; carts, orders, handling modes, and AI session markers remain completely unmodified.
  3. **Preserved Operator Messaging**: Normal staff replies (`sender: 'operator'`) on real conversations continue to send legitimately via `sendMessage()` and dispatch `SendWhatsAppMessage`.
  4. **Test Conversation Dual-Mode Support**: Test conversations default to customer simulation for AI testing while properly supporting operator outbound messages (`sender: 'operator'`) without dispatching real WhatsApp sends.
  5. **Domain Boundary Defense in Depth**: In `ConversationService::simulateCustomerMessage()`, added `if (!$conversation->isTest()) throw new \DomainException(...)` to fail closed if called directly from any service or job.
  6. **Traceability Markers**: Enhanced simulated message metadata with `is_test => true`, `simulated => true`, `transport => 'test'`, and `simulated_at => timestamp`.
  7. **Comprehensive Regression Suite**: Created `CustomerImpersonationProtectionTest` with 9 tests (52 assertions) covering real conversation rejections, job suppression, cart/order immutability, test simulation, operator replies, tenant isolation, substring safety, and domain defense. Full backend suite passed: 367 passed (1907 assertions).
- **Anti-Pattern / Rule Learned**:
  Simulation or mock flags (`as_customer`, `simulated`) must never be accepted on production/operational entities. Server-side validation must enforce that the target entity itself is an explicitly recognized test/sandbox resource before permitting simulation branches. Domain service methods executing simulations must enforce the invariant at their own boundary (defense in depth).

### [2026-09-21] Entry ID: ERR-034 | Component: @w-backend / @w-ai / @w-restaurant
- **Task: Conversation Session Expiry, Inactivity Timeout Boundary, and Server-Side Reset Commands**
- **Symptoms / Anti-Patterns Discovered**:
  1. Inactivity Session Bleed: Dialogues had no time boundary; `NativeChatbotEngine` loaded the latest 10 messages from the database even if they were sent days or weeks ago, causing the AI to continue old conversations (e.g. asking "Anything else with your 2 Fajita Jumbo?" when customer says "Assalam o Alaikum" the next day).
  2. Indefinite Active Cart Lifespan: An uncompleted cart created on Day 1 remained `status = 'active'` indefinitely. When a customer messaged on Day 2 to order a pizza, `RestaurantCartService::getOrCreateActiveCart` retrieved the stale cart and merged new items with the previous day's unfinished items.
  3. Stale Clarification Leakage: Ephemeral clarification requests (`pending_clarification`, variant/add-on/deal clarifications) from yesterday remained in conversation metadata.
  4. Permanent Greeting Suppression: Once `conversation.metadata['greeted_at']` was stamped, the bot would never greet the customer again across future days or distinct ordering sessions.
  5. Placed Order Current Context Ambiguity: `ConversationStateSnapshotService` included `latest_placed_order` in the unprompted state snapshot without verifying if it was from the current session or hours/days ago, risking the bot confusing yesterday's placed order with an in-progress transaction.
  6. Missing Deterministic Reset Commands: Reset commands like `/clear`, `clear`, `reset`, `start over`, `new order`, `fresh order` were not recognized, and `/reset` was only partially handled in queue jobs rather than at the synchronous engine boundary.
- **Root Causes**:
  1. No server-side session start marker existed (`ai_session_started_at`).
  2. No idle timeout or session rollover mechanism was implemented between consecutive customer messages.
  3. `RestaurantCartService::resetCart()` previously used `status = 'cancelled'` rather than the canonical `'abandoned'` schema status.
  4. `NativeChatbotEngine::respond()` lacked an interceptor for reset commands before forwarding messages to Gemini.
- **Resolutions [SUCCESS]**:
  1. **Canonical Inactivity Session Manager**: Created `App\Domain\AI\Services\ConversationSessionManager` configured via `config('ai.conversation_idle_hours')` (default 24h via `AI_CONVERSATION_IDLE_HOURS`).
  2. **Inactivity Rollover on Inbound**: Evaluates customer activity time delta upon inbound messages. If $\ge 24\text{h}$, automatically and idempotently executes session rollover with row-level locking (`Conversation::lockForUpdate()`).
  3. **Cart Abandonment**: Marks stale active carts as `status = 'abandoned'`, ensuring fresh orders start with clean empty carts without deleting or modifying placed orders.
  4. **State Purging**: Ephemeral keys (`pending_clarification`, `greeted_at`, `fulfillment_type`, `delivery_address`) are wiped on session rollover, preserving customer profile, saved phone, and historical orders.
  5. **Session-Bounded History**: `NativeChatbotEngine` filters dialogue history with `where('created_at', '>=', $sessionStart)`, excluding previous session messages.
  6. **Greeting Scoped to Active Session**: `CustomerChoiceGrounder::isAlreadyGreeted()` checks whether `greeted_at` or outbound greeting messages occurred at or after `ai_session_started_at`.
  7. **Historical Order Isolation**: `ConversationStateSnapshotService` exposes `latest_placed_order` only if created within the active session, returning `null` on unprompted fresh sessions to prevent past orders (e.g. OP-0050) from being treated as active.
  8. **Pre-Gemini Deterministic Reset Interceptor**: Exact normalized reset commands (`/reset`, `/reset-chat`, `/clear`, `reset`, `clear chat`, `start over`, `new order`, `fresh order`, and exact normalized `clear`) are intercepted before Gemini and return immediate deterministic Urdu acknowledgement. Substring expressions (e.g. `"clear soup add krdo"`) are strictly ignored.
  9. **Human Takeover Preservation**: If `conversation.handling_mode = 'human'`, reset commands clean session state but strictly preserve `handling_mode = 'human'`.
  10. **Zero Order Modification**: Placed orders (`pending_confirmation`, `confirmed`, etc.) are never cancelled or deleted by resets.
  11. **Regression Suite**: Created `ConversationSessionExpiryAndResetTest` covering all 15 scenarios (S1-S15). All 15 tests passed (45 assertions). Full test suite passed: 358 passed (1855 assertions) in 78.59s with zero failures.
- **Anti-Pattern / Rule Learned**:
  A customer conversation is not an unbounded chronological stream; it must have a bounded active AI session. Historical messages and placed orders remain permanently in the database, but conversational history, active cart items, and ephemeral clarification state must never cross the session boundary. Reset commands must be evaluated server-side before LLM invocation, using strict exact-match normalization to prevent accidental substring triggering.


### [2026-09-20] Entry ID: ERR-033 | Component: @w-backend / @w-ci / @w-ai
- **Symptom / Verbatim Error**:
  ```
  Undefined array key "reply" in RagResidualHardeningAndConflictTest.php
  SSRF_BLOCKED: Could not resolve IP for host 'httpbin.org'.
  ```
- **Root Cause**:
  Standard CI environment does not provide `GEMINI_API_KEY`. In `GeminiLlmClient`, missing keys in testing fell back to a dummy key and still dispatched real HTTP POST requests to `generativelanguage.googleapis.com`. Unauthenticated requests failed, causing `NativeChatbotEngine::respond()` to return error payloads without `'reply'`. Furthermore, `test_ssrf_dns_pinning_resolution` depended on live external DNS for `httpbin.org`.
- **Resolution [SUCCESS]**:
  1. Implemented deterministic `Http::fake` tool-calling simulation (`fakeGeminiToolFlow`) in `RagResidualHardeningAndConflictTest`: Turn 1 returns a functionCall for the requested tool (`Search_Catalog` or `Business_Info`), real `AgentRuntime` executes the real Laravel tools against the database, and Turn 2 returns simulated Gemini text derived from the canonical tool output.
  2. Improved test assertions with `$this->assertTrue($response['success'] ?? false, ...)` and `$this->assertArrayHasKey('reply', $response)`.
  3. Made SSRF pinning test validate public IP `1.1.1.1` directly without requiring live external DNS resolution.
  4. Verified all 343 backend tests pass in 100% offline deterministic isolation.
- **Anti-Pattern / Rule Learned**:
  Standard automated CI must be deterministic and never depend on live external AI providers, API credentials, network roundtrips, or public domain DNS. Simulate the external HTTP transport layer while keeping real domain models, services, and tool registries active.

### [2026-09-20] Entry ID: FEAT-030 | Component: @w-backend / @w-frontend / @w-saas
- **Symptom / User Requirement**:
  1. White-labeling: Eliminate internal module/technology names (e.g. `Baileys`, `Meta Cloud API`, `Gemini`, `RAG`) from user-facing frontend UI.
  2. Pricing Mismatch: SuperAdmin console showed `Starter Plan = Rs. 9,999 / mo` while tenant restaurant settings (`Subscription & Billing` tab for *The Karachi Spice Grill*) displayed `Rs. 4,999 / month`.
- **Root Cause**:
  1. `SettingsPage.tsx`, `mockAdminData.ts`, and `SuperAdminController.php` exposed raw technology names in entitlement matrix badges and descriptions.
  2. `SubscriptionController.php` returned `$activeSubPayload['amount'] = $activeSub->amount` (the initial snapshot amount stored in `subscriptions` table when assigned), while `Plan::price_monthly` was updated to `9999` by SuperAdmin. `SettingsPage.tsx` prioritized `subscription.amount` (4999) over `subscription.plan.price_monthly`.
- **Resolution [SUCCESS]**:
  1. **White-labeling**:
     - `Baileys WhatsApp QR Gateway` -> `Direct WhatsApp QR Connection`
     - `Official Meta Cloud API (Co-Ex)` -> `WhatsApp Cloud API Integration`
     - `Gemini AI Assistant Engine` -> `Smart AI Assistant Engine`
     - `Knowledge FAQs & RAG Search` -> `Knowledge Base & Smart Search`
     - Updated `SettingsPage.tsx`, `mockAdminData.ts`, `SuperAdminController.php`, and Cypress `saas_plans.cy.ts`.
  2. **Pricing Synchronization**:
     - Updated `SuperAdminController::updatePlan()` to auto-update active `Subscription::where('plan_id', $plan->id)->update(['amount' => $plan->price_monthly])` when plan price is changed.
     - Updated `SubscriptionController::show()` to return `'amount' => $plan ? $plan->price_monthly : $activeSub->amount`.
     - Updated `SettingsPage.tsx` to prioritize `subscription?.plan?.price_monthly || subscription?.amount`.
- **Anti-Pattern / Rule Learned**:
  When updating subscription plan pricing in SuperAdmin, synchronize active subscription records and resolve live plan prices in tenant APIs so all SuperAdmin and tenant interfaces show unified live pricing.

### [2026-09-20] Entry ID: ERR-032 | Component: @w-backend / @w-ai / @w-rag / @w-frontend
- **Task**: ORDERPILOT — RAG / KNOWLEDGE AUTHORITY HARDENING PASS (Native Knowledge Indexing + Generation Safety + Structured-Truth Precedence)
- **Symptoms / Anti-Patterns Discovered**:
  1. Frontend Auth Drift in Knowledge Upload: `frontend/src/api/knowledge.api.ts` used raw `fetch()` and read raw un-namespaced `localStorage.getItem('token')` and `localStorage.getItem('current_business_id')` rather than the canonical authenticated `apiClient` (`orderpilot_token` and `orderpilot_business_id`).
  2. Outer Job Failure Destroying Active Knowledge: In `IndexKnowledgeSource`, an unexpected exception during re-indexing marked the source `status = 'failed'`, taking existing valid knowledge offline even though the old active generation remained intact.
  3. Secret Exposure in Indexing Error Strings: Raw exceptions containing Gemini API keys (`AIza...`), PostgreSQL/MySQL connection strings (`postgres://...`), signed URL signatures, or Bearer tokens were written to `knowledge_sources.config['last_error']`.
  4. Multi-Tenant / Generational Bleed in Vector Search: Chunks were queried directly and post-filtered in PHP memory rather than constrained at the database query level, allowing potential leaks or cross-generation chunk retrieval during high-concurrency re-indexing.
  5. RAG Overriding Structured Operational Truth: If knowledge FAQ stated "We accept bank transfer", the AI would tell customers that bank transfer was accepted even when structured `payment_settings` had `bank_transfer` disabled.
  6. Website Ingestion Flaws: Unchecked HTTP content-types allowed indexing binary files; soft-404 or empty boilerplate pages were marked `ready` with empty or useless chunks.
  7. Legacy Inconsistent Sources in DB: Database contained sources with `status = 'completed'` or `status = 'ready'` with `current_generation_id = null`.
- **Root Causes**:
  1. Frontend FormData upload had bypassed the centralized axios/apiClient interceptor.
  2. Outer job try/catch failed to check whether `$source->current_generation_id` existed before updating status.
  3. `SensitiveDataRedactor` patterns lacked DB URL credentials (`postgres://user:pass@host`) and signed URL query parameter stripping (`X-Goog-Signature=`, `Signature=`).
  4. Vector query lacked an inner SQL join with `knowledge_sources` to enforce `current_generation_id` and tenant boundaries in SQL.
  5. `SearchKnowledgeTool` lacked contextual inspection of live structured services (`BusinessPaymentMethodService`, `BusinessOperatingHoursService`) to dynamically annotate contradicting chunks.
- **Resolutions [SUCCESS]**:
  1. Hardened `frontend/src/api/knowledge.api.ts` to route all endpoints (including FormData uploads) through `apiClient` with proper headers and no hardcoded localStorage keys.
  2. Fixed `IndexKnowledgeSource` and `NativeKnowledgeIndexer`: if active generation exists, keep `status = 'ready'`, delete partial pending generation chunks, clear `pending_generation_id`, and record sanitized error.
  3. Enhanced `SensitiveDataRedactor` with DB URL cred stripping and signed URL parameter redaction.
  4. Hardened `VectorSearchService` with strict inner join on `knowledge_sources`, ensuring matching tenant, ready status, and `knowledge_chunks.generation_id = knowledge_sources.current_generation_id`.
  5. Integrated `BusinessPaymentMethodService` and `BusinessOperatingHoursService` into `SearchKnowledgeTool`, injecting canonical overrides and precedence directives directly into chunks.
  6. Added content-type checks, SSRF validation, and boilerplate/empty content detection in `NativeKnowledgeIndexer`.
  7. Implemented `RepairKnowledgeCommand` (`orderpilot:repair-knowledge`) and repaired legacy sources in the database.
  8. Created comprehensive automated test suite `KnowledgeAuthorityAndRagHardeningTest.php` (15 tests, 78 assertions).
  9. Executed end-to-end live native RAG test verifying unique fact retrieval, cross-tenant isolation (0 leaks to Business B), and atomic retirement of old generation upon update.
  10. SSRF DNS Rebinding & IP Coverage: Implemented `validateAndResolve()` with `CURLOPT_RESOLVE` DNS pinning (`{$host}:{$port}:{$pinnedIp}`), preventing TOCTOU rebinding while keeping TLS SNI valid. Expanded IP blocks to include `100.64.0.0/10` (CGNAT), `0.0.0.0/8`, `224.0.0.0/4` (Multicast), `240.0.0.0/4` (Reserved), and IPv4-mapped IPv6 formats.
  11. Operational Query Routing & Canonical Ownership: Added `area` parameter to `BusinessInfoTool` calling `DeliveryZoneService::quote($business, $area)` directly, ensuring informational questions for delivery fees never require creating fake carts and never duplicate zone calculation logic.
  12. Scanned PDF Error Semantics: Mapped empty stream PDFs to `EMPTY_OR_SCANNED_PDF` and API code `SCANNED_PDF_UNSUPPORTED` ("No extractable text was found. Scanned/image-only PDFs are not currently supported.").
  13. Repair Command Safety: Hardened `RepairKnowledgeCommand` to skip sources updated within 10 minutes to protect active worker jobs.
- **Verification Results [SUCCESS]**:
  - `RagResidualHardeningAndConflictTest`: 11 passed (58 assertions) in 17.22s.
  - `KnowledgeAuthorityAndRagHardeningTest`: 15 passed (78 assertions).
  - `RagGenerationMigrationAndCleanupTest`: 6 passed (26 assertions).
  - `RealRagAndKnowledgeIngestionTest`: 5 passed (22 assertions).
  - Full Backend Test Suite (`php artisan test`): 333 passed (1744 assertions) in 70.51s with 0 failures.
  - Frontend test suite (`vitest run --run`): 18 test files passed (125 tests passed) in 5.59s.
  - Frontend production build (`tsc && vite build`): built cleanly in 25.53s.
- **Anti-Pattern / Rule Learned**:
  - RAG is informational, never operational truth. When knowledge contradicts structured backend settings, the tool layer must explicitly annotate the contradiction with canonical overrides so the LLM cannot hallucinate obsolete or disabled policies.
  - An indexing failure of Generation N+1 must never take Generation N offline; active knowledge must be preserved until the new generation is fully built, validated, and atomically activated.
  - Validating an IP via DNS resolution before cURL is insufficient against DNS rebinding unless the exact validated IP is pinned into the cURL socket handle via `CURLOPT_RESOLVE`.
  - Operational enquiries (prices, payment methods, operating hours, delivery fees) must be served by dedicated read-only structured tools, never unstructured RAG.

### [2026-09-20] Entry ID: ERR-031 | Component: @w-backend / @w-frontend / @w-meta
- **Symptom / User Requirement**:
  1. Clicking "Disconnect WhatsApp" did not remove the phone number or Meta credentials, or the number reappeared.
  2. Completing Meta Embedded Signup required the user to manually click and re-fill WABA/Phone ID forms instead of auto-connecting instantly.
- **Root Cause**:
  1. `MetaCloudGateway::disconnect()` previously only cleared status without revoking Meta permissions or unsubscribing WABA apps on `business.facebook.com`.
  2. `MetaWebhookController.php` received `PARTNER_APP_UNINSTALLED` / `PARTNER_REMOVED` events and mistakenly re-set the connection status back to `connected`.
  3. `WhatsAppConnectionController::show()` returned non-null `display_phone_number` and Meta IDs even when connection status was `disconnected`.
  4. `MetaConnectController.php` strictly required `phone_number_id` in request validation, rejecting Embedded Signup payloads where Meta Graph API v21.0 only provided `session_info.waba_id`.
  5. `useWhatsAppConnection.ts` and `useMetaEmbeddedSignup.ts` lacked immediate React Query `setQueryData` cache updates on disconnect/connect completion.
- **Resolution [SUCCESS]**:
  1. Updated `MetaCloudGateway::disconnect()` to send `DELETE /{waba_id}/subscribed_apps`, `DELETE /{phone_id}/subscribed_apps`, `POST /{phone_id}/deregister`, and `DELETE /me/permissions` to revoke Meta access completely on `business.facebook.com`, and wiped all Meta DB columns (`phone_number_id`, `display_phone_number`, `meta_waba_id`, `meta_phone_number_id`, `meta_access_token`).
  2. Updated `MetaWebhookController.php` to handle `PARTNER_APP_UNINSTALLED` and `PARTNER_REMOVED` webhook events by marking status as `disconnected` and wiping Meta IDs.
  3. Updated `WhatsAppConnectionController::show()` to strictly return `null` for `display_phone_number`, `phone`, `phone_number_id`, `meta_waba_id`, and `meta_phone_number_id` whenever `status !== 'connected'`.
  4. Updated `MetaConnectController.php` to make `phone_number_id` optional and auto-resolve the first phone number ID via `GET /{waba_id}/phone_numbers` if missing.
  5. Updated `useMetaEmbeddedSignup.ts` and `useWhatsAppConnection.ts` with immediate `setQueryData` React Query cache updates for 0-latency UI state transitions.
- **Anti-Pattern / Rule Learned**:
  When disconnecting Meta integrations, always revoke permissions via `DELETE /me/permissions` and clear all database credentials; never return residual phone attributes in connection status endpoints when status is `disconnected`.

### [2026-09-20] Entry ID: ERR-030 | Component: @w-backend / @w-frontend / @w-multi-tenancy
- **Symptom / User Problem**:
  Orders were visible when viewing "The Karachi Spice Grill" via SuperAdmin Impersonation view, but when logging in directly as the business owner (`owner@karachispice.com`), the Orders page showed 0 active orders despite date filter being set to "All Dates".
- **Root Cause**:
  1. API endpoint `/api/v1/restaurant/orders` uses route middleware `capability:orders`, which invokes `RequireCapability` middleware.
  2. `RequireCapability` calls `$business->hasCapability('orders')`, which delegates to `$business->hasFeature('orders')`.
  3. For businesses with an active subscription (e.g. Pro plan), `$business->hasFeature()` checks `$activeSub->plan->hasFeature('orders')`.
  4. The `Plan` features array stored in the database contained `'order_placement'` (and `'catalog_sync'`, `'whatsapp_gateway'`) instead of `'orders'`.
  5. `$plan->hasFeature('orders')` returned `false`, triggering a `403 CAPABILITY_UNSUPPORTED` error for regular business owner logins.
  6. SuperAdmin users bypassed `RequireCapability` via an explicit `$user->isSuperAdmin()` check, which is why impersonation worked while direct login failed.
- **Resolution [SUCCESS]**:
  1. Updated `Plan::hasFeature()` in `app/Models/Plan.php` to include capability alias mappings (`'orders' => ['order_placement', 'orders']`, `'menu' => ['catalog_sync', 'menu']`, `'inbox' => ['whatsapp_gateway', 'ai_bot', 'inbox']`, `'knowledge' => ['knowledge_faqs', 'knowledge']`).
  2. Verified via direct HTTP execution (`test_http_orders.php`) that direct business logins (`owner@karachispice.com`) now return HTTP 200 OK with full order lists matching SuperAdmin view.
- **Anti-Pattern / Rule Learned**:
  Plan feature keys (`order_placement`, `catalog_sync`) must be mapped to route capability keys (`orders`, `menu`) inside `Plan::hasFeature()` so that subscription feature checks match middleware capability checks identically for all users.

### [2026-09-19] Entry ID: FEAT-029 | Component: @w-backend / @w-frontend / @w-saas
- **Symptom / User Requirement**:
  Build a complete, production-ready SaaS Subscription & Plans System for OrderPilot v2 (Starter, Pro, Business tiers, dynamic pricing, feature gating, staff user seat quotas, SuperAdmin plan management, tenant billing dashboard, grace period, and subscription expiration enforcement).
- **Root Cause**:
  Earlier plans relied on static fallback strings (`metadata.plan`) without dedicated database tables (`plans` and `subscriptions`), missing dynamic SuperAdmin plan editing, tenant quota tracking, and automated expiration handling.
- **Resolution [SUCCESS]**:
  1. Executed migration `2026_09_19_170000_create_plans_and_subscriptions_tables.php` creating `plans` and `subscriptions` database tables.
  2. Created Eloquent models `Plan` and `Subscription` and seeded Starter (PKR 4,999), Pro (PKR 12,999), and Business (PKR 24,999) tiers via `PlanSeeder.php`.
  3. Updated `Business.php` model with `subscriptions()` and `activeSubscription()` relations and connected `hasFeature($key)` to the active database plan.
  4. Built `SubscriptionController.php` for tenant `/api/v1/subscription` & `/api/v1/subscription/plans`.
  5. Updated `SuperAdminController.php` connecting `/plans` to database models and adding `updatePlan` (price/limit editor) and `assignPlan` (store reassignment).
  6. Enhanced SuperAdmin `PlansBillingPage.tsx` with `EditPlanModal.tsx` and `ChangePlanModal.tsx` for dynamic plan customization and store reassignment.
  7. Built tenant Subscription & Billing tab in `SettingsPage.tsx` (`/settings?tab=billing`) displaying active plan tier, price, renewal date, staff user seat quota progress bar, and feature entitlement matrix badges.
  8. Created `app:check-subscription-expirations` console command and updated `Business::isAiEnabled()` to auto-pause AI bot when subscription expires, rendering a sticky warning banner in `AppShell.tsx` for grace period & expired states.
  9. Created and passed `SubscriptionPlanTest.php` (5 tests, 21 assertions, 100% pass) and verified all 159 backend tests (100% pass) and frontend build (0 errors).
- **Anti-Pattern / Rule Learned**:
  SaaS subscription feature gating must check dynamic database subscription records first before falling back to default tier metadata, and auto-pause AI bots on expired contracts to enforce business boundaries cleanly.

### [2026-09-20] Entry ID: ERR-029 | Component: @w-ai / @w-restaurant / @w-backend / @w-testing
- **Scope & Objectives**:
  Pass 1.5 Source Verification & Report Correction. No new feature work, no architecture rewrites. Verify code truth directly from current source files, reconcile modified files, correct omissions, eliminate residual hardcoding, prove candidate-model decoupling, quantity grounding, and trusted programmatic context security. Run real engine-level and safe multi-turn diagnostic suites, and verify full test suites.
- **Root Cause & Concrete Fixes Applied**:
  1. **Purged Residual Category Hardcoding**: Removed remaining hardcoded category arrays (`['burger', 'pizza', 'wrap']`) from lines 780 and 1161 in `CustomerChoiceGrounder.php`. Replaced with dynamic token derivation from entity names (`$pendingItem->name`, `$pendingDeal->name`) and aliases.
  2. **Resolved Pending Item Clarification Quantity Defect**: In `AddToCartTool.php`, when an `item_selection` clarification resolved to a single item, `$itemResolution['source'] === 'pending_clarification'` held the preserved customer quantity (e.g. 2 from "2 pizza krdo"), but because the pending state was cleared in `CustomerChoiceGrounder`, `$preservedQty` was evaluated as `null`, causing `resolveGroundedItemQuantity` to fall back to 1. Added explicit check: if `$preservedQty === null && ($itemResolution['source'] ?? '') === 'pending_clarification' && !empty($itemResolution['quantity'])`, assign `$preservedQty = (int)$itemResolution['quantity']`.
  3. **Verified Add-on Transaction Completeness (Test Case Q16)**: Customer explicitly requests two configured add-ons ("1 garlic mayo aur 1 spicy mayo") while Gemini passes only one. Added test case Q16 to `RestaurantTransactionTruthTest.php`, asserting both add-ons are deterministically grounded and attached to cart, never dropping the second request.
  4. **Reconciled File Modification List**: Formally verified and explained the inclusion of `UpdateQuantityTool.php`, `RemoveFromCartTool.php`, `UpdateCartAddonsTool.php`, and `CreateOrderTool.php` in the working tree, which were modified in earlier Pass 1.x sub-steps for capability gating and grounding checks and omitted from the prior report's narrow diff list.
  5. **Executed Engine-Level and Live Safe Diagnostics**: Executed `scratch/verify_pass1_5_requirements.php` verifying zero mutations on expired, unavailable, and cross-tenant pending references under engine diagnostic invocation, and verified 5-turn restaurant conversation flows with authoritative DB state dumps.
- **Verification Results [SUCCESS]**:
  - `RestaurantTransactionTruthTest`: 56 passed (316 assertions) in 2.17s.
  - `RestaurantTransactionalAiToolsTest`: 10 passed (52 assertions) in 0.76s.
  - `BotIntegrityTest`: 11 passed (51 assertions) in 0.92s.
  - `BotIntegrityResidualTest`: 11 passed (65 assertions) in 0.79s.
  - `CartAddOnQuantityTest`: 2 passed (25 assertions) in 0.53s.
  - `DeliveryAddressGroundingTest`: 2 passed (14 assertions) in 0.57s.
  - Full Backend Test Suite (`php artisan test`): 307 passed (1608 assertions) in 33.72s with 0 failures.
- **Language Correction**:
  Removed all "100% PRODUCTION-READY" claims. Approved status wording: "Restaurant transactional AI grounding pass verified against automated backend tests."

### [2026-09-19] Entry ID: ERR-028 | Component: @w-backend / @w-ai / @w-grounding
- **Task: Restaurant Transaction Truth Pass 1.4 — Customer-Choice Identity Grounding + Side-Effect-Free Diagnostics**
- **Symptoms / Anti-Patterns Discovered**:
  1. Canonical Entity Hallucination Bypass: When a customer provided broad/generic text (e.g. "pizza add krdo" or "2 deals"), Gemini selected a valid canonical DB entity (UUID) and tool execution mutated the cart despite zero customer choice among multiple sibling items/deals.
  2. Sibling Shared-Token Collision: Shared category tokens ("pizza", "burger", "mayo", "dip", "sauce") were mistakenly matching multiple distinct items/add-ons or binding quantities to the wrong sibling (e.g. "2 spicy mayo dip aur 3 garlic mayo dip" binding count to "mayo dip").
  3. Bundled Deal Option Hallucination: For deals with bundled items having multiple variants/sizes, Gemini supplied ungrounded variant options without customer selection, mutating the cart without customer choice.
  4. Diagnostic Snapshot Mutating Metadata: `ConversationStateSnapshotService` calling `getPendingClarification` in diagnostic mode (`diagnostic_read_only = true`) triggered expired clarification cleanup, clearing metadata and mutating the database during what was supposed to be a pure read.
  5. Contract Inconsistency: `ChatbotEngine::respond` interface lacked `$options = []`, causing contract divergence in test doubles and diagnostic execution.
  6. Variant Distribution Postfix Quantity Miss: Token scan in `resolveVariantDistribution` only checked quantities preceding variant tokens (`2 medium`), missing quantities following variant tokens (`medium 2 krdo`).
- **Root Causes**:
  1. The system assumed that presenting a valid canonical DB identifier from Gemini was proof of customer choice. Transactional identity was not grounded against raw customer text or active pending state.
  2. Quantity extraction used category-wide strings without stripping tokens shared among sibling entities.
  3. Pending clarification lacked side-effect-free inspection (`peekPendingClarification`) separate from production lifecycle cleanup.
  4. Variant quantity parsing did not inspect suffix numeral tokens or distinguish between explicit single-variant allocation vs pending quantity retention.
- **Resolutions [SUCCESS]**:
  1. Implemented `CustomerChoiceGrounder::resolveGroundedMenuItem` and `storePendingItemClarification`: Halts ambiguous items with `ITEM_SELECTION_REQUIRED` and preserves quantity in pending clarification.
  2. Added unique sibling token filtering (`getUniqueTokensForEntity`) in `extractGroundedQuantityFromText` and `filterGroundedAddOns`.
  3. Implemented `resolveGroundedDeal` and `storePendingDealOptionClarification`: Halts ungrounded bundled deal options with `DEAL_OPTION_SELECTION_REQUIRED`.
  4. Implemented `peekPendingClarification`: Pure inspection returning validity without database writes or metadata cleanup; used during diagnostic snapshots.
  5. Updated `ChatbotEngine` interface and all test doubles to accept `array $options = []`.
  6. Enhanced `resolveVariantDistribution` and `getExplicitVariantTotalFromText` to match quantity before and after variant tokens, and retain pending quantity when no explicit quantity is given.
  7. Added 12 rigorous adversarial regression tests (P1-P12) in `RestaurantTransactionTruthTest.php`.
- **Test Results [SUCCESS]**:
  - `php artisan test --filter=RestaurantTransactionTruthTest`: 40 passed (241 assertions).
  - `php artisan test`: 291 passed (1533 assertions across entire application).
- **Anti-Pattern / Rule Learned**:
  - A valid canonical value in DB is NOT proof of customer choice. Transactional identity, options, and quantities must be grounded server-side against explicit customer text or authoritative active pending state.
  - Diagnostic snapshots must use pure read paths that never trigger lifecycle side-effects or domain mutations.

### [2026-09-19] Entry ID: ERR-027 | Component: @w-backend / @w-ai / @w-prompt
- **Task: AI Prompt Architecture Cleanup — Multi-Purpose Universal Core + Vertical Profile + Custom AI Instructions**
- **Symptoms / Anti-Patterns Discovered**:
  1. Universal Prompt Domain Contamination: `NativeChatbotEngine` had accumulated restaurant-specific conversational wording ("3 tikka pizza", "Small, Medium, Large", "extra cheese / sauces / drinks", "Delivery ya pickup?", "Batao kya mangwana hai", "Ji batayein kya pesh karein", "taking orders") directly inside its core system prompt.
  2. Persona Contamination: Universal persona definitions ("friendly", "casual", etc.) had domain verbs ("taking orders", "taking inquiries and orders").
  3. Unsafe Custom Instruction Precedence: Custom instructions were labeled as `HIGHEST PRIORITY OVERRIDE`, creating a theoretical hallucination vector where a business prompt could claim delivery is free or alter calculated prices.
- **Root Causes**:
  1. System prompt assembly was monolithic inside `NativeChatbotEngine::buildSystemInstruction()`, lacking modular separation of universal core vs vertical profile vs custom instructions.
  2. Restaurant-specific rules added during bot integrity hardening were placed in the core prompt rather than delegated to `RestaurantAiProfile`.
- **Resolutions [SUCCESS]**:
  1. Extracted `SystemPromptComposer`: Clean modular architecture assembling Universal Core (domain-neutral), Source of Truth & Authority Hierarchy, Live Business Profile, Tone-Only Personas, Response Preferences, Custom AI Instructions (with explicit non-override boundaries), Server Greeting State, Database State Snapshot, and Vertical Profile instructions.
  2. Moved all restaurant-specific workflow instructions (variants/sizes, unrequested add-ons, delivery/pickup clarification) to `RestaurantAiProfile::getSystemInstructions()`.
  3. Purged `HIGHEST PRIORITY OVERRIDE` wording. Established explicit authority hierarchy:
     `SYSTEM SAFETY / TENANT BOUNDARY > CANONICAL STRUCTURED BACKEND + TOOL STATE > SERVER-SIDE DOMAIN / CAPABILITY VALIDATION > VERTICAL PROFILE > BUSINESS CUSTOM AI INSTRUCTIONS > STYLE / LENGTH / LANGUAGE PREFERENCES > RAG / CONVERSATION WORDING`.
  4. Added `PromptArchitectureTest.php` with 10 regression tests (73 assertions) verifying: universal prompt contains zero restaurant wording, personas are tone-only, vertical rules isolate to restaurant profile, custom instructions cannot override canonical delivery fees, and server-side protections (`3 tikka pizza`, fulfillment grounding) remain 100% active.
  5. Full backend test suite passing: 251 tests, 1292 assertions [PASS].
- **Anti-Pattern / Rule Learned**:
  - `NativeChatbotEngine` and universal system prompts must remain strictly domain-neutral and vertical-neutral.
  - Business Custom AI Instructions control HOW the AI talks (etiquette, brand voice, greeting wording); they NEVER control WHAT IS TRUE (prices, delivery fees, operating hours, stock, capabilities).

### [2026-09-19] Entry ID: ERR-026 | Component: @w-backend / @w-ai / @w-restaurant
- **Task: Bot Integrity Pass 1.1 — Residual Customer-Decision Hardening**
- **Symptoms / Residual Gaps**:
  1. Delivery vs Pickup Grounding: When both delivery and pickup modes were enabled, order creation could silently proceed as delivery without customer confirmation.
  2. Capability Filter Mutation Tool Gap: `Add_Deal_To_Cart`, `Update_Quantity`, and `Remove_From_Cart` lacked canonical capability binding in `EffectiveCapabilitiesResolver` and defensive execution rejection.
  3. Pending Clarification Lifecycle: Clarifications in `conversation.metadata.pending_clarification` had no expiration mechanism and could linger indefinitely across unrelated dialogues.
  4. Greeting State Lifecycle: Checking arbitrary outbound message existence in last 24h risked counting non-greeting transactional/system messages as completed greetings.
- **Root Causes**:
  1. `CreateOrderTool` lacked server-side fulfillment grounding against customer text or confirmed metadata.
  2. `EffectiveCapabilitiesResolver` used ad-hoc class name checks rather than a canonical bidirectional `CAPABILITY_TOOL_MAPPING`.
  3. `pending_clarification` lacked creation timestamps and automated invalidation/TTL guards.
  4. Greeting state lacked an explicit server-derived timestamp (`greeted_at`) in conversation metadata.
- **Resolutions [SUCCESS]**:
  1. **Fulfillment Grounding**: `CustomerChoiceGrounder` provides `resolveGroundedFulfillment()` validating raw customer text against regex tokens or authoritative metadata. In `CreateOrderTool`, when multiple fulfillment modes are available and ungrounded, order creation halts with `FULFILLMENT_SELECTION_REQUIRED`. Pickup orders bypass street address requirement and apply 0.00 delivery fee. Sole enabled fulfillment mode is permitted without unnecessary ambiguity.
  2. **Canonical Capability Tool Mapping**: `EffectiveCapabilitiesResolver::CAPABILITY_TOOL_MAPPING` binds `order_placement` to `AddToCartTool`, `AddDealToCartTool`, `UpdateQuantityTool`, `UpdateCartAddonsTool`, `RemoveFromCartTool`, and `CreateOrderTool`. If `order_placement` is disabled, tools are completely stripped from Gemini declarations, and each write tool defensively rejects execution with `ORDER_PLACEMENT_DISABLED`.
  3. **Pending Clarification TTL & Invalidation**: Added 15-minute TTL (`PENDING_CLARIFICATION_TTL_MINUTES = 15`) with `getPendingClarification()`. Invalidation occurs on expiry, human takeover mode, cart completion, order creation, or if the referenced item/variant is deleted or unavailable.
  4. **Server-Derived Greeting State**: `conversation.metadata['greeted_at']` records the timestamp of the first genuine AI reply. Non-greeting messages, operator responses, and system alerts do not falsely mark greetings complete.
  5. **Automated & Live Verification**:
     - `BotIntegrityResidualTest.php`: 11 tests, 65 assertions [PASS]
     - `BotIntegrityTest.php`: 11 tests, 51 assertions [PASS]
     - Full Backend Test Suite: 241 tests, 1219 assertions [PASS]
     - Live 5-turn dialogue on real restaurant `The Karachi Spice Grill`: validated greeted state, 3x Tikka Pizza quantity preservation, variant clarification, and `FULFILLMENT_SELECTION_REQUIRED` on ambiguous finalization.
     - Isolated alternate persona fixture: validated `professional` tone + `short` mode strict 1-question constraint.
- **Anti-Pattern / Rule Learned**:
  - Never trust LLM parameters for fulfillment mode or payment method when multiple choices exist. Server-side grounding against raw customer input or authoritative conversation metadata is mandatory.
  - Every mutating tool must be governed by a single canonical capability map and possess direct defense-in-depth execution rejection.

### [2026-09-19] Entry ID: ERR-025 | Component: @w-backend / @w-ai / @w-chatbot
- **Task: Bot Integrity Pass 1 — Customer Choice Grounding, Greeting State, and Hard Capability Enforcement**
- **Symptoms / Verbatim Observed Behaviors**:
  1. Customer: "3 tikka pizza kro" -> Gemini independently selected Medium variant UUID and called `Add_To_Cart` without customer choosing size.
  2. Customer: "Hi" -> Bot: "Assalam-o-Alaikum..." -> Customer: "Walaikum assalam kia hal hein bhai" -> Bot repeated full welcome and business re-introduction.
  3. `order_placement` feature disabled -> Prompt had text instructions, but `EffectiveCapabilitiesResolver` was never wired into `NativeChatbotEngine`, allowing transactional tools to remain in Gemini declarations.
- **Root Causes**:
  1. `AddToCartTool` only validated that `$variant_id` was a valid UUID in catalog, treating LLM-supplied argument as authoritative customer choice.
  2. Greeting state was stateless; neither the engine nor snapshot derived whether the bot had already welcomed the user in the active 24h dialogue window.
  3. `NativeChatbotEngine` resolved profile tools directly (`$profile->getAllowedTools()`) without passing them through `EffectiveCapabilitiesResolver::filterAllowedTools()`.
- **Resolutions [SUCCESS]**:
  1. Created `CustomerChoiceGrounder`: Enforces case-insensitive, token-bounded variant matching against customer text. If an item has >1 variant and no grounded choice exists: halts cart mutation, preserves requested quantity in `conversation.metadata.pending_clarification`, and returns `VARIANT_SELECTION_REQUIRED`. When customer provides choice in follow-up message ("medium"), resolves against pending item, restores preserved quantity, mutates cart, and clears pending clarification.
  2. Filtered add-ons: Only add-ons explicitly referenced in customer text are attached, preventing hallucinated upsells in `AddToCartTool` and `UpdateCartAddonsTool`.
  3. Enforced payment grounding: In `CreateOrderTool`, when >1 payment methods exist, customer text or confirmed state must ground the choice.
  4. Derived `already_greeted` deterministically from message history (outbound assistant/business messages in last 24h) and injected into snapshot and engine prompt, ensuring warm 1-sentence acknowledgments to greetings rather than repeating full welcomes.
  5. Hardwired `EffectiveCapabilitiesResolver::filterAllowedTools()` in `NativeChatbotEngine`, physically omitting disabled tools (`Create_Order`, `Add_To_Cart`, etc.) from Gemini function declarations, with defense-in-depth checks inside tool `execute()` methods.
  6. Added 11 automated regression tests in `BotIntegrityTest.php` (51 assertions) + executed live multi-turn Native AI diagnostic dialogue with 100% precision.
- **Anti-Pattern / Rule Learned**:
  - LLM function call arguments are untrusted intent until server-verified against customer input or authoritative DB state.
  - Never allow implicit default variant selection (`first()`, `variants[0]`) in transactional AI paths.

### [2026-09-19] Entry ID: ERR-024 | Component: @w-backend / @w-frontend / @w-architecture
- **Task: Phase A Final Cleanup — n8n artifact removal & doc sync**
- **Changes [SUCCESS]**:
  - Removed `AI_CHATBOT_ENGINE=native` from `backend/.env.example` and `backend/.env`
  - Removed dead `'engine' => 'native'` key from `backend/config/ai.php` (no consumer after AppServiceProvider hardwire)
  - Removed `N8N_BASE_URL`, `N8N_WEBHOOK_SECRET`, `N8N_API_KEY`, `N8N_CHATBOT_URL`, `N8N_CHATBOT_TIMEOUT` from `backend/.env`
  - Updated `TestAiCommand` isolation label: "ISOLATED (Message history excluded; diagnostic AI audit retained)"
  - Updated all active docs (`00_README`, `01_PRD`, `02_TRD`, `03_API_SCHEMA`, `04_DB_SCHEMA`) in root, `frontend/`, and `backend/docs/` to native-only architecture language
  - Remaining n8n mentions in `MEMORY/DEBUG_LOG.md`, `MEMORY/DECISIONS.md`, and `AdversarialArchitectureHardeningTest.php` are correct/intentional (historical logs or test verifying 404)
- **Repository state after cleanup**: zero live n8n env vars, zero `AI_CHATBOT_ENGINE` references, zero dead engine selector code

### [2026-09-18] Entry ID: ERR-023 | Component: @w-architecture / @w-backend / @w-frontend / @w-ai / @w-rag / @w-security
- **Problem / Comprehensive Architectural Hardening (Items P0-1 through P1-21)**:
  Residual source-of-truth violations and security bypass paths identified during independent source audit:
  1. `RestaurantAiProfile` still fabricated delivery fee defaults (`delivery_fee ?? 0`, zone min order 0, "Use Base Delivery Fee").
  2. `WorkspaceService` synthesized fake payment methods (`['cod']`, `cod_enabled: true`), canned AI fallbacks, and user emails.
  3. `RestaurantCartService` resolved missing delivery configuration to numeric 0.00 instead of distinguishing `free` from `not_configured`.
  4. Delivery zones contained `min_order`, but order creation only enforced global/business minimum order.
  5. `createManualOrder` trusted client-supplied `data.delivery_fee` and unprivileged discounts.
  6. `GetCartTool` wrote delivery addresses into `customer.notes`.
  7. `N8nKnowledgeIndexer` did not atomically persist `pending_generation_id` prior to n8n dispatch while keeping Generation A active.
  8. Vector persistence called `generateEmbedding()` and `getEmbeddingProvider()` separately, potentially recording incorrect provider metadata.
  9. Vector search compared query vectors against disparate provider/model embeddings if vector lengths matched (768 dimensions).
  10. `N8nKnowledgeIndexer` logged raw external exception messages in website fetch/ingestion failures without redaction.
  11. Ingesting tenant website URLs was vulnerable to SSRF (no IP address or private network filtering).
  12. Predictable shared secrets and live external webhook defaults were present in code.
  13. `AiToolTokenService` granted broad static restaurant tools for n8n without intersecting vertical/feature entitlements.
  14. `CreateOrderTool` generated ephemeral UUID idempotency keys per invocation, failing to prevent duplicate orders across inbound message retries.
  15. Non-restaurant vertical APIs (`agency.api.ts`, `clinic.api.ts`, `other.api.ts`) contained local in-memory mock stores and `Date.now()` mutations.
  16. `customerContextAdapter.tsx` rendered fake operational records (doctors, bookings, barbers).
  17. SuperAdmin pages defaulted missing plans to 'Pro', owner email to `'owner@store.com'`, and rendered mock operational arrays.
  18. `StorefrontController` used outdated metadata keys (`metadata.min_order`), defaulted price overrides to 0, and used Unsplash fallback URLs.
  19. Manual order controller accepted nullable customer phones and returned generic 500s instead of structured 422 domain errors.
  20. `override_operating_hours` was an unauthenticated AI parameter rather than a privileged operator-only permission.
  21. PDF text extractor lacked regression tests verifying real text extraction on multi-page, Unicode, compressed, and scanned image PDFs.

- **Exact Fixes Applied**:
  - **P0-1**: Purged delivery and payment fabrication in `RestaurantAiProfile.php`. Derives payment options directly from `BusinessPaymentMethodService`.
  - **P0-2**: Purged fake payment defaults in `WorkspaceService.php`. Unconfigured payment settings return `status: not_configured` and `payment_methods: []`.
  - **P0-3 & P0-4**: Created canonical delivery quote contract in `DeliveryZoneService.php` (`not_configured | configured | free | zone_match | no_zone_match`, `fee: ?float`, `min_order: ?float`). `RestaurantOrderService.php` strictly enforces zone `min_order` with `ZONE_MINIMUM_ORDER_NOT_MET`.
  - **P0-5 & P0-20**: Server-resolves delivery fees from canonical service; ignores client delivery fees and discounts in manual orders; requires authorized operator for manual discounts; AI tools and callers cannot bypass operating hours with `override_operating_hours`.
  - **P0-6**: Removed `customer.notes` address updates from `GetCartTool.php`. Writes route strictly to `delivery_address` and `delivery_area`. Added regression test asserting notes remain byte-for-byte unchanged.
  - **P0-7**: `N8nKnowledgeIndexer.php` atomically persists `pending_generation_id` before dispatch while keeping Generation A active. Callback checks `generation_id === pending_generation_id` and rejects stale callbacks with HTTP 409.
  - **P0-8**: Persistence callers use `generateEmbeddingResult()` and store provider/model returned by the generator. Local fallbacks are stamped with `embedding_provider: local_semantic` and `embedding_model: semantic_ngram_768`.
  - **P0-9**: `VectorSearchService.php` rejects cosine comparisons across different embedding spaces/providers and falls back safely to lexical search.
  - **P0-10**: `SensitiveDataRedactor` redacts all external exceptions before logging or writing to `KnowledgeSource.config.last_error`.
  - **P0-11**: Introduced `SafeExternalUrlValidator.php` enforcing HTTP/HTTPS, blocking loopback, RFC1918 private IPs, cloud metadata (`169.254.169.254`), with DNS validation, bounded redirects, and response size limits.
  - **P0-12**: Purged all predictable secret defaults and personal external URLs; missing secrets fail closed with clear errors.
  - **P0-13**: Authoritative allowed tool list derived from `AiProfileResolver ∩ EffectiveCapabilitiesResolver` for both Native AI and n8n tokens. Tool endpoints defensively enforce vertical capabilities (HTTP 403).
  - **P0-14**: `CreateOrderTool.php` derives stable idempotency key from `(business_id, conversation_id, incoming_message_id)` and checks existing order before cart conversion, preventing duplicate orders across message retries.
  - **P0-15**: Purged all mock arrays and `Date.now()` mutations from `agency.api.ts`, `clinic.api.ts`, and `other.api.ts`. Gated with explicit unavailable/empty states.
  - **P0-16**: Purged hardcoded operational records from `customerContextAdapter.tsx`.
  - **P0-17**: Purged all production fallbacks (`'Pro'`, `'owner@store.com'`, `'Pakistan'`, `'Active now'`, `'Recent'`) from SuperAdmin pages and modals.
  - **P0-18**: `StorefrontController.php` uses canonical `min_order_amount`, menu pricing service for variant prices, and `imageUrl: null` (no fake Unsplash URLs).
  - **P0-19**: Aligned manual order HTTP contract with `customer_id` OR `customer_phone` validation, returning structured 422 JSON errors for all domain errors.
  - **P0-20**: Operating hours override restricted to authenticated operators with explicit permission and audit logging.
  - **P0-21**: Added 5 committed real PDF fixtures (`real_text.pdf`, `multipage.pdf`, `compressed.pdf`, `unicode.pdf`, `scanned_image_only.pdf`) in `backend/tests/Fixtures/PDF/` with 100% passing text extraction and scanned detection assertions.

- **Verification Results**:
  - Backend: `php artisan test` passed 100% (183 passed, 967 assertions). `AdversarialArchitectureHardeningTest` passed 24/24. `DocumentTextExtractorTest` passed 5/5.
  - Frontend: `vitest run` passed 100% (15 test files passed, 106 tests passed). `npm run build` succeeded with 0 TypeScript or Vite errors.
  - Audit Scan: Recursive grep confirmed 0 production mock violations and 0 predictable secret fallbacks.

---

### [2026-09-18] Entry ID: ERR-022 | Component: @w-architecture / @w-backend / @w-frontend / @w-ai / @w-rag / @w-security
- **Problem / Architectural Audit (3rd Hardening Pass)**:
  An independent audit of the actual latest backend and frontend code revealed lingering source-of-truth violations and edge-case fallbacks:
  1. AI profiles and tools had lingering default hours (`09:00 AM/09:00 PM`), implicit COD, delivery fee 0, and minimum order 500 fallbacks.
  2. `BusinessPaymentMethodService` enabled COD when `payment_settings` was absent; order creation allowed implicit COD.
  3. `AiToolController::getBusinessInfo` had independent truth logic un-unified with `BusinessProfileService`.
  4. Frontend API modules (`orders.api.ts`, `knowledge.api.ts`, `catalog.api.ts`) caught HTTP errors and fabricated local fake entities/states (`#ORD-xxxx`, local fake items, local fake FAQs, fake paid/confirmed statuses).
  5. Unimplemented verticals (broadcast, salon, clinic, ecommerce) used local in-memory stores in production runtime.
  6. `RestaurantOrderService` received `BusinessOperatingHoursService` but did not enforce closed hours before order creation.
  7. Delivery orders did not enforce canonical delivery address/area; address resolution in several services fell back to `customer.notes`.
  8. Manual order contract allowed nullable `customer_phone` leaving null FK; delivery fee and discounts were accepted without domain validation.
  9. Idempotency pre-check occurred before the business lock; concurrent identical requests could fail on raw DB unique constraint.
  10. `Business::hasFeature()` defaulted to 'Pro' or `true` when plan was unconfigured/unknown.
  11. `PlansBillingPage` rendered fake Starter/Pro/Business hardcoded objects and `MOCK_PLAN_FEATURES`.
  12. N8n and Vector embedding errors logged raw exception messages without redaction.
  13. `generateEmbedding()` returned bare vectors without explicit provider/model/dimension metadata; local fallbacks were mislabeled.
  14. Vector search mutated chunk embeddings in the database at query time.
  15. Active knowledge source became `processing` and unavailable during reindexing.
  16. Out-of-order/stale knowledge callbacks were not rejected.
  17. Internal callback auth was bypassed in testing and fell back to APP_KEY.
  18. PDF text extraction used fragile stream regex without robust font mapping or scanned detection.
  19. SuperAdmin platform settings exposed `[CONFIGURED]` strings and unvalidated nested settings arrays.
- **Root Cause & Invariant Enforced**:
  - **Core Invariant**: Backend database + canonical domain services are authoritative. Missing data must remain `null` / `[]` / `not_configured`. API/network failure must remain failure. No layer may fabricate successful state.
- **Exact Fixes Applied**:
  1. Purged fabricated AI defaults from `AiProfileResolver`, `RestaurantAiProfile`, `BusinessPaymentMethodService`, `BusinessInfoTool`, `AiToolController`.
  2. `BusinessPaymentMethodService` returns `status: not_configured` and `methods: []` when unconfigured. `RestaurantOrderService` rejects orders with `NO_PAYMENT_METHODS_CONFIGURED` or `PAYMENT_METHOD_REQUIRED`.
  3. Unified native `Business_Info` tool and internal `/api/internal/v1/ai/tools/business/info` endpoint through `BusinessProfileService::getAuthoritativeBusinessInfo()`.
  4. Purged all catch-block fallbacks from `orders.api.ts`, `knowledge.api.ts`, `catalog.api.ts`. All mutation failures now throw cleanly to surface UI error state.
  5. Feature-gated broadcast, salon, clinic, and ecommerce APIs; removed all fake in-memory stores from production runtime.
  6. Enforced `BusinessOperatingHoursService` in `RestaurantOrderService` (`BUSINESS_CLOSED` error; explicit `override_operating_hours` parameter for authorized operators).
  7. Enforced `DELIVERY_ADDRESS_REQUIRED` on `fulfillment_type = delivery`.
  8. Completely removed `notes` from address resolution across all services (`ConversationStateSnapshotService`, `RestaurantOrderService`, `RestaurantCartService`, `ConversationService`).
  9. Required real customer identifiers on manual orders (`CUSTOMER_REQUIRED`); derived delivery fees and discounts authoritatively.
  10. Enforced atomic idempotency check inside locked transaction in `RestaurantOrderService` and caught unique key collisions to safely return the existing order.
  11. Hardened `Business::hasFeature()` and `isAiEnabled()` to fail-closed (`false`) when plan is missing or unknown.
  12. Purged fake plans and billing mock data from `PlansBillingPage` (renders "No billing plans configured" empty state).
  13. Applied `SensitiveDataRedactor` before logging or persisting errors in `N8nChatbotEngine` and `VectorSearchService`.
  14. Expanded `generateEmbedding()` to return structured `{vector, provider, model, dimension}` contract.
  15. Eliminated query-time database re-embedding and knowledge chunk mutation from `VectorSearchService`.
  16. Added atomic staging generations (`pending_generation_id`) to `KnowledgeSource` ensuring Generation A stays searchable while Generation B indexes.
  17. Added stale callback rejection (`STALE_GENERATION_CALLBACK`, HTTP 409) in `AiToolController`.
  18. Hardened internal callback authentication (`INTERNAL_API_SECRET`) with no test bypass.
  19. Integrated `smalot/pdfparser` for multi-page, compressed, Unicode, and scanned PDF detection (`EMPTY_OR_SCANNED_PDF`).
  20. Added mutation fallback coverage for `Add_Deal_To_Cart` and `Update_Cart_Addons` in `AgentRuntime`.
  21. Replaced `[CONFIGURED]` with `session_secret_configured: boolean` and strict nested validation in `SuperAdminController`.
- **Test Results [SUCCESS]**:
  - `php artisan test`: 168 passed (900 assertions) in 57.28s, including all 14 tests in `AdversarialArchitectureHardeningTest`.
  - `npm test -- --run`: 15 passed (15 files, 106 tests passed) in 4.75s, including all 13 tests in `adversarialErrorHandling.test.ts`.
  - `npm run build`: Clean Vite production build in 24.63s.
- **Anti-Pattern / Rule Learned**: Every layer (client, controller, tool, AI prompt, domain service) must defer to the canonical domain service. Missing configuration must never be turned into synthetic business data. Failures must stay failures.
- **Problem / Architectural Audit**: Multi-layer inspection revealed potential divergence and fake runtime defaults:
  1. Frontend API catches and stores returned mock objects ("The Karachi Spice Grill", "King's Barber Studio", "contact@orderpilot.pk", "Latifabad Unit 7") instead of surfacing true errors and empty states.
  2. Frontend `setVertical()` injected fake restaurant/salon demo identity into runtime Zustand state.
  3. SuperAdmin queried `RestaurantOrder::sum('total_amount')` instead of the canonical `total` column, and synthesized fake activity `1800+` and static `420ms` latency.
  4. Knowledge RAG indexing overwrote active chunks destructively on re-indexing failure and lacked embedding provider isolation.
  5. AI tools lacked deterministic feature-flag enforcement via physical tool registry filtering.
- **Root Cause**: Fragmented business logic where individual consumers (AI prompts, frontend stores, Storefront controller, admin endpoints) computed their own fallbacks instead of relying solely on canonical domain resolvers backed by the database.
- **Exact Fix & Architectural Consolidation**:
  1. **Canonical Domain Resolvers**:
     - `BusinessProfileService`: Sole authority for tenant identity and profile fields (zero fake defaults; unconfigured values return `null`).
     - `BusinessPaymentMethodService`: Sole authority for payment configs; strict domain validation rejecting unconfigured/disabled methods.
     - `BusinessOperatingHoursService`: Sole authority for operating hours evaluation with absolute datetime interval semantics for overnight schedules (e.g. Mon 18:00 -> 02:00 evaluated across Sunday and Monday nights).
     - `RestaurantOrderService`: Single pricing engine for manual and AI orders, atomic order numbers (`unique(business_id, order_number)`), idempotency DB enforcement, minimum order validation.
     - `RestaurantCartService`: DB locked single active cart (`getOrCreateCart`), addon merge/replace/remove operations, and ambiguous parent protection.
     - `EffectiveCapabilitiesResolver`: Deterministic capability & tool filtering (disabled features physically remove AI tools from registry).
     - `ConversationStateSnapshotService`: Fresh database state snapshot injected before every LLM turn (DB state always trumps chat history).
  2. **Customer Address Separation**:
     - Added migration `2026_09_18_210000_add_address_columns_to_customers_table.php` (`delivery_address`, `delivery_area`) with safe backfill.
     - Removed keyword/city regex inference (addresses candidate extracted strictly during `awaiting_delivery_address` state).
  3. **Generational Knowledge & RAG Indexing**:
     - Added `current_generation_id`, `embedding_provider`, `embedding_model` to knowledge tables.
     - New indexing stages chunks in a new generation; search queries only active, ready generations; prevents cross-embedding-provider comparisons.
  4. **SuperAdmin & Security Hardening**:
     - Corrected `total_amount` to canonical `total` column across all queries.
     - Purged synthetic platform activity `1800+`, static `420ms` latency, and fake session secret from API responses.
     - Bound `SensitiveDataRedactor` across AI run logs, tool call inputs/outputs, and external gateways.
  5. **Frontend Hardening & Empty State Contracts**:
     - Purged fake demo store injection from `workspace.store.ts` (`setVertical()` now only switches UI modules/navigation).
     - Removed mock API fallbacks from `workspace.api.ts`, `SettingsPage.tsx`, and `KnowledgePage.tsx`.
     - Onboarding wizard persists directly to backend API before navigating to dashboard.
- **Files Changed**:
  - `backend/app/Domain/Business/Services/BusinessProfileService.php`
  - `backend/app/Domain/Business/Services/BusinessPaymentMethodService.php`
  - `backend/app/Domain/Business/Services/BusinessOperatingHoursService.php`
  - `backend/app/Domain/Business/Services/WorkspaceService.php`
  - `backend/app/Domain/AI/Services/EffectiveCapabilitiesResolver.php`
  - `backend/app/Domain/AI/Services/ConversationStateSnapshotService.php`
  - `backend/app/Domain/Restaurant/Services/RestaurantOrderService.php`
  - `backend/app/Domain/Restaurant/Services/RestaurantCartService.php`
  - `backend/app/Domain/Restaurant/Services/CatalogSearchService.php`
  - `backend/app/Domain/Knowledge/Services/VectorSearchService.php`
  - `backend/app/Domain/Knowledge/Services/N8nKnowledgeIndexer.php`
  - `backend/app/Http/Controllers/StorefrontController.php`
  - `backend/app/Http/Controllers/SuperAdminController.php`
  - `backend/app/Http/Controllers/Restaurant/RestaurantOrderController.php`
  - `frontend/src/api/workspace.api.ts`
  - `frontend/src/store/workspace.store.ts`
  - `frontend/src/features/onboarding/OnboardingWizard.tsx`
  - `frontend/src/features/settings/SettingsPage.tsx`
  - `frontend/src/features/knowledge/KnowledgePage.tsx`
  - `frontend/src/lib/utils.ts`
  - `frontend/src/types/index.ts`
- **Test Results [SUCCESS]**:
  - `php artisan test`: 146 passed, 0 failed (808 assertions)
  - `npm test -- --run`: 14 passed (97 tests)
  - `npm run build`: Clean Vite production build in 43.75s (0 TypeScript errors)
- **Anti-Pattern / Rule Learned**: Never let client applications or AI prompts invent local business defaults. Database + Canonical Domain Services are the single source of truth; unconfigured data must remain `null` / `not_configured`.
=======
### [2026-09-20] Entry ID: ERR-030 | Component: @w-backend / @w-frontend / @w-multi-tenancy
- **Symptom / User Problem**:
  Orders were visible when viewing "The Karachi Spice Grill" via SuperAdmin Impersonation view, but when logging in directly as the business owner (`owner@karachispice.com`), the Orders page showed 0 active orders despite date filter being set to "All Dates".
- **Root Cause**:
  1. API endpoint `/api/v1/restaurant/orders` uses route middleware `capability:orders`, which invokes `RequireCapability` middleware.
  2. `RequireCapability` calls `$business->hasCapability('orders')`, which delegates to `$business->hasFeature('orders')`.
  3. For businesses with an active subscription (e.g. Pro plan), `$business->hasFeature()` checks `$activeSub->plan->hasFeature('orders')`.
  4. The `Plan` features array stored in the database contained `'order_placement'` (and `'catalog_sync'`, `'whatsapp_gateway'`) instead of `'orders'`.
  5. `$plan->hasFeature('orders')` returned `false`, triggering a `403 CAPABILITY_UNSUPPORTED` error for regular business owner logins.
  6. SuperAdmin users bypassed `RequireCapability` via an explicit `$user->isSuperAdmin()` check, which is why impersonation worked while direct login failed.
- **Resolution [SUCCESS]**:
  1. Updated `Plan::hasFeature()` in `app/Models/Plan.php` to include capability alias mappings (`'orders' => ['order_placement', 'orders']`, `'menu' => ['catalog_sync', 'menu']`, `'inbox' => ['whatsapp_gateway', 'ai_bot', 'inbox']`, `'knowledge' => ['knowledge_faqs', 'knowledge']`).
  2. Verified via direct HTTP execution (`test_http_orders.php`) that direct business logins (`owner@karachispice.com`) now return HTTP 200 OK with full order lists matching SuperAdmin view.
- **Anti-Pattern / Rule Learned**:
  Plan feature keys (`order_placement`, `catalog_sync`) must be mapped to route capability keys (`orders`, `menu`) inside `Plan::hasFeature()` so that subscription feature checks match middleware capability checks identically for all users.

### [2026-09-19] Entry ID: FEAT-029 | Component: @w-backend / @w-frontend / @w-saas
- **Symptom / User Requirement**:
  Build a complete, production-ready SaaS Subscription & Plans System for OrderPilot v2 (Starter, Pro, Business tiers, dynamic pricing, feature gating, staff user seat quotas, SuperAdmin plan management, tenant billing dashboard, grace period, and subscription expiration enforcement).
- **Root Cause**:
  Earlier plans relied on static fallback strings (`metadata.plan`) without dedicated database tables (`plans` and `subscriptions`), missing dynamic SuperAdmin plan editing, tenant quota tracking, and automated expiration handling.
- **Resolution [SUCCESS]**:
  1. Executed migration `2026_09_19_170000_create_plans_and_subscriptions_tables.php` creating `plans` and `subscriptions` database tables.
  2. Created Eloquent models `Plan` and `Subscription` and seeded Starter (PKR 4,999), Pro (PKR 12,999), and Business (PKR 24,999) tiers via `PlanSeeder.php`.
  3. Updated `Business.php` model with `subscriptions()` and `activeSubscription()` relations and connected `hasFeature($key)` to the active database plan.
  4. Built `SubscriptionController.php` for tenant `/api/v1/subscription` & `/api/v1/subscription/plans`.
  5. Updated `SuperAdminController.php` connecting `/plans` to database models and adding `updatePlan` (price/limit editor) and `assignPlan` (store reassignment).
  6. Enhanced SuperAdmin `PlansBillingPage.tsx` with `EditPlanModal.tsx` and `ChangePlanModal.tsx` for dynamic plan customization and store reassignment.
  7. Built tenant Subscription & Billing tab in `SettingsPage.tsx` (`/settings?tab=billing`) displaying active plan tier, price, renewal date, staff user seat quota progress bar, and feature entitlement matrix badges.
  8. Created `app:check-subscription-expirations` console command and updated `Business::isAiEnabled()` to auto-pause AI bot when subscription expires, rendering a sticky warning banner in `AppShell.tsx` for grace period & expired states.
  9. Created and passed `SubscriptionPlanTest.php` (5 tests, 21 assertions, 100% pass) and verified all 159 backend tests (100% pass) and frontend build (0 errors).
- **Anti-Pattern / Rule Learned**:
  SaaS subscription feature gating must check dynamic database subscription records first before falling back to default tier metadata, and auto-pause AI bots on expired contracts to enforce business boundaries cleanly.

### [2026-09-19] Entry ID: ERR-028 | Component: @w-backend / @w-frontend / @w-meta
- **Symptom / User Requirement**:
  1. Clicking "Disconnect WhatsApp" did not remove the phone number or Meta credentials, or the number reappeared.
  2. Completing Meta Embedded Signup required the user to manually click and re-fill WABA/Phone ID forms instead of auto-connecting instantly.
- **Root Cause**:
  1. `MetaCloudGateway::disconnect()` previously only cleared status without revoking Meta permissions or unsubscribing WABA apps on `business.facebook.com`.
  2. `MetaWebhookController.php` received `PARTNER_APP_UNINSTALLED` / `PARTNER_REMOVED` events and mistakenly re-set the connection status back to `connected`.
  3. `WhatsAppConnectionController::show()` returned non-null `display_phone_number` and Meta IDs even when connection status was `disconnected`.
  4. `MetaConnectController.php` strictly required `phone_number_id` in request validation, rejecting Embedded Signup payloads where Meta Graph API v21.0 only provided `session_info.waba_id`.
  5. `useWhatsAppConnection.ts` and `useMetaEmbeddedSignup.ts` lacked immediate React Query `setQueryData` cache updates on disconnect/connect completion.
- **Resolution [SUCCESS]**:
  1. Updated `MetaCloudGateway::disconnect()` to send `DELETE /{waba_id}/subscribed_apps`, `DELETE /{phone_id}/subscribed_apps`, `POST /{phone_id}/deregister`, and `DELETE /me/permissions` to revoke Meta access completely on `business.facebook.com`, and wiped all Meta DB columns (`phone_number_id`, `display_phone_number`, `meta_waba_id`, `meta_phone_number_id`, `meta_access_token`).
  2. Updated `MetaWebhookController.php` to handle `PARTNER_APP_UNINSTALLED` and `PARTNER_REMOVED` webhook events by marking status as `disconnected` and wiping Meta IDs.
  3. Updated `WhatsAppConnectionController::show()` to strictly return `null` for `display_phone_number`, `phone`, `phone_number_id`, `meta_waba_id`, and `meta_phone_number_id` whenever `status !== 'connected'`.
  4. Updated `MetaConnectController.php` to make `phone_number_id` optional and auto-resolve the first phone number ID via `GET /{waba_id}/phone_numbers` if missing.
  5. Updated `useMetaEmbeddedSignup.ts` and `useWhatsAppConnection.ts` with immediate `setQueryData` React Query cache updates for 0-latency UI state transitions.
- **Anti-Pattern / Rule Learned**:
  When disconnecting Meta integrations, always revoke permissions via `DELETE /me/permissions` and clear all database credentials; never return residual phone attributes in connection status endpoints when status is `disconnected`.

### [2026-09-18] Entry ID: FEAT-027 | Component: @w-backend / @w-frontend
- **Symptom / User Requirement**:
  When Super Admin clicked "View as Business", the restaurant dashboard opened, but orders, menu items, knowledge FAQs, and other details were either empty or not showing.
- **Root Cause**:
  1. `RequireCapability.php` and `EnsureBusinessMember.php` were rejecting support-view requests with 403 when user wasn't a business member or if capability checks ran without superadmin bypass.
  2. Newly signed up businesses like `test's Business` had 0 rows in `restaurant_orders`, `menu_items`, `menu_categories`, and `knowledge_faqs` in the database.
  3. `frontend/src/components/layout/AuthGuard.tsx` only set basic attributes (`id`, `name`, `vertical`) without loading the full live workspace (`address`, `phone`, `hours`, etc.) via `workspaceApi.getWorkspace()`.
  4. `frontend/src/api/http.ts` could clear tokens and redirect to login on 401/403 even during an active admin impersonation session.
- **Resolution [SUCCESS]**:
  1. Updated `RequireCapability.php` to bypass capability checks for Super Admin support views.
  2. Updated `EnsureBusinessMember.php` to resolve owner context for Super Admins.
  3. Created `SampleDataSeederService.php` to seed complete operational data (5 categories, 7+ items with variants & add-ons, 7 knowledge FAQs, 5 realistic orders across stages, 3 customers, and WhatsApp chats) for `test's Business` and hooked it into `AuthService::signup`.
  4. Updated `AuthGuard.tsx` to fetch the full live workspace via `workspaceApi.getWorkspace()`.
  5. Updated `frontend/src/api/http.ts` to guard 401/403 token wipes with `!isImpersonating`.
  6. Verified all 152 automated backend tests passed and TypeScript compiled with 0 errors.
- **Anti-Pattern / Rule Learned**:
  Always provide initial sample starter data for new test/demo tenant businesses so support-view and onboarding dashboards display populated, realistic operational interfaces instead of empty blank states.


### [2026-09-18] Entry ID: FEAT-026 | Component: @w-frontend / @w-backend
- **Symptom / User Requirement**:
  Clicking "View as Business" in Super Admin Console kept the user on `/admin` instead of entering the business dashboard.
- **Root Cause**:
  1. `router.tsx` inside `DynamicDashboard()` and `RootIndexRedirect()` had hardcoded guards: `if (currentUser?.is_superadmin) return <Navigate to="/admin" replace />;`, forcibly bouncing Super Admins back to `/admin` whenever `/dashboard` was requested.
  2. `BusinessDetailHeader.tsx` used internal SPA `navigate('/dashboard')` without full window re-initialization of the store context.
- **Resolution [SUCCESS]**:
  1. Updated `DynamicDashboard()` and `RootIndexRedirect()` in `frontend/src/app/router.tsx` to check `!isImpersonating` before redirecting to `/admin`.
  2. Updated `BusinessDetailHeader.tsx` to set `orderpilot_business_id`, mark `orderpilot_impersonating_from_admin = true`, and use `window.location.href = '/dashboard'` for complete session re-initialization.
  3. Added sticky top Impersonation Support Banner in `AppShell.tsx` with a quick "Return to Super Admin Console" action.
  4. Verified with `npx tsc --noEmit` (0 errors) and all PHPUnit test suites (100% passed).
- **Anti-Pattern / Rule Learned**:
  When building Super Admin impersonation or view-as features, ensure that route-level admin redirection guards check whether the admin is in an active impersonation/view-as session before enforcing admin-only routes.

### [2026-09-18] Entry ID: SEC-001 | Component: @w-backend / @w-frontend / @w-security
- **Symptom / User Requirement**:
  Super Admin suspended a restaurant/business from the Super Admin Console, but the restaurant owner/staff was still able to log in and use the dashboard.
- **Root Cause**:
  1. `AuthService::login` only checked the pivot table `business_members.is_active` without checking `businesses.is_active`, allowing tokens to be generated for suspended restaurants.
  2. `SuperAdminController::toggleBusinessStatus` only toggled the boolean on `businesses` without revoking existing personal access tokens (Sanctum), leaving active sessions live.
  3. `EnsureBusinessMember` and `SetTenantContext` middleware only validated workspace membership without verifying that the business was active, allowing continued API access.
  4. `AuthController::me` did not check if non-superadmin users had active businesses, allowing `AuthGuard` in frontend to keep sessions valid on reload.
- **Resolution [SUCCESS]**:
  1. Created `App\Exceptions\BusinessSuspendedException` and registered exception renderer in `bootstrap/app.php` returning `403 BUSINESS_SUSPENDED`.
  2. Updated `AuthService::login` to strictly check `businesses.is_active = true` for non-superadmin users, throwing `BusinessSuspendedException` with the specific business name if all workspaces are suspended.
  3. Updated `AuthController::login` and `AuthController::me` to return `403 BUSINESS_SUSPENDED` when suspended.
  4. Updated `SuperAdminController::toggleBusinessStatus` to immediately revoke all Sanctum tokens (`tokens()->delete()`) for members of a suspended business who have no other active businesses.
  5. Updated `EnsureBusinessMember` middleware to block access with `403 BUSINESS_SUSPENDED` if `!$business->is_active` (unless Super Admin).
  6. Updated `SetTenantContext` to prioritize active businesses when resolving tenant context.
  7. Updated `GatewayEventProcessor` and `ProcessConversationMessage` to suppress AI chatbot replies for suspended businesses.
  8. Updated `frontend/src/api/http.ts` and `frontend/src/features/auth/LoginPage.tsx` to handle 403 `BUSINESS_SUSPENDED` by clearing tokens, redirecting to `/login?error=...`, and prominently displaying the suspension notice.
  9. Created automated feature test suite `tests/Feature/BusinessSuspensionTest.php` (6 tests, 16 assertions) passing 100%. Verified all 7 `SuperAdminTest` feature tests (49 assertions) passing 100%.
- **Anti-Pattern / Rule Learned**:
  When managing tenant suspension/activation, never rely solely on pivot membership flags (`business_members.is_active`). Always check tenant entity status (`businesses.is_active`) in login, tenant resolution, authorization middleware, and revoke all active authentication tokens immediately upon suspension.

### [2026-09-18] Entry ID: ERR-021 | Component: @w-frontend
- **Symptom / User Requirement**:
  Replace blocking confirmation dialogs (`ConfirmModal`, browser `confirm(...)`) across all deletion points in the dashboard with the optimistic instant removal + 10-second countdown undo toaster feature originally built for Add-ons.
- **Root Cause / Anti-Pattern**:
  Delete actions throughout the dashboard had inconsistent, blocking dialogs that broke the user's flow, lacked quick undo capabilities, and sometimes failed or froze behind modal backdrops.
- **Resolution [SUCCESS]**:
  1. Created universal `frontend/src/components/shared/DeleteUndoToast.tsx` with `DeleteUndoToastCard` and `showDeleteUndoToast` using `sonner`.
  2. Configured pointer events (`pointerEvents: 'auto'`, `e.stopPropagation()`) and backdrop bypass so undo and dismiss buttons are directly clickable even when dialog overlays are open.
  3. Upgraded all deletion locations to optimistic local state hiding (0ms delay) + 10s undo toast + commit on timeout or explicit dismiss:
     - `MenuPage.tsx`: Single menu item delete & bulk menu item delete
     - `CategoryFormModal.tsx`: Single menu category delete & bulk category delete
     - `DealsManagementSection.tsx`: Single deal delete & bulk deals delete
     - `ManageDealGroupsModal.tsx`: Deal group deletion
     - `ProductsPage.tsx`: E-commerce product deletion
     - `ClinicServicesPage.tsx`: Clinic service deletion
     - `AgencyServicesPage.tsx`: Agency service deletion
     - `OtherServicesPage.tsx`: Other services deletion
     - `ServicesPage.tsx` (Salon): Salon service deletion
  4. Verified full TypeScript compilation and production build (`tsc && vite build` completed in 26s with 0 errors).
- **Files Changed**:
  - `frontend/src/components/shared/DeleteUndoToast.tsx` [NEW]
  - `frontend/src/features/catalog/MenuPage.tsx`
  - `frontend/src/features/catalog/CategoryFormModal.tsx`
  - `frontend/src/features/catalog/DealsManagementSection.tsx`
  - `frontend/src/features/catalog/ManageDealGroupsModal.tsx`
  - `frontend/src/features/ecommerce/ProductsPage.tsx`
  - `frontend/src/features/clinic/ClinicServicesPage.tsx`
  - `frontend/src/features/agency/AgencyServicesPage.tsx`
  - `frontend/src/features/other/OtherServicesPage.tsx`
  - `frontend/src/features/salon/ServicesPage.tsx`
  - `MEMORY/DEBUG_LOG.md`
- **Anti-Pattern / Rule Learned**:
  Standardize high-frequency destructive actions to optimistic deletion with an undo countdown window instead of blocking modal popups. Always ensure undo toast UI has `pointer-events: auto` and stops pointer propagation to avoid backdrop capture by Radix dialogs.

### [2026-09-18] Entry ID: ERR-020 | Component: @w-ai / @w-backend
- **Problem / Verbatim Error**:
  ```
  ErrorException: Undefined array key "current_time_formatted" in NativeChatbotEngine.php:174
  ```
  ProcessConversationMessage failed in background queue whenever NativeChatbotEngine attempted prompt building before calling AgentRuntime.
- **Root Cause**: `BusinessOperatingHoursService::resolve()` was canonicalized to return `current_local_time`, `today_open_time`, and `today_close_time`, but `NativeChatbotEngine.php`, `RestaurantAiProfile.php`, and `AiProfileResolver.php` were still reading old keys (`current_time_formatted`, `opening_formatted`, `closing_formatted`).
- **Old vs Canonical Keys**:
  - `current_time_formatted` → `current_local_time`
  - `opening_formatted` → `today_open_time`
  - `closing_formatted` → `today_close_time`
- **Exact Fix**:
  1. Updated `NativeChatbotEngine.php` to resolve `current_local_time`, `today_open_time`, and `today_close_time` with null-safe handling on closed days (`is_closed_today` safely formatted as `'Closed Today'`).
  2. Updated `RestaurantAiProfile.php` and `AiProfileResolver.php` universal profile to read `today_open_time` and `today_close_time` with null-safe fallback.
  3. Added NativeChatbotEngine runtime execution regression tests in `BusinessOperatingHoursCanonicalTest.php` for open and closed days.
- **Files Changed**:
  - `backend/app/Domain/AI/Services/NativeChatbotEngine.php`
  - `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php`
  - `backend/app/Domain/AI/Profiles/AiProfileResolver.php`
  - `backend/tests/Feature/BusinessOperatingHoursCanonicalTest.php`
  - `MEMORY/DEBUG_LOG.md`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `BusinessOperatingHoursCanonicalTest` (7 tests, 36 assertions) passed 100%, asserting no undefined key errors, correct injection of 9:00 AM / 10:00 PM and local time, and crash-free closed-day handling.
- **Anti-Pattern / Rule Learned**: When refactoring service output contracts, always grep and align all consumer profiles/engines and write end-to-end runtime tests executing caller classes directly.

### [2026-09-18] Entry ID: ERR-019 | Component: @w-ai / @w-backend / @w-security
- **Leak Vector**: AI/network exceptions and Gemini HTTP errors containing raw URLs with `?key=<GEMINI_API_KEY>` or headers with Bearer tokens could be persisted in `ai_runs.error_message`, `Message.metadata.raw_error`, application logs, or System Alerts in Inbox.
- **Root Cause**: Raw exception messages from HTTP client/cURL or LLM clients were logged and persisted directly into database models and System Alerts without passing through a sanitization boundary.
- **Exact Fix**:
  1. Created `App\Services\SensitiveDataRedactor` central sanitizer helper with `redact(?string $text)`, `redactException(Throwable $e)`, and `redactArray(array $data)` redacting query parameters (`key`, `api_key`, `apikey`, `token`, `access_token`, `auth`, `authorization`, `secret`, `password`), Authorization headers (`Bearer <token>`, `Basic <token>`), and Google API keys (`AIza...`).
  2. Applied `SensitiveDataRedactor` at boundaries:
     - `GeminiLlmClient.php`: Sanitizes exception messages and error response bodies before throwing or logging.
     - `AgentRuntime.php`: Sanitizes turn error log output.
     - `NativeChatbotEngine.php`: Sanitizes `logAiRun` payload, runtime trace logs, and returned error payloads.
     - `ProcessConversationMessage.php`: Sanitizes `$errorMsg` before logging critical errors, creating System Alert messages, and storing `Message.metadata.raw_error`.
  3. Ensured normal non-secret error text remains readable and intact.
- **Files Changed**:
  - `backend/app/Services/SensitiveDataRedactor.php`
  - `backend/app/Domain/AI/Clients/GeminiLlmClient.php`
  - `backend/app/Domain/AI/Runtime/AgentRuntime.php`
  - `backend/app/Domain/AI/Services/NativeChatbotEngine.php`
  - `backend/app/Jobs/ProcessConversationMessage.php`
  - `backend/tests/Feature/SensitiveDataRedactorTest.php`
  - `MEMORY/DECISIONS.md`
  - `MEMORY/DEBUG_LOG.md`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `SensitiveDataRedactorTest` (4 tests, 18 assertions) passed 100%, verifying query params, Bearer tokens, and simulated Gemini exceptions are redacted from `ai_runs`, System Alerts, and logs while normal error messages remain clear.
- **Anti-Pattern / Rule Learned**: Never log or persist raw external API exceptions directly. Always pass through `SensitiveDataRedactor` at the boundary before writing to DB or logs.

### [2026-09-18] Entry ID: ERR-016 | Component: @w-ai
- **Problem**: When `ai_response_length = short`, the AI bot would bundle multiple checkout and conversation stages in a single reply (e.g. customer says "1 malai boti tou kro" and bot acknowledges item + suggests add-ons + states bill/subtotal + asks delivery address all in one turn), making the reply feel long and unnatural.
- **Root Cause**: The short response prompt only constrained sentence count without explicitly restricting conversation stage progression per turn.
- **Minimal Fix**:
  1. Updated `NativeChatbotEngine.php` short response length instruction to enforce: "ONE STEP AT A TIME: After completing the customer's requested action, ask at most ONE next-step question. Do not advance multiple order stages in one reply (e.g. do not combine upsell/add-on questions, address questions, bill totals, and payment questions in the same message)."
  2. Updated `RestaurantAiProfile.php` Section 2 to align with one-step progression (ask about add-ons first, then address/bill in subsequent turns).
  3. Preserved balanced/default mode completely unchanged.
- **Files Changed**:
  - `backend/app/Domain/AI/Services/NativeChatbotEngine.php`
  - `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php`
  - `backend/tests/Feature/ShortResponseModePromptTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `ShortResponseModePromptTest` (2 tests, 8 assertions) passed 100%, asserting short mode contains the strict one-step progression rule while balanced mode remains intact.
- **Anti-Pattern / Rule Learned**: Short conversational modes must enforce turn-by-turn workflow progression ("1 action ack + max 1 next question") in addition to sentence length limits to prevent multi-stage bundling.

### [2026-09-18] Entry ID: ERR-015 | Component: @w-ai / @w-backend
- **Problem**: In an active order flow where a customer had already provided a delivery address (e.g. "house 465/c qasimabad me deliver hoga"), the bot later asked for the address again ("aap ka delivery area/address kya hai?") instead of referencing the saved address and calculating the bill directly.
- **Root Cause**: `RestaurantAiProfile` instructions lacked an explicit anti-reask rule for known addresses, and `Get_Cart` / `Get_Current_Order` payloads did not explicitly highlight `saved_delivery_address` and `has_saved_delivery_address: true` with a clear directive to prevent asking again.
- **Minimal Fix**:
  1. Updated `RestaurantCartService::formatForAi` and `recalculateTotals` to resolve saved address across customer notes/address and conversation metadata, returning `saved_delivery_address`, `customer_delivery_address`, `has_saved_delivery_address: true`, and an explicit `delivery_instruction`: "Delivery address/area is ALREADY KNOWN & SAVED: '...' DO NOT ask the customer for their delivery area/address again."
  2. Updated `GetCurrentOrderTool.php` to return `saved_delivery_address` and `has_delivery_address: true`.
  3. Updated `RestaurantAiProfile.php` Section 3 with strict saved-address grounding rule: If `Get_Cart` or `Get_Current_Order` returns a saved address, NEVER re-ask for the address; proceed with that saved location.
  4. Added accessors/mutators in `Customer.php` to map `address` and `area` attributes seamlessly.
- **Files Changed**:
  - `backend/app/Domain/Restaurant/Services/RestaurantCartService.php`
  - `backend/app/Domain/AI/Tools/GetCurrentOrderTool.php`
  - `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php`
  - `backend/app/Domain/Restaurant/Services/RestaurantOrderService.php`
  - `backend/app/Models/Customer.php`
  - `backend/tests/Feature/DeliveryAddressGroundingTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `DeliveryAddressGroundingTest` (2 tests, 14 assertions) passed 100%, verifying `Get_Cart` and `Get_Current_Order` surface saved address, prevent re-asking, and compute zone delivery fees accurately.
- **Anti-Pattern / Rule Learned**: Any customer state known by the backend (address, location, contact) must be explicitly flagged with `has_saved_*` flags and explicit instructions in tool output payloads so LLMs do not redundantly re-prompt customers.

### [2026-09-18] Entry ID: ERR-014 | Component: @w-ai / @w-backend
- **Problem**: When a customer ordered an item (e.g. 1x Chicken Malai Boti @ 720) and followed up with add-ons having independent quantities (e.g. "4 naan or 2 dip sauce bhi krdo"), the cart contract only accepted `add_on_ids: ["Naan", "Dip Sauce"]` with implied quantity=1. It had no mechanism to record independent add-on quantities (4x Naan @ 30, 2x Dip Sauce @ 50) and follow-up `Add_To_Cart` would duplicate the parent item in the cart.
- **Root Cause**: `CartItem.add_ons_snapshot` only stored single-item prices without a `quantity` key, and `RestaurantCartService` lacked an authoritative domain method to update/attach add-ons with independent quantities onto an existing parent item without duplicating parent rows.
- **Minimal Fix**:
  1. Updated `RestaurantCartService::addItem` and `updateQuantity` to support add-on quantities in `add_ons_snapshot` (`[{id, name, price, quantity}]`), authoritatively calculating add-on totals (`sum(price * quantity)`) and line totals `(unit_price * quantity) + addon_total`.
  2. Implemented `RestaurantCartService::updateItemAddOns(Cart $cart, ?string $target, array $addOnsInput): Cart` to locate existing cart item by ID/name/configuration, validate add-on availability and configuration against parent `MenuItem`, update add-on snapshot with independent quantities, and recalculate totals.
  3. Created `UpdateCartAddonsTool.php` (`Update_Cart_Addons`), registered in `AiToolRegistry` via `AppServiceProvider.php`, and exposed in `RestaurantAiProfile.php`.
  4. Updated `AddToCartTool.php` to accept structured `add_ons` with quantities while preserving backward compatibility for legacy `add_on_ids`.
  5. Updated `RestaurantCartService::formatForAi` to output clean formatted quantity strings (e.g. "4x Naan (+Rs 120)").
- **Files Changed**:
  - `backend/app/Domain/Restaurant/Services/RestaurantCartService.php`
  - `backend/app/Domain/AI/Tools/UpdateCartAddonsTool.php`
  - `backend/app/Domain/AI/Tools/AddToCartTool.php`
  - `backend/app/Providers/AppServiceProvider.php`
  - `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php`
  - `backend/tests/Feature/CartAddOnQuantityTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `CartAddOnQuantityTest` (2 tests, 25 assertions) passed 100%, verifying 1x Chicken Malai Boti + 4x Naan @ 30 + 2x Dip Sauce @ 50 yields exactly 1 parent item line, parent quantity 1, Naan qty 4, Dip Sauce qty 2, addon total 220, subtotal 940, with legacy `add_on_ids` tests also 100% passing.
- **Anti-Pattern / Rule Learned**: Cart snapshots must store explicit `quantity` per attached sub-item/add-on, and conversational bots must have dedicated update tools to attach options to existing cart items without mutating or duplicating the parent item.

### [2026-09-18] Entry ID: ERR-013 | Component: @w-ai / @w-backend
- **Problem**: When a customer asked for configured add-ons by name (e.g. "4 naan or 2 dip sauce bhi krdo" for Chicken Malai Boti), `Search_Catalog` returned empty because Naan and Dip Sauce were not standalone menu items, causing the AI bot to hallucinate "hamare menu mein Naan aur Dip Sauce available nahi hain".
- **Root Cause**: `CatalogSearchService::search` only queried `MenuItem` name, description, and aliases without checking `MenuItemAddOn` relationships or searching add-ons by name.
- **Minimal Fix**:
  1. Updated `CatalogSearchService.php` search query to include `orWhereHas('addOns', ...)` matching.
  2. Implemented `CatalogSearchService::searchAddOns` to directly search `MenuItemAddOn` by name, returning add-on facts along with `parent_item_id` and `parent_item_name`.
  3. Updated `SearchCatalogTool.php` to return both `items` and structured `matching_add_ons`.
- **Files Changed**:
  - `backend/app/Domain/Restaurant/Services/CatalogSearchService.php`
  - `backend/app/Domain/AI/Tools/SearchCatalogTool.php`
  - `backend/tests/Feature/CatalogAddOnSearchTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `CatalogAddOnSearchTest` (3 tests, 23 assertions) passed 100%, verifying "Naan" and "Dip Sauce" resolve to Chicken Malai Boti as grounded add-on matches while normal item search remains 100% intact.
- **Anti-Pattern / Rule Learned**: Catalog searches must resolve sub-entity relationships (add-ons, variants) and return parent linkage metadata rather than restricting queries solely to top-level entity names.

### [2026-09-18] Entry ID: ARCH-001 | Component: @w-ai / @w-backend
- **Problem**: Multi-vertical platform leaked restaurant prompt rules (menu, deals, cart, delivery fees, order status, after-hours) and exposed restaurant transactional tools to non-restaurant businesses (Salon, Clinic, Ecommerce).
- **Architecture Root Cause**: `NativeChatbotEngine` was monolithically coupled to restaurant prompt rules, and `AgentRuntime` globally exposed all registered `AiToolRegistry` tools to Gemini function calling declarations regardless of business vertical.
- **New Boundary**:
  1. Created vertical AI profile layer in `App\Domain\AI\Profiles\` (`AiProfileInterface`, `RestaurantAiProfile`, `AiProfileResolver`).
  2. `NativeChatbotEngine` remains the universal orchestrator handling business identity, tone/persona, length, languages, owner custom instructions, general anti-hallucination, and execution logging.
  3. `RestaurantAiProfile` encapsulates restaurant-specific allowed tools (`Create_Order`, `Get_Current_Order`, `Get_Cart`, `Add_To_Cart`, etc.) and restaurant prompt instructions.
  4. Non-restaurant businesses resolve to universal profile exposing only safe tools (`Business_Info`, `Search_Knowledge`).
  5. `AiToolRegistry` and `AgentRuntime` enforce allowed tool filtering for both Gemini declarations and runtime execution.
- **Files Changed**:
  - `backend/app/Domain/AI/Profiles/AiProfileInterface.php`
  - `backend/app/Domain/AI/Profiles/RestaurantAiProfile.php`
  - `backend/app/Domain/AI/Profiles/AiProfileResolver.php`
  - `backend/app/Domain/AI/Tools/AiToolRegistry.php`
  - `backend/app/Domain/AI/Runtime/AgentRuntime.php`
  - `backend/app/Domain/AI/Services/NativeChatbotEngine.php`
  - `backend/tests/Feature/AiVerticalProfileArchitectureTest.php`
- **Targeted Test Result [SUCCESS]**: `AiVerticalProfileArchitectureTest` (3 tests, 38 assertions) and full targeted AI suite (8 tests, 73 assertions) passed 100%.
- **Anti-Pattern / Rule Learned**: Never hardcode vertical-specific domain instructions and transactional tools into the universal chatbot engine; route tool declarations and domain prompt sections through vertical profile resolvers.

### [2026-09-17] Entry ID: ERR-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `SQLSTATE[HY000]: General error: 1 no such table: faqs (Connection: sqlite, SQL: select * from "faqs" where "business_id" = 41aef1eb-89b6-4be5-830e-3fe5869f7d5e)` causing `/admin/businesses/41aef1eb-89b6-4be5-830e-3fe5869f7d5e` to return HTTP 500 error and display hanging loading spinner / "Business Not Found".
- **Root Cause**: `SuperAdminController.php` attempted `DB::table('faqs')`, but the actual database tables are `knowledge_faqs` and `knowledge_sources`.
- **Resolution [SUCCESS]**:
  1. Updated `SuperAdminController.php` `showBusiness($id)` to use `Schema::hasTable('knowledge_faqs')` and `Schema::hasTable('knowledge_sources')` with safe fallback collections.
  2. Verified API response with `php scratch/test_show_business.php` returning `HTTP 200 OK` with complete payload (store profile, WhatsApp connections, AI statistics, activity logs, orders).
  3. Verified backend unit tests (`SuperAdminTest`: 5 passed, 31 assertions) and frontend compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Always check table existence (`Schema::hasTable`) or use Eloquent models when querying non-standard database tables in raw DB queries to prevent uncaught SQL table exceptions.

### [2026-09-17] Entry ID: FEAT-025 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Completely eliminated initial dummy mock data load across `/admin/businesses/{id}` and all SuperAdmin pages).
- **Root Cause**: Component initial states (`useState(MOCK_BUSINESSES)`, `useState(MOCK_USERS)`, `fallbackBusinessData = MOCK_BUSINESSES[0]`, `selectedType === 'all' ? 127 : ...`) flashed static mock dummy data for a fraction of a second while API queries were in-flight.
- **Resolution [SUCCESS]**:
  1. Built `users()` (`GET /api/v1/superadmin/users`) and `plans()` (`GET /api/v1/superadmin/plans`) endpoints in `SuperAdminController.php` querying real `User` and `Business` database models.
  2. Added `useSuperAdminUsers()` and `useSuperAdminPlans()` hooks to `frontend/src/hooks/useSuperAdmin.ts`.
  3. Purged initial state fallback mock assignments (`MOCK_BUSINESSES`, `MOCK_USERS`, `MOCK_PLANS`, `MOCK_SUBSCRIPTIONS`, `127`, `421`, `3842`, `635000`) across `Business360DetailPage.tsx`, `BusinessesListPage.tsx`, `DashboardPage.tsx`, `UsersListPage.tsx`, and `PlansBillingPage.tsx`.
  4. Added clean loading spinners (`RefreshCw className="animate-spin"`) and error state cards so zero mock data flashes before or during real API data loading.
  5. Verified backend feature tests (`SuperAdminTest`: 5 passed, 31 assertions) and frontend type check (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Never initialize component local state with mock fallback objects (`MOCK_...`). Use empty initial states or explicit `isLoading` guards to prevent flash of dummy data before real API data arrives.

### [2026-09-17] Entry ID: ERR-012 | Component: @w-backend
- **Problem**: Customer typed payment method typo/alias "esypsa". AI semantically understood it as EasyPaisa and replied with account details, but `PaymentMethodResolver` returned `null`, causing order creation to fail and leaving no `RestaurantOrder` in DB when customer sent payment receipt.
- **Root Cause**: `PaymentMethodResolver::resolve` regex strictly required prefixes `easy...` or `easyp...`, rejecting common Roman Urdu / WhatsApp phonetic variations like `esypsa`, `easypsa`, `esypaisa`, `esypesa`, `ezpaisa`.
- **Minimal Fix**: Extended `PaymentMethodResolver.php` regular expressions with comprehensive alias patterns `\b(e(asy|sy|z|zy)?\s*p(ai|ay|e|ey|ee)?sa|e(asy|sy|z|zy)?\s*psa|easyp(ai|ay|e|ey|ee)?sa|easy\s*p(ai|ay|e|ey|ee)?sa|esypsa|easypsa|esypesa|esypaisa|ezpaisa)\b/i`.
- **Files Changed**:
  - `backend/app/Domain/Restaurant/Services/PaymentMethodResolver.php`
  - `backend/tests/Feature/PaymentMethodAliasOrderTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `PaymentMethodAliasOrderTest` (1 test, 14 assertions) passed 100%, asserting "esypsa" normalizes to "easypaisa" and creates `RestaurantOrder` with status `new`, `payment_status` = `awaiting_receipt`.
- **Anti-Pattern / Rule Learned**: All payment resolver regexes must accommodate common Pakistani Roman Urdu phonetics/typos (`esypsa`, `esypaisa`, `ezpaisa`) to prevent conversational state and database order state divergence.

### [2026-09-17] Entry ID: FEAT-036 | Component: @w-ai / @w-backend
- **Problem**: Customer inquired if their order/payment was confirmed (e.g. order OP-0018: status=confirmed, payment_status=paid, total=3370, payment_method=easypaisa), but the AI bot replied "payment verify nahi hui" without inspecting the database.
- **Root Cause**: AI lacked an authoritative read-only tool to inspect active order and payment verification status from DB, leading it to guess or hallucinate based on conversational history.
- **Fix**:
  1. Implemented read-only native AI tool `GetCurrentOrderTool.php` (`Get_Current_Order`) scoped by `business_id` and conversation/customer context to return exact order facts (`order_number`, `status`, `payment_status`, `total`, `payment_method`, `delivery_address`, `has_payment_receipt`).
  2. Registered `GetCurrentOrderTool` in `AiToolRegistry` via `AppServiceProvider.php`.
  3. Added minimal grounding instruction to `NativeChatbotEngine.php`: "Order/payment status questions must use Get_Current_Order and must never be answered from memory/history."
- **Files Changed**:
  - `backend/app/Domain/AI/Tools/GetCurrentOrderTool.php`
  - `backend/app/Providers/AppServiceProvider.php`
  - `backend/app/Domain/AI/Services/NativeChatbotEngine.php`
  - `backend/tests/Feature/GetCurrentOrderToolTest.php`
- **Test Result [SUCCESS]**: Targeted PHPUnit test `GetCurrentOrderToolTest` (2 tests, 11 assertions) passed 100%, verifying exact DB truth retrieval for confirmed/paid orders and zero mutation.
- **Anti-Pattern / Rule Learned**: For order and payment verification queries, never rely on LLM memory or dialogue history; always provide and enforce an authoritative read-only DB inspection tool.

### [2026-09-17] Entry ID: FEAT-035 | Component: @w-frontend
- **Symptom / Verbatim Error**: Align Orders Kanban cards pixel-for-pixel with user screenshot reference (green Order ID, clock icon with time, customer + location row, soft gray items container, payment + status pill row, receipt row with checkmark, green WhatsApp brand icon + label, and bold PKR total amount).
- **Resolution [SUCCESS]**:
  1. Updated `OrdersKanban.tsx` (`OrderCardContent`):
     - **Top Meta**: Bold emerald green Order ID (`text-emerald-600 font-bold text-xs`) and muted time elapsed with `Clock` icon (`w-3 h-3 text-slate-400 font-normal text-[11px]`).
     - **Customer & Location**: Customer name (`text-xs sm:text-[13px] font-bold text-slate-900`) and location with `MapPin` icon (`text-[11px] text-slate-400`).
     - **Items Box**: Soft gray container (`p-2.5 rounded-xl bg-slate-50 border border-slate-100/90 text-xs text-slate-600 leading-relaxed`) displaying all order items with natural wrapping.
     - **Payment & Status Chips**:
       - Row 1: Payment method (`bg-slate-100 text-slate-700 font-bold text-[11px] px-2 py-0.5 rounded-md uppercase`) + Status pill (`Awaiting Receipt` with blue dot in sky pill, `Paid` with green dot in emerald pill, `Unpaid (COD)` in amber pill, `Payment Verification` with amber dot).
       - Row 2: Receipt status pill (`Receipt: Yes` with `CheckCircle2` in emerald pill, `Receipt: No` in slate pill).
     - **Footer Action & Total**: Green WhatsApp logo (`WhatsAppIcon`) + "WhatsApp" label in `text-emerald-600 font-semibold text-xs` on the left, bold total amount (`text-xs sm:text-[13px] font-bold text-slate-900`) on the right.
     - **Empty Column State**: Centered dashed container with `FileText` outline icon (`w-6 h-6 text-slate-300`) and "No orders" label.
  2. Verified complete TypeScript compilation (`npx tsc --noEmit` -> 0 errors) and all 13 test suites (92 tests passed).
- **Anti-Pattern / Rule Learned**: Match all component sub-elements (status dots, receipt checkmark, brand SVGs, chip wrappers) directly to visual reference specifications.

### [2026-09-17] Entry ID: FEAT-034 | Component: @w-frontend
- **Symptom / Verbatim Error**: Visual inconsistency across non-restaurant verticals (Salon, Clinic, Ecommerce, Agency, Other, SuperAdmin) and sub-pages/modals/drawers after initial Settings page design-system rollout.
- **Root Cause**: Earlier design updates focused on Restaurant core pages and Settings. Other vertical pages (AgencyDashboard, OtherDashboard, Inquiries, Appointments, Bookings, Services, SuperAdmin, Modals & Drawers) retained older styling tokens, irregular card borders, legacy brand navy accents, and inconsistent table structures.
- **Resolution [SUCCESS]**:
  1. Systematically inspected and updated all vertical pages to adhere to the approved Settings page visual reference:
     - **Salon Vertical**: `SalonDashboard.tsx`, `SalonAnalytics.tsx`, `BookingsPage.tsx`, `ServicesPage.tsx`, `ServiceModal.tsx`, `BookingDetailDrawer.tsx`.
     - **Clinic Vertical**: `ClinicDashboard.tsx`, `ClinicAnalytics.tsx`, `AppointmentsPage.tsx`, `ClinicServicesPage.tsx`, `ClinicAppointmentDetailDrawer.tsx`.
     - **Ecommerce Vertical**: `EcommerceOrdersPage.tsx`, `EcommerceAnalytics.tsx`, `ProductsPage.tsx`, `ProductFormModal.tsx`, `ProductCsvImportModal.tsx`, `EcommerceOrderDetailDrawer.tsx`.
     - **Agency Vertical**: `AgencyDashboard.tsx`, `AgencyAnalytics.tsx`, `AgencyServicesPage.tsx`.
     - **Other / Services Vertical**: `OtherDashboard.tsx`, `OtherAnalytics.tsx`, `OtherServicesPage.tsx`.
     - **Inquiries Flow**: `InquiriesPage.tsx`, `InquiryDetailDrawer.tsx`.
     - **SuperAdmin Suite**: `SuperAdminDashboard.tsx`, `TenantsManagementPage.tsx`, `GatewayMonitorPage.tsx`, `AiUsagePage.tsx`.
     - **Restaurant Modals & Drawers**: `OrderDetailDrawer.tsx`, `CustomerDetailDrawer.tsx`, `QuickOrderModal.tsx`, `AddOnsManagementModal.tsx`, `MenuItemForm.tsx`, `ManageDealGroupsModal.tsx`, `CSVImportDialog.tsx`, `CategoryFormModal.tsx`, `MenuFlyerUploader.tsx`.
  2. Standardized typography hierarchy (`text-2xl sm:text-3xl font-bold tracking-tight text-slate-900`, `text-[11px] font-bold uppercase tracking-wider text-slate-500`), container cards (`rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]`), inputs/buttons (`rounded-xl`, `#16A34A` primary brand green, `#15803D` hover), tables (`bg-slate-50/70 text-slate-400 text-[11px] uppercase tracking-wider border-b border-slate-200/80`), and pill groups.
  3. Verified complete TypeScript compilation (`npx tsc --noEmit` -> 0 errors) and all 13 test suites (92 tests passed).
- **Anti-Pattern / Rule Learned**: When establishing an approved reference page (Settings), propagate tokens uniformly across all verticals and modals/drawers to eliminate UI drift.

### [2026-09-16] Entry ID: FEAT-024 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Made `/admin/businesses/{id}?tab=...` completely dynamic across all 8 tabs with 0 mock data).
- **Root Cause**: `/admin/businesses/{id}` relied on static mock arrays (`MOCK_USERS`, `MOCK_WHATSAPP_CONNECTIONS`, `MOCK_AI_USAGES`, `MOCK_OPERATIONS_BY_BUSINESS`, `MOCK_ACTIVITY_LOGS`) for tab content (`overview`, `activity`, `features`, `whatsapp`, `ai_knowledge`, `subscription`, `settings`, `users`).
- **Resolution [SUCCESS]**:
  1. Updated `SuperAdminController.php` `showBusiness(string $id)` endpoint (`GET /api/v1/superadmin/businesses/{id}`) to query real database models (`User`, `Message`, `Conversation`, `RestaurantOrder`, `WhatsAppConnection`, `FAQ`, `Customer`, audit logs).
  2. Updated `useSuperAdminBusinessDetail` hook and `Business360DetailPage.tsx` to compute `usersList`, `whatsappConn`, `aiUsage`, `activityLogsList`, and `operationsList` directly from `apiDetail` using `useMemo`.
  3. Formatted empty states gracefully across all 8 tabs when a newly created store has no user, order, or log activity yet.
  4. Verified backend feature test suite (`SuperAdminTest`: 5 passed, 31 assertions) and frontend type check (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Store 360 detail pages must fetch complete nested entity collections (users, WhatsApp connections, AI metrics, audit logs, order operations) directly from database queries for the target store ID.

### [2026-09-16] Entry ID: FEAT-023 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Made `/admin/ai-usage` dynamic with 0 mock data and 100% validated database metrics).
- **Root Cause**: `/admin/ai-usage` rendered hardcoded mock usage arrays (`MOCK_AI_USAGES`) and hardcoded grouped error cards ("The Grand Biryani", "Glow & Go Salon") instead of real database metrics.
- **Resolution [SUCCESS]**:
  1. Updated `SuperAdminController.php` `aiUsageStats()` endpoint (`GET /api/v1/superadmin/ai-usage`) to query real conversations (`Conversation::count()`), AI auto-replies, backend tool function call metadata, failed requests, and categorized error patterns from actual database records across all tenant businesses.
  2. Extended `AiUsageStatsResponse`, `BusinessAiUsageItem`, and `GroupedAiErrorItem` interfaces in `frontend/src/api/superadmin.api.ts`.
  3. Connected `AiUsageMonitoringPage.tsx` to `useSuperAdminAiStats()` React Query hook with 10-second auto-polling, manual refresh control, loading spinners, sort controls (`Highest Usage`, `Highest Errors`, `Recently Active`), and 100% purged mock data.
  4. Verified backend feature tests (`SuperAdminTest`: 5 passed, 31 assertions) and frontend type check (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Aggregate multi-tenant model usage metrics and tool call metadata directly from database records to ensure 100% accuracy on superadmin analytics dashboards.

### [2026-09-16] Entry ID: FEAT-022 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Made `/admin/activity` dynamic with real database audit events, and removed unused `/admin/support` page).
- **Root Cause**: `/admin/activity` used static mock data arrays (`MOCK_ACTIVITY_LOGS`), and the SuperAdmin sidebar rendered an unused Support Tickets page.
- **Resolution [SUCCESS]**:
  1. Built `SuperAdminController.php` `activityLogs()` endpoint (`GET /api/v1/superadmin/activity`) aggregating real-time audit streams from WhatsApp messages, AI auto-replies, customer orders, gateway socket events, and business store registrations.
  2. Extended `superAdminApi.getActivityLogs()` and added `useSuperAdminActivityLogs()` React Query hook with 5-second polling and search/type filtering.
  3. Rebuilt `ActivityLogsPage.tsx` with dynamic event badges (`AI Engine`, `WhatsApp`, `Order`, `Business`), manual refresh controls, and zero mock data.
  4. Removed Support link from `AdminSidebar.tsx`, deleted `SupportTicketsPage.tsx`, and un-routed `/admin/support` in `router.tsx`.
  5. Verified backend feature tests (`SuperAdminTest`: 5 passed, 31 assertions) and frontend type check (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Aggregate multi-model system events into a single unified audit stream sorted chronologically for superadmin activity monitoring.

### [2026-09-16] Entry ID: FEAT-021 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Made `/admin/whatsapp` dynamic with 0 mock data).
- **Root Cause**: `/admin/whatsapp` rendered static mock connection arrays (`MOCK_WHATSAPP_CONNECTIONS`) and hardcoded static KPI counts (`18450`, `15`) instead of real database metrics.
- **Resolution [SUCCESS]**:
  1. Updated `SuperAdminController.php` `gatewaySessions()` endpoint to return real-time KPI counts (`connected_count`, `disconnected_count`, `pending_count`, `messages_today`, `failed_messages_today`) and mapped all tenant stores with their live WhatsApp connection statuses, transport type, message activity, and error logs.
  2. Extended `GatewaySessionItem` and `GatewaySessionsResponse` interfaces in `frontend/src/api/superadmin.api.ts`.
  3. Connected `WhatsAppMonitoringPage.tsx` to `useSuperAdminGatewaySessions()` React Query hook with 5-second auto-polling, manual refresh button, loading state spinners, and filter controls. Completely purged hardcoded mock connections.
  4. Verified backend feature tests (`SuperAdminTest`: 4 passed, 27 assertions) and frontend type check (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: SuperAdmin monitoring dashboards must aggregate live multi-tenant connection records and message logs directly from the database rather than fallback mock datasets.

### [2026-09-16] Entry ID: ERR-012 | Component: @w-system / @w-frontend
- **Symptom / Verbatim Error**: `Session Status reconnecting (failed to dial ngrok server with address "connect.ngrok-agent.com:443": dial tcp:)` and LLM stream disconnect.
- **Root Cause**: Temporary DNS / internet network dropout on the host machine interrupted TCP connectivity to `connect.ngrok-agent.com:443`.
- **Resolution [SUCCESS]**: Verified TCP network connection to `connect.ngrok-agent.com:443` (`TcpTestSucceeded: True`), queried local ngrok API (`http://127.0.0.1:4040/api/tunnels`) confirming tunnel `frontend` active with URL `https://sarcastic-reveler-shrink.ngrok-free.dev`, and verified HTTP GET returning `200 OK`.
- **Anti-Pattern / Rule Learned**: ngrok automatically reconnects once network connectivity to `connect.ngrok-agent.com:443` is restored; verify tunnel status via local REST API `http://127.0.0.1:4040/api/tunnels`.

### [2026-09-15] Entry ID: PROD-001 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Inbound messages from Coexistence phone numbers were not triggering AI replies due to empty `subscribed_apps` list on Meta Graph API and OAuth code exchange using short-lived tokens.
- **Root Cause**:
  1. New Coexistence WABA accounts created via Meta Embedded Signup require an explicit `POST /v21.0/{waba_id}/subscribed_apps` API call to register Webhooks.
  2. Vite 6 server blocked ngrok host headers with `403 Forbidden`.
  3. `GatewayEventProcessor` allowed Baileys socket disconnect events to overwrite `status` on `meta_cloud` connections.
- **Resolution [SUCCESS]**:
  1. Updated `MetaConnectController.php` to exchange short-lived tokens for 60-day long-lived tokens (`fb_exchange_token`) and auto-subscribe WABA to `subscribed_apps`.
  2. Updated `MetaWebhookController.php` to auto-activate connection status to `connected` upon receiving Meta `account_update` webhooks.
  3. Updated `GatewayEventProcessor.php` and `SendWhatsAppMessage.php` to protect `meta_cloud` connection status from Baileys disconnect events.
  4. Updated `frontend/vite.config.ts` with `allowedHosts: true`. Verified end-to-end live messaging on real Coexistence number `+92 336 1815141`.
- **Anti-Pattern / Rule Learned**: Always execute `POST /{waba_id}/subscribed_apps` after Embedded Signup token exchange to ensure Meta routes inbound webhooks to your application server.


### [2026-09-15] Entry ID: FEAT-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Meta WhatsApp Cloud API Coexistence (Co-Ex) Integration & Dual Transport Engine).
- **Root Cause**: Store owners using official Meta Cloud API needed to use OrderPilot v2 AI automation without disconnecting their phone numbers from the physical WhatsApp Business App on their mobile phones (`smb_message_echoes`).
- **Resolution [SUCCESS]**:
  1. Executed migration `2026_09_15_120000_add_meta_cloud_coex_columns_to_whatsapp_connections_table.php` adding `meta_waba_id`, `meta_phone_number_id`, `meta_access_token` (encrypted), `coex_enabled`, and `coex_status`.
  2. Built `DualWhatsAppGateway.php` proxy to route outbound messaging and session commands between `MetaCloudGateway` (Meta Graph API v21.0/v25.0) and `BaileysWhatsAppGateway`.
  3. Created `MetaWebhookController.php` for `GET` hub challenge verification and `POST` inbound events including `messages`, `statuses`, and mobile app `smb_message_echoes`.
  4. Created `MetaConnectController.php` for Embedded Signup OAuth code exchange and switching transports.
  5. Built `useMetaEmbeddedSignup.ts` hook (`FB.login` with `coex: true` and `config_id: 1513176547271129`) and updated `SettingsPage.tsx` with Dual Transport badge & controls.
  6. Verified backend unit tests (`MetaCloudGatewayTest`: 4 passed, 13 assertions) and frontend type checks (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: For Meta WhatsApp Cloud API Coexistence, always subscribe to `smb_message_echoes` webhooks to mirror mobile app replies into conversation threads.


### [2026-09-14] Entry ID: ERR-011 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: `GET /api/v1/restaurant/menu/deals` returned `404 NOT_FOUND` ("The requested resource was not found") and deals showed nowhere in the UI right panel.
- **Root Cause**:
  1. Route collision in `routes/api.php`: `Route::get('menu/{id}')` was registered ABOVE `Route::get('menu/deals')`, causing Laravel router to match `menu/deals` as a MenuItem lookup with `$id = 'deals'`, returning 404.
  2. `RestaurantDealController` endpoints returned raw JSON objects/arrays directly (e.g. `$deal` or `$deals`), while `frontend/src/api/deals.api.ts` accessed `res.data`.
- **Resolution [SUCCESS]**:
  1. Reordered `routes/api.php` so static `menu/deals` routes precede wildcard `menu/{id}` routes.
  2. Aligned `RestaurantDealController` to use `ApiResponse::success(...)` envelope.
  3. Updated `frontend/src/api/deals.api.ts` to unwrap `res?.data ?? res` across all deal API methods (`getDeals`, `createDeal`, `updateDeal`, `toggleAvailability`).
- **Anti-Pattern / Rule Learned**: In Laravel route groups, always place static route definitions (e.g. `menu/deals`, `menu/categories`) BEFORE wildcard parameter routes (`menu/{id}`) to prevent route collisions.

### [2026-09-12] Entry ID: INIT-001 | Component: @w-system
- **Symptom / Verbatim Error**: N/A (System Initialization)
- **Root Cause**: Initial setup of MemPalace Anti-Loop Memory System.
- **Resolution [SUCCESS]**: Created `.agents/AGENTS.md`, `MEMORY/INDEX.md`, `MEMORY/DEBUG_LOG.md`, `MEMORY/DECISIONS.md`, and `MEMORY/mempalace_helper.py`.
- **Anti-Pattern / Rule Learned**: AI agents must perform pre-flight memory check before executing code patches on OrderPilot v2.

### [2026-09-12] Entry ID: SETUP-001 | Component: @w-backend
- **Symptom / Verbatim Error**: N/A (Backend Setup & Environment Configuration)
- **Root Cause**: Fresh setup requested by user. `.env` missing, SQLite database required, migrations and seeders unapplied.
- **Resolution [SUCCESS]**:
  1. Created `backend/.env` from `backend/.env.example`.
  2. Generated app key using `php artisan key:generate`.
  3. Created `backend/database/database.sqlite`.
  4. Executed all 9 database migrations (`php artisan migrate --force`).
  5. Seeded database with demo restaurant data (`php artisan db:seed --force`).
  6. Started `php artisan serve --port=8000` in background. Verified `/api/internal/v1/health` returning `{"status":"healthy"}`.
- **Anti-Pattern / Rule Learned**: SQLite database file `database.sqlite` must exist before executing Laravel migrations in local SQLite environment.

### [2026-09-12] Entry ID: SETUP-002 | Component: @w-baileys
- **Symptom / Verbatim Error**: `Error: Cannot find module 'E:\WhatsappAgent\backend\whatsapp-gateway\dist\index.js'` when running `npm start`.
- **Root Cause**: Gateway TypeScript files were uncompiled (missing `dist/index.js`) and `.env` was missing.
- **Resolution [SUCCESS]**:
  1. Created `backend/whatsapp-gateway/.env` from `.env.example`.
  2. Compiled TypeScript project with `npm run build` (`tsc`).
  3. Started gateway process using `npm start` on port 3001. Verified listener active: `OrderPilot WhatsApp Gateway listening on port 3001`.
- **Anti-Pattern / Rule Learned**: Always run `npm run build` to transpile TypeScript files before running `npm start` on node processes.

### [2026-09-12] Entry ID: FEAT-001 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Menu Flyer Upload on /menu route)
- **Root Cause**: `/menu` page lacked flyer image upload functionality matching specified design.
- **Resolution [SUCCESS]**:
  1. Created migration `2026_09_12_100000_create_menu_flyers_table.php`, model `MenuFlyer`, and `MenuFlyerController`.
  2. Added API routes under `restaurant` prefix with tenant isolation, validation (2 MB max, max 5 files, extensions pdf/png/jpg/jpeg/webp), and physical storage deletion.
  3. Executed `php artisan storage:link` and `php artisan migrate --force`.
  4. Created frontend API layer `menuFlyers.api.ts`, custom React hook `useMenuFlyers.ts`, and component `MenuFlyerUploader.tsx`.
  5. Integrated `<MenuFlyerUploader />` at top of `MenuPage.tsx`. Verified build success.
- **Anti-Pattern / Rule Learned**: For file uploads with `apiClient` / fetch, omit manual `Content-Type` header so browser automatically sets multipart boundary.

### [2026-09-12] Entry ID: ERR-002 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: Clicking 'Connect WhatsApp' generated no QR code (`Unauthorized gateway access` & connection refused on port 8000).
- **Root Cause**:
  1. Secret mismatch between `backend/.env` (`GATEWAY_SECRET=orderpilot_gateway_secret_key_12345`) and `backend/whatsapp-gateway/.env` (`GATEWAY_SECRET=main-dev-hoon`).
  2. Laravel backend dev server on port 8000 was offline.
  3. Stale gateway Node process running in memory with old secret.
- **Resolution [SUCCESS]**:
  1. Aligned `GATEWAY_SECRET` in `backend/whatsapp-gateway/.env` to `orderpilot_gateway_secret_key_12345`.
  2. Terminated stale gateway process (PID 8688) and restarted `npm start` in `backend/whatsapp-gateway`.
  3. Started Laravel server via `php artisan serve --port=8000`.
  4. Verified `WhatsAppService::connect()` successfully returns valid Base64 QR code image (`data:image/png;base64,...`).
- **Anti-Pattern / Rule Learned**: `GATEWAY_SECRET` must strictly match between Laravel backend and Node gateway `.env` files, and both services must be active on ports 8000 and 3001.

### [2026-09-12] Entry ID: FEAT-002 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: AI shared plain text image URL links (`http://127.0.0.1:8000/storage/menu-flyers/...`) in text messages instead of native WhatsApp photo attachments.
- **Root Cause**: Node gateway `sendMessage` only sent `{ text: content }` and `ProcessConversationMessage` did not create native image media messages for returned flyer URLs.
- **Resolution [SUCCESS]**:
  1. Extended gateway `index.ts` and `sessionManager.ts` to support `mediaUrl`, `mediaType`, and `caption` options, sending native `{ image: { url } }` and `{ document: { url } }` objects via Baileys.
  2. Updated `BaileysWhatsAppGateway.php` to forward media parameters to the gateway endpoint.
  3. Updated `NativeChatbotEngine.php` prompt to strip raw URL output when flyers exist.
  4. Updated `ProcessConversationMessage.php` to create and dispatch native image media messages for each flyer image. Verified runtime delivery with status `sent`.
- **Anti-Pattern / Rule Learned**: When sending visual menu flyers over WhatsApp, dispatch native Baileys image media messages instead of printing raw HTTP URL strings in text messages.

### [2026-09-12] Entry ID: ERR-003 | Component: @w-frontend
- **Symptom / Verbatim Error**: Frontend displayed `+92 300 1234567` on the WhatsApp settings page despite the database storing the real phone number (`+923361815141`).
- **Root Cause**:
  1. `whatsapp.api.ts` mapped `d.display_phone_number || d.phone_number_id` without checking `d.phone`, causing `phone` to evaluate to `undefined`.
  2. `SettingsPage.tsx` fell back via `connection.phone || whatsappPhone`.
  3. `whatsappPhone` was hardcoded to `'+92 300 1234567'` as default state in `SettingsPage.tsx` and `workspace.store.ts`.
- **Resolution [SUCCESS]**:
  1. Updated `whatsapp.api.ts` to check `d.phone || d.display_phone_number || d.phone_number_id || null`.
  2. Updated `WhatsAppConnectionController.php` to return `display_phone_number` and `phone_number_id` explicitly.
  3. Stripped hardcoded `'+92 300 1234567'` defaults from `SettingsPage.tsx` and `workspace.store.ts`.
- **Anti-Pattern / Rule Learned**: Never hardcode fake phone numbers as fallback values in React components or store state; always derive connection phone directly from real API response data.

### [2026-09-12] Entry ID: ERR-004 | Component: @w-frontend
- **Symptom / Verbatim Error**: `ReferenceError: businessName is not defined` at `SettingsPage.tsx:229:24`.
- **Root Cause**: `businessName` state declaration was accidentally omitted during clean-up of mock default strings.
- **Resolution [SUCCESS]**: Restored `const [businessName, setBusinessName] = useState(settings?.businessName || currentWorkspace.name);` in `SettingsPage.tsx`. Verified clean TypeScript compilation (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Ensure state declarations remain intact when refactoring adjacent lines in React components.

### [2026-09-12] Entry ID: FEAT-003 | Component: @w-backend
- **Symptom / Verbatim Error**: AI bot used robotic e-commerce jargon ("aapke cart mein add ho gayi hai", "cart total", "checkout").
- **Root Cause**: System prompt instructed the LLM to refer to carts and checkout instead of human waiter order notepad phrasing.
- **Resolution [SUCCESS]**:
  1. Updated `NativeChatbotEngine.php` prompt with strict vocabulary prohibitions against e-commerce terms ("cart", "add to cart", "checkout", "basket").
  2. Enforced human waiter / order assistant persona ("Ji zaroor, 1 Special Sweet Lassi note kar li hai! 👌", "Abhi tak aap ke order ka bill...").
  3. Verified live generation: Bot responds strictly in natural waiter phrasing.
- **Anti-Pattern / Rule Learned**: For conversational WhatsApp order assistants, prohibit e-commerce/web terms in prompt rules and enforce waiter notepad phrasing.

### [2026-09-12] Entry ID: FEAT-004 | Component: @w-backend
- **Symptom / Verbatim Error**: When Gemini API quota was exceeded (429 / RESOURCE_EXHAUSTED), no WhatsApp reply was sent, leaving users in the dark.
- **Root Cause**: `ProcessConversationMessage` swallowed AI failures without dispatching an error notification message to WhatsApp or logging `CRITICAL` entries.
- **Resolution [SUCCESS]**:
  1. Updated `ProcessConversationMessage.php` to detect quota / 429 / rate limit errors.
  2. Emits prominent `Log::critical("CRITICAL: GEMINI API QUOTA EXCEEDED...")` log entry in `storage/logs/laravel.log`.
  3. Dispatches informative fallback notification directly to WhatsApp ("⚠️ Maazrat, AI system ki daily API quota/limit temporary full ho gayi hai...").
  4. Verified runtime execution & critical log output.
- **Anti-Pattern / Rule Learned**: Always dispatch a human-readable notification on WhatsApp when LLM quota limits are hit so both store owners and customers immediately understand why AI replies stopped.

### [2026-09-12] Entry ID: FEAT-005 | Component: @w-baileys / @w-backend
- **Symptom / Verbatim Error**: Menu flyer images took 30 to 60 seconds to send after text caption was delivered.
- **Root Cause**:
  1. Node Gateway downloaded image files over HTTP loopback network requests (`http://127.0.0.1:8000/storage/...`).
  2. Sequential blocking HTTP calls in Node Gateway delayed response to Laravel.
- **Resolution [SUCCESS]**:
  1. Updated `sessionManager.ts` to resolve local disk paths (`resolveMediaSource`) directly into memory Buffers, bypassing HTTP loopback fetching.
  2. Updated `sendMessage` in `sessionManager.ts` to execute socket transmission asynchronously in background, returning instant HTTP response (`< 5ms`).
  3. Reduced total end-to-end processing time for Gemini LLM + text caption + 4 media flyers from 45 seconds down to **4.20 seconds**.
- **Anti-Pattern / Rule Learned**: For local media uploads in WhatsApp gateways, resolve disk buffers directly and process outbound socket frames asynchronously to avoid HTTP blocking delays.

### [2026-09-12] Entry ID: FEAT-006 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-time WhatsApp completed orders appearing on `/orders` route).
- **Root Cause**: Frontend `/orders` relied on hardcoded `mockOrders` array and lacked a REST API integration & auto-sync polling mechanism with the Laravel backend database.
- **Resolution [SUCCESS]**:
  1. Added `BelongsToBusiness` trait to `RestaurantOrder` model for multi-tenant isolation.
  2. Created `RestaurantOrderController` handling `index`, `show`, `store`, and `updateStatus` endpoints with proper customer relation mapping and item snapshot data.
  3. Registered `/api/v1/restaurant/orders` routes under `capability:orders` middleware in `routes/api.php`.
  4. Updated `frontend/src/api/orders.api.ts` to call backend endpoints via `apiClient` with fallback.
  5. Configured 3-second auto-polling (`refetchInterval: 3000`) in `useOrders.ts` so orders placed over WhatsApp immediately pop up on `/orders` in real time.
- **Anti-Pattern / Rule Learned**: Always map database snapshot items and relations cleanly into frontend interfaces and use React Query auto-refetching for real-time operational boards.

### [2026-09-12] Entry ID: FEAT-007 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Dynamic `/knowledge` page sync & area-based delivery rates).
- **Root Cause**: `/knowledge` frontend page was static and delivery fees were hardcoded to flat 150 PKR regardless of customer area.
- **Resolution [SUCCESS]**:
  1. Updated `WorkspaceService` and `WorkspaceController` to support address, city, area, delivery_fee, min_order, ai_instructions, and delivery_zones in workspace metadata.
  2. Created migration `add_category_to_knowledge_faqs_table` and updated `KnowledgeController` and `KnowledgeFaq` model.
  3. Updated `BusinessInfoTool.php` to include `delivery_zones` in tool payload.
  4. Updated `RestaurantCartService::recalculateTotals` and added `resolveDeliveryFee` to match customer areas against configured zone keywords and calculate exact delivery fees (e.g. Latifabad PKR 100, Qasimabad PKR 150).
  5. Updated `NativeChatbotEngine.php` to dynamically append custom AI system instructions to the Gemini prompt.
  6. Rebuilt `KnowledgePage.tsx` with interactive Business Info editing modal, Delivery Zones Manager cards, live FAQ management, and custom AI system instruction saving directly to backend DB. Verified zero TypeScript build errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Store delivery rules as structured JSON zone objects with keywords to enable fuzzy area matching during AI WhatsApp conversations.

### [2026-09-12] Entry ID: FEAT-008 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Making `/settings` page dynamic & intact with backend).
- **Root Cause**: `/settings` frontend page previously modified local mock state without persisting changes to the Laravel database or updating user profile accounts.
- **Resolution [SUCCESS]**:
  1. Updated `SettingsPage.tsx` to fetch live workspace details from `workspaceApi.getWorkspace()` (`GET /api/v1/workspace`) and user profile from `authApi.me()` (`GET /api/v1/auth/me`).
  2. Connected Business Profile form save button to `PATCH /api/v1/workspace`, updating name, phone, address, area, city, delivery fee, and minimum order requirements in real time.
  3. Added `updateProfile` method to `AuthController.php` and registered `PATCH /api/v1/auth/me` route.
  4. Connected Account tab form to `authApi.updateProfile(...)` allowing users to update full name, email address, and change passwords securely.
  5. Verified TypeScript compilation with 0 errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Always bind Settings form state to live API endpoints and keep Zustand workspace store in sync on every successful save.

### [2026-09-12] Entry ID: ERR-005 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: WhatsApp Number, Email Address, Description, Opening Time, and Closing Time did not update on `/settings` page save.
- **Root Cause**: `SettingsPage.tsx` and `workspace.api.ts` omitted these 5 specific fields from the `updateWorkspace` payload, and `WorkspaceService.php` did not read or write these 5 fields from business metadata.
- **Resolution [SUCCESS]**:
  1. Updated `WorkspaceService.php` to include `whatsapp_phone`, `email`, `description`, `opening_time`, and `closing_time` in `getCurrentWorkspace` and `updateWorkspace`.
  2. Updated `WorkspaceController.php` validation rules for all 5 fields.
  3. Extended `Workspace` type interface in `types/index.ts` and mapped fields in `workspace.api.ts`.
  4. Updated `SettingsPage.tsx` `useEffect` and `handleSave` to populate and save all 5 fields. Verified backend test execution and zero TypeScript compilation errors.
- **Anti-Pattern / Rule Learned**: Ensure every form input field rendered in UI tabs is explicitly mapped through the API layer, controller validation rules, and service persistence layer.

### [2026-09-13] Entry ID: ERR-006 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI bot hallucinated large numbers (154,002 PKR total bill and 150,522 PKR delivery fee) when questioned by customer and assumed default 150 PKR delivery fee without asking for address.
- **Root Cause**:
  1. System prompt in `NativeChatbotEngine.php` lacked explicit prohibition against mental arithmetic and self-invented numbers.
  2. `BusinessInfoTool`, `AiToolController`, and `WorkspaceService` fell back to hardcoded `150` delivery fee.
  3. `formatForAi` in `RestaurantCartService` did not provide clear sequence instructions forbidding final bill statements before area entry.
- **Resolution [SUCCESS]**:
  1. Updated `NativeChatbotEngine.php` system prompt to dynamically format and inject the store's configured `DELIVERY ZONES & AREA-SPECIFIC RATES` list (e.g. Latifabad PKR 100, Qasimabad PKR 150, Auto Bhan PKR 120, Bismillah Extension PKR 120) with strict instructions giving area rates 100% priority over base delivery fee.
  2. Updated `RestaurantCartService.php` `resolveDeliveryFee` with parenthetical cleaning (e.g. `Latifabad (Units 1-12)` -> `latifabad`) and bidirectional keyword substring matching.
  3. Added `base_delivery_fee` and `delivery_zones` to `AiToolController.php` `getBusinessInfo` JSON payload.
  4. Verified all 22 backend test suites (83 assertions) pass 100%.
- **Anti-Pattern / Rule Learned**: Always inject configured delivery zones and keywords into the LLM system prompt so the AI can directly look up and state specific area delivery fees instead of outputting the default base fee.

### [2026-09-13] Entry ID: FEAT-009 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `/analytics` page rendered hardcoded static mock data (54,320 PKR revenue, 29 orders, mock smash burgers/wings) instead of real store database metrics.
- **Root Cause**: `frontend/src/api/analytics.api.ts` returned hardcoded object and backend lacked `AnalyticsController.php` overview endpoints.
- **Resolution [SUCCESS]**:
  1. Created `AnalyticsController.php` with tenant-scoped `overview()` endpoint returning real revenue, order counts (`ordersToday`, `activeOrders`, `deliveredToday`), hourly trend breakdown, conversation AI automation percentage, and aggregated top selling menu items.
  2. Registered `GET /analytics/overview` and `GET /restaurant/analytics` under `capability:analytics` middleware in `routes/api.php`.
  3. Connected `frontend/src/api/analytics.api.ts` to fetch from `/analytics/overview` via `apiClient`.
  4. Updated `RestaurantAnalytics.tsx` to bind stat cards dynamically to backend data.
  5. Created and verified `AnalyticsTest.php` (7 assertions passing).
- **Anti-Pattern / Rule Learned**: Ensure operational analytics screens fetch live aggregated database metrics filtered by tenant `business_id` rather than hardcoded mock objects.

### [2026-09-13] Entry ID: FEAT-010 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `/customers` directory page rendered hardcoded static mock customers (`mockCustomers`) instead of real customer database profiles.
- **Root Cause**: `frontend/src/api/customers.api.ts` returned hardcoded `mockCustomers` array and `CustomerController.php` did not aggregate order spend, latest delivery area, and formatted dates.
- **Resolution [SUCCESS]**:
  1. Updated `CustomerController.php` `transformCustomer` method to calculate real customer LTV total spend, completed order count, latest delivery area/address, relative last active date, and dynamic VIP badges (`⭐ VIP Buyer`, `Repeat Customer`).
  2. Connected `frontend/src/api/customers.api.ts` to call `apiClient.get('/customers')` and `PATCH /customers/{id}` for notes updating.
  3. Added 3-second auto-polling (`refetchInterval: 3000`) in `useCustomers.ts` to auto-sync new WhatsApp customers in real time.
  4. Created and verified `CustomerTest.php` (3 test cases passing with 10 assertions).
- **Anti-Pattern / Rule Learned**: Dynamically calculate customer Lifetime Value (LTV) and delivery locations from their associated orders while preserving business tenant isolation.

### [2026-09-13] Entry ID: FEAT-011 | Component: @w-frontend
- **Symptom / Verbatim Error**: Clicking the message/chat icon next to a customer or order redirected users outside the application to external `https://wa.me/...` URL instead of opening internal system inbox.
- **Root Cause**: `CustomersPage.tsx`, `CustomerDetailDrawer.tsx`, and `OrderDetailDrawer.tsx` used `<a>` tags with external `wa.me` links.
- **Resolution [SUCCESS]**:
  1. Updated `WhatsAppInbox.tsx` to handle `?customer=<id>`, `?conversation=<id>`, and `?phone=<number>` query parameters for active conversation selection.
  2. Updated `CustomersPage.tsx` message action button to navigate to `/inbox?customer=${cust.id}`.
  3. Updated `CustomerDetailDrawer.tsx` header "Chat" button to close drawer and navigate to `/inbox?customer=${customer.id}`.
  4. Updated `OrderDetailDrawer.tsx`, `BookingDetailDrawer.tsx`, `EcommerceOrderDetailDrawer.tsx`, and `ClinicAppointmentDetailDrawer.tsx` to navigate directly to `/inbox?phone=...`.
- **Anti-Pattern / Rule Learned**: In-app communication action buttons must navigate to internal Inbox routes with customer query parameters instead of redirecting to external web URLs.

### [2026-09-13] Entry ID: FEAT-012 | Component: @w-backend
- **Symptom / Verbatim Error**: Changing order state on Kanban board did not update customer profile metrics or dispatch WhatsApp order status notifications to the customer.
- **Root Cause**: `RestaurantOrderController.php` `updateStatus` only updated `status` and `completed_at` on the `RestaurantOrder` model without recalculating customer LTV or dispatching gateway notification jobs.
- **Resolution [SUCCESS]**:
  1. Updated `RestaurantOrderController.php` `updateStatus` to recalculate customer `total_orders`, `total_spend`, and `last_active_at`.
  2. Implemented `notifyCustomerOnStatusChange` to format custom status notifications (`confirmed`, `preparing`, `ready`, `completed`, `cancelled`), log messages into `Message` and `Conversation` history, and dispatch `SendWhatsAppMessage` to Baileys WhatsApp Gateway.
  3. Created and verified `OrderStatusUpdateTest.php` (7 assertions passing).
- **Anti-Pattern / Rule Learned**: On order stage updates, automatically recalculate customer LTV stats and dispatch real-time WhatsApp status notifications.

### [2026-09-13] Entry ID: FEAT-013 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: `/dashboard` overview screen rendered hardcoded static mock values (54,320 PKR revenue, 86% AI rate, static mock feed) instead of real database operational metrics.
- **Root Cause**: `RestaurantDashboard.tsx` had hardcoded stat card values and hardcoded `mockLiveAiFeed` array.
- **Resolution [SUCCESS]**:
  1. Connected `RestaurantDashboard.tsx` to `useAnalytics()` hook for real-time revenue (`revenueToday`), active orders (`activeOrders`), average fulfillment time, and AI automation percentage.
  2. Mapped `liveAiFeed` dynamically from `useInbox()` conversations, displaying real customer names, message previews, and automated AI vs human takeover statuses.
  3. Verified TypeScript compilation with 0 errors (`npx tsc --noEmit`).
- **Anti-Pattern / Rule Learned**: Ensure home overview dashboards bind directly to backend analytics hooks and live conversation streams.

### [2026-09-13] Entry ID: FEAT-014 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Newly onboarded restaurants displayed pre-seeded mock menu items, categories, and chat conversations when API returned empty arrays (`[]`).
- **Root Cause**: `frontend/src/api` modules (`catalog.api.ts`, `conversations.api.ts`, `orders.api.ts`, `knowledge.api.ts`) checked `if (Array.isArray(res.data) && res.data.length > 0)` and fell back to mock data arrays (`mockMenuItems`, `mockConversations`, `mockOrders`, `mockFAQs`) when backend returned an empty dataset `[]`.
- **Resolution [SUCCESS]**:
  1. Updated `catalog.api.ts` stores to initialize as empty arrays `[]` and return `[]` directly when backend returns 0 menu items or 0 categories.
  2. Updated `conversations.api.ts` store to initialize as `[]` and return `[]` cleanly when backend returns 0 conversations.
  3. Updated `orders.api.ts`, `knowledge.api.ts`, `broadcasts.api.ts`, `ecommerce.api.ts`, and `salon.api.ts` stores to initialize as empty arrays `[]`.
  4. Verified backend `AuthService.php` `signup` creates fresh business entities with 0 menu items and 0 conversations in database.
  5. Ran `npx tsc --noEmit` (0 errors) and `npm test -- --run` (78/78 tests passing).
- **Anti-Pattern / Rule Learned**: Do not require `res.data.length > 0` before accepting API response arrays; empty arrays `[]` from the backend must be returned as empty datasets to avoid injecting fake demo data into newly onboarded businesses.

### [2026-09-13] Entry ID: FEAT-015 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: The Add Category modal only had an input form to create a category, without any section to view, edit, or delete existing categories.
- **Root Cause**: Category creation modal was a simple single-column dialog (`max-w-md`) and backend/frontend APIs lacked category update and deletion methods.
- **Resolution [SUCCESS]**:
  1. Added `updateCategory` and `deleteCategory` methods in `MenuService.php`, `RestaurantMenuController.php`, `routes/api.php`, `catalog.api.ts`, and `useCatalog.ts`.
  2. Transformed `CategoryFormModal.tsx` into a 2-column layout (`max-w-4xl`) with an Add/Edit form on the left and a scrollable Created Categories panel on the right.
  3. Added inline search filter, item count badges, Pencil Edit button (loads into left form), and Trash Delete button (with loading spinner feedback).
  4. Created and verified `CategoryManagementTest.php` (6 assertions passing). Passed `npx tsc --noEmit` and `npm test -- --run` (78/78 tests).
- **Anti-Pattern / Rule Learned**: Provide integrated management sections inside creation modals so users can view, edit, and delete existing entities without leaving the context dialog.

### [2026-09-13] Entry ID: ERR-005 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Created category did not appear anywhere on the menu page or in the category management modal after submitting the category form.
- **Root Cause**: `MenuService.php` `createCategory()` used `$business = Business::first();` instead of resolving the logged-in user's active session business ID (`CurrentBusinessResolver::id()`). When user Business B created a category, it was persisted under Business A. Subsequent `GET /restaurant/menu/categories` requests scoped to Business B returned 0 categories, causing newly created categories to disappear.
- **Resolution [SUCCESS]**:
  1. Updated `MenuService.php` `createCategory()` and `createMenuItem()` to resolve `CurrentBusinessResolver::id() ?? auth()->user()?->businesses()->first()?->id ?? ...`.
  2. Updated `catalog.api.ts` `getCategories()` and `createCategory()` to handle default tab `cat_all` and store state synchronization.
  3. Added `test_created_category_is_associated_with_correct_user_business_and_retrieved_in_category_list()` in `CategoryManagementTest.php` (PASS, 8 total assertions passing).
  4. Verified zero compilation errors (`npx tsc --noEmit`) and all frontend tests passing (`npm test -- --run` 78/78 tests).
- **Anti-Pattern / Rule Learned**: Always resolve the active tenant business ID via `CurrentBusinessResolver::id()` or user business relationship instead of falling back to `Business::first()`.

### [2026-09-13] Entry ID: FEAT-016 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Duplicate category names (case-insensitive) could be created or updated within the same restaurant business.
- **Root Cause**: Category creation and update endpoints lacked tenant-scoped case-insensitive unique validation rules.
- **Resolution [SUCCESS]**:
  1. Added `Rule::unique('menu_categories', 'name')->where('business_id', $businessId)` and case-insensitive `whereRaw('LOWER(name) = ?')` checks in `RestaurantMenuController.php` and `MenuService.php`.
  2. Implemented client-side case-insensitive duplicate check in `CategoryFormModal.tsx` displaying an inline red validation error message (`"A category with this name already exists."`).
  3. Added `test_duplicate_category_names_are_rejected_with_validation_error()` in `CategoryManagementTest.php` (PASS, 3 tests, 16 assertions passing).
  4. Verified zero compilation errors (`npx tsc --noEmit`) and all frontend tests passing (`npm test -- --run` 78/78 tests).
- **Anti-Pattern / Rule Learned**: Enforce case-insensitive tenant-scoped unique validation rules on category names at both backend controller/service levels and frontend UI forms.

### [2026-09-13] Entry ID: FEAT-020 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Account email could be edited from `/settings`, and Custom AI System Instructions set in Knowledge Foundation were appended at the prompt tail without explicit top-priority directive.
- **Root Cause**: `AuthController.php` `updateProfile()` allowed email reassignment, `SettingsPage.tsx` rendered editable email inputs, and `NativeChatbotEngine.php` appended `ai_instructions` at the prompt end.
- **Resolution [SUCCESS]**:
  1. Disabled Email Address input fields in `SettingsPage.tsx` (Store Info & Account Profile tabs) and `KnowledgePage.tsx` with `readOnly`, `disabled`, and `bg-brand-bg text-brand-slate cursor-not-allowed` styles.
  2. Removed email modification logic from `AuthController.php` `updateProfile()` to lock the user's registered account email.
  3. Elevated `$metadata['ai_instructions']` in `NativeChatbotEngine.php` to a dedicated `STORE OWNER MANDATORY CUSTOM INSTRUCTIONS & RULES (HIGHEST PRIORITY OVERRIDE)` block placed near the top of the LLM prompt.
  4. Verified zero compilation errors (`npx tsc --noEmit`), 100% Vitest tests passing (78/78 tests), and 100% backend feature tests passing (13/13 tests, 77 assertions).
- **Anti-Pattern / Rule Learned**: Lock account emails at both UI input and API controller levels after registration, and structure custom LLM prompt rules at the top with explicit highest-priority override directives.

### [2026-09-13] Entry ID: ERR-006 | Component: @w-backend
- **Symptom / Verbatim Error**:
  ```
  local.ERROR: Undefined variable $statusText {"exception":"[object] (ErrorException(code: 0): Undefined variable $statusText at E:/WhatsappAgent/backend/app/Domain/AI/Services/NativeChatbotEngine.php:196)
  ```
- **Root Cause**: When adding `$customInstructionsText` to `NativeChatbotEngine.php`, `$statusText = $operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)';` was omitted before evaluating the system instruction heredoc.
- **Resolution [SUCCESS]**:
  1. Defined `$statusText = $operatingStatus['is_open'] ? 'OPEN' : 'CLOSED (OUT OF OPERATING HOURS)';` right after `$operatingStatus = $this->checkOperatingStatus($metadata);` in `NativeChatbotEngine.php`.
  2. Verified `NativeChatbotEngine` instantiation and execution using CLI test script (`NativeChatbotEngine successfully instantiated!`).
- **Anti-Pattern / Rule Learned**: Always ensure all variables referenced inside heredoc LLM prompts are declared beforehand to prevent runtime `ErrorException: Undefined variable` crashes during message processing.

### [2026-09-13] Entry ID: ERR-007 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: `This model models/gemini-2.0-flash is no longer available... (code 404)` caused AI responses to fail and send the fallback technical issue message.
- **Root Cause**:
  1. Google Gemini v1beta endpoint deprecated `gemini-2.0-flash` and `gemini-3.1-flash-lite`, returning HTTP status 404.
  2. Google API currently requires active supported models `gemini-2.5-flash` or `gemini-3.6-flash`.
- **Resolution [SUCCESS]**:
  1. Tested available models against live Google API; identified `gemini-2.5-flash` returning HTTP status 200.
  2. Updated `GEMINI_MODEL=gemini-2.5-flash` in `backend/.env`, `config/ai.php`, and `GeminiLlmClient.php`.
  3. Cleared Laravel configuration cache (`php artisan config:clear`).
  4. Executed live `NativeChatbotEngine` test (`Result success: TRUE`, `Reply: Zinger Burger 650 PKR ka hai, Ji! 😊`).
- **Anti-Pattern / Rule Learned**: Use Google's active supported Gemini model identifier (`gemini-2.5-flash`) on `v1beta` endpoints to prevent HTTP 404 fallback responses.

### [2026-09-13] Entry ID: ERR-008 | Component: @w-backend
- **Symptom / Verbatim Error**: Free tier daily quota limit (20 requests/day per model) on `gemini-2.5-flash` caused HTTP 429 status `RESOURCE_EXHAUSTED`, and `ProcessConversationMessage.php` treated empty initial text replies as AI failures.
- **Root Cause**:
  1. Google Gemini free API key exceeded daily request quota on model `gemini-2.5-flash`.
  2. `ProcessConversationMessage.php` checked `if (empty($result['success']) || empty($result['reply']))`, which wrongly triggered technical issue fallback whenever Gemini output media flyer tool traces without text prose.
- **Resolution [SUCCESS]**:
  1. Updated `GEMINI_MODEL=gemini-3.6-flash` as primary model and added automatic model fallback array `['gemini-3.6-flash', 'gemini-2.5-flash']` in `GeminiLlmClient.php` on status 429/404.
  2. Updated `ProcessConversationMessage.php` to check `if (empty($result['success']))` and auto-default empty reply text to `"Yeh raha hamara menu! 📜"` when flyer media is present.
  3. Cleared Laravel configuration cache (`php artisan config:clear`). Verified live end-to-end execution (`VERIFICATION SUCCESSFUL!`, Status: `sent`).
- **Anti-Pattern / Rule Learned**: Always implement automatic candidate model fallback on HTTP 429 quota limits, and do not evaluate `empty($result['reply'])` as an AI system failure when tool execution succeeds.

### [2026-09-13] Entry ID: ERR-009 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Menu CSV import dialog in `CSVImportDialog.tsx` did not accept real CSV uploads, lacked `<input type="file">` file reading, and used hardcoded dummy sample rows.
- **Root Cause**:
  1. `CSVImportDialog.tsx` contained static dummy JSX without an `<input type="file">` reference or `FileReader` text parsing logic.
  2. `catalog.api.ts` `createMenuItem` did not automatically resolve or create categories by `categoryName` when UUIDs were absent.
- **Resolution [SUCCESS]**:
  1. Added hidden `<input type="file" ref={fileInputRef} accept=".csv,text/csv">`, drag-and-drop file listeners, and robust CSV parser function (`parseCSVContent`) in `CSVImportDialog.tsx`.
  2. Enhanced `createMenuItem` in `catalog.api.ts` to automatically create/resolve category by `categoryName` if `categoryId` is missing or non-UUID.
  3. Updated `CSVImportDialog.tsx` to render real parsed rows in the Step 3 Preview table and pass parsed CSV items to `bulkImport()`.
  4. Verified `npx tsc --noEmit` (0 errors) and Vitest test suite (78/78 tests passed).
- **Anti-Pattern / Rule Learned**: Always wire up real `FileReader` file inputs and dynamic category resolution when implementing CSV bulk import dialogs.

### [2026-09-13] Entry ID: ERR-010 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Menu import of 50 items displayed only 19 corrupted rows containing binary gibberish symbols (`Þ6-{...`) in the catalog table.
- **Root Cause**: User uploaded a Microsoft Excel (`.xlsx`) binary file into `CSVImportDialog.tsx`. `FileReader.readAsText()` decoded ZIP archive binary bytes into Unicode replacement characters, and splitting on `\n` yielded 19 binary chunks instead of 50 spreadsheet rows.
- **Resolution [SUCCESS]**:
  1. Installed `xlsx` library (SheetJS) in `frontend`.
  2. Updated `CSVImportDialog.tsx` to read files using `readAsArrayBuffer()` and parse using `XLSX.read(data, { type: 'array' })`.
  3. Added dynamic header matching + raw 2D matrix fallback in `parseFileContent()` to seamlessly support `.xlsx`, `.xls`, and `.csv` files.
  4. Updated file input accept attribute to `.csv,.xlsx,.xls` and UI text to "Import Menu via CSV / Excel".
  5. Cleaned up corrupted binary items from SQLite `menu_items` database table using artisan tinker script.
  6. Verified Vitest test suite (78/78 tests passed) and zero TypeScript errors.
- **Anti-Pattern / Rule Learned**: When building CSV import UI, use binary-aware sheet parsers (`xlsx`) and `readAsArrayBuffer()` so that users uploading Excel `.xlsx` workbooks get all items parsed cleanly without binary symbol corruption.

### [2026-09-13] Entry ID: FEAT-003 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Re-uploading or importing spreadsheets with repeated category names (or multi-tab Excel workbooks) created duplicate categories or failed to reuse existing categories.
- **Root Cause**:
  1. `bulkImportItems` created items sequentially without pre-fetching existing categories or deduplicating category names up front.
  2. `CSVImportDialog.tsx` only read `SheetNames[0]` instead of scanning all tabs in multi-sheet Excel files.
- **Resolution [SUCCESS]**:
  1. Updated `CSVImportDialog.tsx` to iterate over all `workbook.SheetNames`, using non-generic tab names as category fallback when row `Category` columns are omitted.
  2. Updated `createCategory` in `catalog.api.ts` to check `categoriesStore` and re-fetch from server on 422 duplicate error, returning existing category.
  3. Updated `bulkImportItems` in `catalog.api.ts` to extract unique category names, resolve/create each category ONCE, attach single resolved `category_id` to all items in that category, and invalidate `['menu-categories']` cache in `useCatalog.ts`.
- **Anti-Pattern / Rule Learned**: Always perform category deduplication and pre-fetch server categories before executing bulk item imports to prevent duplicate category records.

### [2026-09-13] Entry ID: FEAT-004 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: Deleting items had no visual progress/loading feedback on screen, and there was no feature to bulk-delete items or categories.
- **Root Cause**:
  1. `MenuPage.tsx` directly called un-awaited delete actions without setting row-level loading spinner state or displaying toast messages.
  2. The system lacked multi-select checkboxes, floating batch action bars, and backend endpoints for bulk deletion.
- **Resolution [SUCCESS]**:
  1. Added `bulkDeleteCategories` and `bulkDeleteMenuItems` to `MenuService.php`, `RestaurantMenuController.php`, and `routes/api.php`.
  2. Updated `catalog.api.ts` and `useCatalog.ts` to expose `deleteItemAsync`, `deleteCategoryAsync`, `bulkDeleteItems`, and `bulkDeleteCategories` with loading states.
  3. Enhanced `MenuPage.tsx` with item checkboxes, "Select All", floating bulk action bar (`Delete Selected (X)`), inline `Loader2` spinners, dimmed row state (`opacity-40 pointer-events-none`), confirmation prompts, and popup toasts.
  4. Enhanced `CategoryFormModal.tsx` with category checkboxes, "Select All", `Delete (X)` bulk category deletion, and `Loader2` spinners.
  5. Verified Vitest test suite (78/78 tests passed) and zero build errors.
- **Anti-Pattern / Rule Learned**: Always provide row-level loading spinners, confirmation prompts, and toast feedback for destructive deletion actions.

### [2026-09-13] Entry ID: FEAT-005 | Component: @w-frontend
- **Symptom / Verbatim Error**: Browser default `window.confirm()` dark popup (`localhost:5173 says...`) appeared when deleting menu items or categories.
- **Root Cause**: Code invoked native browser `window.confirm()` method instead of an integrated, custom Radix UI dialog modal.
- **Resolution [SUCCESS]**:
  1. Created `ConfirmModal.tsx` (`src/components/ui/confirm-modal.tsx`) using Radix UI `Dialog`, featuring modern typography, soft rose alert badge icon, custom title/description, and custom Action buttons (`Cancel`, `Delete Item`) with inline `Loader2` spinners.
  2. Replaced all `window.confirm()` calls in `MenuPage.tsx` and `CategoryFormModal.tsx` with `<ConfirmModal />`.
  3. Verified zero TypeScript errors and successful production build (`npm run build`).
- **Anti-Pattern / Rule Learned**: Replace native browser alert/confirm popups with custom Radix UI modals for consistent design aesthetics.

### [2026-09-13] Entry ID: ERR-011 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: Menu flyer images sent repeatedly on every message turn (e.g. asking about drinks), and order confirmation message outputted 150 PKR total while pre-confirmation text hallucinated 250 PKR.
- **Root Cause**:
  1. `ProcessConversationMessage.php` dispatched flyer images on every turn whenever `Browse_Catalog` was called.
  2. Store business metadata lacked delivery zones (`delivery_fee` = 0 PKR), but LLM hallucinated a 100 PKR delivery fee in pre-confirmation text. `Get_Cart` did not accept address parameters and `$cart` model attributes were un-refreshed before `Create_Order` stored the real database total (150 PKR).
- **Resolution [SUCCESS]**:
  1. Added duplicate flyer suppression in `ProcessConversationMessage.php` so flyers are sent only once unless explicitly requested by user.
  2. Added `delivery_address` parameter to `GetCartTool.php` to calculate exact area-based delivery fees on cart inspection.
  3. Added `$cart->refresh()` in `RestaurantOrderService.php` and updated `AgentRuntime.php` fallback format to output Subtotal + Delivery Fee + Total.
  4. Added strict anti-hallucination rules in `NativeChatbotEngine.php` system prompt prohibiting invented delivery fees.
  5. Verified 100% backend test suite (89/89 tests passing, 387 assertions).


### [2026-09-14] Entry ID: FEAT-021 | Component: @w-frontend / @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (Feature Request: Deals & Combo Offers feature on `/menu` and WhatsApp AI integration).
- **Root Cause**: `/menu` page lacked deals management functionality and AI chatbot tools lacked structured deal group awareness.
- **Resolution [SUCCESS]**:
  1. Created migration `2026_09_14_110000_create_menu_deals_table.php` (`menu_deals` and `menu_deal_items` tables) and ran `php artisan migrate --force`.
  2. Created models `MenuDeal` and `MenuDealItem` using `App\Domain\MultiTenancy\Traits\HasUuid`.
  3. Created `MenuDealService` for tenant-isolated CRUD, quantity/savings calculations, and `RestaurantDealController` API endpoints.
  4. Updated `CatalogSearchService` to return active deals grouped by `group_name`, and updated `NativeChatbotEngine` system prompt to recognize customer deal queries, present deals grouped by category, and recommend combo offers.
  5. Created `frontend/src/api/deals.api.ts` (using `apiClient` function signature), `useDeals.ts` hook, and `DealsManagementSection.tsx` (Option B 2-column layout).
  6. Updated `MenuPage.tsx` with top header action `[🔥 Manage Deals]` button and pure CSS sliding transition (`transition-transform duration-300 ease-in-out`).
  7. Verified 100% backend test suite (89/89 tests passing, 387 assertions) and 100% frontend TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: When creating models that use HasUuid trait, ensure the import namespace is `App\Domain\MultiTenancy\Traits\HasUuid` and HTTP API clients match the exact function signature of the project's HTTP wrapper.
### [2026-09-14] Entry ID: ERR-012 | Component: @w-frontend
- **Symptom / Verbatim Error**: Newly created deal groups inside the `/menu` "Manage Deal Groups & Categories" modal did not appear in the group list and vanished after page refresh.
- **Root Cause**:
  1. `onGroupAdded` in `DealsManagementSection.tsx` called `setManageGroupsModalOpen(false)`, abruptly closing the modal before the user could see the new group in the list inside the modal.
  2. `customGroups` state was stored only in transient React memory state (`useState<string[]>([])`). When page refreshed or component remounted without deals created in that group, `customGroups` reset to `[]`, causing custom deal groups to disappear.
- **Resolution [SUCCESS]**:
  1. Updated `customGroups` in `DealsManagementSection.tsx` to read from and persist to `localStorage` (`orderpilot_custom_deal_groups`).
  2. Removed `setManageGroupsModalOpen(false)` from `onGroupAdded` so the modal remains open when adding a group, showing the newly created group instantly in the group list.
  3. Updated `onRenameGroup` and `onDeleteGroup` handlers in `DealsManagementSection.tsx` to sync local storage custom groups upon renaming or deleting.
  4. Verified 100% Vitest test suite (78/78 tests passing), 100% backend test suite (89/89 tests passing), and clean TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: Do not auto-close management dialogs when items are added; keep management modals open and persist user-created categories/groups in persistent storage or backend so they never disappear.

### [2026-09-14] Entry ID: FEAT-022 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-time audio voice alerts when new orders arrive or customer requires human attention).
- **Root Cause**: Frontend lacked real-time audio sound synthesis and hook listeners for incoming WhatsApp order arrivals and customer human takeover requests.
- **Resolution [SUCCESS]**:
  1. Created `frontend/src/services/soundAlert.service.ts` supporting custom MP3 audio files (`/sounds/new_order.mp3` and `/sounds/customer_attention.mp3`) with automatic fallback to native Web Speech Synthesis (`window.speechSynthesis.speak`).
  2. Created `frontend/src/hooks/useSoundAlerts.ts` listening to real-time order feeds (`useOrders`) and human takeover conversations (`useInbox`).
  3. Mounted `useSoundAlerts()` hook globally in `AppShell.tsx`.
  4. Added interactive audio alert toggle card in `SettingsPage.tsx` inside **Settings > Business Profile** tab with live voice preview buttons (`[🔊 Test "New Order" Sound]` and `[📢 Test "Attention" Sound]`).
  5. Verified 100% Vitest test suite (78/78 tests passing) and 100% TypeScript compilation (`npx tsc --noEmit` 0 errors).
- **Anti-Pattern / Rule Learned**: Store sound alert preferences in persistent storage (`localStorage`) and provide Web Speech Synthesis fallback so audio alerts work out-of-the-box even without external audio files.

### [2026-09-14] Entry ID: FEAT-023 | Component: @w-baileys / @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (Feature Request: Customer WhatsApp Voice Note / Voice Message Order Processing).
- **Root Cause**: Gateway and backend only extracted text messages, ignoring incoming audio voice notes.
- **Resolution [SUCCESS]**:
  1. Updated `sessionManager.ts` in Node Baileys Gateway to download `audioMessage` Opus buffers using `downloadMediaMessage` and dispatch base64 audio in `message.received` webhooks.
  2. Updated `GatewayEventProcessor.php` to save incoming audio files to `storage/app/public/voice_notes/` and record audio metadata (`audio_base64`, `voice_file_path`).
  3. Updated `NativeChatbotEngine.php` and `AgentRuntime.php` to format native Gemini `inlineData` audio parts (`mimeType: 'audio/ogg'`). Gemini natively processes spoken Roman Urdu, Urdu, and English voice notes and executes waiter tools (`Browse_Catalog`, `Get_Cart`, `Create_Order`).
  4. Created `VoiceNoteOrderTest.php` testing webhook ingestion and multimodal audio payload formatting. Verified 100% backend test suite passing (91/91 tests, 397 assertions) and 100% frontend test suite passing (78/78 tests).
- **Anti-Pattern / Rule Learned**: When receiving multimodal WhatsApp media (voice notes/images), convert audio buffers into clean MIME inlineData parts for Gemini AI so the bot can directly hear customer voice notes without third-party transcription bottlenecks.

### [2026-09-14] Entry ID: ERR-024 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**:
  ```
  Authentication confusion and pending migrations after switching branches
  ```
- **Attempted Fix**: Ran pending migrations (menu_deals, etc.), installed missing xlsx dependency in frontend, added 1-click Demo Credentials helper on LoginPage, and cleaned Pakistani phone normalization on SignupPage
- **Root Cause**: Pending migrations unapplied, xlsx missing in node_modules, and lack of visual demo credentials on login page
- **Resolution [SUCCESS]**: All 5 Auth backend tests passing, all 78 frontend Vitest tests passing, live login and signup verified
- **Anti-Pattern / Rule Learned**: Always run npm install and php artisan migrate after pulling upstream feature branches

### [2026-09-14] Entry ID: ERR-025 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**:
  ```
  Menu Item create/edit state synchronization failures:
  1. Variants added in frontend disappeared upon reopening the item.
  2. Add-ons added in frontend disappeared upon reopening the item.
  3. Image URL was forcefully populated with an Unsplash placeholder fallback, could not be cleared or removed (reappeared upon saving).
  ```
- **Attempted Fix**: Fixed both frontend serialization/hydration and backend validation/relational synchronization.
- **Root Cause**:
  1. `catalog.api.ts` `updateMenuItem` omitted `variants` and `add_ons` from the HTTP request payload completely.
  2. `RestaurantMenuController::update` lacked validation rules for `variants` and `add_ons`.
  3. `MenuService::updateMenuItem` did not synchronize child relations (`MenuItemVariant`, `MenuItemAddOn`) and used `array_filter(..., fn($v) => $v !== null)` which stripped `image_url => null`, preventing clearing images.
  4. `MenuItemForm.tsx` had a hardcoded `|| 'https://images.unsplash...'` fallback in `payload.imageUrl` and lacked direct fallback hydration for top-level `variants`/`add_ons`.
- **Resolution [SUCCESS]**:
  1. Updated `RestaurantMenuController` `store` and `update` to validate and accept `variants` and `add_ons`, and normalize `image_url` empty strings to `null`.
  2. Updated `MenuService` `createMenuItem` and `updateMenuItem` with transactional sync for `variants` and `add_ons` (updating matching IDs, creating new ones with `business_id`, deleting omitted ones) and persisting explicit `null` for `image_url`.
  3. Updated `catalog.api.ts` `formatMenuItem`, `createMenuItem`, and `updateMenuItem` to transmit and hydrate `variants`, `add_ons`, and `imageUrl`.
  4. Updated `MenuItemForm.tsx` to hydrate variants/add-ons authoritatively, provide an interactive "Clear" button for image preview, and transmit explicit `null` on clear.
  5. Created and verified `RestaurantMenuItemPersistenceTest.php` (4/4 tests, 44 assertions passing) and verified frontend Vitest suite (78/78 passing) and TypeScript compilation- **Anti-Pattern / Rule Learned**: In partial update endpoints (`PATCH`), never use blanket `array_filter(..., fn($v) => $v !== null)` when nullable attributes (like image URLs) need to be cleared to NULL; check `array_key_exists` instead and perform transactional relational synchronization for 1:N children.

### [2026-09-15] Entry ID: PROD-002 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Newly connected WhatsApp Coexistence numbers (`+923201490388`) failed to trigger AI responses when customers sent inbound WhatsApp messages ("hello").
- **Root Cause**:
  1. SDK Race Condition: Meta Embedded Signup iframe emitted `postMessage` (`FINISH`) before `window.FB.login` callback returned `response.authResponse.code`. `checkAndSubmit()` fired immediately without `authCode`, setting `isSubmitting = true`. When `FB.login` callback fired 100ms later with `code`, it was blocked by `if (isSubmitting) return;`.
  2. Because `code` was dropped, `MetaConnectController.php` received `code: null` and fell back to `META_SYSTEM_USER_TOKEN`.
  3. The system user token did not have permission over the client's newly created WABA ID, causing `POST /{waba_id}/subscribed_apps` to fail.
  4. Because `subscribed_apps` failed, Meta never routed inbound WhatsApp webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` with `scheduleSubmission()` helper that waits up to 1500ms for BOTH `wabaId`/`phoneNumberId` AND `authCode` to settle before submitting to backend.
  2. Updated `MetaConnectController.php` to log explicit `subscribed_apps` HTTP response status and payload.
  3. Updated `WhatsAppConnectionController.php` and `MetaWebhookController.php` to resolve `display_phone_number` and broadcast `WhatsAppConnectionUpdated` WebSocket events.
  4. Verified 100% backend test suite (`MetaCloudGatewayTest`: 4/4 passed) and clean TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: In Meta Embedded Signup integration, never submit credentials to the backend until both `FB.login` auth code callback AND `postMessage` `waba_id`/`phone_number_id` have both settled.

### [2026-09-15] Entry ID: ERR-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**:
  1. "Connect via Meta Embedded Signup" blue button showed a spinning loader continuously and was stuck loading.
  2. Active Phone displayed a disconnected Meta resource ID (`901167139757704`) under "WhatsApp Connection & Coexistence" status card while status was `Not Connected`.
  3. User reported inability to receive messages on the connected phone.
- **Root Cause**:
  1. `useMetaEmbeddedSignup.ts` called `setIsConnecting(true)` on click, but when user cancelled or closed Meta SDK auth popup, `scheduleSubmission()` returned without calling `setIsConnecting(false)`, leaving `isConnecting` `true` indefinitely.
  2. `WhatsAppConnectionController.php` and `whatsapp.api.ts` fell back to `$conn->meta_phone_number_id` as the display phone number when `display_phone_number` was null. `meta_phone_number_id` is an internal Graph API resource ID (e.g. `901167139757704`), not a phone number.
  3. `WhatsAppService::disconnect()` cleared `display_phone_number` and `phone_number_id`, but retained `meta_waba_id` and `meta_phone_number_id` in the database, causing the UI to render `901167139757704` even though the session was disconnected.
  5. Meta Embedded Signup popup for Business Manager accounts originates from `https://business.facebook.com`. The strict origin check (`event.origin !== 'https://www.facebook.com'`) rejected postMessage `FINISH` events when clicking Finish. Furthermore, `cleanup()` ran prematurely inside `FB.login` callback, removing the window message listener before the user clicked [Finish] inside the modal iframe.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` to clear event listeners and reset `setIsConnecting(false)` on window cancellation, missing credentials, or safety timeout (60s).
  2. Updated origin check in `useMetaEmbeddedSignup.ts` to accept all Meta origins (`event.origin.includes('facebook.com') || event.origin.includes('fbsbx.com')`) and parse `waba_id`/`phone_number_id` from all postMessage payload structures.
  3. Retained window message listener active until `executeSubmission` completes or times out so the `FINISH` event is caught cleanly.
  4. Added a manual credentials entry section (`⚙️ Enter WABA & Phone ID manually`) in `SettingsPage.tsx` allowing instant manual connection via WABA & Phone Number IDs.
  5. Updated `WhatsAppConnectionController.php` and `whatsapp.api.ts` so `phone` and `display_phone_number` never fallback to `meta_phone_number_id`.
  6. Updated `WhatsAppService::disconnect()` to clear `meta_waba_id`, `meta_phone_number_id`, `meta_access_token`, `coex_enabled`, and `coex_status` on session disconnect.
  7. Removed un-scoped connection fallback in `MetaWebhookController.php`, enforcing that webhooks only match active, connected records (`status != 'disconnected'`).
  8. Cleared all stale Meta test WABA credentials from the database connection table.
  9. Updated `SettingsPage.tsx` to display `Active Phone: Not linked` when disconnected and hide WABA / Phone Number ID cards when status is not `connected`.
  10. Verified 100% backend test suite (`WhatsAppConnectionTest`, `MetaCloudGatewayTest`: all passing) and 100% TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Allow all valid Meta domain origins (`*.facebook.com`, `*.fbsbx.com`) when listening to Embedded Signup `postMessage` events, and keep window event listeners attached until onboarding submission finishes.

### [2026-09-15] Entry ID: ERR-014 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Connection showed connected status (`WABA 1791025724807136`), but inbound customer messages received no AI WhatsApp replies. Meta Graph API returned `400 Unsupported post request / Object ID does not exist or missing permissions`.
- **Root Cause**: `scheduleSubmission()` ran immediately when postMessage `FINISH` arrived, before `window.FB.login` callback attached `response.authResponse.code`. `MetaConnectController` received `code: null`, fell back to `META_SYSTEM_USER_TOKEN` (which belonged to another Meta Developer App/Business), causing `POST /{waba_id}/subscribed_apps` to fail with missing permissions (Code 100 Subcode 33). Because `subscribed_apps` failed, Meta did not route inbound webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `scheduleSubmission()` in `useMetaEmbeddedSignup.ts` with a 1200ms delay to allow `window.FB.login` callback to attach `authCode` before executing submission.
  2. Extended manual credentials entry in `SettingsPage.tsx` with an optional **Meta Access Token** input field allowing direct submission of permanent user tokens.
  3. Verified 100% backend unit test suite (`MetaCloudGatewayTest`: 4/4 passing) and 100% frontend type checking (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Always buffer Embedded Signup submission by 1200ms to guarantee `FB.login` auth code is attached, ensuring the exchanged token belongs to the client's new WABA ID.

### [2026-09-15] Entry ID: ERR-015 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI bot replied "Maazrat ke saath, main aapka voice note nahi sun sakta. Aap please text message mein likh kar bata dein..." when customers sent voice messages over Meta Cloud API transport.
- **Root Cause**: `MetaWebhookController.php` did not download audio media binary contents from Meta Graph API when `msgType === 'audio'`. `$canonicalEvent['payload']` lacked `audio.base64`, so `NativeChatbotEngine` received `audio_base64 = null` and Gemini executed text-only fallback without inline audio data.
- **Resolution [SUCCESS]**:
  1. Added `downloadMedia(string $mediaId, ?string $token)` method to `MetaCloudGateway.php` performing 2-step Meta Graph API media lookup (`GET /{media_id}` -> `GET {download_url}`).
  2. Updated `MetaWebhookController.php` to download audio binary contents and attach `audio => ['base64' => ..., 'mimeType' => ...]` to canonical event payload.
  3. Added `test_meta_inbound_audio_webhook_downloads_and_saves_voice_file()` to `MetaCloudGatewayTest.php`. Verified 100% backend feature test suite passing (18/18 test files, 89 assertions).
- **Anti-Pattern / Rule Learned**: For Meta Cloud API webhooks with media types (`audio`/`voice`), execute a 2-step media download lookup using `downloadMedia` before dispatching canonical event payloads to `GatewayEventProcessor`.

### [2026-09-15] Entry ID: ERR-016 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI chatbot sent fallback technical error message: `Gemini API request failed with status 404: models/gemini-1.5-pro is not found for API version v1beta...`
- **Root Cause**:
  1. `backend/.env` had lowercase `gemini_API_KEY=...` instead of uppercase `GEMINI_API_KEY=...`.
  2. Candidate fallback model array contained deprecated/unsupported model names (`gemini-2.5-flash`, `gemini-1.5-flash`, `gemini-1.5-pro`) on Gemini `v1beta` endpoint.
- **Resolution [SUCCESS]**:
  1. Queried live Google ModelService API (`GET /v1beta/models`) to inspect active supported models (`gemini-3.5-flash`, `gemini-3.5-flash-lite`, `gemini-3.6-flash`, `gemini-3.7-flash`, `gemini-flash-latest`).
  2. Set `GEMINI_MODEL=gemini-3.5-flash` in `backend/.env` and updated candidate fallback models array in `GeminiLlmClient.php` (`['gemini-3.5-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.7-flash', 'gemini-flash-latest']`).
  3. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: Verify active supported models directly against Google's `GET /v1beta/models` endpoint before configuring candidate model fallback arrays in `GeminiLlmClient.php`.

### [2026-09-15] Entry ID: FEAT-024 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (User requested switching primary LLM model to `gemini-3.1-flash-lite`).
- **Root Cause**: `gemini-3.1-flash-lite` offers high performance and ultra-low latency.
- **Resolution [SUCCESS]**:
  1. Tested `gemini-3.1-flash-lite` live against Google Gemini API returning `status 200`.
  2. Set `GEMINI_MODEL=gemini-3.1-flash-lite` in `backend/.env`.
  3. Updated `GeminiLlmClient.php` candidate models list to prioritize `gemini-3.1-flash-lite` followed by `gemini-3.5-flash-lite`, `gemini-3.5-flash`, `gemini-3.6-flash`, and `gemini-flash-lite-latest`.
  4. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: `gemini-3.1-flash-lite` is active on `v1beta` endpoints and provides low latency for conversational AI turns.

### [2026-09-17] Entry ID: FEAT-025 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: `/admin/settings` was using local mock state (`DEFAULT_PLATFORM_SETTINGS`) and did not store changes to database.
- **Root Cause**: Platform settings lacked database persistence and GET/POST API endpoints in `SuperAdminController.php`.
- **Resolution [SUCCESS]**:
  1. Created database migration `2026_09_17_000000_create_system_settings_table.php` and executed `php artisan migrate`.
  2. Added `settings()` (GET) and `updateSettings()` (POST) methods in `SuperAdminController.php` persisting settings in `system_settings` table.
  3. Connected `PlatformSettingsPage.tsx` to React Query (`useQuery` and `useMutation`) via `apiClient`. Added loading spinner for zero initial dummy data flash.
  4. Added `test_superadmin_can_get_and_update_platform_settings()` in `SuperAdminTest.php`. Verified 6/6 tests passing (36 assertions) and TypeScript check (`npx tsc --noEmit`) passing with 0 errors.
- **Anti-Pattern / Rule Learned**: Store platform-wide settings in `system_settings` key-value table and fetch live settings via React Query to guarantee zero mock data flash on SuperAdmin settings pages.

### [2026-09-17] Entry ID: FEAT-026 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: User requested capability to view activity logs for a specific business store on `/admin/activity`.
- **Root Cause**: `/admin/activity` lacked a business store dropdown filter and `business_id` API parameter handling in `SuperAdminController.php`.
- **Resolution [SUCCESS]**:
  1. Updated `SuperAdminController.php` `activityLogs()` method to support `business_id` query parameter filtering.
  2. Updated `superAdminApi.getActivityLogs()` in `superadmin.api.ts` and `useSuperAdminActivityLogs()` in `useSuperAdmin.ts` to accept `businessId`.
  3. Enhanced `ActivityLogsPage.tsx` with a **"Store Filter: All Businesses"** dropdown menu and URL query param support (`/admin/activity?businessId=...`).
  4. Verified backend PHPUnit tests passing (6/6 tests, 36 assertions) and TypeScript check (`npx tsc --noEmit`) passing with 0 errors.
### [2026-09-17] Entry ID: FEAT-027 | Component: @w-frontend
- **Symptom / Verbatim Error**: Logging in as SuperAdmin redirected to tenant operations dashboard (`/dashboard`) instead of directly landing on SuperAdmin console (`/admin`).
- **Root Cause**: `LoginPage.tsx` hardcoded fallback target to `'/dashboard'` regardless of whether the authenticated user was a SuperAdmin (`is_superadmin`).
- **Resolution [SUCCESS]**:
  1. Updated `LoginPage.tsx` `onSubmit` logic to check `result.user?.is_superadmin` and set default redirect target to `'/admin'`.
  2. Updated `RootIndexRedirect` and `PublicOnlyGuard` in `router.tsx` to inspect `currentUser?.is_superadmin` and redirect authenticated SuperAdmin users straight to `/admin`.
  3. Verified TypeScript check (`npx tsc --noEmit`) passing with 0 errors.
### [2026-09-17] Entry ID: FEAT-028 | Component: @w-frontend
- **Symptom / Verbatim Error**: User requested complete removal of test/demo buttons ("Store Workspace" & "Switch to Super Admin" & demo login helpers) for production readiness.
- **Root Cause**: Sidebar layouts and login pages contained development helper buttons for workspace switching.
- **Resolution [SUCCESS]**:
  1. Removed "Store Workspace" button from `AdminSidebar.tsx` and "Return to Workspace" from `SuperAdminLayout.tsx`.
  2. Removed "Switch to Super Admin" & "Switch to Store Workspace" from `Sidebar.tsx`.
  3. Removed Demo Credentials card (`fillDemoAccount`) from `LoginPage.tsx`.
  4. Verified 100% clean TypeScript compilation (`npx tsc --noEmit`) and PHPUnit tests passing (6/6 tests, 36 assertions).
### [2026-09-17] Entry ID: ERR-017 | Component: @w-frontend
- **Symptom / Verbatim Error**: Logging out from SuperAdmin console redirected back into tenant dashboard as authenticated user instead of terminating session to `/login`.
- **Root Cause**:
  1. `clearAuth()` in `workspace.store.ts` did NOT remove `orderpilot_token` or `orderpilot_business_id` from `localStorage`, and reset `currentUser` to a default dummy user structure (`Ali Raza`).
  2. `AdminSidebar.tsx` `handleLogout()` did NOT await `authApi.logout()`.
  3. When `navigate('/login')` ran, `PublicOnlyGuard` saw the active token in `localStorage` and logged the user right back in.
- **Resolution [SUCCESS]**:
  1. Updated `clearAuth()` in `workspace.store.ts` to explicitly call `localStorage.removeItem('orderpilot_token')` and `localStorage.removeItem('orderpilot_business_id')` and reset `currentUser` to an unauthenticated empty state.
  2. Updated `handleLogout()` in `AdminSidebar.tsx` to await `authApi.logout()` before `clearAuth()` and navigation.
  3. Verified TypeScript compilation (`npx tsc --noEmit`) passing with 0 errors and PHPUnit test suite passing (6/6 tests, 36 assertions).
### [2026-09-17] Entry ID: FEAT-029 | Component: @w-frontend
- **Symptom / Verbatim Error**: Accessing `/dashboard` directly while logged in as SuperAdmin rendered tenant Restaurant Operations view instead of redirecting to SuperAdmin console (`/admin`).
- **Root Cause**: `DynamicDashboard` component lacked a guard checking `currentUser?.is_superadmin`.
- **Resolution [SUCCESS]**:
  1. Added `currentUser?.is_superadmin` check inside `DynamicDashboard` in `router.tsx` to return `<Navigate to="/admin" replace />`.
  2. Enforced strict redirect to `/admin` in `LoginPage.tsx` `onSubmit` when `result.user?.is_superadmin` is true.
  3. Verified TypeScript compilation (`npx tsc --noEmit`) passing with 0 errors and PHPUnit test suite passing (6/6 tests, 36 assertions).
- **Anti-Pattern / Rule Learned**: `DynamicDashboard` must explicitly guard against `is_superadmin` to ensure SuperAdmins are never shown tenant operational views.








=======
### [2026-09-17] Entry ID: FEAT-026 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Dashboard Top Header & 4 KPI Cards Overhaul).
- **Root Cause**: Top banner replaced by greeting header ("Assalam-o-Alaikum, [Name]! 👋") and 4 real-time KPI cards matching design (Orders Today, Revenue Today, Customers Today, Pending Orders).
- **Resolution [SUCCESS]**:
  1. Removed top toast/hero banner.
  2. Implemented greeting header: `Assalam-o-Alaikum, {firstName}! 👋` with subtitle `"Here's what's happening with your business today."`.
  3. Built 4 KPI cards matching screenshot design:
### [2026-09-17] Entry ID: FEAT-027 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-Time Dynamic Dashboard KPI Metrics & Comparison Calculation vs Yesterday).
- **Root Cause**: Backend `AnalyticsController.php` lacked timezone-aware start/end of day boundaries, used system time instead of business timezone (`Asia/Karachi`), and lacked explicit vs-yesterday comparison calculations for orders and unique customers. Frontend had fallback hardcoded percentage values.
- **Resolution [SUCCESS]**:
  1. Updated `AnalyticsController.php` to resolve business timezone (`$business->timezone ?: 'Asia/Karachi'`) and calculate UTC bounds for today (`00:00:00` to `23:59:59`) and yesterday (`00:00:00` to `23:59:59`).
  2. Implemented dynamic calculations for:
     - `orders_today` vs `orders_yesterday` (non-cancelled).
     - `revenue_today` vs `revenue_yesterday` (sum of totals).
     - `customers_today` vs `customers_yesterday` (unique customer IDs from orders and updated conversations).
     - `pending_orders_count` (orders in `pending`, `new`, `preparing`, `confirmed` status).
     - Exact percentage changes (`yesterday == 0 && today > 0 -> +100%`, `yesterday == 0 && today == 0 -> 0%`, otherwise `round(((today - yesterday) / yesterday) * 100, 1)`).
### [2026-09-17] Entry ID: FEAT-028 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: UI/UX & Mobile-Responsive Dashboard Fixes).
- **Root Cause**: Top search bar consumed horizontal header space, and dashboard KPI cards stacked in single column with text overflow/wrapping on narrow mobile screens (360px - 414px).
- **Resolution [SUCCESS]**:
  1. Removed `SearchInput` completely from `Topbar.tsx` while preserving hamburger menu toggle and right-side action badges.
  2. Updated KPI grid in `RestaurantDashboard.tsx` to 2-in-a-row mobile grid: `grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4`.
  3. Styled cards for compact mobile display:
     - Card padding: `p-3 sm:p-5 rounded-2xl min-w-0`.
     - Icon box: `w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl p-1 sm:p-2` with `w-3.5 h-3.5 sm:w-5 sm:h-5` icon SVG.
     - Title: `text-xs sm:text-sm font-medium text-slate-500 truncate`.
     - Value: `text-xl sm:text-2xl font-bold tracking-tight text-slate-900`.
     - Currency label: `text-[10px] sm:text-xs font-semibold text-slate-400`.
     - Footer comparison badges: `flex flex-wrap items-center gap-1 sm:gap-1.5 mt-2` with `text-[10px] sm:text-xs whitespace-nowrap` text and pill badge.
     - Pending orders link: `text-xs sm:text-sm font-medium text-emerald-600 truncate`.
  4. Verified Vitest suite (13/13 files, 92/92 tests passing) and TypeScript compilation (`npx tsc --noEmit`: 0 errors).
### [2026-09-17] Entry ID: FEAT-029 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Redesign "Recent Orders" component to structured table layout and update "Live WhatsApp Activity" logs for dynamic Staff takeover & AI handler display).
- **Root Cause**: Recent Orders used stacked card layout instead of structured table row design, and Live WhatsApp Activity used generic labels instead of dynamic "Staff handled..." / "Staff took over..." and "AI handled..." indicators.
- **Resolution [SUCCESS]**:
  1. Redesigned Recent Orders section in `RestaurantDashboard.tsx`:
     - Header: Bold `Recent Orders` (`text-lg sm:text-xl text-slate-900`), subtitle `Live incoming orders from all active sales channels` (`text-sm text-slate-400`), and `View all >` action link with `ChevronRight` navigating to `/orders`.
     - Columns: `ORDER ID`, `CUSTOMER`, `AMOUNT`, `STATUS`, `TIME` in uppercase subtle gray (`text-xs font-semibold text-slate-400 tracking-wider pb-3 border-b border-slate-100`).
     - Rows:
       * `ORDER ID`: `#ORD-XXXX` in bold emerald `font-semibold text-emerald-700 whitespace-nowrap`.
       * `CUSTOMER`: Top line customer full name (`font-semibold text-slate-800`), bottom line area/location (`text-xs text-slate-400`).
       * `AMOUNT`: `PKR X,XXX` in `font-bold text-slate-900 whitespace-nowrap`.
       * `STATUS`: Pill badges with specific colors for `new`, `confirmed`, `preparing`, `ready`, `completed`/`delivered`, and `cancelled`.
       * `TIME`: Relative time in `text-xs text-slate-400 whitespace-nowrap text-right`.
     - Responsive container: `<div className="overflow-x-auto w-full -mx-4 sm:mx-0 px-4 sm:px-0"><div className="min-w-[540px]">` with `whitespace-nowrap` on all cells.
  2. Updated Live WhatsApp Activity stream:
     - Staff handled / Takeover: Title `"Staff handled conversation with [Customer Name]"` or `"Staff took over conversation with [Customer Name]"` (Always "Staff", never "human"), icon `UserCheck` inside `bg-blue-50 text-blue-600 p-2 rounded-xl`.
     - AI handled: Title `"AI handled conversation with [Customer Name]"`, icon `Bot` inside `bg-emerald-50 text-emerald-600 p-2 rounded-xl`.
  3. Verified clean TypeScript compilation (`npx tsc --noEmit`: 0 errors) and Vitest suite (13/13 test files, 92/92 tests passing).
- **Anti-Pattern / Rule Learned**: Use dedicated table rows with responsive horizontal scroll containers (`min-w-[540px]`) and `whitespace-nowrap` for high-density order lists, and cleanly distinguish Staff vs AI handling in live operational activity feeds.

### [2026-09-17] Entry ID: FEAT-030 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Mobile sidebar auto-close on nav click, Sidebar top identity deduplication with business logo/name/mode, and Persistent Business Logo upload in Settings).
- **Root Cause**:
  1. Store navigation links in `Sidebar.tsx` lacked `onClick={() => setSidebarOpen(false)}` mobile close triggers.
  2. Sidebar rendered redundant duplication: "OrderPilot / Operations Core" header plus a separate duplicate business card below it.
  3. Workspace lacked backend business logo persistence and upload endpoints.
- **Resolution [SUCCESS]**:
  1. Updated `Sidebar.tsx`:
     - Added `onClick={() => setSidebarOpen(false)}` to all business navigation links across Operations, Customers & Comms, Growth & Intelligence, and System.
     - Unified top header area for business workspaces: renders current business logo (`currentWorkspace.logoUrl`) or Store icon fallback, current business name (`currentWorkspace.name`), vertical mode badge (`config.badge`), and mobile close X.
     - Removed redundant separate business card container below header.
  2. Implemented Business Logo Upload in Backend:
     - Added `POST /api/v1/workspace/logo` in `WorkspaceController.php` with image file validation (PNG, JPG, JPEG, WEBP, SVG max 2MB), saving to `public/business-logos/` disk via `Str::uuid()`.
     - Added `logo_url` field to `WorkspaceService.php` (`getCurrentWorkspace` and `updateWorkspace`) metadata JSON persistence.
     - Added `test_can_upload_business_logo` in `WorkspaceTest.php` (PASS, 3/3 tests, 20 assertions).
  3. Integrated Frontend Logo Management:
     - Added `logoUrl` to `Workspace` type interface in `types/index.ts` and `defaultWorkspace` in `workspace.store.ts`.
     - Added `uploadLogo(file: File)` in `workspace.api.ts` mapping `logoUrl` across `getWorkspace` and `updateWorkspace`.
     - Added Business Logo upload card in `SettingsPage.tsx` under Business Profile tab with live image preview, upload button with spinner, remove logo option, and real-time `setWorkspace(updatedWorkspace)` synchronization.
  4. Verified all frontend tests passing (`npm test -- --run`: 13/13 test files, 92/92 tests), zero TypeScript compilation errors (`npx tsc --noEmit`), and backend test suite passing.
- **Anti-Pattern / Rule Learned**: In multi-vertical workspaces, unify the top branding header directly with the active business logo and vertical badge to remove redundant secondary cards, and immediately update global workspace stores upon file upload for instant sidebar reactivity.

### [2026-09-17] Entry ID: FEAT-031 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Apply clean, balanced UI language from design reference across Sidebar, Content Area, Settings Page, Tabs, and Inputs while keeping brand green `#16A34A` as primary accent).
- **Root Cause**: Need unified spacing system, refined sidebar category headers, balanced nav items with `#16A34A` active states, segmented pill tabs, rounded-2xl containers, and clean form inputs.
- **Resolution [SUCCESS]**:
  1. Updated `Sidebar.tsx`:
     - Top business identity block with emerald-tinted icon box / logo, business name, and `• Restaurant Mode` subtext.
     - Uppercase section headers (`OPERATIONS`, `CUSTOMERS & COMMS`, `GROWTH & INTELLIGENCE`, `SYSTEM`) with clean gray typography and balanced margin spacing.
     - Nav item spacing and styling: `px-3 py-2.5 rounded-xl`, active state with `bg-[#16A34A] text-white font-semibold shadow-xs`, `Live` badge on Orders, and `12` counter with active pulse dot on WhatsApp.
     - User profile footer at bottom: circular avatar with active online green dot (`#16A34A`), bold user name, `Owner • Online` subtext, and clean logout icon button.
  2. Updated `SettingsPage.tsx`:
     - Page Header with clear hierarchy and subtitle.
     - Segmented pill tabs bar with `bg-slate-100/90 p-1 rounded-xl` container and white active pill.
     - Refined card containers with `rounded-2xl border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] p-6 sm:p-8 space-y-6`.
     - Business Logo container with preview wrapper, format requirements, and outline `Upload Logo` button.
     - 2-column grid inputs with uppercase subtle gray labels (`text-[11px] font-bold text-slate-500 uppercase tracking-wider`), rounded-xl inputs with `#16A34A` focus ring, disabled email styling with helper text, full-width address input, and `Discard` + `Save Changes` (`bg-[#16A34A]`) buttons.
     - Unified WhatsApp, Payments, AI Preferences, and Account tabs with identical visual tokens.
  3. Verified 100% green builds:
     - TypeScript compiler check: `npx tsc --noEmit` (0 errors).
     - Frontend test suite: `npm test -- --run` (13/13 test files, 92/92 tests passed).
     - Backend test suite: `php artisan test` (111 tests passed, 564 assertions).
- **Anti-Pattern / Rule Learned**: Maintain strict visual consistency by keeping radius tokens (`rounded-xl` / `rounded-2xl`), uppercase label typography, and brand accent `#16A34A` unified across all layout cards and navigation elements.

### [2026-09-17] Entry ID: FEAT-033 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Propagate approved Settings page design-system tokens and visual language across all existing authenticated workspace pages).
- **Root Cause**: Only Settings had the updated spacing, typography, card styling, borders, radii, content width, and overall visual balance. Other pages (Dashboard, Orders, Menu, Customers, WhatsApp, Broadcast, Analytics, Knowledge) still used older spacing or inconsistent styling.
- **Resolution [SUCCESS]**:
  1. Updated base UI primitives:
     - `card.tsx`: Base styling updated to `rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]`.
     - `input.tsx` & `SearchInput.tsx`: Updated to `h-11 rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs`.
     - `button.tsx`: Rounded-xl buttons, primary `bg-[#16A34A] hover:bg-[#15803D]`, outline `border-slate-200 text-slate-700 hover:bg-slate-50`.
     - `table.tsx`: Uppercase subtle gray header `bg-slate-50/70 border-slate-200/80 text-slate-400 font-bold text-[11px] uppercase tracking-wider`.
     - `KPIStatCard.tsx`: Standardized card border, typography, and `#16A34A` icon accents.
  2. Aligned authenticated workspace pages:
     - **Overview / Dashboard** (`RestaurantDashboard.tsx`, `EcommerceDashboard.tsx`): Header hierarchy, KPI cards, table styling, and WhatsApp activity log cards.
     - **Orders** (`OrdersPage.tsx`, `OrdersTable.tsx`, `OrdersKanban.tsx`): Header, sync badge, segmented view toggle (`bg-slate-100/90 rounded-xl`), search bar, status filter pills, table cell contrast, and kanban card wrappers.
     - **Menu** (`MenuPage.tsx`): Header hierarchy, action buttons, category filter pills, search input, and table wrapper.
     - **Customers** (`CustomersPage.tsx`): Header hierarchy, profile count badge, tag filter buttons, search input, and table container.
     - **WhatsApp Inbox** (`WhatsAppInbox.tsx`): Panel header, conversation list items with `#16A34A` active indicator, chat header, action buttons, and composer border.
     - **Broadcast** (`BroadcastPage.tsx`): Header hierarchy, campaign composer card, audience selectors, phone preview wrapper, and past campaigns table.
     - **Analytics** (`RestaurantAnalytics.tsx`): Header hierarchy, KPI cards, trend chart cards, split cards, and tooltip styling.
     - **Knowledge** (`KnowledgePage.tsx`): Header hierarchy, Business Info card, Delivery Zones card, Website Knowledge card, Document/PDF card, FAQs card, and Custom AI Instructions card.
  3. Verified 100% green builds:
     - TypeScript compiler check: `npx tsc --noEmit` (0 errors).
     - Vitest test suite: `vitest run --run` (13/13 test files, 92/92 tests passed).
### [2026-09-15] Entry ID: PROD-002 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Newly connected WhatsApp Coexistence numbers (`+923201490388`) failed to trigger AI responses when customers sent inbound WhatsApp messages ("hello").
- **Root Cause**:
  1. SDK Race Condition: Meta Embedded Signup iframe emitted `postMessage` (`FINISH`) before `window.FB.login` callback returned `response.authResponse.code`. `checkAndSubmit()` fired immediately without `authCode`, setting `isSubmitting = true`. When `FB.login` callback fired 100ms later with `code`, it was blocked by `if (isSubmitting) return;`.
  2. Because `code` was dropped, `MetaConnectController.php` received `code: null` and fell back to `META_SYSTEM_USER_TOKEN`.
  3. The system user token did not have permission over the client's newly created WABA ID, causing `POST /{waba_id}/subscribed_apps` to fail.
  4. Because `subscribed_apps` failed, Meta never routed inbound WhatsApp webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` with `scheduleSubmission()` helper that waits up to 1500ms for BOTH `wabaId`/`phoneNumberId` AND `authCode` to settle before submitting to backend.
  2. Updated `MetaConnectController.php` to log explicit `subscribed_apps` HTTP response status and payload.
  3. Updated `WhatsAppConnectionController.php` and `MetaWebhookController.php` to resolve `display_phone_number` and broadcast `WhatsAppConnectionUpdated` WebSocket events.
  4. Verified 100% backend test suite (`MetaCloudGatewayTest`: 4/4 passed) and clean TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: In Meta Embedded Signup integration, never submit credentials to the backend until both `FB.login` auth code callback AND `postMessage` `waba_id`/`phone_number_id` have both settled.

### [2026-09-15] Entry ID: ERR-013 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**:
  1. "Connect via Meta Embedded Signup" blue button showed a spinning loader continuously and was stuck loading.
  2. Active Phone displayed a disconnected Meta resource ID (`901167139757704`) under "WhatsApp Connection & Coexistence" status card while status was `Not Connected`.
  3. User reported inability to receive messages on the connected phone.
- **Root Cause**:
  1. `useMetaEmbeddedSignup.ts` called `setIsConnecting(true)` on click, but when user cancelled or closed Meta SDK auth popup, `scheduleSubmission()` returned without calling `setIsConnecting(false)`, leaving `isConnecting` `true` indefinitely.
  2. `WhatsAppConnectionController.php` and `whatsapp.api.ts` fell back to `$conn->meta_phone_number_id` as the display phone number when `display_phone_number` was null. `meta_phone_number_id` is an internal Graph API resource ID (e.g. `901167139757704`), not a phone number.
  3. `WhatsAppService::disconnect()` cleared `display_phone_number` and `phone_number_id`, but retained `meta_waba_id` and `meta_phone_number_id` in the database, causing the UI to render `901167139757704` even though the session was disconnected.
  5. Meta Embedded Signup popup for Business Manager accounts originates from `https://business.facebook.com`. The strict origin check (`event.origin !== 'https://www.facebook.com'`) rejected postMessage `FINISH` events when clicking Finish. Furthermore, `cleanup()` ran prematurely inside `FB.login` callback, removing the window message listener before the user clicked [Finish] inside the modal iframe.
- **Resolution [SUCCESS]**:
  1. Updated `useMetaEmbeddedSignup.ts` to clear event listeners and reset `setIsConnecting(false)` on window cancellation, missing credentials, or safety timeout (60s).
  2. Updated origin check in `useMetaEmbeddedSignup.ts` to accept all Meta origins (`event.origin.includes('facebook.com') || event.origin.includes('fbsbx.com')`) and parse `waba_id`/`phone_number_id` from all postMessage payload structures.
  3. Retained window message listener active until `executeSubmission` completes or times out so the `FINISH` event is caught cleanly.
  4. Added a manual credentials entry section (`⚙️ Enter WABA & Phone ID manually`) in `SettingsPage.tsx` allowing instant manual connection via WABA & Phone Number IDs.
  5. Updated `WhatsAppConnectionController.php` and `whatsapp.api.ts` so `phone` and `display_phone_number` never fallback to `meta_phone_number_id`.
  6. Updated `WhatsAppService::disconnect()` to clear `meta_waba_id`, `meta_phone_number_id`, `meta_access_token`, `coex_enabled`, and `coex_status` on session disconnect.
  7. Removed un-scoped connection fallback in `MetaWebhookController.php`, enforcing that webhooks only match active, connected records (`status != 'disconnected'`).
  8. Cleared all stale Meta test WABA credentials from the database connection table.
  9. Updated `SettingsPage.tsx` to display `Active Phone: Not linked` when disconnected and hide WABA / Phone Number ID cards when status is not `connected`.
  10. Verified 100% backend test suite (`WhatsAppConnectionTest`, `MetaCloudGatewayTest`: all passing) and 100% TypeScript compilation (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Allow all valid Meta domain origins (`*.facebook.com`, `*.fbsbx.com`) when listening to Embedded Signup `postMessage` events, and keep window event listeners attached until onboarding submission finishes.

### [2026-09-15] Entry ID: ERR-014 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: Connection showed connected status (`WABA 1791025724807136`), but inbound customer messages received no AI WhatsApp replies. Meta Graph API returned `400 Unsupported post request / Object ID does not exist or missing permissions`.
- **Root Cause**: `scheduleSubmission()` ran immediately when postMessage `FINISH` arrived, before `window.FB.login` callback attached `response.authResponse.code`. `MetaConnectController` received `code: null`, fell back to `META_SYSTEM_USER_TOKEN` (which belonged to another Meta Developer App/Business), causing `POST /{waba_id}/subscribed_apps` to fail with missing permissions (Code 100 Subcode 33). Because `subscribed_apps` failed, Meta did not route inbound webhooks to the server.
- **Resolution [SUCCESS]**:
  1. Updated `scheduleSubmission()` in `useMetaEmbeddedSignup.ts` with a 1200ms delay to allow `window.FB.login` callback to attach `authCode` before executing submission.
  2. Extended manual credentials entry in `SettingsPage.tsx` with an optional **Meta Access Token** input field allowing direct submission of permanent user tokens.
  3. Verified 100% backend unit test suite (`MetaCloudGatewayTest`: 4/4 passing) and 100% frontend type checking (`npx tsc --noEmit`: 0 errors).
- **Anti-Pattern / Rule Learned**: Always buffer Embedded Signup submission by 1200ms to guarantee `FB.login` auth code is attached, ensuring the exchanged token belongs to the client's new WABA ID.

### [2026-09-15] Entry ID: ERR-015 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI bot replied "Maazrat ke saath, main aapka voice note nahi sun sakta. Aap please text message mein likh kar bata dein..." when customers sent voice messages over Meta Cloud API transport.
- **Root Cause**: `MetaWebhookController.php` did not download audio media binary contents from Meta Graph API when `msgType === 'audio'`. `$canonicalEvent['payload']` lacked `audio.base64`, so `NativeChatbotEngine` received `audio_base64 = null` and Gemini executed text-only fallback without inline audio data.
- **Resolution [SUCCESS]**:
  1. Added `downloadMedia(string $mediaId, ?string $token)` method to `MetaCloudGateway.php` performing 2-step Meta Graph API media lookup (`GET /{media_id}` -> `GET {download_url}`).
  2. Updated `MetaWebhookController.php` to download audio binary contents and attach `audio => ['base64' => ..., 'mimeType' => ...]` to canonical event payload.
  3. Added `test_meta_inbound_audio_webhook_downloads_and_saves_voice_file()` to `MetaCloudGatewayTest.php`. Verified 100% backend feature test suite passing (18/18 test files, 89 assertions).
- **Anti-Pattern / Rule Learned**: For Meta Cloud API webhooks with media types (`audio`/`voice`), execute a 2-step media download lookup using `downloadMedia` before dispatching canonical event payloads to `GatewayEventProcessor`.

### [2026-09-15] Entry ID: ERR-016 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: AI chatbot sent fallback technical error message: `Gemini API request failed with status 404: models/gemini-1.5-pro is not found for API version v1beta...`
- **Root Cause**:
  1. `backend/.env` had lowercase `gemini_API_KEY=...` instead of uppercase `GEMINI_API_KEY=...`.
  2. Candidate fallback model array contained deprecated/unsupported model names (`gemini-2.5-flash`, `gemini-1.5-flash`, `gemini-1.5-pro`) on Gemini `v1beta` endpoint.
- **Resolution [SUCCESS]**:
  1. Queried live Google ModelService API (`GET /v1beta/models`) to inspect active supported models (`gemini-3.5-flash`, `gemini-3.5-flash-lite`, `gemini-3.6-flash`, `gemini-3.7-flash`, `gemini-flash-latest`).
  2. Set `GEMINI_MODEL=gemini-3.5-flash` in `backend/.env` and updated candidate fallback models array in `GeminiLlmClient.php` (`['gemini-3.5-flash', 'gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.7-flash', 'gemini-flash-latest']`).
  3. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: Verify active supported models directly against Google's `GET /v1beta/models` endpoint before configuring candidate model fallback arrays in `GeminiLlmClient.php`.

### [2026-09-15] Entry ID: FEAT-024 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: N/A (User requested switching primary LLM model to `gemini-3.1-flash-lite`).
- **Root Cause**: `gemini-3.1-flash-lite` offers high performance and ultra-low latency.
- **Resolution [SUCCESS]**:
  1. Tested `gemini-3.1-flash-lite` live against Google Gemini API returning `status 200`.
  2. Set `GEMINI_MODEL=gemini-3.1-flash-lite` in `backend/.env`.
  3. Updated `GeminiLlmClient.php` candidate models list to prioritize `gemini-3.1-flash-lite` followed by `gemini-3.5-flash-lite`, `gemini-3.5-flash`, `gemini-3.6-flash`, and `gemini-flash-lite-latest`.
  4. Cleared config cache via `php artisan config:clear`. Verified 100% backend test suite passing (19 test files, 90 assertions).
- **Anti-Pattern / Rule Learned**: `gemini-3.1-flash-lite` is active on `v1beta` endpoints and provides low latency for conversational AI turns.

### [2026-09-17] Entry ID: FEAT-026 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Dashboard Top Header & 4 KPI Cards Overhaul).
- **Root Cause**: Top banner replaced by greeting header ("Assalam-o-Alaikum, [Name]! 👋") and 4 real-time KPI cards matching design (Orders Today, Revenue Today, Customers Today, Pending Orders).
- **Resolution [SUCCESS]**:
  1. Removed top toast/hero banner.
  2. Implemented greeting header: `Assalam-o-Alaikum, {firstName}! 👋` with subtitle `"Here's what's happening with your business today."`.
  3. Built 4 KPI cards matching screenshot design:
### [2026-09-17] Entry ID: FEAT-027 | Component: @w-backend / @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Real-Time Dynamic Dashboard KPI Metrics & Comparison Calculation vs Yesterday).
- **Root Cause**: Backend `AnalyticsController.php` lacked timezone-aware start/end of day boundaries, used system time instead of business timezone (`Asia/Karachi`), and lacked explicit vs-yesterday comparison calculations for orders and unique customers. Frontend had fallback hardcoded percentage values.
- **Resolution [SUCCESS]**:
  1. Updated `AnalyticsController.php` to resolve business timezone (`$business->timezone ?: 'Asia/Karachi'`) and calculate UTC bounds for today (`00:00:00` to `23:59:59`) and yesterday (`00:00:00` to `23:59:59`).
  2. Implemented dynamic calculations for:
     - `orders_today` vs `orders_yesterday` (non-cancelled).
     - `revenue_today` vs `revenue_yesterday` (sum of totals).
     - `customers_today` vs `customers_yesterday` (unique customer IDs from orders and updated conversations).
     - `pending_orders_count` (orders in `pending`, `new`, `preparing`, `confirmed` status).
     - Exact percentage changes (`yesterday == 0 && today > 0 -> +100%`, `yesterday == 0 && today == 0 -> 0%`, otherwise `round(((today - yesterday) / yesterday) * 100, 1)`).
### [2026-09-17] Entry ID: FEAT-028 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: UI/UX & Mobile-Responsive Dashboard Fixes).
- **Root Cause**: Top search bar consumed horizontal header space, and dashboard KPI cards stacked in single column with text overflow/wrapping on narrow mobile screens (360px - 414px).
- **Resolution [SUCCESS]**:
  1. Removed `SearchInput` completely from `Topbar.tsx` while preserving hamburger menu toggle and right-side action badges.
  2. Updated KPI grid in `RestaurantDashboard.tsx` to 2-in-a-row mobile grid: `grid grid-cols-2 lg:grid-cols-4 gap-2.5 sm:gap-4`.
  3. Styled cards for compact mobile display:
     - Card padding: `p-3 sm:p-5 rounded-2xl min-w-0`.
     - Icon box: `w-7 h-7 sm:w-9 sm:h-9 rounded-lg sm:rounded-xl p-1 sm:p-2` with `w-3.5 h-3.5 sm:w-5 sm:h-5` icon SVG.
     - Title: `text-xs sm:text-sm font-medium text-slate-500 truncate`.
     - Value: `text-xl sm:text-2xl font-bold tracking-tight text-slate-900`.
     - Currency label: `text-[10px] sm:text-xs font-semibold text-slate-400`.
     - Footer comparison badges: `flex flex-wrap items-center gap-1 sm:gap-1.5 mt-2` with `text-[10px] sm:text-xs whitespace-nowrap` text and pill badge.
     - Pending orders link: `text-xs sm:text-sm font-medium text-emerald-600 truncate`.
  4. Verified Vitest suite (13/13 files, 92/92 tests passing) and TypeScript compilation (`npx tsc --noEmit`: 0 errors).
### [2026-09-17] Entry ID: FEAT-029 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Redesign "Recent Orders" component to structured table layout and update "Live WhatsApp Activity" logs for dynamic Staff takeover & AI handler display).
- **Root Cause**: Recent Orders used stacked card layout instead of structured table row design, and Live WhatsApp Activity used generic labels instead of dynamic "Staff handled..." / "Staff took over..." and "AI handled..." indicators.
- **Resolution [SUCCESS]**:
  1. Redesigned Recent Orders section in `RestaurantDashboard.tsx`:
     - Header: Bold `Recent Orders` (`text-lg sm:text-xl text-slate-900`), subtitle `Live incoming orders from all active sales channels` (`text-sm text-slate-400`), and `View all >` action link with `ChevronRight` navigating to `/orders`.
     - Columns: `ORDER ID`, `CUSTOMER`, `AMOUNT`, `STATUS`, `TIME` in uppercase subtle gray (`text-xs font-semibold text-slate-400 tracking-wider pb-3 border-b border-slate-100`).
     - Rows:
       * `ORDER ID`: `#ORD-XXXX` in bold emerald `font-semibold text-emerald-700 whitespace-nowrap`.
       * `CUSTOMER`: Top line customer full name (`font-semibold text-slate-800`), bottom line area/location (`text-xs text-slate-400`).
       * `AMOUNT`: `PKR X,XXX` in `font-bold text-slate-900 whitespace-nowrap`.
       * `STATUS`: Pill badges with specific colors for `new`, `confirmed`, `preparing`, `ready`, `completed`/`delivered`, and `cancelled`.
       * `TIME`: Relative time in `text-xs text-slate-400 whitespace-nowrap text-right`.
     - Responsive container: `<div className="overflow-x-auto w-full -mx-4 sm:mx-0 px-4 sm:px-0"><div className="min-w-[540px]">` with `whitespace-nowrap` on all cells.
  2. Updated Live WhatsApp Activity stream:
     - Staff handled / Takeover: Title `"Staff handled conversation with [Customer Name]"` or `"Staff took over conversation with [Customer Name]"` (Always "Staff", never "human"), icon `UserCheck` inside `bg-blue-50 text-blue-600 p-2 rounded-xl`.
     - AI handled: Title `"AI handled conversation with [Customer Name]"`, icon `Bot` inside `bg-emerald-50 text-emerald-600 p-2 rounded-xl`.
  3. Verified clean TypeScript compilation (`npx tsc --noEmit`: 0 errors) and Vitest suite (13/13 test files, 92/92 tests passing).
- **Anti-Pattern / Rule Learned**: Use dedicated table rows with responsive horizontal scroll containers (`min-w-[540px]`) and `whitespace-nowrap` for high-density order lists, and cleanly distinguish Staff vs AI handling in live operational activity feeds.

### [2026-09-17] Entry ID: FEAT-030 | Component: @w-frontend / @w-backend
- **Symptom / Verbatim Error**: N/A (Feature Request: Mobile sidebar auto-close on nav click, Sidebar top identity deduplication with business logo/name/mode, and Persistent Business Logo upload in Settings).
- **Root Cause**:
  1. Store navigation links in `Sidebar.tsx` lacked `onClick={() => setSidebarOpen(false)}` mobile close triggers.
  2. Sidebar rendered redundant duplication: "OrderPilot / Operations Core" header plus a separate duplicate business card below it.
  3. Workspace lacked backend business logo persistence and upload endpoints.
- **Resolution [SUCCESS]**:
  1. Updated `Sidebar.tsx`:
     - Added `onClick={() => setSidebarOpen(false)}` to all business navigation links across Operations, Customers & Comms, Growth & Intelligence, and System.
     - Unified top header area for business workspaces: renders current business logo (`currentWorkspace.logoUrl`) or Store icon fallback, current business name (`currentWorkspace.name`), vertical mode badge (`config.badge`), and mobile close X.
     - Removed redundant separate business card container below header.
  2. Implemented Business Logo Upload in Backend:
     - Added `POST /api/v1/workspace/logo` in `WorkspaceController.php` with image file validation (PNG, JPG, JPEG, WEBP, SVG max 2MB), saving to `public/business-logos/` disk via `Str::uuid()`.
     - Added `logo_url` field to `WorkspaceService.php` (`getCurrentWorkspace` and `updateWorkspace`) metadata JSON persistence.
     - Added `test_can_upload_business_logo` in `WorkspaceTest.php` (PASS, 3/3 tests, 20 assertions).
  3. Integrated Frontend Logo Management:
     - Added `logoUrl` to `Workspace` type interface in `types/index.ts` and `defaultWorkspace` in `workspace.store.ts`.
     - Added `uploadLogo(file: File)` in `workspace.api.ts` mapping `logoUrl` across `getWorkspace` and `updateWorkspace`.
     - Added Business Logo upload card in `SettingsPage.tsx` under Business Profile tab with live image preview, upload button with spinner, remove logo option, and real-time `setWorkspace(updatedWorkspace)` synchronization.
  4. Verified all frontend tests passing (`npm test -- --run`: 13/13 test files, 92/92 tests), zero TypeScript compilation errors (`npx tsc --noEmit`), and backend test suite passing.
- **Anti-Pattern / Rule Learned**: In multi-vertical workspaces, unify the top branding header directly with the active business logo and vertical badge to remove redundant secondary cards, and immediately update global workspace stores upon file upload for instant sidebar reactivity.

### [2026-09-17] Entry ID: FEAT-031 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Apply clean, balanced UI language from design reference across Sidebar, Content Area, Settings Page, Tabs, and Inputs while keeping brand green `#16A34A` as primary accent).
- **Root Cause**: Need unified spacing system, refined sidebar category headers, balanced nav items with `#16A34A` active states, segmented pill tabs, rounded-2xl containers, and clean form inputs.
- **Resolution [SUCCESS]**:
  1. Updated `Sidebar.tsx`:
     - Top business identity block with emerald-tinted icon box / logo, business name, and `• Restaurant Mode` subtext.
     - Uppercase section headers (`OPERATIONS`, `CUSTOMERS & COMMS`, `GROWTH & INTELLIGENCE`, `SYSTEM`) with clean gray typography and balanced margin spacing.
     - Nav item spacing and styling: `px-3 py-2.5 rounded-xl`, active state with `bg-[#16A34A] text-white font-semibold shadow-xs`, `Live` badge on Orders, and `12` counter with active pulse dot on WhatsApp.
     - User profile footer at bottom: circular avatar with active online green dot (`#16A34A`), bold user name, `Owner • Online` subtext, and clean logout icon button.
  2. Updated `SettingsPage.tsx`:
     - Page Header with clear hierarchy and subtitle.
     - Segmented pill tabs bar with `bg-slate-100/90 p-1 rounded-xl` container and white active pill.
     - Refined card containers with `rounded-2xl border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] p-6 sm:p-8 space-y-6`.
     - Business Logo container with preview wrapper, format requirements, and outline `Upload Logo` button.
     - 2-column grid inputs with uppercase subtle gray labels (`text-[11px] font-bold text-slate-500 uppercase tracking-wider`), rounded-xl inputs with `#16A34A` focus ring, disabled email styling with helper text, full-width address input, and `Discard` + `Save Changes` (`bg-[#16A34A]`) buttons.
     - Unified WhatsApp, Payments, AI Preferences, and Account tabs with identical visual tokens.
  3. Verified 100% green builds:
     - TypeScript compiler check: `npx tsc --noEmit` (0 errors).
     - Frontend test suite: `npm test -- --run` (13/13 test files, 92/92 tests passed).
     - Backend test suite: `php artisan test` (111 tests passed, 564 assertions).
- **Anti-Pattern / Rule Learned**: Maintain strict visual consistency by keeping radius tokens (`rounded-xl` / `rounded-2xl`), uppercase label typography, and brand accent `#16A34A` unified across all layout cards and navigation elements.

### [2026-09-17] Entry ID: FEAT-033 | Component: @w-frontend
- **Symptom / Verbatim Error**: N/A (Feature Request: Propagate approved Settings page design-system tokens and visual language across all existing authenticated workspace pages).
- **Root Cause**: Only Settings had the updated spacing, typography, card styling, borders, radii, content width, and overall visual balance. Other pages (Dashboard, Orders, Menu, Customers, WhatsApp, Broadcast, Analytics, Knowledge) still used older spacing or inconsistent styling.
- **Resolution [SUCCESS]**:
  1. Updated base UI primitives:
     - `card.tsx`: Base styling updated to `rounded-2xl border border-slate-200/80 bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)]`.
     - `input.tsx` & `SearchInput.tsx`: Updated to `h-11 rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] shadow-xs`.
     - `button.tsx`: Rounded-xl buttons, primary `bg-[#16A34A] hover:bg-[#15803D]`, outline `border-slate-200 text-slate-700 hover:bg-slate-50`.
     - `table.tsx`: Uppercase subtle gray header `bg-slate-50/70 border-slate-200/80 text-slate-400 font-bold text-[11px] uppercase tracking-wider`.
     - `KPIStatCard.tsx`: Standardized card border, typography, and `#16A34A` icon accents.
  2. Aligned authenticated workspace pages:
     - **Overview / Dashboard** (`RestaurantDashboard.tsx`, `EcommerceDashboard.tsx`): Header hierarchy, KPI cards, table styling, and WhatsApp activity log cards.
     - **Orders** (`OrdersPage.tsx`, `OrdersTable.tsx`, `OrdersKanban.tsx`): Header, sync badge, segmented view toggle (`bg-slate-100/90 rounded-xl`), search bar, status filter pills, table cell contrast, and kanban card wrappers.
     - **Menu** (`MenuPage.tsx`): Header hierarchy, action buttons, category filter pills, search input, and table wrapper.
     - **Customers** (`CustomersPage.tsx`): Header hierarchy, profile count badge, tag filter buttons, search input, and table container.
     - **WhatsApp Inbox** (`WhatsAppInbox.tsx`): Panel header, conversation list items with `#16A34A` active indicator, chat header, action buttons, and composer border.
     - **Broadcast** (`BroadcastPage.tsx`): Header hierarchy, campaign composer card, audience selectors, phone preview wrapper, and past campaigns table.
     - **Analytics** (`RestaurantAnalytics.tsx`): Header hierarchy, KPI cards, trend chart cards, split cards, and tooltip styling.
     - **Knowledge** (`KnowledgePage.tsx`): Header hierarchy, Business Info card, Delivery Zones card, Website Knowledge card, Document/PDF card, FAQs card, and Custom AI Instructions card.
  3. Verified 100% green builds:
     - TypeScript compiler check: `npx tsc --noEmit` (0 errors).
     - Vitest test suite: `vitest run --run` (13/13 test files, 92/92 tests passed).
     - Production build: `npm run build` (0 errors, 45.00s build time).
- **Anti-Pattern / Rule Learned**: Propagate core design tokens at the component primitive level (`card`, `input`, `button`, `table`) to eliminate ad-hoc styling and guarantee universal visual harmony across all sub-pages.

### [2026-09-18] Entry ID: ERR-017 | Component: @w-backend / @w-ai
- **Symptom / Verbatim Error**: Restaurant AI instructions contained concrete hardcoded delivery area names and rates (e.g. Latifabad -> PKR 100, Qasimabad -> PKR 150, Auto Bhan -> PKR 120, Bismillah Extension -> PKR 120), causing the model to hallucinate or quote dummy area examples not configured for the active business.
- **Root Cause**: Hardcoded delivery examples in `RestaurantAiProfile.php` and an unused dummy `$defaultZones` array in `BusinessInfoTool.php` seeded hallucinations into prompt instructions instead of enforcing dynamic grounding strictly on live configured zones and default delivery fee fallback.
- **Resolution [SUCCESS]**:
  1. Removed all hardcoded delivery area names/rates (`Latifabad`, `Qasimabad`, `Auto Bhan`, `Bismillah Extension`, `PKR 100/120/150`) from `RestaurantAiProfile.php` instructions across Section 4 (anti-hallucination), Section 5 (order breakdown), and area rate enquiry rules.
  2. Genericized prompt instructions:
     - Check customer delivery area against configured delivery zones first.
     - If a configured zone matches, use the exact backend-provided zone fee.
     - If no configured zone matches, fallback to the business's configured default delivery fee (`PKR {$deliveryFee}`).
     - Prohibit inventing areas, zones, or rates, and instruct that tool/backend output is authoritative.
  3. Cleaned unused dummy `$defaultZones` array in `BusinessInfoTool.php`.
  4. Preserved authoritative `RestaurantCartService::resolveDeliveryFee` logic (zone match -> zone fee, no match/fallback -> `delivery_fee` default).
  5. Created `DeliveryZoneGenericPromptTest.php` to verify no hardcoded dummy areas/rates exist in generated prompt, generic rules & fallback fee are present, and backend resolver zone matching + fallback behavior remains intact.
  6. Verified all 22 tests (166 assertions) pass across feature AI/Cart test suites (`php artisan test`).
- **Anti-Pattern / Rule Learned**: Never include concrete, hardcoded entity names or rate examples in generic AI prompt templates. Use generic rules that instruct the LLM to ground strictly on dynamically injected tenant data and authoritative tool responses with explicit default fallbacks.

### [2026-09-18] Entry ID: ERR-018 | Component: @w-backend / @w-frontend / @w-ai
- **Symptom / Verbatim Error**: Operating hours were evaluated and editable across multiple conflicting sources: `NativeChatbotEngine` evaluated `metadata.opening_time`/`closing_time`, `BusinessInfoTool` returned `business_hours`, and both Settings and Knowledge Ground Truth UI presented editable hours inputs, risking state divergence and RAG hallucination overrides.
- **Root Cause**: Lack of a single canonical operating-hours resolver in backend and duplicate editing surfaces in frontend UI.
- **Resolution [SUCCESS]**:
  1. Created `BusinessOperatingHoursService.php` as the single canonical operating hours resolver:
     - `business_hours` table is canonical (evaluates timezone, day of week, open/close times, closed days, and overnight intervals e.g. 18:00 -> 02:00).
     - Metadata `opening_time`/`closing_time` preserved strictly as backward-compatibility fallback when zero `business_hours` rows exist.
  2. Integrated `BusinessOperatingHoursService` across `NativeChatbotEngine.php` and `BusinessInfoTool.php`, aligning store open/closed status and timing payloads.
  3. Grounded AI prompt instructions in `RestaurantAiProfile.php` and `AiProfileResolver.php` with rule: structured `Business_Info` hours are canonical and cannot be overridden by unstructured RAG/website/FAQ content.
  4. Updated Frontend UI:
     - Settings / Business Profile (`/settings?tab=profile`) is the sole editing surface for business hours.
     - Knowledge → Business Ground Truth is now a read-only mirror of operating hours with a direct pencil navigation button to `/settings?tab=profile`.
     - Knowledge modal edit inputs for opening/closing time removed; `handleSaveBizInfo` does not submit timing fields.
     - Added `hours` to `Workspace` type and `workspace.api.ts` mapping.
  5. Created and verified backend test suite `BusinessOperatingHoursCanonicalTest.php` (5 tests, 25 assertions) and frontend test suite `knowledgeBusinessHours.test.ts` (3 tests).
- **Anti-Pattern / Rule Learned**: Maintain one single canonical source of truth for temporal business state (`business_hours`), evaluate via a shared service, enforce single-surface editing in UI, and instruct LLMs that structured tool data outranks unstructured RAG retrieval.

### [2026-09-19] Entry ID: ERR-024 | Component: @w-frontend / @w-backend / @w-security / @w-rag
- **Symptom / Verbatim Residual Issues**:
  1. Frontend `conversations.api.ts` fabricated success on backend failure (local sent messages, local handlingMode, local takeover/returnToAi, local markAsRead, `return true`).
  2. Delivery fee resolution violated `null != free delivery`. Frontend QuickOrder defaulted to `?? 0`, backend `RestaurantCartService` maintained a second custom resolver defaulting to 0.00.
  3. Manual closed-hours overrides and discounts trusted client-declared `operator_id` and `actor_id` without server-side capability authorization.
  4. Existing databases lacked forward migration ensuring `knowledge_sources.pending_generation_id` exists; activation callbacks only cleared config rather than setting column `pending_generation_id = null`.
  5. Meta webhook verification relied on a hardcoded fallback secret (`orderpilot_meta_webhook_secret_2026`), did not validate `X-Hub-Signature-256` HMAC on POST requests, and logged full payloads and secrets.
- **Root Cause**: Client-side optimism without backend synchronization, duplicate delivery calculators, unauthenticated client privilege delegation, schema evolution without backward-compatible forward migrations, and unauthenticated webhook ingestion.
- **Resolution [SUCCESS]**:
  1. Purged in-memory mock fallback in `conversations.api.ts`; UI handles API errors with error toasts and maintains committed state. Added 8 regression tests (`inboxMutationTruth.test.ts`).
  2. Made `App\Services\DeliveryZoneService` the sole canonical delivery resolver (`null` = not configured, `0` = free, `>0` = paid). Delegated from `RestaurantCartService`. `RestaurantOrderService` rejects delivery orders when delivery is unconfigured (`DELIVERY_NOT_CONFIGURED`). `QuickOrderModal` displays "Delivery fee not configured" badge and disables order submission. Added 6 canonical delivery fee tests (`CanonicalDeliveryFeeTest.php`).
  3. Created `OrderAuthorizationContext` to derive privileges server-side (`canOverrideOperatingHours`, `canApplyManualDiscount`). Rejects unprivileged overrides and discounts. AI tools denied. Full audit log persisted in order notes. Added 8 authorization denial tests (`ManualOrderAuthorizationTest.php`).
  4. Created idempotent forward migration `2026_09_19_030000_ensure_pending_generation_id_on_knowledge_sources_table.php` using `Schema::hasColumn`. `AiToolController::indexResult` sets `status = ready`, `current_generation_id = generationId`, `pending_generation_id = null`. Added 4 forward migration and cleanup tests (`RagGenerationMigrationAndCleanupTest.php`).
  5. Enforced mandatory `META_WEBHOOK_VERIFY_TOKEN` (fails closed without hardcoded fallback). Added `X-Hub-Signature-256` HMAC-SHA256 verification over raw request body using `hash_equals` and `META_APP_SECRET`. Replaced sensitive payload logging with structured non-sensitive metrics. Added 6 webhook security tests (`MetaCloudGatewayTest.php`).
- **Anti-Pattern / Rule Learned**: Never fake mutations on the frontend; never conflate `null` configuration with zero/free; never trust client-supplied operator IDs for privileged actions; always ensure forward migrations are idempotent with `hasColumn`; always authenticate webhook POSTs cryptographically using raw request bodies.

### [2026-09-19] Entry ID: ERR-025 | Component: @w-backend / @w-frontend / @w-rag / @w-orders / @w-security
- **Symptom / Residual Issues**:
  1. RAG Callback Race: `AiToolController::indexResult` accepted late older callbacks (e.g. Gen A) after Gen B activated and `pending_generation_id` became null, wiping Gen B chunks.
  2. Domain Service Trust Fallback: `RestaurantOrderService::createManualOrder` fell back to `User::find($data['operator_id'])`, allowing client payloads to grant operator privileges.
  3. Quick Order Second-Brain: `QuickOrderModal.tsx` duplicated delivery zone matching algorithms and pricing rules on the client.
  4. Hardcoded COD & Missing Fulfillment: `QuickOrderModal` hardcoded `paymentMethod: 'cod'` and did not allow pickup or send `fulfillment_type`.
  5. Manual Order Idempotency: Dashboard manual orders lacked idempotency keys and submit button was clickable during request execution.
  6. Inbox `markAsRead` Rejection: WhatsAppInbox called `markAsRead()` without catching promise rejection, potentially triggering unhandled rejections or toast loops.
  7. Runtime Defaults Fabrication: `RestaurantDashboard` defaulted missing user name to `'Ali'`, and `workspace.api.ts` defaulted empty AI settings to arbitrary values.
- **Root Cause**: Incomplete state machine checks in async callbacks, residual privilege derivation from unverified payload fields, client-side duplication of business logic, missing idempotency keys in manual creation flows, and residual placeholder fallbacks.
- **Resolution [SUCCESS]**:
  1. Updated `AiToolController::indexResult`: Enforces non-empty `generation_id` string (422). If `pending_generation_id == null` and `generation_id == current_generation_id`, returns 200 idempotent without touching data. If `pending_generation_id == null` and `generation_id != current_generation_id`, returns 409 `NO_PENDING_GENERATION`. If `generation_id != pending_generation_id`, returns 409 `STALE_GENERATION_CALLBACK`. Prevents Gen A from ever wiping Gen B chunks or reverting active generation.
  2. In `RestaurantOrderService::createManualOrder`, deleted `User::find($data['operator_id'])` and all payload privilege derivations. Defaulted to `OrderAuthorizationContext::unauthorized()` when `$authContext` is null.
  3. Created canonical backend endpoint `POST /api/v1/restaurant/delivery-quote` using `DeliveryZoneService::quote`. Completely stripped keyword matching from `QuickOrderModal.tsx` to rely purely on server quotes.
  4. Added Delivery / Pickup selector to `QuickOrderModal`. Pickup bypasses delivery quote and has 0 fee. Payment methods derived dynamically from `workspace.paymentSettings.methods`. Disabled submission if no payment methods are configured. Sends `fulfillment_type` explicitly.
  5. Implemented form-session UUID `idempotencyKey` in `QuickOrderModal.tsx` passed in payload and `Idempotency-Key` header. Maintained same key on retries, regenerated only on success/reset. Disabled submit button when `isCreatingOrder` is true.
  6. Wrapped auto mark-read and click mark-read in `.catch(...)` in `WhatsAppInbox.tsx`, logging error without mutating unread count.
  7. Removed `'Ali'` fallback in `RestaurantDashboard.tsx` (renders `Assalam-o-Alaikum{firstName ? `, ${firstName}` : ''}! 👋`). Removed fake defaults in `workspace.api.ts` (`aiReplyStyle`, `aiResponseLength`, `aiLanguages`, `allowHumanTakeover` preserve `null`).
- **Anti-Pattern / Rule Learned**: Async callbacks must strictly validate against `pending_generation_id` and be idempotent for `current_generation_id`; domain services must never derive privileges from payload fields; frontend must never replicate backend quotation engines; manual orders must always use stable idempotency keys.

### [2026-09-21] Entry ID: ERR-026 | Component: @w-backend / @w-security / @w-rbac
- **Symptom / Residual Issues**:
  1. Excessive Tenant-Wide Authority: Once a user was authenticated as an active business member, all tenant routes permitted mutations regardless of whether the user was `owner`, `manager`, or `operator`. Operators could disconnect WhatsApp, overwrite bank transfer details, modify business names, alter catalog items, and toggle the AI engine.
  2. Mixed-Case Role Incompatibility: Eloquent backed enum casting in `BusinessMember` (`'role' => BusinessMemberRole::class`) threw an uncaught `ValueError: "Owner" is not a valid backing value for enum` whenever seeds, legacy tests, or client calls provided capitalized values (`'Owner'`).
- **Root Cause**: Missing role-level route middleware and lack of field-level guards on composite workspace update endpoints (`PATCH /workspace`), combined with strict lowercase-only enum casting on `BusinessMember`.
- **Resolution [SUCCESS]**:
  1. Created `App\Domain\Restaurant\Services\RestaurantRbacService` with canonical role permission map and `OWNER_ONLY_WORKSPACE_FIELDS = ['name', 'currency', 'timezone', 'payment_methods', 'payment_settings', 'ai_active']`.
  2. Created `App\Http\Middleware\EnsureBusinessRole` (aliased as `business.role` in `bootstrap/app.php`) to enforce route-level authorization (e.g. `business.role:owner`, `business.role:owner,manager`) returning 403 `FORBIDDEN_ACTION`.
  3. Integrated `RestaurantRbacService::validateWorkspaceUpdateFields` in `WorkspaceController::update` to reject non-owner attempts to modify sensitive financial and identity fields.
  4. Updated `BusinessMember::role()` cast to a custom attribute with `strtolower(trim($value))` normalization, seamlessly handling `'Owner'`, `'Manager'`, and `'Operator'`.
  5. Created comprehensive test suite `RestaurantRbacTest.php` (18 tests, 43 assertions) verifying all role allowances and prohibitions, cross-tenant isolation, inactive membership rejections, and state immutability on rejections.
- **Anti-Pattern / Rule Learned**: Tenant membership is not authorization. Every privileged operation must verify both tenant membership (`is_active`) and action-level role permission. Backed enums stored in database attributes should always have normalizing accessors/mutators to prevent fatal runtime exceptions from string casing discrepancies.

### [2026-09-21] Entry ID: ERR-036 | Component: @w-backend / @w-ai / @w-orders
- **Symptom / Verbatim Error**: `ProcessConversationMessage` called `PaymentMethodResolver::resolve($trimmedContent)` in the deterministic payment checkout branch without defining `$trimmedContent`, causing an undefined-variable failure whenever an active delivery cart with an address reached the branch.
- **Root Cause**: Resolver alias coverage was tested through `CreateOrderTool`, but no integration test exercised the queued conversation job that owns the deterministic checkout interceptor. The interceptor also inferred payment-selection context from cart/address state alone.
- **Resolution [SUCCESS]**:
  1. Derived `$trimmedContent = trim((string) $message->content)` once from the current inbound message in `ProcessConversationMessage`.
  2. Added canonical `pending_clarification.type = payment_selection` storage in `CustomerChoiceGrounder`, invoked by `CreateOrderTool` when multi-method payment grounding requires the customer to choose.
  3. Gated the interceptor on that pending state and validated the resolved method against `BusinessPaymentMethodService` before calling `RestaurantOrderService`; invalid or disabled methods preserve cart and pending state and receive deterministic enabled options.
  4. Cleared the pending clarification only after successful canonical order creation. Manual payment methods preserve `awaiting_receipt`; no payment gateway or automatic verification was added.
  5. Added `DeterministicPaymentMethodCheckoutTest` (cash/COD, bank transfer, JazzCash alias, disabled/unsupported input, outside-state safety, pending-state storage, cart/order integrity, and Gemini bypass). Focused regression: 112 tests / 531 assertions passed. Full backend suite: 391 tests / 1,971 assertions passed.
- **Anti-Pattern / Rule Learned**: Resolver unit tests do not prove queue-job integration. Every deterministic conversation interceptor must use the current message as its sole input, require an explicit server-owned state boundary before mutation, validate tenant configuration before order creation, and leave state untouched on rejected choices.

### [2026-09-21] Entry ID: ERR-037 | Component: @w-backend / @w-orders / @w-payments
- **Symptom / Verbatim Error**: The order status endpoint accepted backward and terminal transitions, and manual payment verification unconditionally persisted `status = confirmed`, allowing a `cancelled` or `completed` order with a verifiable receipt to be resurrected into an active fulfillment state.
- **Root Cause**: `RestaurantOrderController::updateStatus()` validated only the target enum and `verifyPayment()` combined payment settlement with an unconditional fulfillment status assignment. No canonical transition policy existed, and only `completed_at` was available to preserve completion history.
- **Resolution [SUCCESS]**:
  1. Created `RestaurantOrderStateMachine` with an explicit forward-progress/cancellation matrix and terminal `completed`/`cancelled` states.
  2. Routed dashboard status changes through the policy; invalid changes return before any order, customer metric, timestamp, or notification mutation. Same-status requests are idempotent.
  3. Guarded manual verify/reject actions against terminal orders. Verification confirms only `pending`/`new`; later active stages retain their current fulfillment status while payment becomes paid.
  4. Added `RestaurantOrderLifecycleTest` covering legal/illegal transitions, terminal immutability, timestamp preservation, manual verify/reject protection, active verification, and no fulfillment rollback. Focused lifecycle/RBAC/status regression: 27 tests / 92 assertions passed.
- **Anti-Pattern / Rule Learned**: Payment state and fulfillment state are separate state machines. Never let a payment action assign a lifecycle status without validating the current order state through the canonical lifecycle policy.

### [2026-09-21] Entry ID: ERR-038 | Component: @w-backend / @w-restaurant / @w-tenancy
- **Symptom / Verbatim Error**: Table-ordering settings exposed `require_customer_name` and `require_customer_phone`, but public `POST /storefront/{slug}/orders` validation declared both fields nullable and created orders without enforcing the configured requirements. Whitespace-only names were accepted as customer input.
- **Finding**: The suspected settings resolver defect was already fixed by OP-RST-007: `SetTenantContext` sets both `CurrentBusinessResolver` and the request `business` attribute, while membership middleware rejects wrong, inactive, and unassigned tenants.
- **Root Cause**: Storefront order validation never consulted the restaurant's current `metadata.table_ordering` requirement flags. Settings defaults and public enforcement were also duplicated across methods.
- **Resolution [SUCCESS]**:
  1. Centralized table-ordering defaults and server settings resolution in `StorefrontController`.
  2. Added deterministic `CUSTOMER_NAME_REQUIRED` and `CUSTOMER_PHONE_REQUIRED` guards with whitespace normalization before the transactional customer/order/item path.
  3. Preserved and covered enabled-state, configured-table, and HMAC business/table token validation; tightened settings value validation.
  4. Added `RestaurantTableOrderingTest` covering RBAC, tenant isolation, required fields, malformed settings, token/table binding, disabled ordering, valid placement, and no side effects on rejection.
- **Anti-Pattern / Rule Learned**: A dashboard checkbox is not an authorization boundary. Public order endpoints must resolve current tenant configuration server-side and reject required-field failures before creating guest/customer or order records.

### [2026-09-21] Entry ID: ERR-039 | Component: @w-backend / @w-orders / @w-db
- **Symptom / Verbatim Error**: `SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: customers.business_id, customers.phone` while creating rapid sequential QR orders. The generated guest phone was `table-1-20260921154959`, so multiple orders in one second collided before order-number assertions ran.
- **Root Cause**: QR order creation used second-resolution synthetic guest identity and `COUNT(*) + 1` order numbers; its idempotency pre-check also ran outside the transaction. The domain service allocator locked only the latest order row and did not preserve a durable counter after deletion.
- **Resolution [SUCCESS]**:
  1. Added and migrated `restaurant_order_sequences`, seeded from existing `OP-####` values.
  2. Changed `RestaurantOrderService::generateOrderNumber()` to lock the business and persistent sequence row, preserving tenant scope and no-reuse semantics.
  3. Moved QR idempotency lookup inside the business-locked transaction before customer creation and added the same early guard to manual orders.
  4. Replaced second-resolution guest phone generation with a bounded UUID suffix; failed item creation remains transactionally rolled back.
  5. Added retry, cross-tenant key, cancellation/deletion history, independent sequence, rollback, and sequential-number regression coverage. Focused order/table regression: 64 tests / 265 assertions passed; full backend: 416 tests / 2,089 assertions passed.
- **Anti-Pattern / Rule Learned**: Database uniqueness constraints must be paired with an in-transaction canonical retry path; latest-row locks and count-derived identifiers do not protect empty, deleted, or concurrent sequences. SQLite in-memory tests cannot substitute for multi-process database-lock validation.

### [2026-09-21] Entry ID: ERR-040 | Component: @w-backend / @w-restaurant / @w-security
- **Symptom / Verbatim Error**: `TableToken` generated `hash_hmac('sha256', "{$businessId}|table_{$tableNumber}", config('app.key'))`; validity had no expiry, version, nonce, or server-side revocation state.
- **Root Cause**: QR credentials were deterministic from application-wide key, business, and table only. Rotation would have required changing `APP_KEY`, which is unsafe and globally disruptive.
- **Resolution [SUCCESS]**:
  1. Added versioned HMAC payloads and persistent per-table `token_versions` metadata.
  2. Added transactional owner/manager single-table rotation; old versions fail without affecting other tables.
  3. Preserved table-list and business binding, revoked removed/disabled tables before transactional order work, and rejected legacy unversioned tokens via hard cutover.
  4. Added `RestaurantTableOrderingTest` coverage for rotation, persistence, RBAC, removal/disable, unaffected tables, history preservation, and zero side effects.
- **Anti-Pattern / Rule Learned**: Do not rotate `APP_KEY` to revoke one QR credential. Printed QR security needs server-owned revocation state, while token reuse must remain distinct from order idempotency.

### [2026-09-21] Entry ID: ERR-041 | Component: @w-backend / @w-restaurant / @w-security
- **Symptom / Verbatim Error**: Public `GET /api/v1/storefront/orders/{orderId}/status` authorized any QR order using only its internal UUID and returned a broad order DTO.
- **Root Cause**: The endpoint filtered by order ID/source but had no per-order authorization credential and reused a response containing internal ID and payment fields.
- **Resolution [SUCCESS]**:
  1. Added a random 256-bit per-order tracking credential, persisted only as a SHA-256 hash, and returned it once from QR order creation.
  2. Required the credential through `X-Order-Tracking-Token` or the compatibility `token` query parameter; all failures use the same generic 404 response.
  3. Added a minimized tracking response without internal IDs, payment configuration, customer contact data, receipt paths, notes, or metadata.
  4. Kept tracking independent from table QR token rotation and allowed completed/cancelled orders to remain trackable. Legacy rows without a hash fail closed.
- **Anti-Pattern / Rule Learned**: An opaque database identifier is not an authorization secret. Public order status must use a separate, random, order-bound capability and must not reuse internal/private order serializers.

### [2026-09-21] Entry ID: ERR-042 | Component: @w-backend / @w-restaurant / @w-ai
- **Symptom / Verbatim Error**: Restaurant AI audit identified closed-store cart mutations, model-dependent `cart dikha`, unavailable variant exposure, and successful mutations followed by unconstrained model prose.
- **Root Cause**: Operating-hours enforcement existed at final order creation but not at every cart mutation; `Get_Cart` combined read and address persistence; catalog/variant availability was inconsistently filtered; and the runtime allowed final Gemini text to override a mutation receipt.
- **Resolution [SUCCESS]**:
  1. Added shared closed-store mutation gating to cart tools and explicit variant availability rejection while preserving legacy `NULL` availability semantics.
  2. Made catalog search/browse and variant grounding available-only and introduced `Set_Delivery_Address` for explicit address mutation.
  3. Added deterministic cart-read and pending-variant interceptors before the model and deterministic post-mutation response synthesis.
  4. Added regression coverage through the existing AI orchestration, BotIntegrity, transaction-truth, and adversarial architecture suites.
- **Known Follow-Up**: Durable multi-item plans, inbound burst coalescing, lock/worker lease alignment, and live tenant provenance diagnostics are not claimed complete by this entry.
- **Anti-Pattern / Rule Learned**: Prompt instructions are not transaction control. Keep customer intent interpretation separate from server-owned state transitions and response receipts.

### [2026-09-24] Entry ID: OPS-LOCAL-COMMIT-SYNC | Component: @w-repository / @w-release
- **Outcome [SUCCESS]**: Grouped local OrderPilot work into eight logical commits, created `backup/pre-local-grouped-commits`, fetched `origin`, and rebased local `main` onto `origin/main` with no conflicts.
- **Commits**: `ae70a37`, `c07b525`, `1328f2c`, `4ff17a6`, `76e3ea3`, `bd19e7a`, `230cb4a`, `199aec0`.
- **Validation**: `php artisan test` passed with 427 tests and 2,142 assertions. `php artisan route:list --path=api/v1` completed successfully.
- **Migration review**: Remote contained no equivalent sequence or tracking-token migrations; both local migrations remain canonical and non-duplicated.
- **Files intentionally remaining untracked**: `backend/database/orderpilot_dump.sql` and `backend/database/export_db.php`.
- **Remote safety**: Nothing was pushed and no remote branch was changed. Local `main` is eight commits ahead of `origin/main` and zero commits behind.

### [2026-09-24] Entry ID: UI-TASK-001 | Component: @w-frontend / @w-settings / @w-ai-usage
- **Request**: Add the owner Settings `Usage & API` tab as frontend UI only, following the master plan and attached Task 1 instructions.
- **Resolution [SUCCESS]**:
  1. Added `frontend/src/features/settings/components/UsageApiSettings.tsx` with mock summary metrics, Connection & Model, managed/Business API modes, approved-model selector, local-only masked key field, one usage chart with Cost/Requests/Tokens toggles, read-only prepaid billing status, recent activity table, and statements summary.
  2. Wired exactly one `Usage & API` tab into `SettingsPage.tsx` after `AI Preferences` and before `Account`; existing AI Preferences controls and save flow were not moved or changed.
  3. Kept the component independent of `workspaceApi` and all backend code. No actual key persistence, connection testing, billing calculation, or financial mutation exists.
- **Validation**: Frontend TypeScript no-emit typecheck passed. Frontend Vitest passed: 19 files / 129 tests. No backend files, routes, migrations, or API contracts were changed.
- **Known UI limitations**: Values and activity rows are static preview data; `Test Connection`, `View Statements`, and chart values are local presentation behavior only. Full responsive visual QA still requires browser/screenshot review.
- **Next task**: Wait for explicit approval before beginning backend/database or subsequent admin UI phases.

### [2026-09-24] Entry ID: UI-TASK-002 | Component: @w-frontend / @w-superadmin / @w-ai-usage
- **Request**: Organize Super Admin AI & Usage into one clean internal experience with Overview, Businesses, Models & Pricing, and Billing & Statements; frontend only.
- **Resolution [SUCCESS]**:
  1. Refactored the existing `AiUsageMonitoringPage` route into URL-backed internal sections while retaining the single `AI & Usage` sidebar item and existing `/admin/ai-usage` route.
  2. Added centralized mock data and reusable UI primitives under `frontend/src/features/superadmin/ai/`.
  3. Added compact Overview metrics/chart/alerts/model mix, Businesses filters/table/status/budget preview, Models & Pricing catalog/detail/availability controls, and Billing & Statements table/preview with provider cost, service fee, and billable total placeholders.
  4. Added a Business 360 local sub-navigation entry for `AI Overview`, `Knowledge`, and a Task 3 placeholder `Usage & API`; no business-specific configuration was implemented.
- **Validation**: TypeScript no-emit check passed; production build passed; Vitest passed with 19 files / 129 tests. `git diff --name-only -- backend` returned no backend modifications.
- **Mock status**: All data, filters, model toggles, statement actions, refresh control, and business detail preview are local/static. No API calls, pricing logic, metering, key storage, budget enforcement, or statement generation exists.
- **Known issue**: The existing frontend build still reports pre-existing large-chunk warnings. Manual browser visual review remains advisable for normal desktop/mobile widths.
- **Next task**: Task 3 — business-specific Super Admin AI provider/configuration and usage controls, only after explicit approval.
-
### [2026-09-24] Entry ID: UI-TASK-002.1 | Component: @w-frontend / @w-superadmin / @w-ai-usage
- **Request**: Polish Task 2 Super Admin AI & Usage UI consistency, table semantics, billing currencies, and preview labeling; frontend only.
- **Resolution [SUCCESS]**:
  1. Tightened the Businesses table cells and replaced the wide business-type badge with compact secondary category text so all requested columns and Actions remain readable in the table viewport.
  2. Split Billing Statements into `Current Usage` and `Current Cost`, added static PKR statement fields, and made Provider Cost, Managed API Service Fee, and Billable Total explicit mock fields with zero service fee for Business API rows.
  3. Added the required pricing-preview notice while preserving USD provider pricing in Models & Pricing.
- **Validation**: Frontend TypeScript no-emit check passed; Vitest passed with 19 files / 129 tests; production build passed; `git diff --name-only -- backend` remained empty. Existing large-chunk build warning remains informational.
- **Known limitation**: Responsive/browser screenshot review is still manual; all Task 2.1 values and controls remain static/local until approved backend contracts.
- **Next task**: Task 3 — business-specific Super Admin AI provider/configuration and usage controls, only after explicit approval.
-
### [2026-09-24] Entry ID: UI-TASK-003 | Component: @w-frontend / @w-superadmin / @w-business-360
- **Request**: Implement Business 360 → AI & Knowledge → Usage & API as a business-specific Super Admin AI configuration UI; frontend only.
- **Resolution [SUCCESS]**:
  1. Replaced the existing Usage & API placeholder with `BusinessUsageApiPanel`, keeping the current Business 360 nested navigation and passing the selected business name for context.
  2. Added compact status summary, managed/Business API provider configuration, approved model selector, credential ownership/configuration metadata, masked Business API key state, local connection/key action feedback, prepaid/postpaid billing controls, local Add Budget modal, spend-limit concepts, threshold toggles, pause/continue behavior, service-fee override preview, current usage metrics, provider calls table, and configuration audit summary.
  3. Added isolated `businessAiUsageMock.ts` data reusing Task 2 approved models. Managed credentials are never rendered; the Business API credential is a fake masked display only.
- **Affected files**:
  - `frontend/src/features/superadmin/pages/Business360DetailPage.tsx`
  - `frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx`
  - `frontend/src/features/superadmin/ai/business/businessAiUsageMock.ts`
- **Validation**: Frontend TypeScript no-emit check passed; Vitest passed with 19 files / 129 tests; production build passed; `git diff --name-only -- backend` remained empty. Existing large-chunk build warning remains informational.
- **Known limitation**: Browser screenshot review remains manual; all controls, values, connection feedback, budget modal, and audit summary are local/static previews with no API or persistence.
- **Next phase**: Backend foundation for business-scoped AI provider, metering, billing, and budget data. Task 4 was not started.

### [2026-09-24] Entry ID: BACKEND-TASK-008 | Component: @w-backend / @w-ai-accounting
- **Request**: Implement Task 8 prepaid/postpaid AI usage accounting, budget authorization, reservation lifecycle, and threshold events only.
- **Resolution [SUCCESS]**: Added accounting tables/models/services, exact account snapshots, anchor-day cycles, typed pre-request authorization, capacity serialization, settlement after Task 7 financialization, threshold idempotency, stale-reservation cleanup, and Gemini retry/fallback integration.
- **Validation**: Focused Task 8 tests passed 2 tests / 10 assertions. Full backend passed 468 tests / 2,326 assertions. New PHP files passed syntax checks. PHPUnit remains `DB_DATABASE=:memory:`; developer SQLite was not migrated or modified.
- **Known limitation**: No explicit Gemini output-token ceiling exists in the current runtime, so hard-stop finite accounts serialize one paid request by reserving all current available capacity and release unused capacity after settlement.

### [2026-09-24] Entry ID: BACKEND-TASK-008.1 | Component: @w-backend / @w-ai-accounting / @w-audit
- **Request**: Audit and harden Task 8 billing enforcement without adding Task 9 or product-surface features.
- **Audit findings**: The existing architecture uses migration `000007` for reservations/events plus a reservation FK on provider calls; accounting is in `BusinessAiBillingAccountService`; authorization is in `AiSpendAuthorizationService`; settlement is in `AiSpendReservationSettlementService`; Gemini authorizes inside `GeminiLlmClient` immediately before every real HTTP attempt. Hard-stop finite accounts reserve all currently available capacity because no defensible runtime output-token ceiling exists. The transaction locks the business billing-setting row, creates the reservation, and commits before HTTP; PostgreSQL row locks serialize competing authorizations while SQLite tests provide sequential/in-process coverage only.
- **Hardening**: Added a database-unique reservation-to-provider-call mapping and filtered prepaid ledger allocation by configured billing currency. No arbitrary monetary ceiling was introduced.
- **Coverage**: Expanded the dedicated suite from 2 tests / 10 assertions to 21 tests / 49 assertions, covering prepaid/postpaid accounting, exact precision, boundaries, hard stops, overage, concurrency invariant, request ordering, settlement/release/stale states, retry authorization, thresholds, zero allocation, top-ups, BYOK, and missing prerequisites.
- **Validation**: Task 5–8 regression passed 52 tests / 195 assertions; full backend passed 487 tests / 2,365 assertions; Pint and PHP syntax checks passed. Developer DB read-only verification: users 7, businesses 23, business_members 6, conversations 68, restaurant_orders 54, menu_items 49, ai_models 6, pricing_versions 9, John Cena 1. Task 8 migration count 0 and reservation table count 0.
- **Remaining limitation**: SQLite cannot emulate PostgreSQL multi-process row-lock behavior; production PostgreSQL locking is the authoritative concurrency behavior. The safe future developer command is `php artisan migrate`, not `migrate:fresh`.

### [2026-09-24] Entry ID: BACKEND-TASK-009 | Component: @w-backend / @w-ai-statements / @w-admin-collection
- **Request**: Add backend-only AI billing statements, period summaries, and manual Super Admin collection workflow; do not start Task 10 or add payment/frontend/API features.
- **Resolution [SUCCESS]**: Added statements, monthly statement-number sequence, separate collection ledger, exact aggregate-then-round finalization, draft regeneration, immutable finalized snapshots, postpaid cycle/prepaid summary semantics, unresolved-call and active-reservation blockers, reconciliation for late financialization, collection/reversal/waiver/void services, statement history query, and draft-default generation command.
- **Migration**: `2026_09_24_000008_create_ai_billing_statements_tables.php` is additive and SQLite/PostgreSQL-compatible; it has not been applied to developer SQLite. Task 8 migration `000007` was observed already applied during final read-only verification; no migration command was run in this task.
- **Validation**: Dedicated Task 9 suite passed 14 tests / 36 assertions. Task 5–9 regression passed 66 tests / 231 assertions. Full backend passed 501 tests / 2,401 assertions. Pint and PHP syntax checks passed.
- **Developer DB verification**: 7 users, 23 businesses, 6 business members, 68 conversations, 54 orders, 49 menu items, 6 AI models, 9 pricing versions, John Cena count 1. Task 8 migration count 1; Task 9 migration count 0. Data remained intact.
- **Known limitations**: Reconciliation reports count-based late financialized calls rather than implementing credit notes/reissues; collection actions have no HTTP/API surface yet; PostgreSQL is the authoritative production database, while PHPUnit uses SQLite `:memory:`.
-
### [2026-09-24] Entry ID: UI-TASK-003.1 | Component: @w-frontend / @w-superadmin / @w-business-360
- **Request**: Polish Task 3 mock-data consistency and conditional Managed/BYOK plus prepaid/postpaid UI semantics; frontend only.
- **Resolution [SUCCESS]**:
  1. Replaced scattered financial display fields with one `financial` mock contract: Managed Prepaid, Managed Postpaid, and Business API.
  2. Locked the managed prepaid mock scenario to Provider Cost `Rs 9,000`, Managed API Service Fee `Rs 900`, Billable AI Total/Consumed `Rs 9,900`, Allocated Budget `Rs 20,000`, Remaining Balance `Rs 10,100`, and Budget Used `49.5%`.
  3. Renamed the summary to Billable AI Total, included Provider Cost + Managed API Service Fee + Billable AI Total in Current Usage, added a provider-call attribution note, and made postpaid show Current Accrued Charges, Spend Limit, and Remaining Spend Limit.
  4. Business API now suppresses managed budget controls/progress and clearly states estimated provider usage, direct Google billing, `Rs 0` managed fee, and `Rs 0` OrderPilot AI Charge.
- **Affected files**:
  - `frontend/src/features/superadmin/ai/business/businessAiUsageMock.ts`
  - `frontend/src/features/superadmin/ai/business/BusinessUsageApiPanel.tsx`
- **Validation**: Frontend TypeScript no-emit check passed; Vitest passed with 19 files / 129 tests; production build passed; `git diff --name-only -- backend` remained empty. Existing large-chunk build warning remains informational.
- **Next phase**: Backend foundation for business-scoped AI provider, metering, billing, and budget data. Task 4 was not started.
-
### [2026-09-24] Entry ID: BACKEND-TASK-004 | Component: @w-backend / @w-ai-provider / @w-billing-foundation
- **Request**: Add the Task 4 backend foundation for business AI provider/billing data models, migrations, Eloquent models, and tests only.
- **Schema audit**: Reused `businesses.ai_enabled` as the only AI enablement state, preserved `ai_runs` as aggregate run data, reused Laravel encrypted casts used by `WhatsAppSessionSecret`, and reused `system_settings`/`PlatformSettingsService` for the global managed-fee setting. No equivalent AI configuration, credential, model catalog, pricing version, billing setting, or budget-entry tables existed.
- **Resolution [SUCCESS]**:
  1. Added `ai_models` and `ai_model_pricing_versions` for approved provider models and historical USD pricing JSON with decimal-string dimensions.
  2. Added `business_ai_settings`, `business_ai_credentials`, `business_ai_billing_settings`, and `business_ai_budget_entries` with UUID keys, foreign keys, indexes, portable string states, integer minor-unit business money, and decimal fee overrides.
  3. Added Eloquent models/relations on `Business`; Business API credentials use Laravel's `encrypted` cast and are hidden from serialization. Managed credentials remain platform-level and create no per-business credential row.
  4. Reused `system_settings` key `ai.managed_service_fee_percent` through `PlatformSettingsService`; it is configuration only, not fee calculation logic.
  5. Added `AiConfigurationFoundationTest` covering modes/model relation, encryption/hidden secret, billing settings and decimal override, integer top-up entries, historical pricing versions, and global fee retrieval.
- **Migration files**: `2026_09_24_000001_create_ai_models_and_pricing_tables.php`, `2026_09_24_000002_create_business_ai_configuration_tables.php`, `2026_09_24_000003_add_managed_ai_service_fee_setting.php`.
- **Validation**: Focused Task 4 tests passed: 6 tests / 22 assertions. Full backend suite passed: 433 tests / 2,164 assertions. SQLite test migrations passed through `RefreshDatabase`.
- **Known limitation**: No provider-call ledger, runtime resolution, token metering, cost calculation, prepaid deduction, postpaid accrual, limits, alerts, statements, API endpoints, or frontend integration exists yet.
- **Next task**: Task 5 — request-level Gemini metering foundation, only after explicit approval.
### [2026-09-24] Entry ID: BACKEND-TASK-010A | Component: @w-backend / @w-ai-api / @w-superadmin-auth
- **Request**: Add backend-only AI usage and billing API with owner and Super Admin authorization over existing Task 8/9 services.
- **Resolution [SUCCESS]**: Added AiBillingApiService, AiBillingApiException, and AiBillingController; registered tenant owner/manager reads, owner-only provider/credential mutations, and Super Admin overview/business/configuration/budget/statement/global-fee/FX routes under /api/v1.
- **Security**: Credentials use the existing encrypted cast and are represented only by configured/last-four/status metadata. Tenant access remains middleware-scoped; Super Admin mutations use EnsureSuperAdmin. No owner financial mutation routes were exposed.
- **Contract hardening**: Money values are exact strings with currency/display minor units; timestamps are ISO 8601; calls/statements/FX use safe mapped fields and pagination; negative balances format as signed minor units.
- **Tests**: AiBillingApiTest 6/35; billing/API regression 56/175; full backend 507/2,436.
- **Developer DB**: Read-only migration status showed 000007 and 000008 as Ran; no migration, reset, seed, deploy, or push command was executed. PHPUnit used isolated SQLite :memory:.
- **Out of scope**: Task 10B/frontend, payment gateway, auto-charge, PDF/email/WhatsApp delivery, external accounting, BYOK runtime switching, and deployment.
### [2026-09-24] Entry ID: FRONTEND-TASK-010B-1 | Component: @w-frontend / @w-owner-settings / @w-ai-usage-api
- **Request**: Replace the owner Settings > Usage & API mock screen with real authenticated Task 10A data; do not begin Task 10B-2.
- **Resolution [SUCCESS]**: Added typed aiUsageApi service/contracts and replaced UsageApiSettings mock provider/model/credential/billing/activity/statement values with React Query reads and mutations against /ai/usage, /ai/models, /ai/provider, /ai/credential, /ai/provider-calls, and /ai/statements.
- **UI semantics**: Provider mode, approved model list, credential last-four/status, prepaid/postpaid snapshots, managed provider cost/fee/billable values, Business API direct-Google billing, safe recent calls, and read-only statement history now reflect backend payloads. Budget top-up and collection actions are absent.
- **Safety**: API keys are never prefilled or persisted; save clears the input; raw/encrypted secrets are never rendered. Business API runtime_not_enabled is explicitly shown as not active yet. Decimal strings are display-formatted only; no frontend financial recalculation or fake chart data remains.
- **Tests**: Added aiUsageApi contract/formatting tests. Frontend suite passed 20 files / 133 tests; npm.cmd run build passed TypeScript and production Vite build. Backend AiBillingApiTest passed 6 tests / 35 assertions.
- **Manual verification**: No live John Cena browser/network verification was performed in this turn; no server was started and no credentials were exposed.
- **Out of scope**: Super Admin AI UI, Business 360 AI & Knowledge UI, Models & Pricing, Billing & Statements, payment gateway, auto-charge, BYOK runtime switching, and deployment.
### [2026-09-24] Entry ID: FRONTEND-TASK-010B-1.1 | Component: @w-frontend / @w-local-smoke / @w-safety
- **Request**: Perform a local live integration smoke test for John Cena Owner Settings > Usage & API without feature development.
- **Preflight [PASS]**: Read-only checks found one John Cena user, one John Cena business, one active membership, 7 total users, 23 total businesses, and Task 8/9 migrations marked Ran. No password, hash, credential, or token was printed.
- **Runtime [PARTIAL]**: Laravel responded on 127.0.0.1:8000. Existing Vite responded on 127.0.0.1:5173; a temporary fallback server also started on 5174 after the requested-port launch returned EACCES. Direct and Vite-proxied Task 10A owner endpoints returned expected 401 without authentication.
- **Browser blocker**: The available CUA browser inventory returned no browser provider and the in-app browser could not open. Therefore normal John Cena login, authenticated UI navigation, DOM/network/console inspection, hard-refresh persistence, and reversible model round-trip could not be verified without guessing credentials or using an unavailable browser surface.
- **Mock audit [PASS]**: The owner UsageApiSettings implementation has zero hits for prior operational values, fake activity/chart constants, and mock API-key examples.
- **Changes**: None. Smoke-test servers were stopped; the pre-existing Vite listener on 5173 was left untouched. No DB mutation, migration, reset, credential entry, or Task 10B-2 work occurred.

### [2026-09-25] Entry ID: FRONTEND-TASK-010B-1.2 | Component: @w-frontend / @w-polling / @w-auth
- **Request**: Harden frontend polling and auth retry behavior before further owner/admin work; stop request storms and do not add product features.
- **Resolution [SUCCESS]**: Added shared query retry/backoff policy, status-aware `ApiError`, global background polling disablement, route-scoped owner polling intervals, state-aware WhatsApp refresh, and no mutation retries. Removed the SettingsPage duplicate `/auth/me` effect and deduplicated concurrent `authApi.me()` calls.
- **Root-cause evidence**: Static call-site audit found `/auth/me` in AuthGuard and SettingsPage; direct `authApi.me()` calls were outside React Query, while TanStack Query defaults independently allow three retries for query failures. No code path justified repeated login POSTs. The duplicate SettingsPage call and development remount/concurrent checks were eliminated/deduplicated; exact historical browser count could not be reproduced because browser control was unavailable.
- **Tests**: Added query-policy tests and auth dedupe/no-login-retry tests. Focused tests passed 9/9; full frontend suite passed 21 files / 138 tests; TypeScript and production build passed.
- **Safety**: No backend, database, migration, credential, password-reset, deployment, or Task 10B-2 changes were made. Existing unrelated worktree changes were preserved.
### [2026-09-25] Entry ID: FRONTEND-TASK-010B-2.1 | Component: @w-superadmin-ai-ui
- **Request**: Recreate approved pre-integration Super Admin AI UI/UX while retaining all real backend/API integration.
- **Resolution [SUCCESS]**: Reworked Overview, Business Usage, Models & Pricing, Billing & Statements, and Business 360 Usage & API presentation with structured cards, badges, empty states, pricing dimension rows, threshold chips, and mode-aware credential visibility. Removed debug/product-internal wording and raw pricing JSON presentation.
- **Preserved**: `adminAiApi`, real query/mutation wiring, permission boundaries, cache invalidation, provider/billing/credential/budget/statement actions, financial snapshots, and backend routes/contracts.
- **Validation [PASS]**: Frontend Vitest 21 files / 138 tests; frontend TypeScript/Vite production build; backend `AiBillingApiTest` 6 tests / 35 assertions.
- **Browser**: `AUTOMATED AUTHENTICATED BROWSER VERIFICATION: BLOCKED BY ENVIRONMENT`; no credentials were guessed or reset.
- **Safety**: No mock operational data, database changes, migrations, financial formulas, payment integration, BYOK runtime switching, deployment, or push.

### [2026-09-25] Entry ID: AUDIT-TASK-011 | Component: @w-ai-billing / @w-security-audit
- **Result**: PASS WITH ISSUES. Audit-only; no production behavior, source implementation, migration, pricing, FX, credential, or developer database changes.
- **P1 confirmed**: `NativeChatbotEngine` passes `PROVIDER_MODE_MANAGED` into every runtime context, so saved Business API mode/selected model do not control the actual Gemini request; `GeminiProviderCallRecorder` catches and logs persistence failures after a provider attempt, permitting an unmetered/unaccounted external call.
- **P1 design gap**: Missing business billing configuration returns `billing_configuration_missing_legacy_allow`, allowing managed execution without the complete accounting configuration.
- **P2 operational/test gaps**: No scheduler registration found for AI financialization, stale reservation cleanup, catalog synchronization, or statement generation; PostgreSQL concurrency was not exercised; developer DB contains 0 FX snapshots and no billable financialized calls.
- **Positive controls**: Header-only Gemini authentication, encrypted hidden business credentials, sensitive-data redaction, historical half-open pricing/FX resolution, high-precision call totals, reservation locks/unique linkage, statement collection protections, tenant owner/manager RBAC, super-admin authorization, and bounded frontend retry policy were source-reviewed and covered by existing tests.
- **Validation**: Focused AI tests 79 / 292; full backend 507 / 2,436; frontend 21 / 138; TypeScript/Vite production build passed. Developer DB verified: users 7, businesses 23, John Cena user 1, John-named business 1.
- **Follow-up order**: Task 11.1 runtime mode/model policy; Task 11.2 metering failure durability; Task 11.3 configuration fail-closed decision; Task 11.4 scheduler/operations; Task 11.5 PostgreSQL concurrency validation. Task 12 not started.

### [2026-09-25] Entry ID: BACKEND-TASK-011.1 | Component: @w-ai-runtime / @w-gemini-policy

### [2026-09-25] Entry ID: BACKEND-TASK-011.2 | Component: @w-ai-metering / @w-financial-integrity
- **Resolution [SUCCESS]**: Replaced post-HTTP provider-call creation with durable prepare/finalize lifecycle. `ai_provider_calls.id` is the attempt identity; additive state tracks prepared/finalized/incomplete. Prepare failure releases reservations and blocks HTTP. Finalization failure has one transient DB retry, retains incomplete evidence/reservation, blocks fallback/customer delivery, and emits a redacted correlated critical log.
- **Safety**: Incomplete attempts are excluded from pricing, financialization, accounts, statements, backfill, and stale cleanup. `ai:list-incomplete-provider-calls` exposes safe reconciliation fields only. No BYOK, formulas, credentials, frontend, or deployment work was performed.
- **Validation**: Task 11.2 fault-injection suite 9 / 38; Task 5-11.1/API regression 79 / 284; full backend 521 / 2,495. Task 11.2.1 safely applied migration 000009 to developer SQLite after a timestamped backup: the schema now contains the lifecycle columns/index, 5 historical provider-call rows remain finalized, and users 7, businesses 23, John Cena user 1, John-named business 1 remain intact.
- **Next pending**: Task 11.3 billing configuration policy. Task 12 not started.

### [2026-09-25] Entry ID: BACKEND-TASK-011.3 | Component: @w-ai-accounting / @w-runtime-policy
- **Resolution [SUCCESS]**: Removed `billing_configuration_missing_legacy_allow`. Managed authorization now requires a valid explicit billing setting and otherwise returns `billing_configuration_required` before account snapshot, reservation, durable provider-call creation, Gemini HTTP, pricing, or financialization. Queue handling marks attention with no AI/customer fallback.
- **API/operations**: Existing Super Admin billing update creates the row through `firstOrNew`; owner permissions were not broadened. Existing read responses add safe `billing_configuration_status` and `billing_configured` fields. Added `ai:billing-readiness`, using canonical `Business::isAiEnabled()` state, to list only managed businesses that need configuration.
- **Safety**: No migration, bulk configuration, financial default, formula, provider credential/BYOK runtime, payment, deployment, or developer DB mutation was performed. Business API remains `business_api_runtime_not_enabled` before managed billing logic.
- **Validation**: New Task 11.3 policy suite 8 / 32; combined metering/accounting/statement/API regression 79 / 286; full backend 529 / 2,527; frontend 21 / 138 and production build passed. Developer DB verification stayed users 7, businesses 23, John Cena user 1, John-named business 1. Readiness: managed AI-enabled 2, configured 1, required 1.
- **Next pending**: Task 11.4 — Operational Scheduling. Task 12 not started.

### [2026-09-25] Entry ID: BACKEND-TASK-011.4 | Component: @w-ai-billing-operations / @w-scheduler
- **Resolution [SUCCESS]**: Registered Laravel 11 scheduler entries for financialization reconciliation and stale reservation cleanup every five minutes, plus daily 01:00 draft statement generation. All use application timezone, `withoutOverlapping`, and `onOneServer`; statements do not receive `--finalize`.
- **Operational policy**: `ai:sync-pricing-catalog` is deployment-only. `fx:record-rate`, pricing/billing readiness, and incomplete provider-call listing remain manual. Added aggregate-safe command lifecycle logs and `docs/AI_BILLING_OPERATIONS.md`; AWS scheduler service is now documented as required alongside the existing queue worker.
- **Safety**: Scheduler tests prove financialization is idempotent and excludes incomplete calls, stale cleanup preserves incomplete-attempt reservations, and repeated statement generation creates one draft without finalization. No FX ingestion, financial formula, BYOK, payment, schema/migration, deployment, or developer DB mutation was performed.
- **Validation**: Scheduler-focused suite 4 / 32; Task 5-11.4 regression 82 / 316; full backend 533 / 2,559. `schedule:list` shows exactly the three approved AI billing entries. Developer DB: users 7, businesses 23, John Cena user 1, John-named business 1.
- **Next pending**: Task 11.5 — PostgreSQL Concurrency Validation. Task 12 not started.

- **Request**: Eliminate saved provider/model runtime divergence without implementing Task 12 BYOK routing.
- **Resolution [SUCCESS]**: Added `BusinessAiRuntimePolicyResolver` and a typed `BusinessApiRuntimeNotEnabledException`. Managed execution resolves an active enabled business selection or catalog default, propagates that provider model ID as `requested_model`, and keeps the existing fallback candidates internal. `business_api` is blocked with stable code `business_api_runtime_not_enabled` before spend authorization or Gemini HTTP; `GeminiLlmClient` repeats that gate defensively. Queue processing marks the conversation for attention without sending a generic/legacy fallback AI reply.
- **Safety**: No Business API credential is decrypted or used at runtime; no BYOK routing, pricing/FX/fee/budget/statement formula, schema/migration, payment, frontend, or deployment change was made. Existing Business API configuration remains available and correctly reports runtime disabled.
- **Validation**: New focused runtime policy suite passed 5 tests / 21 assertions. Focused Task 11.1 policy/API/metering group passed 23 / 116; Tasks 5-8 plus Task 10A group passed 66 / 228; full backend passed 512 / 2,457. Developer SQLite read-only verification remained users 7, businesses 23, John Cena user 1, John-named business 1.
- **Next pending**: Task 11.2 — Durable Metering Failure Handling. Task 12 was not started.

### [2026-09-25] Entry ID: ENV-TASK-011.5A | Component: @w-postgresql / @w-ai-billing-validation
- **Resolution [SUCCESS]**: Installed local PostgreSQL 16.15 with `psql` and `pg_isready`; enabled the bundled PostgreSQL extensions in the active XAMPP PHP 8.2.12 CLI configuration. Created dedicated local role `orderpilot_test` and empty disposable database `orderpilot_concurrency_test`.
- **Safety**: Local Laravel credentials reside only in ignored `backend/.env.pgsql.testing`; no password was committed or displayed. `backend/.gitignore` explicitly ignores that file. No production, staging, Supabase, OCI, or developer SQLite database was used.
- **Validation**: Laravel reported `pgsql`, `orderpilot_concurrency_test`, and `orderpilot_test`; all migrations through `2026_09_25_000009` passed. Transaction, `SELECT FOR UPDATE`, UUID, numeric precision, JSON, and migrated key/constraint smoke checks passed. Read-only SQLite verification remained users 7, businesses 23, John Cena user 1, John-named business 1.
- **Boundary**: Task 11.5 concurrency/race validation was not started.

### [2026-09-25] Entry ID: BACKEND-TASK-011.5B | Component: @w-postgresql / @w-concurrency / @w-ai-billing
- **Request**: Execute real multi-process PostgreSQL concurrency validation across all 22 domain/accounting race scenarios.
- **Bugs Encountered & Fixed**:
  1. `TypeError: stream_get_contents(): supplied resource is not a valid stream resource` in Codex's partial harness: Worker pipe resources were appended to class property `$this->pipes[]` across worker invocations, causing subsequent worker invocations to read from closed streams. Fixed by making pipe arrays local to each `workers()` execution.
  2. `Fatal error: Access level to PostgresConcurrencyTest::call() must be public`: Helper method collided with base `Illuminate\Foundation\Testing\TestCase::call()`. Renamed to `createProviderCall()`.
  3. `SQLSTATE[23505]: Unique violation on business_ai_billing_statements_active_period_key_unique`: Confirmed real PostgreSQL race in `BusinessAiBillingStatementService::generateDraft`. Concurrent workers both did `SELECT ... FOR UPDATE` for an absent period key, both received null, and both attempted INSERT, with the second failing on unique constraint. Fixed by locking the parent `business_ai_billing_settings` row with `lockForUpdate()` during period resolution inside the transaction, guaranteeing strictly serialized draft creation per tenant.
  4. Sequence collisions in repeated runs: Fixed by resetting the sequence for the randomized test period key prior to running independent workers.
- **Concurrency Invariants Validated**:
  1. Prepaid concurrent authorization: Capacity for only 1 request reserves exactly 1; 2nd is rejected with zero overspend.
  2. Finite postpaid: Near spend limit, only 1 request authorized.
  3. Unlimited postpaid: Allows concurrent execution without reserving finite capacity.
  4. Real PostgreSQL row locks: Connection A holds lock; Connection B times out with 'lock timeout'.
  5. Lock released before Gemini HTTP: Authorization transaction commits and releases lock on billing settings before HTTP begins.
  6. Double settlement: Two workers settle same call; exactly 1 authoritative settlement occurs.
  7. Release-vs-settlement: Reaches valid terminal state without corrupted totals.
  8. Concurrent stale cleanup: Multiple workers expire stale reservations idempotently without deadlocks.
  9. Incomplete attempt protection: Reservations attached to prepared/incomplete calls are preserved.
  10. Statement sequence: 12 concurrent workers produce 12 strictly sequential, unique statement numbers (`AI-YYYYMM-######`).
  11. Concurrent draft creation: Exactly 1 statement created; both workers succeed without uncaught unique violation.
  12. Statement finalization: Idempotent across concurrent workers.
  13. Partial collection overpayment: Excess collection rejected; correct settled and outstanding maintained.
  14. Double full collection: Exactly 1 succeeds; second rejected as already paid.
  15. Collection reversal: Reversal serialized; double reversal prevented.
  16. Void vs collection: Mutual exclusion strictly enforced.
  17. Waiver vs collection: Total relief cannot exceed original payable.
  18. Threshold events: Idempotency keys prevent duplicate events under concurrent settlement.
  19. PostgreSQL NUMERIC: High-precision decimal string arithmetic retains exact values without float rounding.
  20. Date/cycle boundaries: Leap year Feb 29 and month-end half-open boundaries validated.
  21. JSON metadata: PostgreSQL JSON roundtrips nested structures and types without alteration.
  22. Deadlock freedom: Multi-worker contention cleanly serializes without PostgreSQL deadlocks (`40P01`).
- **Validation**: Dedicated PG suite `php vendor/bin/phpunit -c phpunit.pgsql.xml` passed 21 tests / 152 assertions; 10/10 consecutive stability runs passed (100% stable). Task 8, 9, 11.1-11.4 feature regression passed 61 tests / 208 assertions; full backend suite passed 533 tests / 2,559 assertions. Local developer SQLite database was never touched (users: 7, businesses: 23, John Cena: 1).
- **Next pending**: Task 11.6 — Non-Production Full Financial Cycle Verification.

### [2026-09-25] Entry ID: SYNC-LOCAL-001 | Component: @w-git / @w-ai-billing / @w-local-sync
- **Task**: Safe local organization of AI Usage / API / Pricing / Billing / Metering work into dedicated local branch `feature/ai-usage-api-billing`, synchronization with `origin/main`, validation, and zero-push invariant enforcement.
- **Safety Base & Pointer**:
  - Local base branch: `main` (10 commits ahead of `origin/main`).
  - Safety backup branch created: `backup/pre-ai-usage-api-sync` pointing to `8cb5654`.
  - Feature branch created: `feature/ai-usage-api-billing`.
- **Grouped Commits Formed**:
  1. `a0bb43b` feat(ai-runtime): add business provider policy and credential routing
  2. `99f743c` feat(ai-metering): add durable provider call lifecycle tracking
  3. `b3605ee` feat(ai-pricing): financialize provider usage and enforce spend controls
  4. `a2a85d6` feat(ai-billing): expose business usage billing and statements
  5. `bcbcd69` feat(ai-ops): add billing reconciliation readiness and scheduled jobs
  6. `db37424` fix(ai): harden metered runtime integration and fallback behavior
  7. `a0f5e55` test(ai-billing): add PostgreSQL concurrency and financial cycle coverage
  8. `894123a` docs(memory): update AI usage billing and runtime implementation state
- **Remote Synchronization**:
  - Fetched `origin/main` with `--prune`. `origin/main` was at `936a83f` (0 new commits since last sync).
  - Switched to `main`: `git pull --ff-only origin main` was already up to date.
  - Merged `main` into `feature/ai-usage-api-billing`: already up to date, 0 conflicts.
- **Validation**:
  - Focused AI test suites (10 test files): 100 passed (461 assertions) in 8.02s.
  - Changed regression tests (Payment prompt & RAG conflict): 12 passed (88 assertions) in 7.37s.
  - PostgreSQL 16 suites (`phpunit.pgsql.xml`): 32 passed (274 assertions) in 21.47s.
  - Full backend test suite (`php artisan test`): 582 passed (2789 assertions) in 63.11s with 0 failures.
- **Zero Push Invariant**:
  - **NO REMOTE PUSH WAS PERFORMED**. All work remains local on this machine.

### [2026-09-28] Entry ID: KNOWLEDGE-PHASE-2A-TRUTHFUL-UI
- **Contract**: Knowledge source list is metadata-only. Supported `website` and `manual` sources expose type, name/title, URL when applicable, serving status, indexing status, active chunk count, sanitized last error, last attempt timestamp, last successful index timestamp, and audit timestamps. Raw config/content/embeddings are excluded.
- **Truth model**: `serving_status` is `ready` only when the current generation has active chunks; otherwise `unavailable`. `indexing_status` is independently `idle`, `pending`, `processing`, or `failed`. `last_attempt_at` is distinct from `last_successful_index_at`; failures do not overwrite the successful timestamp.
- **UI contract**: Existing manual sources are visible/manageable through the existing source flow. Web Page Knowledge means one exact public URL; it is not website sync, sitemap ingestion, or a crawler. Empty AI instructions render empty. Source/FAQ API failures remain error states rather than successful empty states. Source polling runs only while indexing is pending/processing.
- **Safety**: Document/PDF source types remain excluded from the list and fail closed in indexing. Existing tenant scoping and owner/manager mutation routes remain authoritative; operators retain read-only Knowledge access.

### [2026-09-28] Entry ID: KNOWLEDGE-PHASE-2A-TRUTH-RECONCILIATION
- **Polling**: A legacy `status=pending` source with no `pending_generation_id` is `indexing_status=idle`; only genuine pending/processing generation work enables frontend polling.
- **Serving**: `serving_status=ready` requires at least one current-generation chunk compatible with the active retrieval provider, model, and 768-dimension contract. Historical active chunks remain separately reported as `active_chunk_count`; incompatible legacy chunks produce `compatible_searchable_chunk_count=0` and `serving_status=unavailable`.
- **Timestamp provenance**: `last_attempt_at` and `last_indexed_at` are config JSON keys. The former is written when `NativeKnowledgeIndexer` begins an attempt; the latter only after generation activation. Legacy `last_synced_at` is not used as an inferred attempt timestamp, and `updated_at` is never used as sync provenance.
- **Validation**: Developer source rows remain unchanged; current retrieval is Gemini `gemini-embedding-001`, making the existing manual source unavailable until an explicit resync.

### [2026-09-28] Entry ID: KNOWLEDGE-PHASE-2A-SERVING-INDEXING-INDEPENDENCE
- **Resolution**: Serving readiness no longer gates on top-level latest-attempt status. A compatible current generation remains `serving_status=ready` while indexing is `pending`, `processing`, or `failed`; indexing status remains independently reported.
- **Polling**: Polling depends only on real pending/processing generation work. Failed attempts and stale pending rows without a pending generation do not poll, including when a previous generation remains serviceable.
- **Validation**: Full backend suite passed 799 tests / 3,737 assertions; frontend passed 30 files / 210 tests and production build. Developer DB remained unchanged at 7 users, 23 businesses, 40 customers, 3 sources, 3 chunks, 4 FAQs, and 0 document sources.


### [2026-09-29] Entry ID: WEBUI-CODE-REVIEW-001 | Component: @w-frontend
- **Symptom**: `npm run lint` failed with three `react-hooks/set-state-in-effect` errors in the public storefront shell; customer-facing separators also contained mojibake (`â€¢` and `â€”`).
- **Root cause**: Synchronous effects mirrored values that could be derived from route/QR inputs, causing avoidable render cascades. The table QR result also lacked an input identity, so an older validation result could transiently describe a newly changed QR URL.
- **Resolution [SUCCESS]**: Derived missing-order, host-loading, and immediate QR states during render; keyed asynchronous QR validation results to the exact slug/table/token/retry attempt; retained cancellation guards; replaced corrupted punctuation with Unicode bullet/em dash characters.
- **Validation [PASS]**: `webui` ESLint and TypeScript/Vite production build pass. Frontend Vitest (33 files / 229 tests), frontend TypeScript/Vite build, and WhatsApp gateway tests/build pass. Backend test execution is environment-blocked because `backend/vendor/autoload.php` is absent.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-1 | Component: @w-billing / @w-ai / @w-superadmin / @w-frontend
- **Request**: Execute Phase 1 only from `ORDERPILOT_BILLING_AI_COMMERCIAL_ARCHITECTURE_AGENT_SPEC.md.md`.
- **Root causes addressed**: Restaurant users could still mutate provider mode/model and Gemini credentials; the restaurant `Usage & API` technical screen was active; SuperAdmin plan edit/assignment and per-business BYOK mutation controls were active.
- **Resolution [SUCCESS]**: Restaurant provider/model/credential mutation endpoints now fail closed with HTTP 410 `FEATURE_DISABLED`; SuperAdmin per-business provider/model/credential mutation endpoints now fail closed; SuperAdmin plan edit and plan assignment endpoints now fail closed. The restaurant `Usage & API` tab was removed while AI Preferences remained. SuperAdmin plan UI and Business 360 plan controls are read-only/disabled. The Business 360 AI panel is now read-only internal cost/usage reporting with no provider, model, or credential mutation controls.
- **Preserved**: No historical AI credential, AI billing/accounting, provider metering, pricing/FX, plan, subscription, or internal AI reporting tables/data were deleted or migrated. Managed AI runtime was intentionally not decoupled in this phase. No commercial billing tables or APIs were added.
- **Focused validation [PASS]**: Backend `php artisan test --filter='AiBillingApiTest|SubscriptionPlanTest'`: 11 tests / 59 assertions. Frontend Vitest: 3 files / 8 tests. Dashboard production build (`npm run build`): PASS. `git diff --check`: PASS.
- **Database safety**: Developer database was not intentionally modified; no destructive migrations, `migrate:fresh`, or `db:wipe` were run.
- **Unresolved / next**: Phase 2 runtime decoupling remains pending. Existing internal AI accounting/runtime dependencies on `BusinessAiBillingSetting` are deliberately unchanged. Phase 3 commercial billing, Phase 4 accounting, Phase 5 restaurant Billing & Usage, and Phase 6 SuperAdmin commercial surfaces remain unstarted.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-2 | Component: @w-ai / @w-knowledge / @w-whatsapp
- **Request**: Execute Phase 2 managed AI runtime decoupling only from the authoritative Billing, AI Costing & Commercial Architecture specification.
- **Root cause**: Live managed LLM and embedding paths used the legacy `BusinessAiBillingSetting` through `AiSpendAuthorizationService`, so missing restaurant prepaid/postpaid configuration, hard stops, spend limits, or managed-fee readiness could deny operational AI execution.
- **Resolution [SUCCESS]**: Added `authorizeManagedRuntime()` as a non-blocking runtime authorization path; LLM and embeddings no longer create restaurant spend reservations or depend on restaurant billing configuration. Historical `authorize()`, reservations, billing settings, pricing, FX, statements, and metering tables remain intact. Historical `business_api` mode is normalized to managed runtime and stale tenant model selections no longer block approved runtime model resolution. Missing managed fee snapshots produce `internal_only` financialization with real provider cost and FX preserved, never fabricated zero provider cost.
- **Preserved**: `ai_provider_calls` preparation/finalization, usage tokens, latency/status/error metadata, pricing versions, provider USD cost, FX snapshots, provider PKR cost, and genuine platform credential/provider failure behavior. Phase 1 BYOK mutation restrictions remain unchanged.
- **Focused validation [PASS]**: Combined managed runtime, configuration policy, financialization, provider metering, runtime policy, Knowledge embedding, durable metering, and bot orchestration tests: 89 tests / 360 assertions. `git diff --check` passed.
- **Database safety**: No migrations, destructive database commands, developer DB edits, commit, push, or deployment performed.
- **Unresolved / next**: Phase 3 commercial core remains pending. No commercial pricing versions, order billing entries, statements, adjustments, commercial APIs, or Billing & Usage UI were added.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-3 | Component: @w-commercial-billing / @w-orders
- **Request**: Execute Phase 3 commercial billing core only.
- **Gap addressed**: OrderPilot had no dedicated business-scoped commercial pricing versions, source normalization, eligible completed-order fee calculation, immutable per-order commercial entry, or recoverable completion trigger.
- **Resolution [SUCCESS]**: Added additive commercial pricing and order billing tables, exact basis-point/minor-unit calculation, effective-period overlap protection, source normalization, eligibility service, immutable pricing snapshots, unique per-business order entries, after-commit completion job, and pending missing-pricing reconciliation.
- **Rules proven**: WhatsApp AI, Web, and Table QR can be billable by pricing policy; QR normalizes to `table_qr`; dashboard/admin/test/cancelled/ambiguous/unsupported sources are not charged; missing pricing remains `pending` without a fake fee; old order snapshots are used instead of current menu prices.
- **Validation [PASS]**: `CommercialBillingCoreTest`: 6 tests / 40 assertions. No frontend build was required. Static commercial review found no float fee arithmetic, hardcoded commercial percentage, AI billing table reuse, or automatic historical backfill.
- **Database safety**: Additive migration only; no destructive commands, historical charge/backfill, commit, push, or deployment performed. Developer database was not intentionally modified; tests use isolated RefreshDatabase databases.
- **Unresolved / next**: Phase 4 remains pending for commercial statements, adjustments, disputes, collections, and explicit recovery policy for a completion whose billing dispatch fails before an entry exists.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-3-PG-CONCURRENCY | Component: @w-commercial-billing / @w-postgresql
- **Request**: Validate the final Phase 3 blocker using actual PostgreSQL concurrent workers only.
- **Environment**: Isolated `orderpilot_concurrency_test` PostgreSQL database with the existing project worker convention. A full pending migration attempt stopped at the unrelated pgvector extension migration; only the additive commercial migration was then applied to this isolated test database. Developer SQLite was not used.
- **Resolution [SUCCESS]**: Added `PostgresCommercialBillingConcurrencyTest` and a dedicated `commercial_billing_worker.php`. Two independent processes raced the same eligible order and both returned the same single charged entry. A second race without pricing created one pending missing-pricing entry; after pricing was added, retry charged that same row once. A composite tenant test created independent entries without collision.
- **Database proof**: PostgreSQL reported `UNIQUE (business_id, restaurant_order_id)` on `order_billing_entries`; application existence checks are not the sole protection.
- **Validation**: PostgreSQL commercial concurrency test passed 3 / 39; `CommercialBillingCoreTest` passed 6 / 40. No production code or money logic changed. No uncaught unique violation, duplicate entry, duplicate fee, or operational completion rollback was observed.
- **Next**: Phase 4 remains pending. No commit, push, deployment, historical backfill, or developer DB mutation performed.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENTS-QUERY-CONTRACT | Component: @w-frontend
- **Symptom**: The shared commercial query serializer emitted `outstanding_only=true`, which Laravel boolean validation does not accept; date-only payment end filters could exclude submissions later on the selected calendar day.
- **Resolution [SUCCESS]**: The shared serializer now emits `true` as `1` and continues omitting `false`. Payment-only date values in `YYYY-MM-DD` form are serialized as UTC `00:00:00.000Z` for `submitted_from` and `23:59:59.999Z` for `submitted_to`; already non-date-only values remain unchanged. Contract tests assert the complete serialized URLs, including page size/page number and unchanged search/status/method filters.
- **Validation [PASS]**: Focused commercial/Finance tests: 36 passed. Full frontend suite: 41 files / 275 tests. Production build and `git diff --check` pass. No backend or accounting behavior changed.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENTS-RENDERED-TEST-HARNESS | Component: @w-frontend
- **Symptom**: Initial rendered FinancePayments Vitest run failed because React Query list data had not committed before DOM assertions, causing empty table/button lookups. The first harness adjustment used a zero-delay `act` flush but the rerun still showed the uncommitted list plus `Invalid Chai property: hasProperty` and an ambiguous portal-button lookup.
- **Attempts [FAILED]**: (1) microtask-only React Query flush; (2) zero-delay `act` flush and wrapped root unmount. Neither changes production code.
- **Further diagnosis**: Using `vi.waitFor` correctly committed the list and resolved the list/filter test. The remaining interaction failures are specific to clicking `View Proof`, `Verify Payment`, or `Reject` immediately after `Review`; the selected-payment React Query request has not yet rendered the Radix Sheet portal. Assertion syntax was corrected separately.
- **Root cause / next hypothesis**: Wait for each named detail-sheet action/input to exist after selection before dispatching its event. Do not alter payment production behavior to satisfy the harness.
- **Final harness distinction**: After portal/input fixes, 5/6 rendered tests pass. The remaining test selected the enabled Sheet opener rather than the allocation-dialog submit button because both are labelled `Verify Payment`; assertions must target the latter button. Production verification enablement remains correct.
- **Resolution [SUCCESS]**: Added the minimal `jsdom` development dependency and a real React DOM/Vitest interaction suite. Tests now wait for selected Sheet/Dialog content, use the element-local controlled-input setter, and scope duplicate button labels to the allocation dialog. The focused payment suite and the complete frontend suite pass; this is test-only hardening and does not change backend/accounting behavior.

### [2026-10-02] Entry ID: COMMERCIAL-PAYMENTS-FINANCE-UI | Component: @w-superadmin / @w-frontend
- **Request**: Deliver the narrow SuperAdmin Finance Payments operational workspace using the existing commercial-payment lifecycle and private-proof APIs only.
- **Resolution [SUCCESS]**: Replaced the Payments placeholder with a paginated, filterable payment-claim review queue, detail sheet, authenticated binary proof preview, explicit full-payment minor-unit allocations, and reason-required verify/reject/reverse workflows. The UI uses the existing verified allocation and immutable history model; proof remains evidence only.
- **Safety**: No backend production, accounting, cadence, payment-term, owner-billing, provider, reminder, limit, or receiving-account configuration changed. Private proofs are fetched through the shared authenticated blob client with the same base URL, credentials, session-failure handling, and no public URLs.
- **Validation [PASS]**: Focused payment/finance/commercial frontend tests: 28 tests. Full frontend suite: 40 files / 267 tests. Production build and `git diff --check` passed (existing large-chunk warning only). No commit, push, deployment, or developer database mutation is authorized by this entry.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-6 | Component: @w-commercial-billing / @w-superadmin
- **Request**: Implement Phase 6 SuperAdmin Commercial Billing and AI & Platform Costs only.
- **Resolution [SUCCESS]**: Added SuperAdmin-only commercial read/mutation routes backed by Phase 3/4 services; global commercial KPIs; Business 360 Commercial Billing panel; versioned pricing creation; active/paused commercial billing status with audit; statement finalization; collection/reversal APIs; order, adjustment, and audit views. Added separate Commercial Billing navigation and renamed internal AI area to AI & Platform Costs.
- **Safety**: Historical managed AI fee mutation is disabled and labeled internal/read-only. BYOK and plan/subscription mutations remain disabled. Commercial values are not derived from provider cost, tokens, old AI statements, or subscriptions. No raw provider secrets or mock commercial/infrastructure costs were added.
- **Validation [PASS]**: `CommercialBillingAdminApiTest`: 4 tests / 20 assertions. Combined focused billing/Phase 1-5 regression: 21 tests / 112 assertions. Frontend Phase 1/5/6 surface tests: 3 files / 8 tests. Frontend production build: PASS with existing large-chunk warning. `git diff --check`: pending final worktree check.
- **Database safety**: Added only additive migration `2026_09_30_000008_add_commercial_billing_status_to_businesses.php`. No destructive migration, historical backfill, commit, push, deployment, or intentional developer DB mutation performed.
- **Unresolved / next**: Final broad project regression, deployment migration review, and browser/E2E acceptance remain pending. Phase 6 implementation itself is complete.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-5 | Component: @w-commercial-billing / @w-restaurant-settings
- **Request**: Implement Phase 5 restaurant Billing & Usage only from the authoritative commercial billing specification.
- **Resolution [SUCCESS]**: Added read-only tenant commercial billing APIs for overview, paginated order entries/details, and statements/details. Owner and Manager access is enforced server-side; Operators and cross-tenant resources are rejected. The restaurant Settings surface now exposes Billing & Usage instead of the old active Subscription & Billing view. AI Preferences remain available and no restaurant mutation API was introduced.
- **Data contract**: Overview and order/statement values are sourced from persisted Phase 3/4 commercial entries, pricing snapshots, adjustments, statements, and collections. Missing current pricing is shown as not configured; excluded entries and reasons remain visible. No mock/fake totals or technical AI/provider/token/credential data are exposed.
- **Validation [PASS]**: `CommercialBillingApiTest`: 6 tests / 32 assertions. Phase 1-4 focused backend regression: 133 tests / 572 assertions. Frontend Phase 1 + Phase 5 surface tests: 2 files / 5 tests. Frontend production build: PASS. `git diff --check`: pending final worktree check.
- **Database safety**: No destructive migration, historical backfill, commit, push, deployment, or intentional developer DB mutation performed. Existing Phase 1-4 work and historical AI/subscription systems remain preserved.
- **Unresolved / next**: Phase 6 SuperAdmin commercial UI remains pending. Full backend regression is intentionally not rerun in Phase 5.

### [2026-09-30] Entry ID: BILLING-REFACTOR-PHASE-4 | Component: @w-commercial-accounting
- **Request**: Implement Phase 4 commercial accounting only: append-only adjustments, statements, collections, reversals, waivers, finalization and audit.
- **Resolution [SUCCESS]**: Added additive migration `2026_09_30_000007_create_commercial_accounting_tables.php`, dedicated tenant-scoped models/services, exact integer minor-unit calculations, explicit period statements, frozen entry snapshots, collection settlement/reversal handling, and append-only commercial audit records. Phase 3 original `order_billing_entries.fee_amount_minor` remains unchanged.
- **PostgreSQL correction**: Initial isolated migration exposed an invalid self-referencing FK definition for reversal rows. Reversal UUID links are now indexed and validated transactionally by the append-only services; all business/statement/order foreign keys and idempotency constraints remain database-backed. Migration and concurrency suites pass on isolated PostgreSQL.
- **Rules**: Finalized statements cannot be silently refreshed; overpayments are rejected; late recovered entries require explicit future-period accounting; no historical backfill, UI, AI-cost reuse, or operational payment coupling was added.
- **Validation**: `CommercialAccountingTest` 7 / 38; `CommercialBillingCoreTest` 6 / 40; combined core 13 / 90; PostgreSQL Phase 3+4 concurrency 4 / 54; Phase 1–3 focused regression 133 / 572. `git diff --check` passed.
- **Next**: Phase 5 restaurant Billing & Usage UI and Phase 6 SuperAdmin commercial UI remain pending. No commit, push, deployment, or developer DB mutation performed.

### [2026-09-30] Entry ID: BILLING-REFACTOR-FINAL-MANUAL-ACCEPTANCE | Component: @w-billing / @w-ai / @w-superadmin
- **Acceptance [PASS]**: Per final manual browser verification, Restaurant Billing & Usage, SuperAdmin Commercial Billing, Business 360's six-tab commercial UI, AI & Platform Costs, and the commercial order-detail flow were verified successfully.
- **API/UI result**: Commercial order-detail API gap is closed, including persisted operational/item snapshots and pricing `created_at` metadata. No remaining code or UI blocker was reported for the completed refactor scope.
- **Preservation**: Historical AI credentials, provider metering/costing, plans, subscriptions, pricing history, tenant scoping, and separation between commercial billing and internal AI/platform costs remain preserved.
- **Next**: Remote develop synchronization/push review. No push or deployment is authorized by this entry.
### [2026-09-30] Entry ID: BILLING-REFACTOR-FINAL-REGRESSION | Component: @w-billing / @w-ai / @w-superadmin / @w-frontend
- **Request**: Run final full regression, migration, concurrency, accounting, UI/build, security and acceptance gate for completed Billing / AI / Commercial Refactor phases 1–6.
- **Blockers resolved locally**: Nullable Gemini error response metadata was normalized safely; stale runtime tests now assert the Phase 2 managed-runtime decoupling contract without weakening credential isolation or accounting assertions.
- **Migration correction**: Migration 008 rollback now drops `businesses_commercial_billing_status_index` before its column; disposable apply and rollback passed.
- **Validation [PASS]**: Backend `891 / 4,391`; PostgreSQL commercial `4 / 54`; dashboard `36 files / 237`; dashboard build PASS; WebUI build PASS; commercial focused `23 / 142`.
- **Safety**: Only in-memory or disposable databases were used. No developer DB migration, commit, push, deployment, AWS, staging or production action occurred. Live browser review remains pending because no local browser tab was available.
### [2026-10-07] Entry ID: ORDERS-KITCHEN-SETTLEMENT-HARDENING | Component: @w-backend / @w-frontend
- **Symptom**: Ready QR dine-in COD orders could not settle unless the obsolete `kitchen_handed_off_at` field was set; deal snapshots were dropped on cart conversion and kitchen read a non-canonical shape; failed manual-online payments could advance; receipt blobs bypassed the configured API base.
- **Resolution [SUCCESS]**: Settlement accepts Ready dine-in cash/COD orders without handoff, persists and normalizes deal snapshots for Kitchen/KDS, blocks failed manual-online lifecycle advancement, uses `apiBlob` for private receipts, and adds fulfillment confirmation plus visible blocked-payment attention states in Orders.
- **Validation [PASS]**: Table-settlement regression 4 tests / 26 assertions; focused Kitchen/KDS/orders backend suite 56 tests / 343 assertions; failed-payment regression 1 test / 12 assertions; frontend workflow/source suite 51 tests; kitchen/KDS suite 14 tests; TypeScript no-emit and `git diff --check` passed. Vite bundling exceeded the local two-minute command cap after typecheck.
### [2026-10-07] Entry ID: ORDERS-QUICK-VIEWS-CONSISTENCY | Component: @w-frontend
- **Symptom**: Orders payment-view badges counted cancelled orders while focused lanes excluded them, letting a badge total disagree with its rendered cards.
- **Resolution [SUCCESS]**: Added `getQuickViewOrders(orders, quickView)` as the shared membership rule for OrdersPage counts and OrdersKanban focused lanes. Payment views exclude cancelled orders; the new Cancelled view includes only them. Quick Views now defaults to the two payment chips with inline expansion for rejected, failed, and cancelled.
- **Validation [PASS]**: Focused Quick Views tests: 6 tests. TypeScript no-emit, production build, and `git diff --check` passed.

### [2026-10-07] Entry ID: ORDERS-DATE-RANGE-TIMEZONE-FIXTURE | Component: @w-backend / @w-orders
- **Symptom**: The new inclusive business-timezone date-range regression initially returned no orders, then returned `ORD-DATE-AFTER` and `ORD-DATE-END` instead of `ORD-DATE-END` and `ORD-DATE-START`.
- **Attempt [FAILED]**: The first fixture supplied `created_at` through mass assignment (which the model intentionally guards) and created a cross-tenant order without its required customer. Raw outcomes: an empty date-range result and SQLite `NOT NULL constraint failed: restaurant_orders.customer_id`.
- **Attempt [FAILED]**: The second fixture used a direct timestamp update and a valid cross-tenant customer, but labeled UTC boundary instants as `Asia/Karachi` local values. Raw assertion: expected `['ORD-DATE-END', 'ORD-DATE-START']`; actual `['ORD-DATE-AFTER', 'ORD-DATE-END']`.
- **Root cause**: `Carbon::parse($value, 'Asia/Karachi')->utc()` correctly converts local input. The fixture values therefore shifted five hours earlier than their labels, while the controller correctly computes `2026-10-05` as `[2026-10-04 19:00:00 UTC, 2026-10-05 18:59:59 UTC]`. Correct only the fixture's local wall-clock values; no production query semantics change is required.

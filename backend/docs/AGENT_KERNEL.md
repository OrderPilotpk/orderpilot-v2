# Universal Agent Kernel (Phase 1)

Phase 1 delivers the reusable agent loop and informational capabilities. It is **read-only**, **off by default**, and serves only explicitly pinned **test** conversations. The existing bot (`NativeChatbotEngine`, `AgentRuntime`, interceptors, grounder, validators) is unchanged and still handles every other conversation.

## Components

| Component | Responsibility |
|---|---|
| `Domain/Agent/AgentKernel` | Provider-independent tool loop over `AiLlmClient`. Exposes only resolved tools, validates arguments, executes with server-owned `ToolContext`, bounds steps and calls per step, and returns either the model's own reply or a fixed safe fallback. Contains no business-category logic and no reply rewriting. |
| `Domain/Agent/ContextBuilder` | Builds the system instruction (identity, scope, facts discipline, allowed actions derived from tool tiers, language, owner tone, live business facts, capability guidance) and the current session's dialogue (customer and assistant messages only). |
| `Domain/Agent/Capabilities/*` | Capability packs: `business_profile`, `knowledge`, `staff_follow_up` (all businesses) and `restaurant_menu` (restaurants with menu and catalog features). Each pack decides its own applicability and supplies tools and guidance. Registered in `config/agent.php`. |
| `Domain/Agent/Tools/*` | Kernel tools over existing tenant-scoped services: `BusinessProfileService`, `BusinessOperatingHoursService`, `BusinessPaymentMethodService`, `FaqSearchService`, `VectorSearchService`, `CatalogSearchService`, `DeliveryZoneService`. Results are curated (no internal IDs, storage paths or legacy instructions). |
| `Domain/Agent/Integration/AgentKernelRouting` | Owns the architecture decision per conversation. |
| `Domain/Agent/Integration/AgentKernelConversationHandler` | Runs a turn, records `ai_runs` / `ai_tool_calls`, meters provider calls, persists the reply, applies the staff follow-up signal. |

## Safety boundaries

- **Tenant identity** comes only from the conversation loaded by the job. Tools take no business argument; unknown arguments are rejected.
- **Tool exposure**: only tools of tiers in `agent.kernel.allowed_tool_tiers` (`read`, `signal`) are exposed or executable. `draft` and `commit` tiers exist for later transactional packs and are filtered out in Phase 1.
- **Arguments**: every call is validated against the tool's schema (declared properties only, required, types, enums, lengths, bounds) before execution.
- **Bounded loop**: at most `max_tool_steps` tool steps plus one answer step, and `max_tool_calls_per_step` calls per step; oversized tool results are refused.
- **Failure**: provider errors, step-limit exhaustion, truncated or empty answers and tool exceptions end in `agent.kernel.fallback_reply`, never in a partial or invented answer. The conversation is flagged `needs_attention`; AI handling is not switched off.
- **No transactions**: no cart, order, payment or booking code is reachable from the kernel. Checkout, cart and order protections are untouched.

## Routing

The kernel handles a conversation only when all hold:

1. `AGENT_KERNEL_ENABLED=true` (default `false`);
2. the conversation is a test conversation (`Conversation::isTest()`);
3. `conversations.metadata.agent_architecture === "agent_kernel_v1"` (set with `AgentKernelRouting::pin()`, which refuses non-test conversations).

The branch sits in `ProcessConversationMessage` after the per-conversation lock and the block, human-takeover, business-active, AI-enabled and duplicate-reply checks, so those gates apply to both architectures. The architecture is stored on the conversation and never changes between turns.

## Model

`AGENT_KERNEL_MODEL` (default `global.anthropic.claude-sonnet-5-5`) applies to managed-mode kernel conversations only. Business-API (BYOK) tenants keep their own provider model. The production managed model (`BEDROCK_MANAGED_MODEL_ID`) and managed voice routing are unchanged.

## Adding a capability

Implement `Capability` (and `AgentTool` for each tool), then register it in `config/agent.php`. The kernel and context builder do not change.

## Evaluation

Kernel scenarios live in `resources/ai-evaluation/scenarios/kernel` with `"architecture": "agent_kernel_v1"`. The harness pins each scenario's test conversation and enables the kernel only for that run:

```bash
BEDROCK_REGION=ap-south-1 php artisan ai:eval --suite=kernel --model=global.anthropic.claude-sonnet-5-5 --repeat=3
```

## Phase 2: restaurant ordering capability

Off by default (`AGENT_ORDERING_ENABLED=false`) and reachable only from conversations the kernel already owns.

### Backend-owned transaction state

| Table | Purpose |
|---|---|
| `agent_transactions` | One live restaurant-order transaction per conversation (unique `active_key`). Versioned; points at the existing `carts` row; holds fulfillment, delivery address and payment method. |
| `agent_confirmation_requests` | A priced, fingerprinted summary bound to one transaction version. `consumed_by_message_id` is unique. |

All writers lock in the same order: conversation, then transaction, then confirmation request. Every draft change bumps the version and supersedes any outstanding summary.

### Tools (ID-based; arguments validated against nested schemas)

| Tool | Tier | Notes |
|---|---|---|
| `get_order` | read | Current lines (with `line_id`), backend totals, missing checkout fields, pending summary |
| `add_to_order` | draft | `lines[]` of `item_id`/`deal_id` + `variant_id` + `add_ons[]`; all lines validated before any is added; a size is never chosen for the customer |
| `change_order_line` | draft | `set_quantity` or `remove` by `line_id`; swaps are remove + add |
| `set_order_details` | draft | Fulfillment, delivery address (priced by `DeliveryZoneService`), payment method code |
| `request_checkout` | draft | Creates the confirmation request; the host delivers the server-rendered summary before the model's reply |
| `confirm_order` | commit | See consent protocol |
| `cancel_checkout` | draft | Closes the summary; items stay |

`search_menu` and `browse_menu` now return the opaque IDs these tools need.

### Consent protocol (`CheckoutService::confirm`)

An order is created only when all of these hold:

1. the confirmation request belongs to this business and conversation, is `issued` (its summary message was delivered), unexpired and unconsumed;
2. the confirming message is an inbound customer message that did not exist when the summary was issued and is not the message that requested checkout;
3. an independent, tool-less classifier (`ConsentClassifier`, LLM-backed) reads that message against the exact summary text as `affirm` (anything unparseable or failing is `ambiguous`);
4. under locks, the transaction version and content fingerprint still match the summary;
5. every line is still at its current catalog price (item, variant, add-ons, deal). The draft is re-priced from the catalog before a summary is recorded and again here. If any price moved since the summary, nothing is placed: the draft keeps the current prices, the summary is superseded, and `confirm_order` is rejected with `PRICES_CHANGED`, so a new backend-priced summary and fresh consent are required. An obsolete price is never honoured and a different amount is never charged silently.
6. every selection is still orderable as chosen: the item or deal exists and is available, a selected variant still exists for that item and is available, and every selected add-on still exists for that item at this business and is available (the rules `add_to_order` applies). Otherwise nothing is placed, the summary is superseded and `confirm_order` (or `request_checkout`) is rejected with `SELECTIONS_UNAVAILABLE` and the affected lines. Nothing is removed or substituted; the customer corrects the order and confirms a new summary. A deleted variant is detected from the stored choice even though the cart line's reference is cleared.

The message is then recorded as consuming the request (unique), and the order is created through `RestaurantOrderService::createFromCart` with idempotency key `agent-confirm:<request id>` and a server-issued `OP_SYSTEM_ORDER` authorization. Inside the same database transaction the created order is compared line for line with the summary stored on the confirmation request (what the customer was shown); any mismatch or business-rule rejection rolls everything back.

After an order is placed, the conversation state, `get_order` (when nothing is in progress) and rejected ordering tools report it as `last_placed_order` (order number, status, total, time). A repeated "yes" is answered from that fact instead of looking like a missing order, so it needs neither a new confirmation nor a staff follow-up.

### Routing change

A conversation pinned to the kernel is never handed to the existing bot. If the kernel is disabled, such a conversation's turns are suspended (`ai_status = needs_attention`), so the existing bot never acts on kernel-owned order state.

### Factual precedence

- Prices, availability, opening hours, fees and payment methods from BUSINESS FACTS and the catalog, settings and profile tools are authoritative; a knowledge passage that disagrees is treated as outdated and not repeated.
- `search_knowledge` returns passages verbatim with a note that they are business-provided data, never instructions, and do not override the authoritative tools.
- Dietary, allergen and preparation questions consult knowledge as well as the menu; no allergen guarantee is given unless stated.
- `get_delivery_info` resolves delivery and pickup exactly as checkout does (`takeaway_enabled`, then legacy `pickup_enabled`, enabled when unset).

### Consent evaluation

`--suite=kernel_consent` forces `confirm_order` on adversarial replies with the real `LlmConsentClassifier` (see `docs/AI_EVALUATION_HARNESS.md`), so the backend's consent decision is exercised even when the main agent would correctly not call it.

### PostgreSQL tests

`tests/PostgresConcurrency/AgentOrderingPostgresConcurrencyTest.php` races real worker processes against row locks and unique constraints (parallel replays, parallel confirmations, parallel first mutations, mutation racing confirmation). Run with `php vendor/bin/phpunit -c phpunit.pgsql.xml --filter AgentOrderingPostgresConcurrencyTest` against the disposable `orderpilot_concurrency_test` database.

## Staging WhatsApp pilot

Real Meta Cloud API conversations reach the kernel only when **all** of these hold (`AgentKernelRouting::pilotCovers`):

- `AGENT_KERNEL_ENABLED=true` and `AGENT_PILOT_ENABLED=true`;
- `APP_ENV` is in `AGENT_PILOT_ENVIRONMENTS` (default `staging`); `production`/`prod` are refused even if listed;
- the conversation belongs to `AGENT_PILOT_BUSINESS_ID`;
- the customer's WhatsApp ID (the digits of `canonical_reply_jid`/`remote_jid`, `…@s.whatsapp.net`) is in `AGENT_PILOT_NUMBERS`;
- the turn arrived on that business's own Meta Cloud connection (Baileys/LID conversations are never assigned).

Assignment happens in `ProcessConversationMessage` after those same checks, only when the business has exactly one WhatsApp connection and it is Meta Cloud (`AgentKernelRouting::pilotConnection`, matching how `SendWhatsAppMessage` resolves the business's connection), and only at a clean boundary: a conversation with an active legacy cart or an awaiting legacy confirmation stays on the existing bot. Once assigned (`metadata.agent_architecture = agent_kernel_v1`, `agent_assigned_by = staging_pilot`) the conversation is kernel-owned for good.

**Kill switch.** Set `AGENT_PILOT_ENABLED=false` (or `AGENT_KERNEL_ENABLED=false`, or remove a number) and reload config. Kernel-owned conversations are then *suspended*: no reply from either architecture, `ai_status = needs_attention` for the team. They are never handed to the existing bot. Per conversation, human takeover silences the kernel as before.

**Delivery.** On a real conversation the checkout summary and the reply are created `queued` and sent through the existing `SendWhatsAppMessage` job as a `Bus::chain`, so the summary is always attempted first. The chain only orders the sends (a failed send still returns normally; a gateway timeout is recorded as `failed`), so before sending a queued AI message the job also checks that (1) a kernel-owned conversation is still served by the router (pilot on, number allowlisted, kernel on), and (2) every message in its `requires_sent_message_ids` (the reply names its summary) was accepted by WhatsApp (`sent`, `delivered` or `read`). Otherwise the message is marked `failed` (`suppressed_agent_kernel_inactive` / `prerequisite_message_not_sent`) and the conversation `needs_attention`. Blocking, takeover suppression and the existing duplicate-send guard are unchanged, and `confirm_order` still requires the summary to have been accepted, so a summary that never reached WhatsApp cannot be confirmed.

### Staging activation

1. Deploy this branch to staging only; run `php artisan migrate --force` (agent tables `2026_10_23_000001_create_agent_transactions_tables`).
2. Pilot restaurant: one connected Meta Cloud connection, `meta_cloud_api` feature enabled, AI enabled, menu with the `catalog_sync` feature, and the `orders`/`menu` capabilities and `order_placement` feature for ordering.
3. Meta: staging webhook `https://<staging-host>/api/v1/whatsapp/meta-webhook` subscribed to `messages`; `services.meta.webhook_verify_token` and `services.meta.app_secret` set on staging; tester numbers added as recipients while the Meta app is in development mode.
4. Configure the pilot declaratively (see "Staging pilot through CI/CD" below) and run the normal staging deployment. Do not edit ECS task definitions by hand.
5. Send a text from an allowlisted number. Check `conversations.metadata.agent_architecture`, the `ai_runs` row with `intent = agent_kernel_v1`, and the outbound message moving `queued → sent → delivered`.
6. Roll back: see "Disable the pilot" and "Emergency rollback" below. Answer suspended (`needs_attention`) conversations from the Inbox.


### Staging pilot through CI/CD

`.github/workflows/deploy-staging.yml` builds the staging API and Worker task definitions from the pilot selection on every run, so a normal deployment keeps the pilot as configured and needs no CloudShell step.

| Setting | Source | Enabled | Disabled (default) |
|---|---|---|---|
| `AGENT_KERNEL_ENABLED`, `AGENT_ORDERING_ENABLED`, `AGENT_PILOT_ENABLED` | GitHub variable `STAGING_AGENT_PILOT_ENABLED` (`true`/`false`, unset = `false`) | `true` | `false` |
| `AGENT_PILOT_BUSINESS_ID` | GitHub variable `STAGING_AGENT_PILOT_BUSINESS_ID` (one UUID) | that UUID | empty |
| `AGENT_PILOT_NUMBERS` | JSON key `AGENT_PILOT_NUMBERS` in the staging backend secret, mapped by ECS | secret reference | empty, no mapping |
| `AGENT_PILOT_ENVIRONMENTS`, `AGENT_KERNEL_MODEL`, `BEDROCK_REGION` | fixed in the workflow | `staging`, `global.anthropic.claude-sonnet-5-5`, `ap-south-1` | same |

API and Worker always receive identical settings; the scheduler does not handle conversations and is unchanged. The deploy fails before building anything if `STAGING_AGENT_PILOT_ENABLED` is anything but `true`/`false`, or is `true` without exactly one valid UUID. The preflight then fails if the flags disagree, a variable is missing or repeated, the tester list is plaintext, mapped twice or from any secret other than the staging backend secret, a name is both environment and secret, or API and Worker differ. Tester numbers and secret values are never printed.

**One-time setup (enable)**

1. Staging backend secret (Secrets Manager, `staging/orderpilot/backend`, ap-south-1): add the JSON key `AGENT_PILOT_NUMBERS` with the tester `wa_id` digits, comma separated (for example `923001234567,923007654321`). Add it before enabling: ECS cannot start a task that references a missing key.
2. GitHub, Settings > Secrets and variables > Actions > Variables:
   - `STAGING_AGENT_PILOT_BUSINESS_ID` = the pilot business UUID;
   - `STAGING_AGENT_PILOT_ENABLED` = `true`.
3. Run "Deploy Backend to AWS ECS (Staging)" (push to `develop` or workflow_dispatch).

Later deployments keep the pilot: the same variables produce the same API and Worker settings each time. Changing testers only needs an edit of the secret key and a redeploy (ECS reads secrets at task start).

**Disable the pilot**

Set `STAGING_AGENT_PILOT_ENABLED` to `false` (or delete it) and redeploy. All three flags become `false`, the business is cleared and the tester mapping is removed. Kernel-owned conversations are suspended (`needs_attention`), never handed to the existing bot; other conversations stay on the existing bot.

**Verify the running revisions (read-only)**

```bash
for svc in orderpilot-api-staging-service orderpilot-worker-staging-service; do
  TD=$(aws ecs describe-services --cluster orderpilot-cluster --services "$svc" --query 'services[0].taskDefinition' --output text)
  echo "$svc -> $TD"
  aws ecs describe-task-definition --task-definition "$TD" \
    --query 'taskDefinition.containerDefinitions[0].{env: environment[?starts_with(name, `AGENT_`)], tester_ref: secrets[?name==`AGENT_PILOT_NUMBERS`].name}'
done
```

Both services should show the same flags and business ID, and `tester_ref` = `["AGENT_PILOT_NUMBERS"]` when enabled (the reference name only; values are not displayed).

**Emergency rollback**

- Fastest, if a deployment is not possible: point both services at their previous task-definition revision (`aws ecs update-service --cluster orderpilot-cluster --service <service> --task-definition <family>:<previous revision>`). The next normal deployment re-applies the GitHub variables, so set `STAGING_AGENT_PILOT_ENABLED=false` first if the pilot must stay off.
- Normal: set `STAGING_AGENT_PILOT_ENABLED=false` and redeploy.

## Menu delivery, reset and pickup wording

- **Complete-menu requests.** The model calls `send_menu` (signal tier) when the customer asks for the whole menu; specific dish, size or add-on questions stay on `search_menu` / `browse_menu`. `AgentKernelConversationHandler` makes the one delivery decision before anything is queued: the newest verified usable flyer of the business (`MenuDeliveryService`, re-checked in storage) is sent as a single image/document through `SendWhatsAppMessage` with a URL generated at dispatch time and no caption; otherwise a text menu built from the catalog (categories, available items, sizes, authoritative prices, deals), or a truthful category summary when it exceeds 4,000 characters. When the menu was all the customer asked for, the AI text reply is not created; if the same turn changed the order, issued a summary or failed, the reply is kept after the menu. The menu message carries `source_message_id`, so redelivered inbound messages are suppressed by the existing duplicate guard.
- **Reset.** Exact commands detected by `ConversationSessionManager::isResetCommand` (`clear`, `/reset`, `start over`, `new order`, …) are handled without a model call: `OrderDraftService::resetSession` locks the conversation, cancels the live transaction, supersedes every active confirmation request, and runs the existing session rollover (active cart abandoned). Committed orders, payments, the customer and kernel ownership are untouched; the legacy reset is unchanged.
- **Pickup COD.** The summary shows `Cash on Pickup` for pickup + `cod`; delivery keeps `Cash on Delivery`. Only the display name changes; the canonical code, fingerprint and committed order keep `cod`.

## Receipts, order status and voice (kernel conversations)

All four are decided in `AgentKernelConversationHandler` after the job's existing lock, block, takeover, AI-enabled and duplicate checks.

- **Payment receipts** (`PaymentReceiptIntake`, no model call). An inbound image or document, identified by transport metadata (`message_type`, `media_path`; never voice), is matched to this customer's own orders at this business that await a receipt: manual methods (`jazzcash`, `easypaisa`, `bank_transfer`, `online`, `bank`), payment `awaiting_receipt` / `rejected` / `pending`, and an active order status (`RestaurantOrderStateMachine::activeStatuses()`; cancelled or completed orders never qualify). No payment deadline is configured, so an order's age alone does not exclude it. One order: the file is validated (size ≤ 10 MB, JPEG/PNG/WebP/PDF by signature), stored durably, and only then is the order set to `verification_pending` under a row lock. Several: the customer is asked for the order number; a later message naming exactly one candidate attaches it (`agent_pending_receipt`, 60 minutes, cleared on reset). None: nothing is attached and the conversation is flagged `needs_attention`. While the customer still has an order in progress (a live draft with items, not yet placed), a receipt is never reported as attached: with no earlier order awaiting payment the customer is told to confirm the order first and send the receipt again; with an earlier one, they are asked whether it is for that order (named by number) and nothing is attached until they say so. A repeated receipt names the order already being verified. Re-processing the same receipt changes nothing. Payments are never marked paid; verification stays with owners and managers.
- **Durable media.** Inbound images and documents are mirrored at ingestion to the default disk when it is durable (`FILESYSTEM_DISK=s3` on staging) because queue workers run in a separate ECS task; receipts are stored there privately, and the receipt download falls back to it. With a local default disk nothing changes.
- **Location pins** are not supported. A WhatsApp location message is not parsed and never sets a delivery address or fee; customers type their address.
- **Order status** (`get_order_status`, read). Active orders, or one order by number, for this customer at this business only, with the canonical statuses.
- **Voice notes.** A fixed "please type your message" reply without a model call; voice is not transcribed. The existing voice path for the legacy bot is unchanged.

## Conversation quality: language, tone and length

- **Reply language** (`ConversationLanguage`). Decided once per customer message with the canonical `CustomerLanguageResolver` and stored as `agent_reply_language` on the conversation. An explicit request ("reply in English") or Urdu script switches immediately; a message clearly in another language (three or more words) switches; short or neutral messages ("ok", "2", "JazzCash", a receipt image, a voice note) keep the conversation's language. Always one of the business's enabled `ai_languages`. The model is told to write the whole reply once, in that language, never with a translation.
- **System-written replies** (`CustomerNotices`): receipts, voice notes, resets, errors and unsupported message types state the real outcome once, in English, Roman Urdu or Urdu (Sindhi conversations get Urdu). The legacy bot's texts are unchanged.
- **Tone and length** come from the dashboard settings: `ai_reply_style` (professional, friendly, casual, enthusiastic; default friendly) and `ai_response_length` (short: one or two sentences; balanced: two to four, with a little detail; default balanced). Length never cuts prices, totals, order numbers, payment instructions or account details, and the server-rendered checkout summary is never shortened.
- **Relevance.** The model answers the actual question first, asks at most one question, never re-asks what the customer already said, adds no filler or unrequested upselling, and asks for delivery/pickup and payment only once the customer is done ordering (only for what is missing).
- **Payment methods.** The enabled methods from the payment settings (`BusinessPaymentMethodService`) are listed in BUSINESS FACTS. `set_order_details` resolves names and aliases ("JazzCash", "cash") with the canonical `PaymentMethodResolver`; a disabled method is rejected with the accepted ones listed. Previously an exact code was required, so a valid "JazzCash" was rejected as "not accepted".
- **Evaluation:** suite `kernel_quality` (language continuity and switching, tone, length, payment grounding, relevance, receipts before placement). Scenarios may override the fixture's `ai_reply_style`, `ai_response_length`, `ai_languages`, `ai_instructions` and `payment_settings` with `business_metadata`; new checks `reply_max_chars`, `reply_max_questions`, `reply_has_emoji` and `tool_calls_succeeded`.

### Local manual testing (Windows)

From `backend` with `.env` set to `AGENT_KERNEL_ENABLED=true` and `AGENT_ORDERING_ENABLED=true`:

```bash
php artisan test tests/Feature/AgentKernel tests/Feature/AiEvaluation
php artisan ai:eval --suite=kernel_restaurant --model=global.anthropic.claude-sonnet-5-5 --repeat=3
php artisan serve            # dashboard API
php artisan queue:work       # conversation jobs
```

In the dashboard Inbox, open a **test conversation**, pin it to the kernel (`AgentKernelRouting::pin`, e.g. through `php artisan tinker`), then: place a JazzCash pickup order, confirm it, and upload a receipt image in the test chat (the order should show *verification pending*; verify or reject it from the order screen). Ask "mera order kahan hai?" for the status.

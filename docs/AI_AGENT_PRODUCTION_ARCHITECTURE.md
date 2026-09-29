# OrderPilot Production AI Agent Architecture

**Status:** Implementation plan — no runtime behavior is changed by this document
**Scope:** WhatsApp conversational AI, restaurant ordering, RAG/knowledge retrieval, concurrency, latency, reliability, and evaluation
**Primary objective:** Make the bot fast, source-grounded, tenant-safe, predictable under load, and explicit about ambiguity or missing information.

## 1. Honest outcome statement

This plan does **not** promise universal 100% intent accuracy, zero latency, or zero failure. No LLM or external provider can provide that guarantee across arbitrary human input and infrastructure failures.

It is designed to enforce the properties that software can guarantee:

- prices, availability, cart state, totals, delivery fees, payment methods, and order status come only from canonical Laravel domain services and database records;
- RAG is used for tenant-specific informational knowledge, never as authority over structured operational data;
- missing or conflicting evidence fails closed instead of being guessed;
- every mutation is validated, tenant-scoped, idempotent, and auditable;
- messages in one conversation are ordered while independent conversations can execute concurrently;
- provider calls have bounded deadlines, concurrency limits, and observable fallback behavior;
- accuracy and scalability claims are made only against repeatable evaluation and load-test results.

## 2. Existing foundations to retain

The current codebase already provides useful foundations that should be evolved rather than replaced:

- `GatewayEventProcessor` persists and deduplicates inbound WhatsApp events.
- `ProcessConversationMessage` serializes work per conversation.
- Laravel domain services own carts, totals, delivery fees, payment rules, and orders.
- `NativeChatbotEngine` supplies tenant-scoped tools and current conversation state.
- `AiToolRegistry` filters and executes allowed tools.
- `NativeKnowledgeIndexer`, `VectorSearchService`, `SearchKnowledgeTool`, PostgreSQL, and pgvector provide the RAG path.
- `AiRun`, `AiToolCall`, and provider-call records provide an observability base.
- outbound delivery is separated through `SendWhatsAppMessage`.

This plan keeps those boundaries and removes avoidable LLM discretion from factual and transactional workflows.

## 3. Target architecture

```text
WhatsApp / Meta / Baileys
          |
          v
Fast Ingestion API
  - authenticate/signature check
  - normalize and deduplicate
  - persist inbound message
  - acknowledge immediately
          |
          v
Redis priority stream/queue
          |
          v
Conversation Coordinator
  - short burst coalescing
  - per-conversation ordering
  - compact state loading
  - session and human-takeover checks
          |
          v
Intent + Entity Understanding
  - deterministic patterns first
  - bounded structured LLM extraction when needed
  - explicit ambiguity result
          |
          v
Workflow State Machine / Policy Router
  - decides required canonical reads/tools
  - never lets the LLM invent the workflow
          |
          +---------------------------+
          |                           |
          v                           v
Structured domain tools         RAG retrieval
(menu/cart/order/payment)       (FAQs/manual/website)
          |                           |
          +-------------+-------------+
                        v
Evidence Reconciler
  - structured truth has absolute priority
  - tenant and generation validation
  - citations/provenance retained internally
                        |
                        v
Response Renderer
  - deterministic templates for transactions
  - constrained LLM wording for informational chat
  - fail closed on missing evidence
                        |
                        v
Outbound priority queue -> WhatsApp
```

## 4. Authority hierarchy

Every answer must use this enforceable hierarchy:

1. Security, tenant isolation, authorization, and human-takeover state.
2. Canonical structured backend state: catalog, availability, prices, cart, totals, delivery zones, payment configuration, and orders.
3. Domain validation and explicit customer selections.
4. Current workflow state and pending clarification.
5. Tenant RAG evidence from active, compatible knowledge generations.
6. Business conversational instructions and response style.
7. Recent conversation history.
8. General model knowledge only for harmless language assistance, never business facts.

A prompt stating this hierarchy is not enough. The router, tool executor, evidence reconciler, and response renderer must enforce it in code.

## 5. Conversation state machine

Introduce one canonical state per active conversation session:

```text
IDLE
BROWSING_MENU
SELECTING_ITEM
SELECTING_VARIANT
SELECTING_ADDONS
CART_ACTIVE
AWAITING_FULFILLMENT
AWAITING_ADDRESS
AWAITING_PAYMENT_METHOD
READY_TO_PLACE
ORDER_PLACED
AWAITING_RECEIPT
PAYMENT_VERIFICATION
HUMAN_HANDOFF
```

Each state records:

- state name and version;
- selected canonical entity IDs;
- pending field or clarification;
- when it was entered and its expiry;
- the inbound message that caused it;
- the last successful action receipt;
- permitted next actions.

Examples:

```text
CART_ACTIVE + explicit address
  -> Set_Delivery_Address
  -> AWAITING_PAYMENT_METHOD

AWAITING_PAYMENT_METHOD + "COD"
  -> validate configured payment method
  -> READY_TO_PLACE

READY_TO_PLACE + "krdo"
  -> Create_Order
  -> ORDER_PLACED
```

Short replies such as `han`, `krdo`, `wahi`, or `1 wala` are interpreted only against an active, unexpired pending state. If more than one action remains plausible, the bot asks one specific clarification instead of guessing.

## 6. Intent and tool policy

### 6.1 Intent classes

Use a typed result rather than free-form inferred intent:

```json
{
  "intent": "ADD_ITEM",
  "confidence": 0.97,
  "entities": {
    "item_name": "beef burger",
    "quantity": 1
  },
  "ambiguity": null
}
```

Initial intent set:

- `GREETING`
- `MENU_BROWSE`
- `ITEM_SEARCH`
- `KNOWLEDGE_QUERY`
- `ADD_ITEM`
- `ADD_DEAL`
- `UPDATE_QUANTITY`
- `UPDATE_ADDONS`
- `REMOVE_ITEM`
- `SHOW_CART`
- `SET_ADDRESS`
- `SELECT_FULFILLMENT`
- `SELECT_PAYMENT`
- `PLACE_ORDER`
- `ORDER_STATUS`
- `PAYMENT_RECEIPT`
- `RESET_SESSION`
- `REQUEST_HUMAN`
- `GENERAL_CHAT`
- `AMBIGUOUS`

### 6.2 Mandatory action matrix

| Intent | Required action | Direct ungrounded answer allowed? |
|---|---|---:|
| `MENU_BROWSE` | `Browse_Catalog` | No |
| `ITEM_SEARCH` | `Search_Catalog` | No |
| `ADD_ITEM` | canonical item resolution, then `Add_To_Cart` | No |
| `SHOW_CART` | `Get_Cart` | No |
| `SET_ADDRESS` | `Set_Delivery_Address` | No |
| `SELECT_PAYMENT` | validate enabled payment configuration | No |
| `PLACE_ORDER` | cart/state validation, then `Create_Order` | No |
| `ORDER_STATUS` | `Get_Current_Order` | No |
| `KNOWLEDGE_QUERY` | hybrid RAG retrieval | No business-fact answer without evidence |
| `GREETING` | deterministic or compact response | Yes |
| `GENERAL_CHAT` | constrained response | Yes, but no unsupported business facts |

The LLM may extract intent and entities. Laravel decides which tool is required.

## 7. Strict tool boundary

Tool arguments are untrusted input even when generated by the model.

Before execution:

1. Validate JSON shape and types.
2. Validate UUID syntax before UUID database comparisons.
3. Separate `id` and `name` fields; do not overload one field with both meanings.
4. Resolve names/aliases to tenant-scoped canonical IDs.
5. Reject zero or multiple matches with a typed clarification result.
6. Validate the entity is active/available.
7. Validate the action against current workflow state and capabilities.
8. Apply idempotency and concurrency protections.
9. Execute the domain service.
10. return a typed receipt.

Example input:

```json
{
  "item_ref": {
    "id": null,
    "name": "Beef Burger"
  },
  "quantity": 1
}
```

Example success receipt:

```json
{
  "success": true,
  "action": "ADD_ITEM",
  "item_id": "canonical-uuid",
  "item_name": "Beef Burger",
  "quantity": 1,
  "cart_version": 4,
  "total": "550.00"
}
```

Example safe failure:

```json
{
  "success": false,
  "code": "ITEM_SELECTION_REQUIRED",
  "candidates": [
    {"selection_token": "...", "label": "Beef Burger"},
    {"selection_token": "...", "label": "Double Beef Burger"}
  ]
}
```

Never expose SQL exceptions, UUID parsing failures, internal IDs, or raw provider errors to customers.

## 8. RAG and pgvector design

### 8.1 RAG will remain part of the bot

RAG is required for tenant-specific informational questions such as:

- restaurant policies;
- catering or event information;
- ingredients and general dietary guidance when present in approved sources;
- refund or exchange policy;
- delivery coverage descriptions;
- brand and branch information;
- FAQs;
- approved manual knowledge;
- indexed website content.

RAG must not determine live prices, current availability, cart totals, payment enablement, delivery fees, or order state. Those always come from structured services.

### 8.2 Indexing path

```text
Knowledge source (manual/website/FAQ)
  -> safety and type validation
  -> normalized content
  -> bounded chunking
  -> Gemini `gemini-embedding-001`
  -> 768-dimensional RETRIEVAL_DOCUMENT embeddings
  -> `knowledge_chunks.embedding_vector`
  -> new generation activation
  -> `knowledge_sources.current_generation_id`
```

Generation activation is atomic: the previous ready generation remains searchable until the new generation is complete.

### 8.3 Query path

```text
Customer informational question
  -> normalized retrieval query
  -> Gemini 768-dimensional RETRIEVAL_QUERY embedding
  -> tenant-scoped pgvector cosine search
  -> FAQ PostgreSQL full-text search
  -> rank fusion and deduplication
  -> relevance threshold
  -> structured truth reconciliation
  -> bounded evidence packet
  -> constrained answer or no-answer response
```

### 8.4 PostgreSQL/pgvector requirements

Production retrieval uses:

- PostgreSQL `vector(768)` storage;
- cosine distance via `<=>`;
- HNSW index for bounded approximate nearest-neighbor retrieval;
- a relational filter index for business, generation, provider, and model;
- strict filters on both chunk and source `business_id`;
- only the source's `current_generation_id`;
- matching embedding provider and model;
- non-null compatible vectors.

No vector comparison is permitted across different embedding providers, models, or dimensions.

### 8.5 Hybrid retrieval

Use two evidence lanes:

1. **Semantic lane:** pgvector similarity for paraphrases and meaning.
2. **Lexical FAQ lane:** PostgreSQL full-text search for exact terms, names, and keywords.

Fuse the lanes using reciprocal rank fusion, deduplicate equivalent content, and return a small evidence packet. Current defaults can remain a starting baseline (12 vector candidates, 4 vector finalists, 8 FAQ candidates, maximum 5 fused context records), but thresholds must be tuned against a labeled tenant query dataset.

### 8.6 Retrieval gating

Do not run embeddings for every customer message. Run RAG only for `KNOWLEDGE_QUERY` or a workflow step that explicitly requires informational evidence.

Do not run RAG for:

- greetings;
- exact cart operations;
- address capture;
- payment selection;
- order placement;
- order status;
- receipt upload;
- reset commands.

This reduces latency, token usage, embedding cost, and irrelevant evidence.

### 8.7 Evidence contract

The answer composer receives only:

```json
{
  "question": "...",
  "structured_truth": {...},
  "evidence": [
    {
      "source_id": "...",
      "title": "...",
      "content": "bounded excerpt",
      "score": 0.82,
      "origin": "knowledge_chunk"
    }
  ],
  "answer_policy": "answer_only_from_evidence"
}
```

If evidence is missing or below the tuned threshold, the response must be:

- a precise clarification question; or
- an explicit statement that the information is not available in the business's configured knowledge; or
- a human handoff when required.

The model must never fill missing business facts from general knowledge.

### 8.8 RAG cache

Cache retrieval results only with a tenant-safe key containing:

- business ID;
- active generation ID;
- embedding provider/model;
- normalized query hash;
- retrieval-policy version.

Generation activation automatically changes the key and prevents stale knowledge reuse. Never share cached evidence across businesses.

## 9. Response generation policy

### 9.1 Deterministic responses

Use backend templates for:

- cart mutations;
- address confirmation;
- delivery quote;
- payment selection;
- order creation;
- payment receipt state;
- order status;
- capability/configuration failures.

These templates render directly from typed tool receipts, eliminating a second LLM request and preventing fabricated transactional claims.

### 9.2 Constrained generative responses

Use an LLM only for:

- natural greetings;
- intent/entity extraction when deterministic parsing is insufficient;
- summarizing retrieved RAG evidence;
- phrasing safe clarification questions;
- general non-business conversation.

The response validator rejects or replaces an answer when it:

- contains a price/fee not present in structured evidence;
- claims availability without a catalog result;
- claims a mutation succeeded without a success receipt;
- claims an order/payment status without an order result;
- introduces unsupported contact, timing, policy, or delivery facts;
- exposes internal identifiers or implementation details.

## 10. Prompt and token budget

The current multi-thousand-token pattern must be replaced with bounded context:

- stable system policy: target 800–1,500 tokens;
- compact current state: target 200–600 tokens;
- recent relevant dialogue summary plus limited raw turns;
- only tools relevant to the current state;
- only retrieved evidence relevant to the current query;
- never include the full menu when a compact catalog result or flyer action is sufficient.

Set explicit budgets per request and record actual input/output tokens. A request that exceeds its budget should compact or fail safely rather than silently expanding.

## 11. Concurrency and queue topology

### 11.1 Required queues

Use Redis and separate workloads:

```text
whatsapp-ingress-high
conversation-deterministic-high
conversation-ai
whatsapp-outbound-high
media-processing
knowledge-indexing-low
billing-low
maintenance-low
dead-letter
```

Customer-facing queues must never wait behind indexing, billing, or reporting work.

### 11.2 Ordering model

- Preserve strict ordering within one conversation.
- Allow different conversations, including conversations belonging to the same restaurant, to execute in parallel.
- Use a distributed conversation lock as a safety guard.
- Prefer partition/FIFO routing by `hash(conversation_id)` for predictable ordering.
- Apply tenant fairness so one busy restaurant cannot starve others.

### 11.3 Burst coalescing

Apply a short configurable debounce, initially 1–2 seconds, for consecutive text messages from the same customer:

```text
"House 456/c unit 10"
"payment COD hogi"
```

can become one turn. Do not delay payment receipts, reset, stop, human-handoff, or other priority commands.

### 11.4 Autoscaling signals

Scale workers using:

- queue depth;
- oldest job age;
- arrivals per second;
- completions per second;
- provider concurrency and quota headroom;
- p95/p99 latency;
- error/fallback rate.

CPU alone is insufficient because workers may spend time waiting on provider network calls.

### 11.5 Provider concurrency limits

Use global and per-business limits:

- prevent Gemini quota storms;
- preserve fair capacity across tenants;
- cap concurrent provider calls per worker pool;
- backpressure or safely degrade before provider saturation;
- expose retry-after behavior internally.

## 12. Latency and fallback policy

Set a total deadline for each customer turn rather than allowing retries to multiply without a bound.

Suggested initial service objectives:

- deterministic path p95: <= 1.5 seconds;
- one-model informational path p95: <= 5 seconds;
- tool-assisted path p95: <= 8 seconds;
- hard customer-turn deadline: 12–15 seconds, followed by safe degradation.

Retry classification:

| Failure | Policy |
|---|---|
| invalid tool schema/UUID | no provider fallback; repair or clarify |
| domain validation failure | no provider fallback; render typed response |
| missing business configuration | no provider fallback; explain/handoff |
| 400 provider request | no blind retry; record contract error |
| 429 | circuit breaker/backpressure; at most one eligible fallback |
| 5xx/connection timeout | one bounded retry or one fallback within deadline |
| empty response | one repair attempt within deadline |
| provider unavailable after deadline | honest degraded response; never fake success |

Use a circuit breaker so every request does not independently rediscover that a model/provider is failing.

## 13. Observability

Every inbound turn receives one correlation ID across:

- gateway receipt;
- Laravel persistence;
- queue wait;
- lock wait;
- intent result;
- workflow state before/after;
- tool calls and typed outcomes;
- embedding request;
- pgvector/FAQ retrieval timing and evidence counts;
- each LLM attempt/model/fallback;
- response validation;
- outbound queue wait;
- WhatsApp send/delivered/read status.

Required metrics:

- end-to-end latency p50/p95/p99;
- queue wait and lock wait;
- intent accuracy by class;
- clarification rate;
- required-tool miss rate;
- tool validation failure rate;
- fallback rate by reason/model;
- prompt and completion tokens;
- RAG hit/no-evidence rate;
- retrieval relevance metrics;
- deterministic vs LLM response ratio;
- duplicate/lost mutation count;
- cross-tenant isolation violations;
- provider and embedding cost per successful conversation/order.

Hard-coded confidence values are not accuracy measurements. Confidence must be calibrated against labeled examples or omitted from product claims.

## 14. Testing strategy

### 14.1 Deterministic unit and integration tests

Cover:

- UUID versus item-name references;
- tenant-scoped item/variant/add-on resolution;
- ambiguous item selection;
- short replies against every pending state;
- cart version and concurrent mutations;
- address and delivery-zone calculation;
- enabled/disabled payment methods;
- duplicate confirmation/idempotency;
- no success response after failed mutation;
- human takeover suppression;
- state expiry/reset;
- RAG tenant isolation and generation isolation;
- embedding provider/model mismatch;
- empty/low-relevance evidence;
- structured truth overriding conflicting RAG content.

### 14.2 Conversation evaluation corpus

Create labeled Roman Urdu, Urdu, and English conversations for:

- spelling variants and slang;
- split messages and rapid bursts;
- greetings and repeated greetings;
- menu/flyer requests;
- product/category search;
- quantities, variants, and add-ons;
- corrections and removals;
- delivery/pickup;
- addresses and delivery areas;
- payment selection;
- checkout confirmations;
- payment receipts;
- order status;
- unavailable configuration;
- knowledge/FAQ questions;
- conflicting knowledge and structured truth;
- deliberately ambiguous requests;
- provider/tool failures.

For every turn assert:

- expected intent or explicit ambiguity;
- required tool set;
- exact tenant context;
- expected state transition;
- expected database mutation or absence of mutation;
- factual claims supported by structured data or RAG evidence;
- latency, provider-call count, fallback count, and token budget.

### 14.3 RAG evaluation

Maintain a labeled query/evidence dataset per representative vertical and measure:

- Recall@K;
- Precision@K;
- mean reciprocal rank;
- no-answer accuracy;
- answer faithfulness to retrieved evidence;
- conflicting structured-truth resolution;
- cross-tenant retrieval rate, which must remain zero.

Tune chunking, similarity threshold, candidate limits, and rank fusion using this dataset—not intuition alone.

### 14.4 Load and soak testing

Minimum scenarios:

1. 100 simultaneous conversations for one restaurant.
2. 100 simultaneous conversations distributed across restaurants.
3. 100 customers each sending multi-message bursts.
4. Same conversation receiving ordered rapid messages.
5. Menu and knowledge retrieval spikes.
6. Concurrent cart mutation and checkout.
7. Worker termination/restart during processing.
8. Gemini latency, 429, 5xx, malformed response, and timeout injection.
9. Embedding failure and pgvector no-result behavior.
10. Redis/database pressure and recovery.
11. One noisy tenant competing with normal tenants.
12. Multi-hour soak with queue-depth and memory monitoring.

A load test must use disposable tenants, carts, orders, credentials, and infrastructure. Never run destructive load against production customers.

## 15. Acceptance criteria

Initial release gate:

- zero observed cross-tenant reads/writes in the complete adversarial suite;
- zero duplicate orders in concurrency and retry tests;
- zero fabricated successful mutations;
- zero SQL/UUID exceptions from tool arguments;
- 100% transactional factual accuracy on the approved deterministic corpus;
- 100% required-tool invocation on covered mandatory intents;
- at least 98% correct intent or correct-ambiguity outcome on the approved clear-intent corpus;
- at least 95% correct clarification on the approved ambiguous corpus;
- zero unsupported business facts on the approved hallucination corpus;
- RAG no-answer behavior when evidence is absent;
- p95 end-to-end latency <= 8 seconds under the specified 100-conversation environment;
- no sustained queue backlog after the defined burst;
- fallback rate and token budgets below agreed thresholds.

These are testable release criteria, not universal claims about every possible future message or external outage.

## 16. Phased implementation plan

### Phase 0 — Baseline and reproducibility

- capture current latency, token, tool-miss, fallback, and error baselines;
- reproduce the `Beef Burger` UUID failure as a regression test;
- turn the supplied real conversation into a redacted automated scenario;
- define the first labeled evaluation corpus and load-test environment.

### Phase 1 — Correctness blockers

- create typed intent/entity and tool-result contracts;
- separate UUID and human-name references;
- validate every tool argument before ORM use;
- make catalog/cart/address/payment/order-status tools mandatory by intent;
- add address mutation to authoritative response handling;
- implement fail-closed factual response validation;
- classify errors so tool/domain failures never trigger irrelevant model fallback.

### Phase 2 — Workflow engine

- persist the explicit conversation state machine;
- implement deterministic transitions and pending actions;
- interpret short replies only against pending state;
- provide one-question clarification for ambiguity;
- render transactional responses directly from typed receipts.

### Phase 3 — RAG hardening

- route informational intents to hybrid retrieval;
- keep pgvector tenant/generation/provider/model guards;
- add query/evidence caching with generation-aware tenant keys;
- add relevance/no-answer thresholds;
- attach internal provenance to every knowledge claim;
- build and score the RAG evaluation corpus.

### Phase 4 — Latency optimization

- reduce prompt and tool payloads;
- send only current-state tools;
- bypass second LLM call after deterministic mutations;
- add burst coalescing;
- apply overall deadlines, one bounded fallback, and circuit breakers.

### Phase 5 — Scale and resilience

- move all production conversation queues/locks to shared Redis;
- separate priority queues;
- deploy multiple worker replicas;
- implement tenant fairness and provider concurrency limits;
- autoscale on queue age/depth and provider headroom;
- add dead-letter and safe replay operations.

### Phase 6 — Release validation

- run full regression, conversation evaluation, PostgreSQL concurrency, and RAG suites;
- run repeated 100-conversation same-tenant and multi-tenant load tests;
- run provider/worker/Redis fault injection;
- publish measured p50/p95/p99 latency, accuracy, tool-miss, fallback, RAG, and cost results;
- release only when acceptance criteria pass.

## 17. Non-goals and prohibited shortcuts

- Do not claim literal zero hallucination outside a bounded verified corpus.
- Do not use RAG as the source of current price, stock, payment, fee, cart, or order truth.
- Do not solve reliability by adding more prompt instructions alone.
- Do not execute raw LLM identifiers against UUID columns.
- Do not retry validation errors across multiple models.
- Do not put indexing/billing jobs ahead of customer messages.
- Do not remove same-conversation ordering to gain throughput.
- Do not cache knowledge without tenant and generation identity.
- Do not silently claim an action succeeded when the domain receipt is absent.

## 18. Definition of done

This architecture is complete only when:

1. the workflow engine, RAG path, queue topology, and response policies are implemented;
2. every factual response is traceable to structured state or retrieved evidence;
3. every mutation is traceable to a typed successful receipt;
4. ambiguous input produces clarification rather than a guessed action;
5. 100-conversation same-restaurant and multi-restaurant tests pass repeatedly;
6. the published latency, accuracy, isolation, fallback, and token metrics meet the release gate;
7. operational dashboards and alerts can identify queue, provider, RAG, tool, and delivery failures separately.

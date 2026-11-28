# WhatsApp and AI reliability (audit of develop @ 49fe704d, 2026-11-26)

Repository-only. Nothing run. Whether production uses the legacy bot or the Agent Kernel is UNVERIFIED (`AGENT_ROLLOUT_MODE` is a GitHub variable defaulting to `off`, which leaves the kernel off); the kernel path was not traced in depth.

## Traced flow
1. `POST /api/v1/whatsapp/meta-webhook`, `throttle:1200,1` per IP (`routes/api.php:60`).
2. `MetaWebhookController::handle`: HMAC-SHA256 over the raw body with `META_APP_SECRET`, `hash_equals`, fail-closed on missing secret or header. Connection resolved by `phone_number_id`; WABA-only match needs exactly one active connection; ambiguous is ignored. Reactions and stickers skipped. Media downloaded synchronously (WA-004).
3. `GatewayEventProcessor::process`: connection by `session_id`; `meta_cloud_api` feature gate; duplicate check by `(business_id, event_id)` with DB unique index `wa_gateway_events_biz_event_id_unique` (migration `2026_09_27_000000`); event_id is the wamid (statuses: `<id>_<status>`). Redelivery of a processed message is idempotent at DB level. Failure behaviour: WA-001.
4. `handleInboundMessage`: customer upsert (unique business_id+phone), conversation lookup, `messages` row (no unique on `whatsapp_message_id`, only a non-unique index; the audit unique row is what prevents duplicates). Audio stored as base64 in metadata. Dispatch of `ProcessConversationMessage` only if not blocked, `handling_mode=ai`, business active, AI enabled.
5. `ProcessConversationMessage` (timeout 150, tries 3, maxExceptions 1): Redis lock per conversation; guards (duplicate run/reply, previous attempt changed order, opening hours, 20 msgs/10 min, 2,000 turns/day, typing indicator); deterministic interceptors (reset, final confirmation -> `CreateOrderTool` with idempotency key and unique index `restaurant_orders_biz_idempotency_unique`, cart read, variant selection); otherwise engine (legacy `NativeChatbotEngine` or kernel); success, handoff (`needs_attention` plus acknowledgement) or failure branch.
6. `sendDeterministicReply` stores an outbound message (`queued`) and dispatches `SendWhatsAppMessage` (3 tries, backoff 2/5/10 s; retryable on 429, 5xx, connection errors; re-checks block and handling mode at send time).
7. Status webhooks applied monotonically (`isBackwardStatusTransition`).
8. Bot orders carry `source = whatsapp_ai` (UI mapping at `RestaurantOrderController.php:700-704`); fee-side tagging not traced (billing lane).

## Failure-mode table
| Failure | Current behaviour | Customer impact | Gap |
|---|---|---|---|
| Meta redelivers a processed message | Unique (business_id, event_id); answered 200 | none | none |
| Processing throws after audit row (new-customer race, deadlock, Redis blip) | Rollback; audit stays `failed`; 500; redelivery ignored | Message lost silently | WA-001 (P1) |
| Bad or missing signature/secret | 403, logged | none | none |
| One failing message in a multi-message payload | Whole POST 500; others dedupe; failed one lost | One message lost | WA-001 |
| Large or slow media | Synchronous 10 + 20 s, no size cap, base64 in memory | Slow webhook, 500, retries | WA-004 |
| Job popped before commit | Message not found, silent return | No answer | WA-003 |
| Single worker, shared queue | Serial processing | Minutes of delay at peak | WA-002 (P1) |
| Bot turn throws or times out (150 s) | `failed()`: AiRun failed, incident, `needs_attention`, fallback reply once | Generic apology | acceptable |
| Worker killed mid-turn (deploy) | `previousAttemptChangedTheOrder` stops repeats, hands to staff | Possibly fallback | OPS-010 |
| Bedrock outage or throttle | 3 attempts on transient errors, 60 s timeout, then fallback | Minutes late, backlog | WA-006 |
| AI config or metering halt | `needs_attention`, return | Silence | WA-005 |
| Business AI disabled | Fallback, system alert, incident (15 min dedupe) | Apology | OK |
| Human takeover or block | AI suppressed at job and send time | none | OK |
| Flood (> 20 msgs/10 min) | One notice, then no bot reply | Silence after notice | acceptable |
| Daily budget (2,000 turns) | Hourly notice, `needs_attention` | Notice | WA-007 |
| Order confirmation retried | Idempotency key plus unique index, `verifyPersistedOrder` | none | OK; concurrent two-worker race not tested |
| Price outside catalog | Validator repairs menu-related replies; keyword-free replies pass | Wrong price possible | WA-010 |
| Unresolved/variant items | Pending clarification and variant interceptor | Clarifying question | not deeply verified |
| Send: token invalid (190/401) | `markTokenInvalid`; `bot:alert` email | Replies fail until new token | email-only alert |
| Send outside 24 h window / 4xx | Non-retryable, message `failed`; chat flagged only for ai/agent/system | Not delivered | WA-008 |
| Send timeout | Retried up to 3; may duplicate | Possible duplicate | WA-011 |
| Opt-out (STOP) | Not handled | n/a | WA-008 |
| Stuck conversation | `needs_attention` in dashboard; `bot_turns_stuck` after 10 min | Waiting | needs phone alert |
| Tenant credentials | `meta_access_token` encrypted (`WhatsAppConnection.php:42`); platform token read from secret per call; disconnect no longer revokes shared token | none | expiry noticed only after failure |
| Voice/images | Images mirrored to durable disk; audio base64 in DB | Works | WA-004 |

Findings: WA-001, WA-002 (P1); WA-003 to WA-007, WA-010, WA-011 (P2); WA-008, WA-009 (P3). See `RISK_REGISTER_INTEGRATION_DEVOPS_PERF.md`.

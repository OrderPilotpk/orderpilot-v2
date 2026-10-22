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

The branch sits in `ProcessConversationMessage` after the shared turn claim and preflight, so locking, duplicate suppression, blocking, human takeover and AI-enabled gates apply to both architectures. The architecture is stored on the conversation and never changes between turns.

## Model

`AGENT_KERNEL_MODEL` (default `global.anthropic.claude-sonnet-5-5`) applies to managed-mode kernel conversations only. Business-API (BYOK) tenants keep their own provider model. The production managed model (`BEDROCK_MANAGED_MODEL_ID`) and managed voice routing are unchanged.

## Adding a capability

Implement `Capability` (and `AgentTool` for each tool), then register it in `config/agent.php`. The kernel and context builder do not change.

## Evaluation

Kernel scenarios live in `resources/ai-evaluation/scenarios/kernel` with `"architecture": "agent_kernel_v1"`. The harness pins each scenario's test conversation and enables the kernel only for that run:

```bash
BEDROCK_REGION=ap-south-1 php artisan ai:eval --suite=kernel --model=global.anthropic.claude-sonnet-5-5 --repeat=3
```

# OrderPilot Restaurant Fix Master

**Date:** 2026-09-21  
**Scope:** Restaurant vertical only  
**Purpose:** Vibe-coding execution plan for fixing verified restaurant pilot gaps one task at a time.

---

## 0. Scope Lock

### In scope
- Restaurant dashboard
- Restaurant WebUI storefront
- WhatsApp + AI ordering
- Restaurant catalog, deals, cart, checkout, orders, customers, analytics
- QR table ordering
- Manual payment verification
- Authentication, tenancy, permissions, media/security issues that directly affect the restaurant product

### Explicitly out of scope for this pass
Do **not** implement, redesign, or fix product-completeness gaps for:
- Salon
- Clinic
- Ecommerce
- Agency
- Other business vertical
- Broadcasts as a cross-vertical product module

These verticals may remain disabled/stubbed for now. Do not remove shared architecture merely because those verticals are not being worked on.

### Payment architecture lock
OrderPilot currently has **no third-party payment gateway integration**. This is intentional.

The expected payment flow is:
1. Customer selects a supported manual payment method or COD.
2. If proof is required, customer provides a receipt/proof.
3. Restaurant staff manually verifies or rejects the payment.
4. Order/payment state changes only after the manual action.

Therefore:
- Do **not** add Stripe, JazzCash API, EasyPaisa API, bank APIs, card processing, webhooks, or automatic payment verification.
- Do **not** treat the absence of automatic verification as a defect.
- Fix only **manual payment flow correctness, state integrity, receipt privacy, and supported-method validation**.

---

# 1. Agent Rules For Every Fix

Before modifying code for any task:

1. Read the current source relevant to the task. Do not rely only on this audit.
2. Read `MEMORY/INDEX.md`, `MEMORY/DECISIONS.md`, `MEMORY/DEBUG_LOG.md`, and `.agents/AGENTS.md` if present.
3. Reproduce or prove the issue from current code before changing it.
4. If the issue is no longer present, report it as already fixed and do not create unnecessary code.
5. Reuse existing canonical services instead of creating duplicate business logic.
6. Preserve tenant isolation and current public contracts unless a contract change is required for correctness.
7. Add regression tests for the exact bug and important edge cases.
8. Run focused tests first, then the full relevant suite.
9. Do not weaken existing session/reset, RAG, tenant, or AI safeguards.
10. Do not implement unrelated refactors.
11. Do not deploy, push to production, or change live infrastructure.
12. At completion, report:
   - Root cause
   - Exact files changed
   - Behavior before vs after
   - Tests added/updated
   - Focused test result
   - Full-suite result
   - Any remaining limitation
13. Update project memory/decision/debug records when the change is architectural or fixes a real historical defect.

---

# 2. Execution Order

The tasks below should be handled **one at a time in this order**. Do not combine large unrelated fixes into one pass.

## P0 - Customer ordering and data integrity

### OP-RST-001 - Make delivery and pickup checkout create real orders
**Status:** Pending  
**Confidence:** Source-confirmed  
**Primary paths:**
- `webui/src/App.tsx`
- WebUI checkout/cart API layer
- `backend/app/Http/Controllers/Api/V1/StorefrontController.php`
- `backend/app/Domain/Restaurant/Services/RestaurantOrderService.php`

**Problem:** Non-dine-in checkout currently navigates to a fake success route instead of creating a real backend order.

**Required outcome:**
- Delivery checkout creates a real restaurant order.
- Pickup checkout creates a real restaurant order.
- Server owns totals and order identity.
- Success page receives the real order UUID/number.
- Do not create a second weaker order-creation engine if the canonical restaurant order service can be reused/refactored safely.

**Minimum regression scenarios:**
- Delivery happy path
- Pickup happy path
- Invalid/unavailable item
- Restaurant closed server-side rejection
- Duplicate submit/idempotency behavior
- Server total differs from manipulated client total

---

### OP-RST-002 - Replace fake order tracking with real persisted tracking
**Status:** Pending  
**Confidence:** Source-confirmed  
**Primary paths:**
- `webui` tracking/success components
- WebUI storefront API client
- storefront order-status endpoint

**Problem:** Tracking uses fake order number/status/ETA and React-only state. Refresh/deep link loses the actual order.

**Required outcome:**
- Success/tracking route contains a real safe order reference.
- Refresh fetches persisted order state.
- Tracking UI maps actual backend states correctly.
- No `OP-12345`, forced `preparing`, fake items, fake ETA, or fake tracking data.
- Protect tracking data with an appropriate unguessable/signed tracking credential instead of treating a plain identifier as sufficient authorization.

---

### OP-RST-003 - Preserve variants, add-ons and special instructions end-to-end
**Status:** Pending  
**Confidence:** Source-confirmed  
**Primary paths:**
- WebUI product customization dialog
- WebUI cart model/store
- storefront order payload
- backend storefront order validation/pricing

**Problem:** UI-selected variant/add-ons/instructions are displayed as text but structured IDs/instructions are lost before backend order creation.

**Required outcome:**
- Cart stores canonical customization fields.
- Request sends variant/add-on IDs and instructions.
- Backend validates that selections belong to the selected menu item/current tenant.
- Server recalculates price from authoritative data.
- Stored order items preserve choices.
- UI total and server total stay consistent.

---

### OP-RST-004 - Implement a correct storefront deal/combo order contract
**Status:** Pending  
**Confidence:** Source-confirmed  
**Primary paths:**
- WebUI deals/cart
- storefront request DTO/validation
- restaurant deal/cart/order services

**Problem:** WebUI stores a deal ID as `productId`, then submits it as `menu_item_id`; backend looks for a menu item and fails.

**Required outcome:**
- Request explicitly distinguishes menu items from deals, or uses a canonical server-owned cart representation.
- Deal pricing/components are server-authoritative.
- Deal order items remain auditable.
- Existing AI deal ordering behavior is not broken.

---

### OP-RST-005 - Remove fake checkout/payment/order placeholders
**Status:** Pending  
**Confidence:** Source-confirmed  

**Remove or replace:**
- Fake `PIZZA15` coupon behavior
- Fake/default bank account numbers
- Fake order IDs
- Fake tracking items/status/ETA
- Any simulated social/payment success that can be mistaken for a real transaction

**Rules:**
- If no coupon backend exists for the restaurant pilot, hide/disable coupon UI instead of simulating discounts.
- If manual bank/wallet details are not configured, show unavailable/not configured.
- Never fabricate financial data.

---

## P0 - Conversation, permissions and AI safety

### OP-RST-006 - Block customer impersonation on real conversations
**Status:** Completed  
**Confidence:** Source-confirmed  
**Primary path:** `ConversationController::sendMessage()`

**Problem:** `as_customer=true` can be used on a real conversation and enters the real AI/order pipeline as a forged inbound customer message.

**Required outcome:**
- Customer simulation is allowed only for explicit test conversations.
- Real WhatsApp conversations reject `as_customer`.
- No inbound message/cart/order mutation occurs on rejection.
- Preserve existing test-conversation simulator.

---

### OP-RST-007 - Enforce restaurant RBAC for owner, manager and operator
**Status:** Completed  
**Confidence:** Source-confirmed  
**Primary paths:**
- tenant middleware/policies/routes
- workspace settings
- WhatsApp connection
- catalog/deals/knowledge
- customers
- orders/inbox

**Required outcome:** Define and enforce a minimal permission matrix.

Suggested baseline:
- **Owner:** all restaurant workspace/admin actions.
- **Manager:** operations/catalog/orders/customers/analytics; no destructive ownership-sensitive settings unless explicitly allowed.
- **Operator:** inbox/order operations needed for support; no payment/bank/WhatsApp/workspace-sensitive mutations.

Do not enforce RBAC only in frontend. Backend is authoritative.

---

### OP-RST-008 - Fix deterministic payment-method resolver integration
**Status:** Completed (2026-09-21)  
**Confidence:** Verified in queue-job integration  
**Primary path:** `ProcessConversationMessage.php`

**Problem:** `PaymentMethodResolver::resolve($trimmedContent)` referenced a variable not defined in the inspected job scope. The checkout interceptor also treated an active cart plus delivery address as sufficient payment-selection context.

**Required outcome:**
- Derive normalized incoming customer content from the canonical message source once.
- Manual payment-method phrases resolve deterministically.
- No undefined-variable notice/fallthrough.
- Do not add automatic payment verification or any gateway integration.

**Resolution:** `ProcessConversationMessage` now normalizes the current inbound message once and runs the deterministic interceptor only after `CreateOrderTool` has stored `pending_clarification.type = payment_selection`. The resolved method must be canonically enabled through `BusinessPaymentMethodService`; invalid or disabled choices retain the cart and pending clarification. Successful selection clears the pending clarification only after `RestaurantOrderService` creates the order. COD remains pending; receipt-required manual methods remain awaiting receipt.

**Verification:** `DeterministicPaymentMethodCheckoutTest` covers COD/cash, bank transfer, JazzCash alias, disabled and unsupported input, outside-state messages, cart integrity, and Gemini bypass. Focused regression: 112 tests / 531 assertions passed. Full backend suite: 391 tests / 1,971 assertions passed.

**Regression:** COD/cash, configured manual bank/wallet methods, unrelated text, empty text/media message.

---

### OP-RST-009 - Add a legal restaurant order state machine and protect manual payment verification
**Status:** Completed (2026-09-21)  
**Confidence:** Verified with lifecycle/payment integration regression  

**Problem:** Order status endpoint accepts target enums without a legal transition graph. Manual payment verify/reject can create contradictory terminal-state behavior.

**Important:** Manual verification itself is intentional and must remain.

**Required outcome:**
- Explicit legal status transition map.
- Terminal states cannot be silently resurrected.
- `completed_at` remains semantically correct.
- Manual `verify payment` changes payment/order state only when the current lifecycle permits it.
- Manual `reject payment` is similarly guarded.
- COD/manual payment behavior remains usable.
- Fulfillment-specific notifications use correct wording for delivery/pickup/dine-in.

**Canonical transition matrix:**
- `pending` (legacy) -> `new`, `confirmed`, `preparing`, `ready`, `completed`, `cancelled`.
- `new` -> `confirmed`, `preparing`, `ready`, `completed`, `cancelled`.
- `confirmed` -> `preparing`, `ready`, `completed`, `cancelled`.
- `preparing` -> `ready`, `completed`, `cancelled`.
- `ready` -> `completed`, `cancelled`.
- `completed` and `cancelled` are terminal. Same-status requests are idempotent no-ops.

**Resolution:** Added `RestaurantOrderStateMachine` and routed dashboard status updates plus manual payment verification/rejection through it. Invalid transitions mutate nothing and notify nobody. `completed_at` is written only when entering `completed` and is preserved thereafter. Manual verification can move `pending`/`new` to `confirmed`, but never reopens terminal orders or moves later active stages backward; payment remains manually verified and separate from fulfillment status.

**Verification:** `RestaurantOrderLifecycleTest`, `OrderStatusUpdateTest`, and `RestaurantRbacTest` pass: 27 tests / 92 assertions.

---

## P0 - QR/table storefront correctness

### OP-RST-010 - Fix table-ordering settings tenant resolution and enforce required customer fields
**Status:** Completed (2026-09-21)  
**Confidence:** Verified with table-ordering regression coverage

**Problem A:** Settings controller reads a request `business` attribute that tenant middleware does not appear to set.  
**Problem B:** `require_customer_name` / `require_customer_phone` settings are not enforced during public order placement.

**Required outcome:**
- Use the canonical tenant resolver/context.
- Settings GET/PUT work for valid restaurant members.
- Public order placement enforces configured required fields server-side.

**Finding verification:** Problem A was **already fixed by OP-RST-007**. `SetTenantContext` now sets both `CurrentBusinessResolver` and the request `business` attribute, and `EnsureBusinessMember`/`EnsureBusinessRole` enforce active tenant membership and role access. Problem B remained present: public order validation accepted missing and whitespace-only required fields.

**Resolution:** Centralized table-ordering defaults in `StorefrontController`, enforced `CUSTOMER_NAME_REQUIRED` and `CUSTOMER_PHONE_REQUIRED` after resolving current server settings, normalized whitespace-only values to missing, preserved the existing enabled/table-list/HMAC token checks, and tightened settings values to booleans and bounded string table identifiers. No token rotation, table registry, payment gateway, or automatic verification was added.

**Server rules:** Defaults remain `enabled=false`, empty table list, both customer requirements false, and `auto_confirm=true`. A non-empty configured table list is the canonical active table registry; a table outside it is rejected. An empty list remains intentionally free-form. Tokens are HMAC-bound to the current business and requested table. Rejected settings/order/token requests occur before transactional customer/order/item creation.

**Verification:** `RestaurantTableOrderingTest`, `RestaurantRbacTest`, `StorefrontApiTest`, `TenantIsolationTest`, `RestaurantTransactionTruthTest`, `RestaurantOrderLifecycleTest`, `DeterministicPaymentMethodCheckoutTest`, and `CustomerImpersonationProtectionTest`: 110 tests / 540 assertions passed. Token rotation is implemented in the QR token lifecycle hardening task below.

---

### OP-RST-011 - Make QR/storefront order creation concurrency-safe and idempotent
**Status:** Completed (2026-09-21)  
**Confidence:** Verified with transactional regression coverage; true parallel locking requires PostgreSQL/MySQL validation

**Problems:**
- Order number uses race-prone `count()+1` logic.
- Idempotency is checked before protected insertion, so parallel duplicate requests can race.

**Required outcome:**
- Reuse/refactor canonical `RestaurantOrderService` locking/idempotency if possible.
- Two concurrent valid orders never receive duplicate order numbers.
- Two concurrent requests with the same idempotency key return the same order/result and neither returns a generic 500.
- Transaction boundaries are explicit.

**Finding verification:** The QR path still used `COUNT(*) + 1`, while `RestaurantOrderService` had a latest-order lock that did not safely allocate the first/gapped number. QR idempotency was checked before its transaction. The database already had unique `(business_id, order_number)` and `(business_id, idempotency_key)` constraints, but application retries needed to resolve before unique errors.

**Resolution:** Added `restaurant_order_sequences`, initialized from existing numeric order numbers, with one persistent counter per business. `RestaurantOrderService::generateOrderNumber()` now locks the business and sequence row, and QR/storefront creation uses this same allocator. QR idempotency lookup now occurs after the business row lock and before customer/order work. Manual order idempotency now checks at the same locked boundary. Same-key payload differences safely return the original canonical order; they never mutate it. Guest table customers now receive collision-resistant bounded UUID suffixes.

**Behavior:** Numbers remain business-scoped and use `OP-0001` formatting. Cancelled/deleted orders do not cause reuse once the sequence exists; gaps are acceptable. Existing unique constraints remain the final database defense. QR retries return HTTP 200 with the original order; first creation returns HTTP 201. SQLite test runs use `:memory:` and cannot prove true multi-process row-lock behavior; production PostgreSQL/MySQL row locks plus unique constraints provide the concurrency guarantee.

**Verification:** Focused order/table regression: 64 tests / 265 assertions passed. Full backend suite: 416 tests / 2,089 assertions passed. Deferred: QR token rotation/expiry, public tracking authorization, receipt/media privacy, and unrelated verticals.

---

### OP-RST-012 - Enforce restaurant availability and configured payment methods server-side
**Status:** Pending  
**Confidence:** Source-confirmed

**Required outcome:**
- Public API rejects order creation while restaurant is closed according to canonical operating-hours rules.
- Raw API cannot bypass UI availability.
- Only payment methods actually configured/enabled for the restaurant are accepted.
- Remove unsupported generic `card` behavior unless a real card integration exists later.
- Preserve manual payment architecture.

---

## P0 - Secrets, authentication and media/privacy

### OP-RST-013 - Clean distributable secrets and database dump exposure
**Status:** Pending  
**Confidence:** Source/package-confirmed

**Scope:** Packaging/repository hygiene, not live deployment.

**Required outcome:**
- `.env` files are not included in future shared archives/build artifacts.
- `orderpilot_dump.sql` is excluded from distributable source archives.
- Add safe `.env.example` placeholders if needed.
- Rotate the Gemini API key, Laravel APP_KEY only with a migration/impact plan, and gateway secrets as appropriate for the actually exposed environment.
- Do not blindly rotate APP_KEY in production without assessing encrypted data/cookies/tokens.
- Document what must be rotated manually by the operator.

---

### OP-RST-014 - Add auth/reset abuse protection
**Status:** Pending  
**Confidence:** Application-level protection absent in inspected source

**Required outcome:**
- Named Laravel rate limiters for login, signup, forgot-password and reset-password.
- Password reset failed-attempt counter/lockout or equivalent safe design.
- Same public forgot-password response for known/unknown emails remains.
- Do not leak whether an account exists.

---

### OP-RST-015 - Add WhatsApp/dashboard media limits and private sensitive media storage
**Status:** Pending  
**Confidence:** Source-confirmed

**Required outcome:**
- Enforce max bytes before/while downloading where possible in gateway.
- Enforce Laravel request/base64 size caps before decode/storage.
- Avoid retaining duplicate base64 in DB when a stored file reference is sufficient.
- Payment receipts must be private.
- Customer voice notes/private media should not rely on permanently public paths.
- Serve sensitive media through authenticated or short-lived signed access.
- Add gateway/raw-event retention/pruning policy.

---

## P1 - Tenant/data quality

### OP-RST-016 - Make all restaurant child-resource validation tenant-aware
**Status:** Pending  
**Confidence:** Source-confirmed

**Examples:**
- Menu item `category_id`
- FAQ `source_id`
- Deal menu-item references
- Any variant/add-on/deal/category child IDs accepted from request data

**Required outcome:** every referenced child must belong to the current restaurant/business and be valid for the parent relation.

---

### OP-RST-017 - Harden restaurant customer CRM data handling
**Status:** Pending

**Required outcome:**
- Normalize phone numbers before identity/uniqueness matching.
- Tenant-scoped clean 422 duplicate validation.
- Cap `per_page`.
- Remove customer-list N+1 order queries using aggregates/eager loading.
- Preserve existing customer/order relationships.

---

### OP-RST-018 - Correct restaurant analytics truth
**Status:** Pending  
**Confidence:** Source-confirmed

**Fixes:**
- Include actual order sources such as `dashboard` / `qr_menu` consistently.
- Do not substitute AI conversation percentage for order channel share when there are no orders.
- Date-range filters must actually affect date-scoped metrics.
- Define human takeover metric from real events/state history, not `100 - current AI mode`.
- Include `ready` in appropriate active counts.
- “Delivered/completed today” should use completion time.
- Zero fulfillment samples must return no-data/null/0 according to UI contract, never an invented 15 minutes.
- Decide explicitly whether “Revenue” means booked GMV or paid/recognized revenue and name/query it consistently.

---

### OP-RST-019 - Harden restaurant order list and source/state consistency
**Status:** Pending

**Required outcome:**
- Paginate large order lists.
- Canonicalize order source vocabulary used by create paths and analytics.
- Correct fulfillment-specific status notifications.
- Ensure timestamps remain aligned with lifecycle transitions.

---

## P1/P2 - QR token and public tracking hardening

### OP-RST-020 - Add revocable/versioned QR table tokens (requested OP-RST-012 token lifecycle)
**Status:** Completed (2026-09-21)  
**Confidence:** Verified with persistent rotation and revocation regression coverage

**Required outcome:**
- Current QR can be invalidated without rotating global APP_KEY.
- Token version/nonce or equivalent server-side revocation mechanism.
- Existing table print/regenerate workflow stays simple.

This is not required to become a short-expiry QR if permanent printed table QR is the product requirement. The goal is **revocability**, not forcing customers to scan a new token every few minutes.

**Resolution:** Replaced the permanent `HMAC(APP_KEY, business|table)` credential with a versioned HMAC bound to `business|table|version`. Per-table versions persist in `businesses.metadata.table_ordering.token_versions`. Owner/manager-only `POST /table-ordering/tables/{tableNumber}/rotate-token` increments one table version transactionally; old tokens fail immediately while other tables remain valid. Removed tables increment retained versions so re-adding the same number cannot revive an old credential. No automatic expiry is used because printed/laminated restaurant QR codes need to remain practical; credentials remain valid until rotation, removal, or disabling table ordering.

**Migration policy:** Hard cutover. Pre-versioned deterministic tokens are rejected; the project is not treated as a deployed printed-QR production system, and new settings responses issue version-1 tokens. Existing restaurant orders are unchanged.

**Verification:** `RestaurantTableOrderingTest` covers binding, owner/manager/operator rotation permissions, persistence, old-token rejection, unaffected tables, disabled/removed tables, zero side effects, hard-cutover legacy rejection, and order-history preservation.

---

### OP-RST-021 - Add safe public order tracking authorization
**Status:** Completed (2026-09-21; requested task label OP-RST-013)  

**Required outcome:**
- Tracking endpoint requires an unguessable tracking secret/signed token associated with the order.
- A leaked internal UUID alone is not the entire authorization mechanism.
- Tracking response exposes only customer-appropriate fields.

Can be implemented together with OP-RST-002 if that task naturally introduces the tracking credential.

**Resolution:** Added a random 256-bit tracking credential to QR/storefront order creation, storing only its SHA-256 hash in `restaurant_orders.tracking_token_hash`. Public status now requires the credential via `X-Order-Tracking-Token` or the compatibility `token` query parameter; missing, wrong, unknown, and legacy no-hash cases all return the same generic 404. The tracking DTO excludes internal IDs, payment configuration, customer contact data, receipt paths, notes, and metadata. Tracking remains valid across QR table-token rotation and terminal order states; AI/dashboard orders retain their existing private contracts.

**Verification:** `RestaurantTableOrderingTest` covers credential issuance and shape, missing/wrong/cross-order rejection, idempotent retry behavior, minimized response fields, QR-token rotation independence, terminal-state tracking, and legacy fail-closed behavior.

---

# 3. Intentionally Not Defects

The agent must **not** "fix" the following during this pass:

1. **No automatic payment verification** - intentional. Verification is manual.
2. **No payment gateway** - intentional for current scope.
3. **Salon/Clinic/Ecommerce/Agency/Other not implemented** - currently out of scope.
4. **Broadcast module not implemented** - out of scope for this restaurant-focused pass.
5. Do not replace Baileys/Meta architecture merely because alternative providers exist.
6. Do not remove historical orders when AI session resets.
7. Do not reintroduce legacy AI fallback when AI is disabled.

---

# 4. Completion Definition

This restaurant hardening pass is considered ready for pilot review when:

- Delivery and pickup create real orders.
- QR/delivery/pickup use server-authoritative pricing and stable order creation.
- Variants/add-ons/deals/instructions survive end-to-end.
- Tracking is real and refresh-safe.
- No fake financial/order/tracking placeholder can reach a customer.
- Real conversations cannot be forged as customer from dashboard.
- RBAC is enforced server-side.
- Manual payment verification is lifecycle-safe.
- Order state transitions are legal and auditable.
- Table settings and required customer fields work.
- Concurrent order/idempotency tests pass.
- Closed restaurant and unsupported payment methods are rejected server-side.
- Sensitive media is size-limited and private.
- Tenant child references cannot cross businesses.
- Restaurant analytics stop fabricating/misclassifying metrics.
- Relevant focused tests and full regression suite pass in the proper project environment.

---

# 5. Prompt Delivery Rule

Prompts should be executed in numerical order beginning with **OP-RST-001**.

Only one prompt should be given to the coding agent at a time. After the agent completes it:
1. Review its diff/report.
2. Confirm tests.
3. Resolve any regressions.
4. Then proceed to the next prompt.

This avoids a vibe-coding agent changing several interacting systems at once and hiding root causes.

# OrderPilot Orders Workflow, Drawer & Kitchen Status Policy — Locked Implementation Specification

**Status:** LOCKED — implementation handoff
**Repository:** `OrderPilotpk/orderpilot-v2`
**Baseline branch reviewed:** `develop`
**Baseline commit reviewed:** `aeb8781bcd01a09383fad24bf8b7625d0d6a5153`
**Decision date:** 2026-10-05
**Implementation handoff revision:** 2026-10-05 — Antigravity compatibility/regression guardrails integrated

---

## 1. Purpose

This document locks the operational order-status behavior that must be shared by:

- Owner / Manager Orders Kanban
- Order Detail Drawer
- Future Kitchen Display System (KDS)
- Backend order state transitions
- Payment verification flow
- Dine-in Table QR flow

The goal is to eliminate inconsistent status logic across the product.

> Kanban, Drawer and Kitchen are different views of the same canonical `RestaurantOrder`, not separate workflows.

---

## 2. Current `develop` Baseline

Current Orders Kanban lanes:

```text
Awaiting Receipt
Payment Verification
New
Confirmed
Preparing
Ready
Completed
Cancelled
```

Order statuses:

```text
pending
new
confirmed
preparing
ready
completed
cancelled
```

Payment statuses include:

```text
pending
awaiting_receipt
verification_pending
paid
rejected
refunded
failed
```

Fulfillment types:

```text
delivery
pickup
dine_in
```

Order sources include:

```text
whatsapp
whatsapp_ai
qr_menu
web
manual
```

### 2.1 2026-10-05 `develop` compatibility audit — mandatory implementation guardrails

The reviewed `develop` head is the same baseline commit named above. The following working platform contracts are **protected** and must not be redesigned as part of this workflow task:

```text
Table QR HMAC validation
Table token versioning / rotation
Storefront tenant resolution
Canonical storefront URL resolution
Active/verified custom-domain resolution
Custom-domain provisioning / DNS / certificate lifecycle
Public tracking-token security
Checkout idempotency
Server-authoritative catalog pricing
Commercial order intake guard
```

In particular, preserve the behavior represented by:

```text
StorefrontTenantResolver
StorefrontUrlResolver
StorefrontDomainProvisioningService
TableToken
StorefrontController table/domain contracts
```

A valid Table QR must continue to work on both:

```text
{slug}.orderpilot.pk / staging equivalent
active + verified primary custom storefront domain
```

This Orders workflow task may consume those contracts, but must not turn into a custom-domain or Table QR rewrite.

### 2.2 Cross-document precedence lock

This document is authoritative for the canonical restaurant order lifecycle and completion rules.

If the sibling Dine-In Place Order specification contains wording that could be read as allowing an unpaid dine-in order to become `completed`, this document takes precedence:

```text
Dine-In + Pay at Table
Ready + payment pending
→ may be served / handed off operationally
→ canonical order remains Ready
→ Mark Paid / Cash Collected
→ payment_status = paid
→ Complete Order
→ status = completed
```

`completed` must never be used as a substitute for “food has been served” while dine-in payment is still pending.

---

## 3. Locked Core Principle

There must be one canonical action policy shared by every UI.

Do not maintain independent hardcoded rules for Kanban, Drawer and Kitchen.

Introduce a shared frontend/domain policy that answers:

- What is the current operational state?
- What actions are valid?
- What action label should be shown?
- Is the action blocked by payment?
- Does the action require confirmation?
- Can the action be undone?

Backend remains final authority.

---

## 4. Canonical Forward Lifecycle

Normal workflow:

```text
New
  ↓
Confirmed
  ↓
Preparing
  ↓
Ready
  ↓
Completed
```

Kitchen labels:

```text
New
→ To Prepare
→ Preparing
→ Ready
```

Mapping:

```text
New          = status:new
To Prepare   = status:confirmed
Preparing    = status:preparing
Ready        = status:ready
```

Kitchen stops at `Ready`. Kitchen does not own `Completed`.

---

## 5. Payment Gating

Manual-online orders must not enter food preparation while payment is:

```text
awaiting_receipt
verification_pending
rejected
```

These states allow no fulfillment advancement:

```text
No Confirm
No Start Preparing
No Mark Ready
No Complete
No Kitchen entry
```

Dine-in Pay-at-Table remains a valid exception:

```text
payment_method = cod
payment_status = pending
fulfillment_type = dine_in
```

It may proceed through kitchen preparation.

---

## 6. Kanban Routing Priority

Routing must use terminal order state before payment state.

Correct priority:

```text
1. status = cancelled → Cancelled
2. status = completed → Completed
3. payment_status = awaiting_receipt → Awaiting Receipt
4. payment_status = verification_pending → Payment Verification
5. payment_status = rejected → Payment Rejected / blocked handling
6. otherwise route by operational order status
```

This prevents cancelled orders from remaining inside Payment Verification or Awaiting Receipt.

---

## 7. Payment Rejected Behavior

If:

```text
payment_status = rejected
```

the order is blocked.

Display:

```text
Payment Rejected
```

Do not expose:

```text
Confirm Order
Start Preparing
Mark Ready
Complete
```

until a future payment recovery/resubmission flow resolves payment.

---

## 8. New → Confirmed — Locked Safety Flow

`New → Confirmed` requires explicit confirmation because it sends the order into the kitchen queue.

**Scope of this confirmation rule:** it applies to a human/operator action that changes an already-created order from `new`/`pending` to `confirmed`. It does **not** disable or intercept the existing Table QR creation setting `table_ordering.auto_confirm`. When `auto_confirm = true`, a valid newly-created QR order may be persisted directly as `confirmed` without showing an operator confirmation modal.

### Kanban drag

Drag:

```text
New → Confirmed
```

must not mutate immediately.

Show:

```text
Accept Order #OP-1042?

This will confirm the order and send it to the kitchen queue.

[Keep in New] [Confirm Order]
```

Dine-in copy:

```text
Confirm Table 07 order?

Once confirmed, the kitchen can start preparing it.

[Keep in New] [Confirm Order]
```

Cancel means no backend mutation and card returns to New.

Confirm executes canonical confirm action.

---

## 9. Drawer Confirm Action

Drawer `Confirm Order` must use the same confirmation component and same action policy as Kanban drag.

Both call the same logical action:

```text
confirmOrder(orderId)
```

No duplicate status logic.

---

## 10. Undo Confirmation — Controlled Reversal

Accidental confirmation is recoverable, but backward drag is not allowed.

Only normal backward exception:

```text
confirmed → new
```

through explicit:

```text
Undo Confirmation
```

This is a correction action, not a normal lifecycle transition.

---

## 11. Undo Conditions

Undo allowed only when:

```text
current status = confirmed
preparation has not started
order is not ready
order is not completed
order is not cancelled
payment rules remain valid
```

If order is already `preparing`, `ready`, `completed`, or `cancelled`, reject Undo.

Message:

```text
Preparation has already started. This order can no longer be moved back to New.
```

---

## 12. Quick Undo Toast

After confirmation:

```text
Order #OP-1042 confirmed.
[Undo]
```

Recommended duration: 5–10 seconds.

Undo must revalidate backend state.

If still confirmed:

```text
confirmed → new
```

If kitchen already moved it to preparing:

```text
Undo fails safely.
Order remains Preparing.
Show clear error.
```

---

## 13. Persistent Undo from Drawer

For a confirmed order, Drawer can expose secondary action:

```text
Undo Confirmation
```

Modal:

```text
Move order back to New?

Use this only if preparation has not started.

Reason *
- Confirmed by mistake
- Customer requested hold
- Need to verify order
- Other

[Cancel] [Move Back to New]
```

Reason required for manual/persistent undo.

Quick toast undo may use a canonical system reason such as `quick_undo`.

---

## 14. Reversal Audit

Every controlled reversal must be auditable.

Minimum event fields:

```text
order_id
business_id
from_status
to_status
actor_id
actor_role
reason
created_at
```

Prefer a first-class order status history/event model instead of relying on `updated_at`.

---

## 15. No General Backward Dragging

Do not allow:

```text
Ready → Preparing
Preparing → Confirmed
Ready → New
Completed → Ready
```

Restaurant orders are operational records, not generic task cards.

---

## 16. Locked Drawer Actions

| State | Primary action |
|---|---|
| Awaiting Receipt | No fulfillment action |
| Verification Pending | Verify Payment / Reject Payment |
| Payment Rejected | No fulfillment action |
| New | Confirm Order |
| Pending | Confirm Order |
| Confirmed | Start Preparing |
| Preparing | Mark Ready |
| Ready — Delivery | Complete / Delivered according to delivery model |
| Ready — Pickup | Mark Collected |
| Ready — Dine-In unpaid | Collect Payment first |
| Ready — Dine-In paid | Complete Order |
| Completed | No lifecycle action |
| Cancelled | No lifecycle action |

---

## 17. Rename `Send to Kitchen`

Current `confirmed → preparing` label `Send to Kitchen` is wrong once KDS exists.

A confirmed order is already visible in Kitchen `To Prepare`.

Use:

```text
Start Preparing
```

Canonical actions:

```text
Confirm Order
Start Preparing
Mark Ready
Complete / context-specific close action
```

---

## 18. Dine-In Completion Gate

For:

```text
fulfillment_type = dine_in
payment_method = cod|cash
status = ready
payment_status != paid
```

do not expose enabled `Complete Order`.

Primary financial action:

```text
Mark Paid / Cash Collected
```

Completion stays hidden/disabled until `payment_status = paid`.

Message:

```text
Payment must be collected before completing this dine-in order.
```

---

## 19. Dine-In Payment Labels

For dine-in, do not display:

```text
COD
Unpaid (COD)
Cash on Delivery
```

Use:

```text
Pay at Table
Payment Pending
Paid
```

---

## 20. Fulfillment-Aware Status Labels

| Fulfillment | `ready` | `completed` |
|---|---|---|
| Delivery | Ready for Rider | Delivered / Completed |
| Pickup | Ready for Pickup | Collected |
| Dine-In | Ready to Serve | Completed |
| Generic | Ready | Completed |

Do not use a single generic label like `Delivered` for dine-in/pickup.

---

## 21. Separate Order and Payment Badges

Create separate semantics:

```text
OrderStatusBadge
PaymentStatusBadge
```

An order status `pending` must never render as `Unpaid (COD)`.

Order status and payment status are separate domains.

---

## 22. `pending` Order Status

Current backend supports `pending`, and Kanban treats it like New.

Drawer must do the same unless backend later removes `pending`.

Locked behavior:

```text
pending → Confirm Order
```

---

## 23. Mutation UX

Do not close Drawer immediately after starting a mutation.

Unsafe:

```text
updateStatus(...)
closeDrawer()
```

Correct:

```text
1. Disable action
2. Show progress
3. Await backend response
4. On success:
   - update detail cache
   - update orders list cache
   - keep state consistent
5. On failure:
   - drawer remains open
   - show backend-safe error
```

---

## 24. Query Cache Synchronization

List and detail use different query keys.

Every mutation must synchronize both:

```text
['orders', businessId, ...]
['order', orderId]
```

Required for:

- confirm
- undo confirmation
- start preparing
- mark ready
- complete
- cancel
- verify payment
- reject payment
- settle cash

A Drawer reopened immediately after Kanban mutation must show fresh status and correct next action.

---

## 25. Optimistic Update Fix

Do not update an incomplete list cache key.

Prefer:

```text
queryClient.setQueriesData({ queryKey: ['orders', businessId] }, ...)
```

or authoritative invalidation/refetch.

If optimistic updates remain:

- update all matching list caches,
- rollback all affected caches on error,
- synchronize detail cache too.

---

## 26. Confirmation Requirements

| Action | Confirmation |
|---|---|
| New → Confirmed | Yes |
| Confirmed → Preparing | No |
| Preparing → Ready | No |
| Ready → Completed | Yes / context-aware |
| Undo Confirmation | Yes for persistent/manual undo |
| Cancel Order | Yes + reason |
| Verify Payment | Yes |
| Reject Payment | Yes + reason |

Do not slow every kitchen action with a modal.

---

## 27. Cancellation Policy

Cancellation is terminal.

Require cancellation reason.

Recommended reasons:

```text
Customer requested cancellation
Item unavailable
Duplicate order
Payment issue
Restaurant unable to fulfill
Other
```

Persist/audit:

```text
cancelled_at
cancelled_by
cancellation_reason
```

or equivalent event.

---

## 28. Paid Order Cancellation

If `payment_status = paid`, show:

```text
This order is already paid.

Cancelling the order does not automatically refund the customer.

[Back] [Cancel Order]
```

Do not imply refund automation unless it actually exists.

---

## 29. Payment Verification

For `verification_pending`, Drawer shows:

```text
Verify Payment
Reject Payment
```

Verify confirmation:

```text
Verify payment for Order #OP-1042?

Confirm only after matching the uploaded proof with the restaurant account.

[Back] [Verify Payment]
```

Reject requires reason.

---

## 30. Payment Audit Information

When available display:

```text
paymentReference
paymentVerifiedAt
paymentVerifiedBy
paymentRejectionReason
```

Example:

```text
Bank Transfer
Paid
Reference: ABC123
Verified at: 8:42 PM
Verified by: Manager
```

---

## 31. Receipt UI

Receipt proof UI only for payment methods where proof can exist:

```text
JazzCash
EasyPaisa
Bank Transfer
Manual Online
```

For dine-in Pay-at-Table, do not show `Receipt Attached: No Receipt`.

Use:

```text
Pay at Table
Payment Pending
[Mark Paid / Cash Collected]
```

---

## 32. Open Chat Action

Do not show internal WhatsApp/Inbox action just because a phone number exists.

Order detail should expose:

```text
conversationId
hasConversation
```

If conversation exists:

```text
Open Chat
```

If not, hide the internal-chat action or implement a real outbound flow separately.

---

## 33. Receipt Blob Privacy

When switching order/receipt:

- clear previous receipt URL immediately,
- revoke old object URL,
- show loading state,
- never flash previous order's receipt.

---

## 34. Role / Permission Policy

Recommended initial policy:

| Action | Owner | Manager | Operator |
|---|---:|---:|---:|
| View order | Yes | Yes | Yes |
| Confirm | Yes | Yes | Yes |
| Start Preparing | Yes | Yes | Yes |
| Mark Ready | Yes | Yes | Yes |
| Undo Confirmation | Yes | Yes | No |
| Mark Cash Paid | Yes | Yes | Explicit decision |
| Verify Online Payment | Yes | Yes | No by default |
| Reject Payment | Yes | Yes | No by default |
| Cancel unpaid order | Yes | Yes | Explicit decision |
| Cancel paid order | Yes | Yes | No by default |

Enforce backend-side, not frontend-only.

---

## 35. Recommended Explicit Backend Actions

Preferred endpoints:

```text
POST /api/v1/restaurant/orders/{id}/confirm
POST /api/v1/restaurant/orders/{id}/unconfirm
POST /api/v1/restaurant/orders/{id}/start-preparing
POST /api/v1/restaurant/orders/{id}/mark-ready
POST /api/v1/restaurant/orders/{id}/complete
POST /api/v1/restaurant/orders/{id}/cancel

POST /api/v1/restaurant/orders/{id}/verify-payment
POST /api/v1/restaurant/orders/{id}/reject-payment
POST /api/v1/restaurant/orders/{id}/settle-cash
```

Existing generic status endpoint must remain available during this implementation unless **all** of its existing callers are migrated and regression-tested in the same change. New Owner/Kitchen UI must use the explicit command endpoints.

Do not globally tighten or remove the legacy generic status contract merely to make the new UI sequential. The reviewed baseline contains older callers/tests that rely on the generic transition path being more permissive. Sequential workflow enforcement belongs in the new explicit command/action service first. Any later deprecation of the generic endpoint is a separate compatibility migration.

For cancellation specifically, the new Owner/Kitchen flow must use the explicit `/cancel` action with a required reason. Do not silently break an unidentified legacy caller of generic `PATCH .../status`; audit/migrate those callers before making the legacy route stricter.

All explicit command endpoints must delegate to one canonical backend transition/action service rather than copying side-effect logic into every controller method.

That service must preserve existing completion/status side effects exactly once, including where applicable:

```text
completed_at
CustomerMetricsService recalculation
customer WhatsApp/status notification
CommercialOrderBillingJob dispatch after committed completion
audit/history event creation
```

Retries/no-op commands must not duplicate notifications, billing entries, metrics side effects or terminal timestamps.

---

## 36. Explicit Transition Rules

### Confirm

Allowed:

```text
new → confirmed
pending → confirmed
```

Blocked for:

```text
awaiting_receipt
verification_pending
rejected
```

### Unconfirm

Allowed:

```text
confirmed → new
```

only when:

```text
preparation not started
current status exactly confirmed
actor authorized
reason recorded
```

### Start Preparing

```text
confirmed → preparing
```

No skip.

### Mark Ready

```text
preparing → ready
```

No skip.

### Complete

```text
ready → completed
```

Dine-in cash/cod additionally requires:

```text
payment_status = paid
```

### Cancel

Terminal:

```text
active state → cancelled
```

Requires reason.

Paid cancellation gets refund warning.

---

## 37. Sequential Workflow

Normal Owner/Kitchen command APIs must not use permissive forward skipping such as:

```text
new → ready
```

Target normal sequence:

```text
new/pending → confirmed
confirmed → preparing
preparing → ready
ready → completed
```

This strict sequence is mandatory for the new explicit command APIs and all newly-updated Owner/Kitchen surfaces. It does not authorize a breaking rewrite of the legacy generic status endpoint in this phase.

---

## 38. Kitchen Integration Boundary

Future Kitchen columns:

```text
New
To Prepare
Preparing
Ready
```

Mapping:

```text
New = new/pending + payment-safe
To Prepare = confirmed
Preparing = preparing
Ready = ready and not kitchen-handed-off
```

Payment-held orders do not appear.

---

## 39. Owner Dashboard Remains Master Control

Do not remove `New`, `Confirmed`, `Preparing`, `Ready` from Owner Orders board when KDS is introduced.

Kitchen becomes primary production surface.

Owner Dashboard remains:

```text
master operational view
payment view
fallback control
exception handling
```

Both operate the same canonical order.

---

## 40. Kitchen Handoff Is Not Completion

Future KDS must not use `completed` to mean food left kitchen.

For dine-in:

```text
Ready
→ waiter takes food
→ Kitchen Handoff
```

Order can remain:

```text
status = ready
payment_status = pending
```

until table settlement.

Future event/fields:

```text
kitchen_handed_off_at
kitchen_handed_off_by
```

---

## 41. Order Status History

Recommended table:

```text
restaurant_order_status_events
```

Fields:

```text
id
business_id
order_id
from_status
to_status
action
actor_id
actor_type
reason
metadata
created_at
```

Supports:

- undo audit
- cancellation audit
- prep-time analytics
- confirmation time
- ready time
- future kitchen metrics

---

## 42. Locked Drawer Information Architecture

### Header

```text
Order #OP-1042
Dine-In • Table 07
Preparing
QR Menu • 8 min ago
```

### Customer

```text
Name
Phone
Open Chat only if real conversation exists
```

### Items

Show:

```text
Quantity
Item
Variant
Add-ons
Deal components
Special instructions
```

Special instructions must be prominent:

```text
⚠ NO ONION
```

### Payment

Dine-in:

```text
Pay at Table
Pending
[Mark Paid]
```

Online:

```text
EasyPaisa
Verification Pending
Receipt
Reference
[Verify] [Reject]
```

Paid:

```text
Paid
Verified at
Verified by
```

### Totals

```text
Subtotal
Delivery fee only when relevant
Discount
Grand Total
```

### Operational Timeline

When status history exists:

```text
Placed       8:31 PM
Confirmed    8:32 PM
Preparing    8:35 PM
Ready        —
Completed    —
```

### Footer

Show one valid primary operational action, plus secondary exception actions and cancellation where allowed.

Never show an action the backend is guaranteed to reject.

---

## 43. Shared Frontend Action Policy

Create a shared policy module/hook.

Conceptual interface:

```ts
getOrderActions(order, userContext)
```

Returns:

```ts
{
  primaryAction,
  secondaryActions,
  canAdvance,
  blockedReason,
  requiresConfirmation,
  displayStatusLabel,
  paymentDisplayLabel
}
```

Kanban, Drawer and Kitchen consume this same policy.

Do not maintain independent `nextStatusMap` objects.

---

## 44. Required Frontend Tests

Minimum:

1. New → Confirm drag shows confirmation.
2. Cancelling modal keeps order in New.
3. Confirming calls confirm action.
4. Confirmation updates Kanban and Drawer caches.
5. Reopen Drawer immediately after drag → Confirmed.
6. Confirmed Drawer shows Start Preparing.
7. Confirmed order exposes Undo Confirmation where allowed.
8. Undo only succeeds while Confirmed.
9. Undo fails once Preparing.
10. Rejected payment cannot advance.
11. Cancelled verification order routes to Cancelled.
12. Awaiting Receipt cannot advance.
13. Verification Pending shows Verify/Reject.
14. Dine-in Ready unpaid cannot complete.
15. Cash settlement unlocks dine-in completion.
16. Dine-in payment label is Pay at Table.
17. Dine-in completed label is not Delivered.
18. Pickup completed label is Collected.
19. API failure keeps Drawer open.
20. API error is visible.
21. Kanban and Drawer stay synchronized.
22. Pending status behaves like New.
23. Payment `pending` is not used as order-status wording.
24. Paid cancellation warning appears.
25. Cancellation reason required.
26. Open Chat only with actual conversation.

Tests must exercise actual shared policy/components rather than duplicate hardcoded arrays.

---

## 45. Required Backend Tests

Minimum:

1. `new → confirmed` works.
2. `pending → confirmed` works if retained.
3. unverified manual-online confirm blocked.
4. rejected payment confirm blocked.
5. `confirmed → new` undo works under valid conditions.
6. undo records actor + reason.
7. `preparing → new` blocked.
8. `ready → new` blocked.
9. `confirmed → preparing` works.
10. `preparing → ready` works.
11. explicit command API does not allow normal `new → ready`.
12. dine-in unpaid `ready → completed` blocked.
13. dine-in paid `ready → completed` works.
14. cancelled remains terminal.
15. cancellation reason persisted/audited.
16. paid cancellation does not silently mutate payment.
17. role policy enforced.
18. tenant isolation preserved.
19. duplicate/idempotent actions safe.
20. no duplicate customer notifications on no-op retries.
21. completion side effects are emitted once only: `completed_at`, metrics, notification and commercial billing dispatch.
22. legacy generic status endpoint remains compatible for existing audited callers while explicit command endpoints enforce the new sequential workflow.
23. Table QR auto-confirm still creates `confirmed` directly when enabled; the human confirmation modal is not applied to order creation.
24. Table QR validation/token rotation behavior remains unchanged.
25. default storefront QR URL continues to resolve correctly.
26. active + verified custom-domain QR URL continues to resolve and place/track the correct tenant order.
27. inactive/unverified/foreign custom domain remains rejected.
28. delivery, pickup and WhatsApp-sourced order lifecycle regression coverage remains green.

---

## 46. Manual QA

### Accidental confirmation

```text
1. Open New order.
2. Drag New → Confirmed.
3. Confirmation appears.
4. Keep in New → no backend change.
5. Drag again.
6. Confirm Order.
7. Order becomes Confirmed.
8. Reopen Drawer immediately.
9. Drawer shows Confirmed + Start Preparing.
10. Use Undo.
11. Order returns to New.
12. Audit event exists.
```

### Kitchen beats Undo

```text
1. Confirm order.
2. Kitchen moves Confirmed → Preparing.
3. Manager presses Undo.
4. Backend rejects.
5. Order remains Preparing.
6. Clear error shown.
```

### Dine-in Ready unpaid

```text
1. Create Table QR order.
2. Move to Ready.
3. payment_status = pending.
4. Drawer shows Pay at Table.
5. Complete blocked.
6. Mark Paid / Cash Collected.
7. payment_status = paid.
8. Complete becomes available.
```

### Payment rejected

```text
1. Manual-online order.
2. Receipt uploaded.
3. Reject payment.
4. Cannot drag/advance.
5. Drawer shows no fulfillment advancement.
6. Backend rejects advancement.
```

### Cancel verification order

```text
1. payment_status = verification_pending.
2. Cancel with reason.
3. Order appears in Cancelled.
4. It no longer appears in Payment Verification.
```

---

## 47. Definition of Done

```text
✓ Kanban and Drawer use one shared action policy.
✓ Kitchen can reuse the same policy.
✓ New → Confirmed requires confirmation.
✓ Confirmed → New only through controlled Undo.
✓ Backward drag disabled.
✓ Undo blocked once preparation begins.
✓ Reversals audited.
✓ Drawer and Kanban caches synchronized.
✓ Drawer never shows stale lifecycle buttons.
✓ Mutation failure keeps Drawer open and shows error.
✓ Rejected payment cannot advance.
✓ Cancelled orders route to Cancelled regardless of payment.
✓ Dine-in Ready unpaid cannot complete.
✓ Dine-in uses Pay at Table wording.
✓ Order/payment badges are separate.
✓ Pending status handled consistently.
✓ Send to Kitchen renamed Start Preparing.
✓ Paid cancellation warns refund is not automatic.
✓ Cancellation reason required.
✓ Permissions explicit.
✓ Real drag → drawer sync tests exist.
✓ Explicit command APIs preserve completion/notification/metrics/commercial-billing side effects exactly once.
✓ Legacy generic status callers are not silently broken by the sequential workflow migration.
✓ Table QR auto-confirm remains functional.
✓ Table QR token validation/rotation contracts remain unchanged.
✓ Normal OrderPilot storefront-domain QR flow remains functional.
✓ Active verified custom-domain QR → menu → place order → secure tracking remains functional.
✓ Delivery/pickup/WhatsApp/QR flows do not regress.
```

---

## 48. Explicitly Not Allowed

```text
free backward Kanban dragging
Ready → Preparing drag
Preparing → Confirmed drag
Confirmed → New drag
Completed → active-state resurrection
frontend-only payment gating
frontend-only authorization
duplicate Kitchen order records
separate Kitchen status source of truth
silent mutation failures
automatic refund assumptions
breaking/removing the legacy generic status endpoint without auditing all callers
rewriting Table QR token security as part of the Orders workflow task
rewriting custom-domain provisioning/resolution as part of the Orders workflow task
duplicating completion side effects across new command controllers
```

---

## 49. Final Locked Product Contract

> **Forward progression is the normal workflow. Backward movement is an explicit, controlled, audited exception.**

> **For dine-in Pay at Table, service/handoff may happen at `ready`, but `completed` requires `payment_status = paid`.**

> **Table QR, tracking security and custom-domain routing are protected platform contracts and must remain regression-safe.**

Normal:

```text
New
→ Confirmed
→ Preparing
→ Ready
→ Completed
```

Protected confirmation:

```text
New → Confirmed
requires explicit confirmation.
```

Accidental confirmation recovery:

```text
Confirmed → New
only through Undo Confirmation
only before preparation starts
with backend validation and audit.
```

Payment and fulfillment remain separate.

Kanban, Drawer and Kitchen must always agree on:

```text
current status
valid next action
payment gate
fulfillment context
permissions
```

This workflow is now **LOCKED** for implementation.

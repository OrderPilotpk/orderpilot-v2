# OrderPilot — Dedicated Kitchen Display (KDS) + Orders Operations Hardening
## Implementation Contract / Architecture Lock / Agent Execution Plan

**Project:** OrderPilot  
**Repository:** `OrderPilotpk/orderpilot-v2`  
**Source branch:** `develop`  
**Feature branch:** `feat/kds-order-operations-flow`  
**Staging KDS route:** `https://staging.orderpilot.pk/kds`  
**Production KDS route later:** `https://app.orderpilot.pk/kds`

---

# 1. Purpose

This document is the implementation contract for:

1. Cleaning up the Orders Management operational Kanban.
2. Separating payment-attention states from the order lifecycle.
3. Correcting fulfillment semantics around `ready`.
4. Creating a secure standalone Kitchen Display System (KDS).
5. Adding secure Kitchen Station pairing and revocation.
6. Preserving compatibility with a future rider/dispatch system.
7. Hardening order state transitions so UI, backend, notifications, and future delivery workflows agree.

This is not a redesign of the full restaurant platform.

The agent must execute this work **phase by phase**, with tests and stop gates after each phase.

---

# 2. Non-Negotiable Guardrails

These rules apply to every phase.

## 2.1 Git safety

Start from the latest remote `develop`.

Required first commands:

```bash
git status
git branch --show-current
git fetch origin
git rev-parse origin/develop
```

Create a new branch:

```text
feat/kds-order-operations-flow
```

Do not implement this work directly on `develop`.

Never use:

```bash
git reset --hard
git clean
git checkout -- .
git restore .
git push --force
```

Do not destroy, overwrite, or silently discard user work.

Do not merge into `develop` unless explicitly instructed.

---

## 2.2 Anti-loop rules

For any single failing issue:

- Maximum 3 materially similar attempts.
- After the third failed attempt:
  - stop,
  - preserve the worktree,
  - report the failure,
  - report what was tried,
  - report the current diff and test state.

Do not keep modifying code indefinitely.

---

## 2.3 Anti-hallucination rules

Before importing, calling, or editing any:

- function,
- service,
- class,
- route,
- model,
- hook,
- component,
- type,
- config,
- helper,

verify that it actually exists and inspect its real API.

Do not invent filenames, schemas, routes, permissions, exports, or conventions.

Current repository code is the source of truth.

If the implementation conflicts with this document because the repository contains a material architectural constraint, stop and report the conflict instead of silently inventing a workaround.

---

## 2.4 Scope control

Do not:

- add unrelated features,
- refactor unrelated modules,
- redesign the full dashboard,
- introduce a second order system,
- create a second kitchen-order table,
- build rider functionality,
- add station-routing complexity,
- add unnecessary dependencies,
- claim polling is realtime.

No new dependency without explicit approval.

Prefer the smallest correct architecture over broad rewrites.

---

# 3. Verified Existing Foundation

The current repository already contains useful Kitchen and Orders infrastructure.

Existing relevant frontend modules include:

```text
frontend/src/features/orders/OrdersPage.tsx
frontend/src/features/orders/OrdersKanban.tsx
frontend/src/features/orders/OrdersTable.tsx
frontend/src/features/kitchen/KitchenPage.tsx
frontend/src/features/kitchen/KitchenOrderCard.tsx
frontend/src/features/kitchen/KitchenTicketDrawer.tsx
frontend/src/features/kitchen/kitchenOrderPolicy.ts
```

Existing backend foundation includes:

```text
RestaurantOrder
RestaurantOrderItem
RestaurantKitchenController
RestaurantOrderController
RestaurantOrderActionService
RestaurantOrderStateMachine
CurrentBusinessResolver
RestaurantRbacService
```

The existing Kitchen API already uses a least-privilege DTO and excludes customer PII and financial totals.

Existing Kitchen polling is near-live polling, not realtime streaming.

Existing order lifecycle actions already include:

```text
confirm
startPreparing
markReady
complete
cancel
```

The implementation must reuse the canonical order domain instead of duplicating it.

---

# 4. Core Architecture Lock

The following concepts must remain separate.

## 4.1 Order lifecycle

```text
new
→ confirmed
→ preparing
→ ready
→ completed

cancelled is terminal and may occur from allowed active states.
```

## 4.2 Payment state

Payment state is not an order lifecycle stage.

Examples:

```text
pending
awaiting_receipt
verification_pending
paid
rejected
```

## 4.3 Fulfillment type

Fulfillment is separate from order status.

```text
dine_in
pickup
delivery
```

## 4.4 Source

Source is separate from both order status and fulfillment.

Examples:

```text
whatsapp
web
qr_menu
manual
```

## 4.5 Future rider lifecycle

Future rider/dispatch states must be modeled separately from kitchen preparation.

Do not implement rider states now.

Future direction:

```text
RestaurantOrder
    |
    +-- preparation/order lifecycle
    |
    +-- future DeliveryAssignment / DeliveryTask
            unassigned
            assigned
            accepted
            picked_up
            en_route
            delivered
            failed/cancelled
```

Do not cram future rider states into the existing primary order status.

---

# 5. Orders Management — Final Product Contract

## 5.1 Board columns

The Orders Management Board must represent the active order lifecycle.

Final board columns:

```text
NEW
CONFIRMED
PREPARING
READY
COMPLETED
```

`Cancelled` must not be a permanent Kanban lane.

Completed remains visible because staff may need to verify recently completed operational work.

Cancelled belongs in history/table filtering.

---

## 5.2 Column meaning

### New

Backend:

```text
status = new
```

Meaning:

> Order exists but the restaurant has not yet accepted/confirmed it.

Primary action:

```text
Confirm
```

---

### Confirmed

Backend:

```text
status = confirmed
```

Meaning:

> Restaurant has accepted the order and it is queued for preparation.

UI may continue using `Confirmed`.

Do not rename backend status.

---

### Preparing

Backend:

```text
status = preparing
```

Meaning:

> Kitchen preparation is actively in progress.

---

### Ready

Backend:

```text
status = ready
```

Meaning:

> Food preparation is complete and the order is waiting for fulfillment.

Critical semantic rule:

```text
READY != SERVED
READY != PICKED UP
READY != HANDED TO RIDER
READY != OUT FOR DELIVERY
READY != DELIVERED
```

---

### Completed

Backend:

```text
status = completed
```

Meaning:

> The actual fulfillment flow has been completed according to the fulfillment type.

---

# 6. Orders Management — Payment Attention

The current design must not treat payment-review states as order lifecycle columns.

Remove payment-specific lanes from the primary Kanban:

```text
Awaiting Receipt
Payment Verification
```

Replace them with a compact `Needs Attention` area above the board.

Example:

```text
Needs Attention

[ Awaiting Receipt  3 ]   [ Verify Payment  2 ]
```

These counters/actions represent payment attention, not order progression.

Clicking them may filter or surface the affected orders using existing data patterns.

Do not create a second payment state machine.

---

# 7. Orders Management — Filters

## 7.1 Board mode

Use compact filters:

```text
Search
Source
Type
```

Do not add a redundant Status dropdown to the Board because Board columns already represent status.

---

## 7.2 Table mode

Table mode must expose:

```text
Search
Source
Type
Status
```

Status options:

```text
All
New
Confirmed
Preparing
Ready
Completed
Cancelled
```

This is where cancelled orders are intentionally surfaced.

---

# 8. Orders Management — Fulfillment Semantics

The same `ready` status has different operational meaning based on fulfillment type.

## 8.1 Dine-In

```text
READY
→ waiter/front-of-house serves
→ settlement if required
→ COMPLETED
```

`Ready` means:

> Food is ready for service.

It does not mean served.

---

## 8.2 Pickup

```text
READY
→ front counter hands order to customer
→ COMPLETED
```

`Ready` means:

> Ready for customer pickup.

It does not mean already collected.

---

## 8.3 Delivery — current system

```text
READY
→ dispatch/front-of-house handles delivery handoff
→ completion according to current supported operational flow
```

`Ready` means:

> Food/order is ready and waiting for dispatch.

It does not mean rider pickup.

---

## 8.4 Delivery — future rider system

Future flow:

```text
READY
→ waiting for rider
→ rider assigned
→ rider accepted
→ picked up
→ en route
→ delivered
→ COMPLETED
```

Do not implement this rider workflow in this feature.

This document only locks the boundary so current KDS work does not conflict with it later.

---

# 9. Mandatory Customer Notification Correction

The current delivery `ready` notification must not claim that the order has already been handed to a rider.

Correct semantic requirements:

## Delivery + Ready

Message meaning:

> The order is ready and waiting for dispatch.

Do not say:

```text
handed to rider
out for delivery
on the way
```

unless an actual future rider workflow confirms that state.

---

## Pickup + Ready

Message meaning:

> The order is ready for pickup.

---

## Dine-In + Ready

Message meaning:

> The order is ready for service.

Do not say it has already been served.

---

# 10. Canonical State Machine Hardening

The actual service methods currently enforce strict sequential transitions.

The canonical transition definition must agree with those rules.

Target conceptual transition rules:

```text
pending -> new / confirmed as required by existing legacy/payment behavior
new -> confirmed | cancelled
confirmed -> preparing | cancelled
preparing -> ready | cancelled
ready -> completed | cancelled
completed -> none
cancelled -> none
```

The final implementation must preserve any legitimate existing `pending` payment semantics, but must remove accidental generic skipping such as:

```text
new -> ready
new -> completed
confirmed -> completed
```

unless a verified existing flow explicitly requires it.

Do not change transition behavior blindly.

Before modifying `RestaurantOrderStateMachine`, search all usages of:

```text
transitions()
canTransition()
assertCanTransition()
assertCanAdvanceStatus()
```

and verify regressions.

---

# 11. Dedicated KDS — Product Goal

Create a standalone Kitchen Display System at:

```text
/staging target: https://staging.orderpilot.pk/kds
/production later: https://app.orderpilot.pk/kds
```

The KDS must not be a hidden fullscreen version of the owner dashboard.

It must use a separate Kitchen Station identity/session.

---

# 12. Dedicated KDS — Final Kitchen Flow

Dedicated KDS has only three lanes:

```text
TO PREPARE
→ PREPARING
→ READY
```

Backend mapping:

```text
confirmed -> To Prepare
preparing -> Preparing
ready -> Ready
```

Dedicated KDS must not contain a `New` lane.

Order confirmation belongs to front-of-house / Orders Management.

---

# 13. Kitchen Responsibility Boundary

Kitchen responsibility starts after restaurant acceptance.

Kitchen responsibility ends at `Ready`.

Dedicated KDS is allowed to:

```text
read kitchen-safe tickets
start preparing
mark ready
```

Dedicated KDS is not allowed to:

```text
confirm orders
unconfirm orders
cancel orders
complete orders
settle cash
verify payment
reject payment
upload/view payment proof
serve dine-in orders
mark pickup collected
mark handed to rider
assign riders
view customers
view WhatsApp chats
view billing
view analytics
manage menu/settings
switch business manually
```

---

# 14. Ready Handoff Ownership

Once Kitchen marks an order `Ready`, another operational surface owns fulfillment.

## Dine-In

```text
Kitchen: Ready
→ Waiter / front-of-house: Served
```

## Pickup

```text
Kitchen: Ready
→ Counter / front-of-house: Given to customer
```

## Delivery

Current:

```text
Kitchen: Ready
→ Dispatch/front-of-house handles delivery handoff
```

Future:

```text
Kitchen: Ready
→ Rider system handles pickup and delivery
```

Kitchen must not infer external handoff.

---

# 15. Existing `kitchen_handed_off_at`

Do not delete or casually repurpose the existing handoff field.

Its intended operational meaning should be:

> The prepared order physically left the kitchen preparation responsibility.

It must not mean:

```text
delivered to customer
rider delivered
order completed
```

Future rider-specific timestamps belong to the rider/delivery domain.

Examples for future architecture:

```text
rider_assigned_at
rider_accepted_at
picked_up_at
delivered_at
```

These are not part of this implementation.

---

# 16. Secure Kitchen Station Architecture

## 16.1 Owner flow

```text
Owner / Manager Dashboard
→ Settings
→ Kitchen Displays
→ Add Kitchen Display
→ Name station
→ Generate temporary pairing code
```

Example station:

```text
Main Kitchen
```

---

## 16.2 Kitchen device flow

```text
Open /kds
→ enter one-time pairing code
→ backend validates code
→ secure Kitchen Station session issued
→ standalone KDS opens
```

After successful pairing, page reload should not require the owner password.

---

# 17. Kitchen Station Persistence

Add the smallest repository-consistent persistence model.

Conceptual fields:

```text
id UUID
business_id
name
pairing_code_digest nullable
pairing_expires_at nullable
credential_hash nullable
credential_expires_at nullable if expiration is used
paired_at nullable
last_seen_at nullable
revoked_at nullable
created_by nullable
timestamps
```

Follow current project naming, UUID, migration, model, relationship, and cast conventions.

Do not create fields that are not needed.

---

# 18. Pairing Security

Pairing code requirements:

- server-generated,
- cryptographically secure,
- short-lived,
- one-time use,
- user-enterable,
- avoid visually ambiguous characters where practical.

Recommended:

```text
8-character unambiguous code
5-minute expiry
```

Do not store the raw pairing code.

Because a human-enterable code has limited entropy, use an appropriate keyed digest/HMAC or equivalent server-side protected comparison pattern rather than storing a plain fast hash that makes offline guessing trivial.

Do not add a new crypto dependency unless necessary.

Never log the raw code.

---

# 19. Kitchen Station Credential Security

After pairing:

- generate a high-entropy station credential,
- minimum security equivalent to 256 random bits,
- store only its hash/digest,
- never store raw credential,
- never return it in JSON,
- never put it in URL,
- never put it in localStorage,
- never reuse the owner `orderpilot_token`.

Use a dedicated cookie such as:

```text
orderpilot_kds_token
```

Required properties on staging/production:

```text
HttpOnly
Secure
SameSite=Lax or stricter compatible setting
Path scoped appropriately
```

The exact expiration policy should be explicit and tested.

---

# 20. KDS Authentication Middleware

Create dedicated KDS station authentication.

Conceptual middleware:

```text
AuthenticateKitchenStation
```

It must:

1. Read only the KDS station credential.
2. Hash/digest it.
3. Find the active, non-revoked station.
4. Reject expired station credential if expiry is used.
5. Resolve the Business from the station record.
6. Reject inactive/suspended/unapproved business.
7. Attach trusted station/business context to the request.
8. Update `last_seen_at` cheaply.

Critical tenant rule:

```text
KDS business identity comes from the station credential.
```

Never trust these for KDS tenant selection:

```text
X-Business-Id
X-Workspace-Id
business_id query parameter
frontend-provided business IDs
```

A station paired to Business A must never access Business B.

Do not create a fake `User`.

Do not grant a KDS station owner/manager/operator Sanctum permissions.

---

# 21. KDS `last_seen_at`

KDS polling will occur frequently.

Do not write `last_seen_at` on every 3-second poll.

Use a throttled write approach, for example only when the stored timestamp is older than approximately 60 seconds.

Avoid database write amplification.

---

# 22. KDS Management APIs

Owner/Manager only.

Required operations:

```text
GET kitchen-stations
POST kitchen-stations
POST kitchen-stations/{station}/pairing-code
POST kitchen-stations/{station}/revoke
```

Exact route nesting must follow repository conventions.

Rules:

### Create

- business-scoped,
- station name required,
- no cross-business access.

### Generate pairing code

- invalidate previous unused code,
- generate fresh one-time code,
- short expiry,
- return plaintext only once,
- raw code never stored.

### Revoke

- invalidate active station credential immediately,
- invalidate any unused pairing code,
- next KDS API request must fail.

Never expose existing raw station credentials to owner/manager.

---

# 23. Public Pairing Endpoint

Add tightly throttled endpoint.

Concept:

```text
POST /api/v1/kds/pair
```

Input:

```json
{
  "pairingCode": "..."
}
```

Behavior:

1. normalize safely,
2. validate active non-expired code,
3. ensure station/business is valid,
4. enforce one-time use,
5. issue fresh KDS station credential,
6. store only credential hash,
7. clear pairing code after successful use,
8. set the dedicated HttpOnly KDS cookie,
9. update `paired_at`.

Failed pairing response must be generic.

Do not reveal whether a station/business/code exists.

Apply brute-force rate limiting.

---

# 24. KDS Session Endpoint

Add:

```text
GET /api/v1/kds/session
```

Return only safe metadata.

Example conceptual response:

```text
station:
  id
  name
  active state

business:
  id
  name
```

Do not expose:

```text
owner email
owner phone
billing
payments
API keys
financial totals
customer data
WhatsApp configuration
provider credentials
```

---

# 25. KDS Order APIs

Create KDS-specific endpoints protected by KDS middleware only.

Required:

```text
GET /api/v1/kds/orders
POST /api/v1/kds/orders/{id}/start-preparing
POST /api/v1/kds/orders/{id}/mark-ready
```

Do not let station credentials call generic owner/dashboard order endpoints.

---

# 26. KDS Ticket DTO

Reuse/refactor the existing least-privilege Kitchen DTO rather than introducing duplicate transformation logic.

KDS tickets may expose:

```text
id
order number
status
fulfillment type
table number
source
placed/created time
safe order note
items
item names
quantities
variants
add-ons
deal components
special instructions
```

KDS must not expose:

```text
customer phone
customer email
full delivery address
payment method
payment status
payment proof
subtotal
delivery fee
discount
total
commercial billing
conversation/chat data
customer history
```

---

# 27. KDS Visibility Rules

Dedicated KDS should show only:

```text
confirmed
preparing
ready
```

Do not show:

```text
new
pending
completed
cancelled
```

Existing payment-hold restrictions must remain respected.

Do not allow an unverified manual-online order to advance into kitchen preparation.

---

# 28. KDS Transition Logic

Do not duplicate the state machine.

KDS actions must reuse canonical order domain logic.

Required transitions:

```text
confirmed -> preparing
preparing -> ready
```

Forbidden examples:

```text
confirmed -> ready
new -> preparing
new -> ready
ready -> completed through KDS
```

Server remains authoritative.

Frontend controls are not security boundaries.

---

# 29. KDS Audit Attribution

Current user-driven status events identify a User actor.

KDS is not a User.

Do not make KDS transitions look anonymous or indistinguishable from generic system actions.

Use the smallest repository-compatible audit extension so Kitchen Station actions can be identified as:

```text
actor_type = kitchen_station
```

and include safe station identity in metadata, such as:

```text
station_id
station_name
```

Keep `actor_id` nullable if the existing schema expects a User foreign key.

Do not weaken user RBAC.

Do not overload a fake user account for stations.

---

# 30. Standalone `/kds` Frontend Shell

The KDS route must not render inside the normal dashboard `AppShell`.

Standalone KDS must not show:

```text
dashboard sidebar
owner account menu
customers
inbox
billing
analytics
settings
menu editing
commercial billing
superadmin navigation
```

Top bar may include only useful operational data:

```text
OrderPilot Kitchen
Business Name
Station Name
Connection state
Last sync
Fullscreen control
```

---

# 31. KDS Pairing UI

Unpaired `/kds` should show a minimal pairing experience.

Example:

```text
OrderPilot Kitchen

Connect this Kitchen Display

Pairing Code
[ _ _ _ _ _ _ _ _ ]

[ Connect ]
```

Requirements:

- large touch-friendly input,
- clear error state,
- no leak of business existence,
- no owner-login dependency,
- no unnecessary onboarding screens.

---

# 32. KDS Board UI/UX

Final KDS board:

```text
TO PREPARE
PREPARING
READY
```

The UI should be optimized for kitchen use, not desktop administration.

Requirements:

- large order number,
- large readable item text,
- strong quantity emphasis,
- visible fulfillment context,
- table number prominent for Dine-In,
- Pickup/Delivery prominent,
- source badge secondary,
- variants visible,
- add-ons visible,
- deal components visible,
- special instructions highlighted,
- age/timer visible,
- lane counts visible,
- large touch targets,
- minimal visual noise,
- no customer PII,
- no financial values.

---

# 33. KDS Actions

## To Prepare

Show:

```text
Start Preparing
```

Action:

```text
confirmed -> preparing
```

---

## Preparing

Show:

```text
Mark Ready
```

Action:

```text
preparing -> ready
```

---

## Ready

No preparation action.

Show passive fulfillment state based on type:

```text
Dine-In:
Waiting for service

Pickup:
Waiting for pickup

Delivery:
Waiting for dispatch
```

Do not expose:

```text
Served
Picked Up
Handed to Rider
Complete
```

on dedicated KDS.

---

# 34. KDS New-Ticket Alert

KDS should draw attention to genuinely new confirmed kitchen tickets.

Use the existing polling architecture unless repository evidence supports another current mechanism.

Requirements:

- visible-tab polling,
- refresh when page becomes visible,
- visual highlight for a newly arrived confirmed ticket,
- optional sound for a genuinely new ticket,
- no sound on every poll,
- no repeated sound for an already-known ticket,
- mute/sound preference,
- no fake "realtime" wording.

Do not add WebSockets only for this feature.

---

# 35. Connection Health

KDS must clearly show freshness.

Healthy example:

```text
Connected • Last sync 2s ago
```

Failure example:

```text
Offline / reconnecting
Last successful sync: 1m ago
```

Do not silently show stale data as if current.

---

# 36. Responsive Requirements

Primary target:

- desktop kitchen monitor,
- 1080p display,
- tablet/touchscreen.

Also provide usable smaller-screen fallback.

Do not create a separate mobile architecture.

Use responsive layout.

Requirements:

- no horizontal page overflow caused by shell,
- cards remain readable,
- controls remain touchable,
- columns may adapt/wrap/scroll appropriately,
- pairing screen must work well on tablet/mobile.

---

# 37. Dashboard — Kitchen Displays Management UI

Add a simple owner/manager settings surface.

Example:

```text
Kitchen Displays

Main Kitchen
Connected
Last active: 2 min ago
[ Revoke ]

[ + Add Kitchen Display ]
```

V1 capabilities:

```text
create station
station name
generate pairing code
show pairing expiry
show paired/unpaired/revoked state
show last active
revoke station
re-pair station
```

Do not build:

```text
multi-station item routing
printer routing
station-specific menu section routing
grill/dessert routing
complex kitchen topology
```

unless separately approved later.

---

# 38. Existing Dashboard Kitchen Screen

Do not delete the current authenticated dashboard `/kitchen` feature.

Owner/manager/operator may continue using the existing dashboard Kitchen screen according to current permissions.

Dedicated `/kds` is a separate operational surface for a physical kitchen device.

However:

- dedicated KDS uses the new preparation-only 3-lane contract,
- dashboard Kitchen behavior must not accidentally weaken KDS security,
- any future cleanup of dashboard Kitchen handoff semantics must preserve current user workflows unless explicitly approved.

---

# 39. Testing Requirements

Testing must be focused first, then regression-based.

Do not run huge unrelated suites unless a shared foundational change requires it.

---

## 39.1 Kitchen Station security tests

Must prove:

```text
owner can create station
manager can manage station if existing policy permits
operator cannot manage station
Business A station cannot access Business B
raw pairing code is not stored
raw station credential is not stored
expired pairing code rejected
pairing code is one-time use
invalid pairing failure is generic
revoke immediately invalidates KDS access
KDS tenant cannot be overridden with X-Business-Id
KDS tenant cannot be overridden with query business_id
KDS session exposes only safe metadata
```

---

## 39.2 KDS order security tests

Must prove:

```text
KDS does not return customer PII
KDS does not return financial/payment fields
KDS does not show new/pending orders
confirmed order appears in To Prepare
preparing order appears in Preparing
ready order appears in Ready
completed/cancelled do not appear
confirmed -> preparing succeeds
preparing -> ready succeeds
confirmed -> ready is rejected
new -> preparing is rejected
KDS cannot complete
KDS cannot cancel
KDS cannot verify/reject payment
KDS cannot settle cash
KDS cannot use generic dashboard endpoints
cross-business order mutation is blocked
```

---

## 39.3 Audit tests

Must prove Kitchen Station actions are distinguishable in order status history.

Expected semantic attribution:

```text
actor_type = kitchen_station
```

with safe station metadata.

---

## 39.4 Notification tests

Must prove:

```text
Delivery Ready does not claim rider pickup/out-for-delivery.
Pickup Ready says ready for pickup.
Dine-In Ready says ready for service.
```

---

## 39.5 Orders Board tests

Must cover:

```text
Board has:
New
Confirmed
Preparing
Ready
Completed

Board does not have:
Awaiting Receipt lane
Payment Verification lane
Cancelled lane

Payment attention counters still surface held orders.

Table Status filter includes Cancelled.
Source filtering still works.
Fulfillment filtering still works.
Search behavior remains intact.
Drag/drop keeps strict sequential order transitions.
```

---

## 39.6 Existing regressions

Run relevant tests for:

```text
RestaurantKitchenController
RestaurantOrderActionService
RestaurantOrderStateMachine
RestaurantTableOrdering
Dine-In payment settlement
Web Storefront orders
QR Menu orders
WhatsApp orders
Commercial account restrictions if completion behavior is touched
Tracking security if notification/tracking response code is touched
```

---

# 40. Phase Execution Plan

The agent must execute one phase at a time.

A phase is not complete until its tests and diff checks are green.

---

# Phase 0 — Baseline and Branch

Goals:

1. Fetch remote.
2. Confirm latest `origin/develop`.
3. Confirm worktree state.
4. Create:

```text
feat/kds-order-operations-flow
```

5. Record base SHA.
6. Run focused existing Orders/Kitchen baseline tests.

Do not change behavior in Phase 0.

### Phase 0 stop report

Report:

```text
branch
base SHA
git status
baseline tests
existing relevant failures
```

Stop if baseline is unexpectedly red.

---

# Phase 1 — KDS Backend Security Foundation

Implement:

- KitchenStation migration/model,
- relationships,
- owner/manager management APIs,
- one-time pairing code,
- secure KDS cookie,
- KDS auth middleware,
- KDS session endpoint,
- KDS-safe list endpoint,
- start-preparing KDS endpoint,
- mark-ready KDS endpoint,
- strict tenant resolution,
- revocation,
- throttled last-seen,
- audit attribution.

Do not build final KDS UI yet.

Do not modify Orders Board yet.

### Phase 1 validation

Run focused backend tests and relevant Kitchen regressions.

Also run:

```bash
php -l <each touched PHP file>
git diff --check
```

### Phase 1 stop report

Report:

```text
exact migration/model shape
credential design
pairing design
cookie settings
middleware tenant resolution
management endpoints
KDS endpoints
audit attribution
files changed
tests/assertions
regressions
git diff --check
git status
factual gaps
```

Do not continue if security tests are red.

---

# Phase 2 — Order Semantics and Notification Hardening

Implement:

1. Correct `ready` notification wording.
2. Audit/harden canonical state-machine transition definitions.
3. Preserve legitimate payment and pending behavior.
4. Ensure sequential transitions remain authoritative.

Do not build rider functionality.

### Phase 2 required proof

Verify:

```text
new cannot skip to ready
new cannot skip to completed
confirmed cannot skip to completed
confirmed -> preparing works
preparing -> ready works
ready -> completed works subject to existing payment gates
```

Run affected backend tests.

Stop and report.

---

# Phase 3 — Orders Management Board Cleanup

Implement the final board contract:

```text
New
Confirmed
Preparing
Ready
Completed
```

Remove permanent board lanes:

```text
Awaiting Receipt
Payment Verification
Cancelled
```

Add/retain `Needs Attention` area for payment attention.

Board filters:

```text
Search
Source
Type
```

Table filters:

```text
Search
Source
Type
Status
```

Status:

```text
All
New
Confirmed
Preparing
Ready
Completed
Cancelled
```

Preserve existing source/type presentation and current modern Orders UX.

No broad redesign.

### Phase 3 validation

Focused frontend tests:

- lane set,
- payment attention behavior,
- drag/drop transition behavior,
- filtering,
- table cancelled filter,
- responsive rendering where tests exist.

Then:

```bash
frontend build
git diff --check
```

Stop and report.

---

# Phase 4 — Standalone `/kds` Frontend

Implement:

```text
/kds
```

outside normal dashboard shell.

Add:

- station session bootstrap,
- pairing state,
- pairing form,
- standalone shell,
- 3-lane KDS,
- Start Preparing,
- Mark Ready,
- Ready passive states,
- connection health,
- last-sync indicator,
- polling,
- page visibility refresh,
- new-ticket visual highlight,
- safe sound handling,
- fullscreen affordance,
- responsive UI.

Reuse existing Kitchen card/ticket presentation logic where practical.

Do not duplicate domain rules.

Do not expose owner/dashboard APIs through KDS frontend.

### Phase 4 validation

Test:

```text
unpaired state
pairing success
invalid pair
revoked session
confirmed/preparing/ready rendering
safe DTO assumptions
start preparing
mark ready
no complete/cancel/payment controls
polling visibility behavior
new-ticket sound does not repeat
responsive route rendering
```

Run frontend build and diff check.

Stop and report.

---

# Phase 5 — Dashboard Kitchen Displays Management UI

Add owner/manager Settings UI for:

```text
list stations
create station
generate pairing code
show expiry
show connection/last active
revoke
re-pair
```

Operator must not receive management controls.

Keep UX simple.

Do not add QR generation dependency unless already available and verified.

V1 pairing code is sufficient.

### Phase 5 validation

Focused frontend and backend authorization tests.

Build + diff check.

Stop and report.

---

# Phase 6 — Integrated Security and Regression Pass

Run targeted integrated regressions covering:

```text
tenant isolation
RBAC
KDS isolation
Dine-In
Pickup
Delivery
Web
QR Menu
WhatsApp
manual order flow
payment holds
payment verification
cash settlement
order completion
notification semantics
Orders Kanban
Kitchen dashboard
Dedicated KDS
```

Verify no owner/dashboard session is required for a paired KDS device.

Verify KDS session cannot access dashboard APIs.

Verify owner revoke cuts off access.

Do not hide failing tests.

Stop and report full results.

---

# Phase 7 — Commit / Push / Staging Verification

Only after all previous phases are green and user approves.

Use atomic commits by logical phase.

Example commit structure:

```text
feat(kds): add secure kitchen station pairing
fix(orders): harden ready and transition semantics
refactor(orders): simplify operational kanban lanes
feat(kds): add standalone kitchen display
feat(settings): manage kitchen display stations
test(kds): cover station security and operations
```

Do not squash automatically unless asked.

Push feature branch.

Do not merge to `develop` without explicit approval.

After approved merge/deploy, verify:

```text
https://staging.orderpilot.pk/kds
```

Smoke test:

```text
owner creates station
pairing code works once
KDS survives reload
KDS shows only confirmed/preparing/ready
Start Preparing works
Mark Ready works
Ready notification wording is correct
KDS cannot complete/cancel/payment
Business isolation holds
owner revoke disconnects device
Orders board shows five lifecycle lanes
Cancelled visible in Table via Status filter
payment attention visible outside lifecycle lanes
```

---

# 41. UI/UX Acceptance Criteria

## Orders Board

```text
[ ] clean 5-column operational lifecycle
[ ] New
[ ] Confirmed
[ ] Preparing
[ ] Ready
[ ] Completed
[ ] no Cancelled lane
[ ] payment holds moved to Needs Attention
[ ] Source and Type remain filters
[ ] board remains readable at desktop width
[ ] mobile behavior remains usable
```

## Table

```text
[ ] Status dropdown exists
[ ] Cancelled is accessible
[ ] Completed is accessible
[ ] Source filter works
[ ] Type filter works
[ ] Search works
```

## KDS

```text
[ ] dedicated standalone route
[ ] no dashboard chrome
[ ] no owner navigation
[ ] To Prepare
[ ] Preparing
[ ] Ready
[ ] no New lane
[ ] no Complete action
[ ] no Cancel action
[ ] no payment action
[ ] no handoff action
[ ] large readable cards
[ ] special instructions visually prominent
[ ] touch-friendly actions
[ ] station/business clearly identified
[ ] connection freshness visible
[ ] stale/offline state visible
[ ] responsive on monitor/tablet
```

---

# 42. Security Acceptance Criteria

All must be true before merge approval:

```text
[ ] KDS does not reuse owner session
[ ] KDS has separate credential
[ ] raw pairing code not stored
[ ] raw station credential not stored
[ ] station token never placed in URL
[ ] station token never placed in localStorage
[ ] KDS uses HttpOnly secure cookie in deployed environments
[ ] pairing is one-time
[ ] pairing expires
[ ] pairing is throttled
[ ] station is business-bound
[ ] X-Business-Id cannot switch KDS tenant
[ ] revoked station immediately loses access
[ ] KDS cannot access customer PII
[ ] KDS cannot access financial data
[ ] KDS cannot call owner-only operations
[ ] cross-business order access blocked
[ ] station actions have auditable attribution
```

---

# 43. Functional Acceptance Criteria

```text
[ ] canonical RestaurantOrder remains source of truth
[ ] no duplicate kitchen order table
[ ] payment state remains independent
[ ] source remains independent
[ ] fulfillment remains independent
[ ] Ready does not imply rider pickup
[ ] Ready does not imply Dine-In served
[ ] Ready does not imply Pickup collected
[ ] delivery Ready notification is semantically correct
[ ] pickup Ready notification is semantically correct
[ ] dine-in Ready notification is semantically correct
[ ] strict sequential transitions enforced server-side
[ ] future rider architecture remains possible without rewriting Kitchen
```

---

# 44. Definition of Done

The work is complete only when:

1. Feature branch is isolated and based on the intended `develop` SHA.
2. All phases are implemented and validated.
3. Orders Management uses:

```text
New | Confirmed | Preparing | Ready | Completed
```

4. Cancelled is available from Table status filtering.
5. Payment attention is separate from lifecycle lanes.
6. `/kds` is standalone and securely paired.
7. KDS only supports:

```text
confirmed -> preparing -> ready
```

8. KDS exposes no sensitive customer/payment/financial data.
9. KDS cannot use owner/dashboard privileges.
10. Revocation works.
11. Ready notifications are correct.
12. State-machine definitions and actual services agree.
13. Existing restaurant order flows remain green.
14. `git diff --check` passes.
15. Relevant frontend builds pass.
16. No unresolved factual gaps remain.
17. Merge has not occurred without explicit user approval.

---

# 45. Agent Reporting Format

After every phase, report in this exact structure:

```text
PHASE:
STATUS: PASS / BLOCKED / FAIL

BASE / HEAD:
- base SHA:
- current SHA:
- branch:

FILES CHANGED:
- ...

BEHAVIOR IMPLEMENTED:
- ...

SECURITY:
- ...

TESTS:
- command:
- result:
- assertions/counts:

BUILD/LINT:
- ...

DIFF CHECK:
- ...

REGRESSIONS:
- ...

DEVIATIONS FROM SPEC:
- none / details

FACTUAL GAPS:
- none / details

GIT STATUS:
- ...

NEXT RECOMMENDED PHASE:
- ...
```

Do not silently continue past a blocked phase.

---

# 46. Final Locked Decisions

These decisions are final for this feature unless the user explicitly changes them:

```text
1. New feature branch will be used.
2. Canonical RestaurantOrder is reused.
3. No duplicate KDS/order state system.
4. Orders Board = New / Confirmed / Preparing / Ready / Completed.
5. Cancelled is not a board lane.
6. Cancelled is available through Table Status filtering.
7. Payment attention is not an order lifecycle lane.
8. Dedicated KDS = To Prepare / Preparing / Ready.
9. Dedicated KDS does not confirm New orders.
10. Dedicated KDS ends at Ready.
11. Dedicated KDS does not serve/pickup/handoff/complete.
12. KDS uses a separate station credential.
13. Owner session is not reused by KDS.
14. Pairing code is temporary and one-time.
15. KDS credential is never exposed in URL/localStorage.
16. Kitchen Station determines tenant identity.
17. Ready notification must not claim rider handoff.
18. Rider workflow is future work.
19. Polling may remain near-live; do not call it realtime.
20. No new dependency without approval.
21. No broad unrelated refactor.
22. No merge to develop without explicit approval.
```

---

**End of implementation contract.**

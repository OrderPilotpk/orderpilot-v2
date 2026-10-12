# OrderPilot Dine-In QR Ordering — Locked Place Order Flow & Implementation Specification

**Status:** LOCKED — implementation handoff
**Scope:** Dine-in Table QR flow from QR scan through successful order placement and customer order tracking
**Repository:** `OrderPilotpk/orderpilot-v2`
**Baseline branch:** `develop`
**Baseline commit reviewed:** `aeb8781bcd01a09383fad24bf8b7625d0d6a5153`
**Decision date:** 2026-10-05
**Implementation handoff revision:** 2026-10-05 — Antigravity compatibility/regression guardrails integrated

---

## 1. Purpose

This document locks the first production version of OrderPilot's dine-in Table QR **Place Order** experience.

The objective is simple:

> A customer sitting at a restaurant table scans that table's QR code, browses the live menu, builds a cart, enters their name and WhatsApp number once, places a secure dine-in order, and then tracks that order from the same web experience.

This phase does **not** attempt to solve the full table-service lifecycle. Features such as **Call Waiter, Add More after order, Change/Cancel Request, Request Bill, table session recovery, consolidated table bill, and final online table settlement** are intentionally deferred to the next Table Session phase.

The implementation must build on the existing `develop` architecture rather than replacing working Table QR infrastructure.

---

# 2. Locked Product Decision

The locked V1 flow is:

```text
Customer sits at Table 07
        ↓
Scans Table 07 QR
        ↓
OrderPilot validates restaurant + table + secure table token
        ↓
Dine-In menu opens
        ↓
Customer browses menu
        ↓
Selects item / variant / add-ons / deal
        ↓
Adds items to cart
        ↓
Reviews cart
        ↓
Checkout
        ↓
Name + WhatsApp number
        ↓
Payment = Cash / Pay at Table
        ↓
Final review
        ↓
Place Order
        ↓
Backend revalidates table, menu, availability and prices
        ↓
Creates canonical dine-in order
        ↓
Restaurant dashboard receives order
        ↓
Customer lands on live order tracking
        ↓
Pending/Confirmed → Preparing → Ready
        ↓
Food may be served / handed off
        ↓
Mark Paid / Cash Collected
        ↓
Completed
```

This is the canonical V1 behavior.

---

## 2.1 Cross-document lifecycle precedence and protected platform contracts

This specification must be implemented together with `ORDERPILOT_ORDERS_DRAWER_KANBAN_STATUS_POLICY_LOCKED_ANTIGRAVITY_READY.md`.

For any conflict about restaurant order lifecycle, transition permissions, or dine-in completion, the Orders Workflow specification is authoritative. The locked dine-in completion sequence is:

```text
Confirmed
→ Preparing
→ Ready
→ food may be served / handed off
→ Mark Paid / Cash Collected
→ payment_status = paid
→ Completed
```

An unpaid dine-in order may be physically served while it is `ready`, but its canonical `RestaurantOrder.status` must **not** become `completed` until payment has been marked paid.

The reviewed `develop` baseline already has a backend `DINE_IN_PAYMENT_REQUIRED` guard and regression coverage for this rule. Preserve it.

The following existing platform contracts are protected and must not be redesigned as part of this task:

```text
Table QR HMAC validation
Table token versioning / rotation
StorefrontTenantResolver host-to-tenant resolution
StorefrontUrlResolver canonical URL + QR URL generation
StorefrontDomainProvisioningService lifecycle
active/verified primary custom-domain routing
custom-domain CORS isolation
public tracking-token security
checkout idempotency
server-authoritative pricing
```

A generated Table QR must continue to work on both the OrderPilot subdomain and an active + verified primary custom storefront domain.

---

# 3. Non-Negotiable Decisions

## 3.1 QR identifies the table

Each configured table keeps its own secure QR URL.

The table number must come from the validated QR context and must **not** be manually selectable or editable by the customer.

Example:

```text
https://abc-restaurant.orderpilot.pk/?table=07&table_token=<secure-token>
```

The existing HMAC table-token architecture must be retained.

## 3.2 No login or signup before ordering

A dine-in customer must be able to scan, browse, customize, and add to cart without creating an account.

Identity is requested only at checkout.

## 3.3 Name and WhatsApp number are required at checkout

The locked fields are:

```text
Name
WhatsApp Number
```

The current backend already requires both fields for Table QR orders. This behavior must remain.

Phone normalization and validation remain server-authoritative.

The customer must not repeatedly enter these fields while browsing the menu.

## 3.4 Dine-in V1 uses Pay at Table only

The locked payment option is:

> **Cash / Pay at Table**

Do **not** add receipt upload or manual bank-transfer payment to the initial dine-in order placement flow.

Reason:

- the customer is physically present,
- the table bill can change during the visit,
- the customer may add more items later,
- upfront receipt payment creates unnecessary partial-payment/refund complexity,
- staff can settle the final dine-in payment at the table/counter.

Current `develop` already enforces this server-side. Preserve that rule.

The V1 order is created with:

```text
payment_method = cod
payment_status = pending
```

For dine-in UI, the customer-facing label should be **Pay at Table**, not "Cash on Delivery".

## 3.5 Order state and payment state remain separate

Food lifecycle:

```text
new
→ confirmed
→ preparing
→ ready
→ completed
```

Payment lifecycle:

```text
pending
→ paid
```

These remain separate state domains, but dine-in V1 has a locked completion gate:

```text
ready + payment pending
→ food may be served / handed off
→ canonical order remains ready
→ staff marks Pay at Table payment collected
→ payment_status = paid
→ ready → completed
```

Do not automatically equate “served” with `completed`, and do not automatically equate every non-dine-in `completed` order with `paid`. For dine-in Pay at Table specifically, however, the current backend rule must remain: unpaid `ready → completed` is rejected.

## 3.6 Restaurant data is authoritative

The client must never be trusted for item availability, deal availability, variant ownership, add-on ownership, item price, deal price, table validity, commercial intake permission, restaurant identity, or final order total.

The existing backend re-pricing and validation path must remain authoritative.

If catalog/pricing changed after the customer opened the menu, return the existing `CART_CHANGED` behavior and require the customer to review the refreshed cart before resubmitting.

## 3.7 Duplicate order protection is mandatory

A customer double-tapping `Place Order`, retrying after a network interruption, or the browser retrying a request must not create duplicate orders.

Keep the existing checkout idempotency behavior.

The same checkout attempt must resolve to the same canonical order.

---

# 4. Current `develop` Baseline — Preserve

The reviewed `develop` branch already provides the following required foundations.

## 4.1 Public storefront routes

Existing routes:

```text
GET  /api/v1/storefront/resolve
GET  /api/v1/storefront/{slug}/menu
GET  /api/v1/storefront/{slug}/table/validate
POST /api/v1/storefront/{slug}/orders
GET  /api/v1/storefront/orders/{orderId}/status
```

Do not create duplicate parallel APIs for V1.

## 4.2 Table ordering administration

Existing tenant routes:

```text
GET  /api/v1/table-ordering/settings
PUT  /api/v1/table-ordering/settings

GET  /api/v1/table-ordering/domain
PUT  /api/v1/table-ordering/domain
POST /api/v1/table-ordering/domain/verify

POST /api/v1/table-ordering/tables/{tableNumber}/rotate-token
```

Existing behavior includes restaurant-level `table_ordering` settings, configured table identifiers, per-table token versions, secure Table QR URL generation, owner/manager credential management, operator credential redaction, and optional restaurant custom storefront domain.

These behaviors are not to be redesigned in this task.

## 4.3 Existing order representation

`restaurant_orders` already contains the fields needed for V1:

```text
business_id
order_number
customer_id
status
fulfillment_type
table_number
subtotal
delivery_fee
discount
total
payment_method
payment_status
source
idempotency_key
tracking_token_hash
encrypted_tracking_token
notes
placed_at
completed_at
```

Existing migration already provides:

```text
restaurant_orders.table_number
```

No new database table is required for the locked Place Order V1.

## 4.4 Existing canonical dine-in order values

The current `StorefrontController::placeOrder()` already creates Table QR orders with the intended canonical semantics:

```text
fulfillment_type = dine_in
source = qr_menu
table_number = validated QR table
delivery_fee = 0
discount = 0
payment_method = cod
payment_status = pending
```

Preserve these values.

## 4.5 Existing secure tracking

The existing flow issues a dedicated public order tracking token and stores only its hash plus an encrypted recoverable copy server-side.

Public status access is protected by the tracking token.

Do not make public tracking available by order UUID alone.

---

# 5. Customer UX — Exact Locked Flow

## Step 1 — Scan QR

Customer scans the QR attached to the physical table.

The web app must immediately enter a validation state:

```text
Verifying table...
```

The app calls the existing table validation endpoint.

### Success

The app receives:

```text
valid = true
table = 07
```

and activates dine-in mode.

### Failure

Ordering must not continue.

Permanent invalid state:

```text
Invalid table QR
This table QR is no longer active.
Please ask restaurant staff for assistance.
```

Temporary/network failure:

```text
Unable to verify table QR
[Try Again]
```

Do not silently fall back to normal web ordering.

---

# 6. Menu Experience

After successful QR validation, the customer enters the restaurant's public storefront.

A persistent but compact context banner should show:

```text
DINE-IN • TABLE 07
```

Requirements:

- Table number must always remain visible enough to reassure the customer.
- The customer must not be allowed to edit the table.
- Dine-in does not show delivery/pickup selection.
- Delivery address is not requested.
- Delivery fee is not used.
- Menu comes from the canonical storefront API.
- Unavailable items/deals are not orderable.
- Variants must be selected when required.
- Add-ons remain explicit customer choices.
- Special instructions remain supported per item.

The menu experience should remain fast and familiar. Do not place customer identity fields on the menu page.

---

# 7. Cart Experience

Customer can review selected items, change quantities, remove items, review variants, review add-ons, review item notes, and see subtotal/final total.

## Dine-in pricing presentation

Do not show:

```text
Delivery Fee: Rs. 0
```

as if this were a delivery checkout.

Preferred presentation:

```text
Subtotal     Rs. X
Dine-In      Included
--------------------
Total        Rs. X
```

Or omit the fee row entirely.

The actual backend value remains:

```text
delivery_fee = 0
```

Preferred CTA:

```text
Continue to Checkout
```

---

# 8. Checkout Experience

The checkout page must clearly identify the order context.

Header:

```text
Dine-In Order
Table 07
```

Customer details:

```text
Name *
WhatsApp Number *
```

Recommended phone copy:

```text
Used for your order updates and customer record.
```

Do not request delivery address, delivery area, account signup, password, or payment screenshot.

---

# 9. Payment Section

The dine-in payment section contains exactly one V1 option:

```text
● Pay at Table

Pay the restaurant at your table or counter.
```

Internally this maps to:

```text
payment_method = cod
```

The generic storefront may continue to support other payment methods for non-dine-in modes, but dine-in must never expose or accidentally submit them.

## Defense in depth

Keep both controls:

Frontend:

```text
Dine-in UI exposes only Pay at Table.
```

Backend:

```text
If dine-in payment method != cod:
    reject with PAYMENT_METHOD_INVALID
```

Do not rely on frontend-only restrictions.

---

# 10. Final Review

Before submission, customer sees:

```text
ABC Restaurant
Dine-In • Table 07

Customer
Ebad
+92 300 1234567

Order
2 × Zinger Burger
1 × Fries
2 × Drinks

Special instructions
No onion

Total
Rs. 2,350

Payment
Pay at Table
```

Primary button:

```text
Place Order • Rs. 2,350
```

The button must disable while the request is in flight.

---

# 11. Submit Contract

The existing public `POST /storefront/{slug}/orders` contract remains the basis.

Conceptual payload:

```json
{
  "table_number": "07",
  "table_token": "<validated-table-token>",
  "customer_name": "Ebad",
  "customer_phone": "+923001234567",
  "payment_method": "cod",
  "items": [
    {
      "menu_item_id": "<uuid>",
      "quantity": 2,
      "variant_id": "<uuid-or-null>",
      "add_on_ids": [],
      "expected_unit_price": 750,
      "special_instructions": "No onion"
    }
  ],
  "idempotency_key": "<stable-checkout-attempt-key>"
}
```

`expected_unit_price` is only a stale-cart detection aid. It must never become the source of truth for charging.

---

# 12. Backend Order Creation Sequence

The backend implementation must execute this logical sequence.

```text
1. Validate request shape and limits
2. Resolve restaurant from authoritative storefront tenant
3. Confirm restaurant has Table Ordering entitlement
4. Confirm Table Ordering is enabled
5. Normalize and validate customer name/phone
6. Validate configured table identifier
7. Validate table HMAC/token/version
8. Enforce payment_method = cod
9. Lock business for the atomic intake transaction
10. Resolve idempotent retry if the order already exists
11. Check commercial intake permission for qr_menu
12. Load each item/deal from DB
13. Validate availability
14. Validate required variants
15. Validate add-ons belong to the item/business
16. Recalculate effective unit prices server-side
17. Compare expected price only for stale-cart detection
18. Calculate canonical subtotal
19. Resolve/create guest customer
20. Generate order number
21. Issue tracking credential
22. Create RestaurantOrder
23. Create immutable order item snapshots
24. Recalculate customer metrics
25. Commit transaction
26. Return public order + tracking token
```

Do not reorder the flow in a way that creates customers/orders before catalog validation succeeds.

---

# 13. Auto-Confirmation

Retain the existing restaurant setting:

```text
table_ordering.auto_confirm
```

### `auto_confirm = true`

New valid QR order starts as:

```text
confirmed
```

This is a **system creation rule**, not a human `New → Confirmed` action. Do not show or require the Owner/Kanban confirmation modal during creation when `auto_confirm = true`.

### `auto_confirm = false`

New valid QR order starts as:

```text
new
```

The customer tracking UI must correctly represent both.

Recommendation for most small restaurants:

```text
auto_confirm = true
```

But this remains a restaurant configuration, not a hardcoded product rule.

---

# 14. Restaurant Dashboard Behavior

The new order must enter the existing restaurant Orders system.

It must be distinguishable as:

```text
Fulfillment: Dine-In
Table: 07
Source: Table QR
Payment: Pay at Table
Payment Status: Pending
```

Order detail must show table number, customer, phone, items, variants, add-ons, special instructions, total, order state, and payment state.

Existing staff kitchen flow remains:

```text
Confirmed
→ Preparing
→ Ready
```

At `Ready`, the food may be served/handed off even if Pay at Table is still pending. The canonical order remains `ready` until payment is collected.

Staff cash settlement remains:

```text
Mark Paid / Cash Collected
```

After successful cash settlement:

```text
payment_status = paid
Ready → Completed
```

Only authorized restaurant staff may settle payment. Kitchen handoff itself must not mark the order paid or completed.

---

# 15. Customer Success / Tracking Screen

After successful placement, clear the submitted cart and navigate to the secured tracking URL.

The success screen must be dine-in specific.

Preferred top section:

```text
Order Received
Table 07

Order #ORD-XXXX
Your order has been sent to the restaurant.
```

Then show:

```text
Live Order Status

Confirmed
Preparing
Ready
Completed
```

## Dine-in copy rules

Do not show delivery-oriented content such as rider map, rider ETA, delivery route, delivery address, or "out for delivery".

For dine-in use:

```text
Confirmed
Restaurant accepted your order.

Preparing
Kitchen is preparing your food.

Ready
Your order is ready to be served.

Completed
Order completed.
```

## Current generic tracking component cleanup

`CustomerOrderTrackingPage` is shared with non-dine-in presentation and currently contains delivery/rider-oriented visual structures.

Implementation must conditionally render a true dine-in presentation when:

```text
orderData.tableNumber != null
OR validated dine-in context exists
```

Do not merely change labels while still displaying an irrelevant delivery map/rider card.

---

# 16. WhatsApp Status Updates

The backend already has dine-in-specific status messages.

Preserve dine-in wording using:

```text
Table {table_number}
Order #{order_number}
```

WhatsApp notifications are supporting communication, not the primary source of order truth.

The web tracking page and restaurant dashboard remain canonical operational surfaces.

Failure to send a WhatsApp notification must not corrupt or roll back a valid order-state transition.

---

# 17. Customer Record Rules

The customer supplied WhatsApp phone number is used to resolve/create the guest customer record.

Requirements:

- normalize phone on backend,
- do not trust client formatting,
- keep tenant isolation,
- do not create the customer until cart/catalog validation has passed,
- recalculate customer metrics only after successful order persistence.

The dine-in order should contribute to the restaurant's real customer history.

---

# 18. Error UX

## Invalid table

```text
This table QR is not valid.
Please ask restaurant staff for assistance.
```

## Restaurant/table ordering disabled

```text
Table ordering is currently unavailable.
Please place your order with restaurant staff.
```

## Missing name

```text
Enter your name.
```

## Invalid phone

```text
Enter a valid WhatsApp number.
```

## Cart changed

```text
One or more items changed since you opened the menu.
Please review your cart.
```

Refresh the canonical catalog and require explicit review.

## Order submission network failure

```text
We could not confirm whether your order was placed.
Retry safely.
```

The same checkout idempotency key must be reused for the same unchanged attempt.

Do not generate a new idempotency key simply because the network response was lost.

---

# 19. Security Requirements

## Table authorization

- HMAC/token bound to business + table + token version.
- Table must exist in restaurant's configured table list.
- Token rotation invalidates the appropriate previous credential.
- QR credentials remain visible only to permitted owner/manager roles.

## Public order limits

Retain request byte limit, maximum order lines, maximum quantity per line, maximum add-ons per line, and public rate limits.

## Tenant isolation

Every menu item, variant, add-on, deal and created order must be scoped to the authoritative storefront business.

Never accept a business ID from the public request.

## Tracking privacy

Public tracking requires the issued tracking credential.

Do not expose private customer details through the tracking response.

---

# 20. Frontend Implementation Map

Primary web storefront files:

```text
webui/src/App.tsx
webui/src/features/storefront/customer-menu-page.tsx
webui/src/features/storefront/customer-product-customization-dialog.tsx
webui/src/features/storefront/customer-deal-dialog.tsx
webui/src/features/storefront/customer-checkout-page.tsx
webui/src/features/storefront/customer-order-tracking-page.tsx
webui/src/lib/api.ts
webui/src/lib/checkoutAttempt.ts
webui/src/lib/orderTracking.ts
webui/src/lib/storefrontLimits.ts
```

## `App.tsx`

Preserve table query parsing, table validation, dine-in mode, cart, checkout-attempt idempotency, place-order call, and tracking-token navigation.

Improve:

- ensure dine-in mode never falls through to delivery/pickup assumptions,
- ensure `payment_method` is always `cod` for dine-in,
- keep table context through Menu → Checkout → Tracking,
- ensure submitted cart is cleared only after confirmed success/idempotent success.

## `customer-menu-page.tsx`

Dine-in mode must show Table context, hide/disable fulfillment switching, avoid delivery-specific copy, and retain canonical products/deals/customization.

## `customer-checkout-page.tsx`

Dine-in mode must:

- show Dine-In / Table header,
- require name + WhatsApp,
- hide delivery address,
- expose only Pay at Table,
- never render receipt upload,
- remove misleading "Delivery Fee Rs. 0",
- show correct total,
- use `Place Order • Rs. X` CTA,
- prevent accidental bank-transfer submission.

## `customer-order-tracking-page.tsx`

Add a first-class dine-in presentation.

For dine-in:

- no delivery map,
- no rider card,
- no rider iconography,
- no generic WhatsApp-confirmation button unless it has a real implemented action,
- show table,
- show order number,
- show order status,
- show ordered items,
- show total,
- show Pay at Table/payment state when available.

Generic delivery functionality for future/non-dine-in use must not regress.

---

# 21. Backend Implementation Map

Primary files:

```text
backend/app/Http/Controllers/Api/V1/StorefrontController.php
backend/app/Http/Controllers/Api/V1/RestaurantOrderController.php
backend/app/Domain/Restaurant/Services/RestaurantOrderService.php
backend/app/Domain/Restaurant/Services/RestaurantOrderStateMachine.php
backend/app/Models/RestaurantOrder.php
backend/app/Models/RestaurantOrderItem.php
backend/app/Services/TableOrderingAvailabilityService.php
backend/app/Services/BusinessPaymentMethodService.php
backend/app/Support/TableIdentifier.php
backend/app/Support/TableToken.php
backend/app/Support/OrderTrackingToken.php
backend/config/storefront.php
backend/routes/api.php
```

For this locked V1, prefer **hardening existing code over creating new services or schemas** unless a verified defect requires it.

The existing `StorefrontController::placeOrder()` already implements most canonical backend behavior.

Do not refactor purely for style during this feature.

---

# 22. Dashboard Implementation Map

Primary files:

```text
frontend/src/features/orders/OrdersPage.tsx
frontend/src/features/orders/OrdersKanban.tsx
frontend/src/features/orders/OrdersTable.tsx
frontend/src/features/orders/OrderDetailDrawer.tsx
frontend/src/hooks/useOrders.ts
```

Requirements:

- Dine-In is visually distinguishable from Delivery/Pickup.
- Table number is visible on order cards/table rows where space permits.
- Order detail shows Table context prominently.
- Payment label for `cod + dine_in` should read `Pay at Table` / `Cash at Table`, not delivery-specific COD language.
- Existing `Mark Paid / Cash Collected` action remains.
- Do not add a separate Dine-In order backend or duplicate order board.

---

# 23. Table Ordering Settings — Preserve

Existing restaurant Table Ordering settings remain the source of truth for:

```text
enabled
tables
require_customer_name
require_customer_phone
auto_confirm
token_versions
```

Important baseline reality:

Although the settings structure exposes `require_customer_name` and `require_customer_phone`, the current public place-order controller enforces both as required.

For this locked V1 that is acceptable and intentional.

If optional identity is ever desired later, it must be treated as a separate product decision and implemented consistently in both UI and backend. Do not silently make fields optional in this task.

---

# 24. Tests — Required

## Backend — extend `RestaurantTableOrderingTest`

Must verify at minimum:

1. valid Table QR validates,
2. wrong table/token fails,
3. disabled Table Ordering fails,
4. unavailable entitlement fails,
5. missing name fails,
6. missing phone fails,
7. invalid phone fails,
8. dine-in non-COD payment fails,
9. valid COD/Pay-at-Table order succeeds,
10. order stores `fulfillment_type = dine_in`,
11. order stores correct `table_number`,
12. order stores `source = qr_menu`,
13. delivery fee is zero,
14. payment status starts pending,
15. auto-confirm=true produces confirmed,
16. auto-confirm=false produces new,
17. stale price returns `CART_CHANGED`,
18. unavailable item returns safe cart-change behavior,
19. foreign-tenant item/variant/add-on cannot be ordered,
20. same idempotency key does not duplicate the order,
21. tracking without token fails,
22. tracking with correct token succeeds,
23. public tracking does not leak sensitive customer data,
24. cash settlement is allowed only for valid dine-in cash orders and correct roles,
25. completion and cash settlement remain distinct operations,
26. unpaid dine-in `ready → completed` returns `DINE_IN_PAYMENT_REQUIRED`,
27. after cash settlement, `ready → completed` succeeds,
28. repeated settlement/completion retries do not duplicate financial/notification side effects,
29. default OrderPilot-domain generated QR still validates and places the correct tenant order,
30. active + verified custom-domain generated QR still validates and places/tracks the correct tenant order,
31. inactive/unverified/foreign custom domains remain rejected,
32. custom-domain CORS remains scoped to active verified storefront domains only.

Also keep the existing `StorefrontCustomDomainLifecycleTest` and Table Ordering regression coverage green; do not replace those tests with weaker mocks.

## WebUI tests

**Current baseline infrastructure note:** the reviewed `webui/package.json` has build/lint scripts but no executable automated test script. Antigravity must not claim these tests passed unless it first adds a minimal runnable WebUI test harness (recommended: Vitest + jsdom + Testing Library, consistent with the repository frontend tooling) and wires the focused tests into CI or an equivalent repeatable command.

Add focused tests for:

- valid Table QR enters dine-in mode,
- invalid Table QR blocks menu ordering,
- Table banner renders correct table,
- fulfillment switch hidden/disabled in dine-in,
- checkout does not ask for delivery address,
- checkout renders only Pay at Table,
- receipt upload absent in dine-in,
- delivery fee copy absent in dine-in,
- name/phone validation works,
- place-order payload sends `cod`,
- same retry preserves idempotency key,
- cart-changed forces explicit review,
- success route receives tracking token,
- dine-in tracking hides rider/map UI,
- dine-in tracking displays correct Table number and statuses.

## Dashboard tests

Verify dine-in order renders Table number, payment label is appropriate, cash settlement action appears only when valid, unpaid dine-in completion remains blocked, and existing delivery/pickup presentation does not regress.

Also run the existing custom-domain dashboard/Settings tests so Table Ordering changes do not regress connect/verify/disconnect behavior or QR URL refresh after domain changes.

---

# 25. Manual Acceptance Script

## Scenario A — Happy path

```text
1. Configure Table 07.
2. Generate QR.
3. Scan QR from mobile.
4. Confirm Table 07 displayed.
5. Add variant item.
6. Add add-on.
7. Add special instruction.
8. Checkout.
9. Enter valid name + WhatsApp.
10. Confirm only Pay at Table is available.
11. Place order.
12. Confirm success screen.
13. Open restaurant dashboard.
14. Confirm same order appears as Dine-In / Table 07.
15. Move order Confirmed → Preparing → Ready.
16. Confirm tracking updates and customer sees Ready / ready-to-serve semantics.
17. Attempt Complete while payment is pending and confirm it is blocked.
18. Mark payment collected.
19. Confirm payment becomes Paid.
20. Complete the order.
21. Confirm tracking becomes Completed.
```

## Scenario B — Invalid QR

Rotate Table 07 token, then scan the old QR.

Expected:

```text
Ordering blocked.
No customer/order created.
```

## Scenario C — Price changes mid-cart

Customer opens menu and adds an item. Restaurant changes price/availability before checkout submission.

Expected:

```text
CART_CHANGED
Catalog refresh
Customer explicitly reviews new cart before resubmitting
No stale-price order
```

## Scenario D — Network retry

Submit order and simulate lost client response. Retry unchanged checkout.

Expected:

```text
one canonical order only
same order returned
```

## Scenario E — Custom-domain QR regression

```text
1. Confirm a restaurant works on its normal OrderPilot storefront subdomain.
2. Generate/validate a Table QR and place a test dine-in order.
3. Activate an existing verified primary custom storefront domain.
4. Regenerate/read the Table QR URL.
5. Confirm the canonical QR URL now uses the active custom domain.
6. Scan the custom-domain QR.
7. Confirm host resolves to the same restaurant, token validates, menu loads, order places once and secure tracking works.
8. Confirm another restaurant slug/tenant cannot be resolved through that custom domain.
```

Expected:

```text
No QR/token redesign.
No tenant leakage.
No custom-domain provisioning regression.
No fallback to the wrong production/staging hostname.
```

---

# 26. Definition of Done

This phase is complete only when all of the following are true:

```text
✓ Table QR validation is secure and working.
✓ Customer cannot change table identity.
✓ Menu/cart use real canonical catalog data.
✓ Name + WhatsApp are required once at checkout.
✓ Dine-in exposes Pay at Table only.
✓ No receipt upload appears in dine-in.
✓ No delivery-specific fields/copy appear in dine-in checkout.
✓ Server recalculates all pricing.
✓ Stale cart cannot be silently submitted.
✓ Duplicate submission cannot create duplicate order.
✓ Order persists as dine_in + qr_menu + table_number.
✓ Delivery fee is zero.
✓ Customer gets secure tracking.
✓ Dine-in tracking contains no rider/delivery-map UI.
✓ Dashboard clearly identifies Table orders.
✓ Order lifecycle and payment lifecycle remain separate.
✓ Food may be served at Ready while payment is pending without falsely completing the canonical order.
✓ Unpaid dine-in Ready → Completed is rejected.
✓ Staff can mark dine-in cash payment collected.
✓ Paid dine-in Ready → Completed succeeds.
✓ Table QR HMAC/token rotation contracts remain unchanged.
✓ Normal OrderPilot-domain Table QR still works.
✓ Active verified custom-domain Table QR → menu → place order → secure tracking still works.
✓ Custom-domain tenant isolation/CORS behavior remains intact.
✓ WebUI has an executable focused-test command; test success is not claimed from build/lint alone.
✓ Backend, WebUI and dashboard focused tests pass.
✓ Existing delivery/pickup/order flows do not regress.
```

---

# 27. Explicitly Deferred — Do Not Implement in This Phase

```text
Call Waiter
Waiter request queue
Add More Items after order
Supplemental table orders grouped into one visit
Change Order Request
Cancel Item Request
Kitchen approval for changes
Request Bill
Table session / visit entity
Session resume after browser closure
Multi-device table session
Consolidated table bill
Online payment at final bill
Dine-in payment screenshot upload
Partial payments
Split bill
Refund/adjustment workflow
Tips
Table occupancy
Waiter assignment
Kitchen Display System redesign
POS integration
Customer self-edit of a placed order
```

These belong to the future **Dine-In Table Session** phase.

Do not partially introduce them while implementing the locked Place Order flow.

---

# 28. Next Phase Boundary

Once this V1 is implemented and accepted, the next product specification should start **after** order placement:

```text
Placed Order
    ↓
Persistent Table Session
    ├── Add More Items
    ├── Call Waiter
    ├── Change / Cancel Request
    ├── Request Bill
    ├── Final Cash / Online Settlement
    └── Close Table
```

That phase will require a deliberate table-session data model and must not be improvised inside the existing individual-order model.

---

# 29. Agent Execution Rules

An implementation agent working from this document must:

1. Start from the reviewed `develop` baseline or rebase to latest `develop` and report any drift affecting this specification.
2. Read the existing Table Ordering tests and repository `MEMORY` architectural decisions before modifying code.
3. Preserve working Table QR security, idempotency, tenant isolation, canonical pricing and tracking-token behavior.
4. Treat `StorefrontTenantResolver`, `StorefrontUrlResolver`, `StorefrontDomainProvisioningService`, `TableToken`, custom-domain lifecycle and host/CORS isolation as protected platform contracts; modify them only if a narrowly-proven bug requires it, and then keep all existing regression tests green.
5. Implement the dine-in completion rule from the sibling Orders Workflow spec: unpaid `ready → completed` remains blocked; serve/handoff does not equal completion.
6. Preserve `table_ordering.auto_confirm`: system-created QR orders may start `confirmed` without a human confirmation modal.
7. Do not globally break/remove the legacy generic order-status endpoint just to enforce the new sequential Owner/Kitchen workflow. New UI should use explicit command endpoints from the Orders Workflow spec; legacy callers require audit/migration before stricter behavior.
8. Preserve existing completion side effects (including commercial billing dispatch, customer metrics and notifications) exactly once; do not duplicate that logic across new controllers.
9. Prefer incremental changes over rewrites.
10. Do not fabricate data.
11. Do not weaken authorization or public throttling.
12. Do not add online dine-in receipt payment in this phase.
13. Do not introduce Table Session features in this phase.
14. Add/adjust tests before declaring a requirement complete.
15. Because WebUI currently lacks a test script, add a runnable focused-test harness/command before claiming required WebUI tests pass.
16. Run focused backend tests, custom-domain/Table Ordering regressions, relevant frontend/WebUI tests, production builds, formatting/lint checks and `git diff --check`.
17. Report every changed file and every behavior change.
18. Update repository memory/decision documentation only after implementation matches the locked contract.

---

# 30. Final Locked Statement

For OrderPilot Dine-In V1, the product contract is:

> **Scan the table QR, browse the real restaurant menu, build the order, enter name and WhatsApp number, choose Pay at Table, place a server-validated dine-in order, and track it live.**

The table is identified by the QR.

The customer does not log in.

The customer does not upload a payment receipt.

Food may be served while the order is `ready`, but a Pay-at-Table dine-in order becomes `completed` only after staff marks payment paid.

Table QR security, canonical storefront URL resolution and active verified custom-domain routing remain existing protected contracts; this phase must not regress them.

The restaurant remains the source of truth for menu, prices, order status and payment settlement.

The order is securely attributable to:

```text
Restaurant
+ Table
+ Customer
+ Canonical items
+ Dine-In fulfillment
+ Table QR source
```

This flow is now **LOCKED** for implementation.

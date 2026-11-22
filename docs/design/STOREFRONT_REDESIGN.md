# Storefront redesign (webui pages), phase 3

The customer storefront (menu, item options, cart, checkout, tracking, message pages) rebuilt on the foundation tokens and primitives. Frontend only; no API contract, tenant, table or tracking-token logic changed.

## Plan and critique (before building)

The people using this are hungry customers on a phone, on a restaurant's own menu. The plan was: a restaurant header and a list that reads like a printed menu, one decision per screen, the order shown as a slip.

What was a default and what was a choice:

| Idea | Default or choice | Decision |
|---|---|---|
| Full-width image card per dish, 3-column grid | Default of every food template | Replaced by compact rows. A photo appears only when the dish has one. |
| Rounded cards for every block, soft shadows | Default | Flat sections separated by rules; one bordered box per category. No shadows except sheets. |
| Pill chips with counts, gradient active state | Default | Plain bordered chips; the active one uses the accent tint. |
| Green "Place Order" with a lot of decoration | Default | One accent button, the total on it, the reason it is blocked written next to it. |
| Status tracker with animated pulses | Default | A numbered stepper with a ring on the current step, plus one sentence ("Your order is being prepared."). No animation. |
| The slip (parchi) for the order | Choice, from the restaurant world | Used once, on the tracking page's Order Summary: ruled rows, a heavy line above the total, the order number at the top. |
| Bottom tab bar with Menu / Deals / Cart | Kept (customers know it), but the Cart tab now opens the cart on the same page | Flat bar, current tab marked by a top rule; the cart count is in the label. |

## What changed per page

| Page | Before (audit) | After |
|---|---|---|
| Menu | A 5,951 px column of full-width image cards, most with an empty picture block; a pill search; a floating header card | 2,629 px on a phone. Header (name, open or closed, address, phone, rating, delivery fee), sticky search and category chips, deals as compact tiles, dishes as rows with a 44 px add button. A search with no match explains itself and offers "Clear search". |
| Item options | The extras list was hidden on a phone, radios had no names, "Add" was disabled without a reason | A bottom sheet: the choices scroll, quantity and the live total sit on the Add button and stay visible. Required choice is marked; pressing Add without it scrolls to it and says what is missing. Every radio and checkbox has an accessible name (ChoiceGroup). |
| Cart | The phone Cart tab jumped straight to the checkout form, so the cart could not be edited | The Cart tab opens an editable cart on the menu page (steppers named after the dish, remove, note via checkout). "Proceed to Checkout" is a separate step and stays visible above the bottom bar. |
| Checkout | A tall form with "Delivery Details" even for pick-up, a disabled Place Order with no reason, errors only after touching a field | One column in grouped sections (Delivery or Pick-up, Your details, Payment, Order note) and a summary. Pick-up has no address field and no delivery text. Errors appear next to the field and as a summary at the button; the first problem takes focus. When the button must be disabled (empty cart, closed, address cannot be delivered to, below the minimum) the reason is written beside it. |
| Tracking | A card per concern, an animated "current status" pill, a WhatsApp Confirmation button that did nothing | One plain sentence about what is happening, a stepper, the order slip, a Call button. The dead WhatsApp button is no longer shown (the app passed a no-op handler). The title follows the status ("Preparing Your Order", "Order Ready"). |
| Not found / unavailable | An "Order Not Found" card in raw colours; customers saw "Resolving tenant" while loading | The restaurant's name, what happened, a way back and a Call button; the loading text says "Opening the menu". |
| Table hub | Hard-coded greens, ALL-CAPS micro-labels, 10 to 11 px text | Same tokens and sizes. Its logic was not touched (it cannot be exercised without table tokens), so it is tested only through the unchanged tests and by reading. |

Hard-coded colours in the pages: 371 hex literals before, **0** now (App.tsx, the five page files, the dialogs, dish-image). A test fails if one comes back, or an arbitrary radius or shadow. Intentionally kept: none in the pages; the only hex values left in the app are the defaults in `lib/theme.ts` and the token definitions in `index.css`.

## Evidence

Screenshots: `storefront-screenshots/` (README there); before images are `audit-screenshots/webui-*` (menu-home, item-customization, cart, checkout-*, order-tracking, store-*). Measured on 23 phone and 22 desktop screens with the same kind of probe as the audit:

| | Audit (webui, phone) | Now (phone) | Now (desktop) |
|---|---|---|---|
| Controls under 44 px | 59% (63 of 106) | 0% (0 of 379) | 0% (0 of 391) |
| Text under 14 px, per screen | 7 | 0.7 | 0.7 |
| Distinct corner radii on one screen (max) | 7 | 4 | 3 |
| Distinct shadows on one screen (max) | 6 | 2 | 2 |
| Distinct background colours on one screen (max) | 11 | 7 | 7 |
| Horizontal overflow | none reported | none | none |

The probes are written separately from the audit's, so small differences in how an element is counted are possible; the direction and size of the change are what to read.

Tests: 15 files, 193 tests (was 14 and 182). All 182 existing tests pass without any edit to them. New (`storefrontPages.test.tsx`, 11 tests): the phone cart is editable and does not open checkout; photoless dish rows have no picture block; an empty search offers a way back; pick-up has no delivery fields; Place Order is enabled for missing fields and the errors and summary say what is missing; disabled states give a reason; the item sheet has named groups, radios, checkboxes and actions and explains a missing size; tracking says what is next and offers a Call button; the pages use tokens only; a theme changes the variables and darkens a pale accent.

## The pick-up order 500

Read-only trace, not reproduced (the backend was not run):

- The webui sends for pick-up: `fulfillment_type: "pickup"`, `customer_name`, `customer_phone`, `payment_method: "cod"`, `items`, optional `notes` and `idempotency_key`, and no `delivery_address`. The backend `placeWebOrder` requires exactly `fulfillment_type`, `items`, `customer_name`, `customer_phone`, `payment_method` and makes `delivery_address` nullable, and it only reads `delivery_address` inside the `delivery` branches. A pick-up payload from this UI is valid; a validation problem would return 422, not 500.
- The backend already has a passing pick-up test (`StorefrontWebOrderingTest`).
- So the 500 is not explained by what the UI sends. Plausible causes are on the server side of that throwaway run: a missing `APP_KEY` makes `Crypt::encryptString` for the tracking token throw (the audit hit the same 500 until it set one), or a seed gap (opening hours, payment method setup). No webui change was needed and none was made.

## Remaining gaps

- The table hub (QR dine-in) was restyled, not redesigned, and not exercised in a browser.
- Restaurant hours are not shown on the menu header because the menu API does not send them. The store-unavailable page can show them only when the server provides them.
- The deal tile keeps a small placeholder box when the deal has no picture (an existing test requires a named image there).
- Themes with the Lora or DM Sans font need Google Fonts reachable; otherwise the page falls back to Public Sans.
- The WhatsApp confirmation button is not shown anywhere any more. If a real handler is wanted, pass `onWhatsAppConfirmation` again.
- Minimum-order and delivery-fee text on the menu header uses `deliveryFee` from the menu API; `minOrder` is shown at checkout only.

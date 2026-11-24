# Phase 1 quick wins (from the MenuThere study)

Seven small changes, all frontend or webui only: no backend, migration, API-contract or billing change. Built on the dashboard redesign branch (`design/dashboard-home-orders`, PR #126), so they depend on it. The tracking wording is on its own branch off `develop` (`feat/phase1-tracking-wording`) because it touches the storefront app.

| # | Change | Where | Notes |
| --- | --- | --- | --- |
| 1 | Get-live checklist | Home: `features/dashboard/goLive.ts`, `useGoLive.ts`, `GoLiveChecklist.tsx` | Four steps worked out from real data (menu has dishes, WhatsApp connected, first order, a table QR if dine-in is on). One "Next" step with a button, progress bar, "Hide this checklist" remembered per restaurant in the browser. Owners and managers only. Nothing is shown until the menu and orders have loaded. |
| 2 | Share store link | Home: `StoreLinkCard.tsx`, `storeLink.ts` | Uses the address the server already returns (`/table-ordering/domain`). Copy, send on WhatsApp (no number, the owner picks who), open. Shows nothing if the server has no usable address. |
| 3 | Next step on every order row | Orders list: `OrderAdvance.tsx`, `OrdersTable.tsx` | Same server actions and the same two confirmations (confirm a new order, finish an order) as the board. Payment holds show "Check payment" and open the order. Unpaid dine-in cash cannot be finished from here, as on the board. Phone: a full-width button under each chit. |
| 4 | Order progress line | Order sheet | Already existed (`OrderProgress`); nothing to build. Covered by an existing test. |
| 5 | Send update on WhatsApp | Order sheet: `orderMessages.ts`, `SendStatusButton` | Opens WhatsApp with the customer's number and a ready-made message by status and order type. The owner presses send. No tracking link: that link needs a secret only the customer has. |
| 6 | Tracking wording by order type | Storefront: `trackingCopy.ts`, tracking page, `App.tsx` | Delivery says delivered, pickup says collected, dine-in says served. Removes the hard-coded pickup steps in `App.tsx`. |
| 7 | Settings search | Settings: `settingsSearch.ts`, `SettingsPage.tsx` | Narrows the section list by name, hint and common words ("password", "hours", "logo"). |

## Verified
- tsc clean; vitest on the dashboard branch: the full suite passed except two tests that the change affected, both fixed (a test that looked for an empty field by value, and the phone rule that hides the section list); build passes. WebUI: tsc, eslint, 201 tests, all passing.
- Mocked-API browser pass at 390 and 1440 wide (Home, Orders list, confirm dialog, order sheet, Settings with search): no page errors, 0 controls under 44px on phone, no horizontal overflow. One clipped column on desktop found and fixed.

## Not verified
- No real backend, real phone, or screen reader. Staging check with real data is still to do: Home (checklist and store link for a new restaurant), Orders list buttons on real orders, Send update on a real order.
- The store link needs `/table-ordering/domain` to return `canonical_url` or `default_url` for the restaurant.

## Known gaps
- The checklist is on Home only, not in the sidebar.
- The orders list and the board each have their own copy of the confirm/finish dialogs; the board can adopt `useOrderAdvance` later.
- The settings search matches section names, hints and keywords, not every individual field inside a section.

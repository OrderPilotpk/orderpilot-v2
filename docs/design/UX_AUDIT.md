# OrderPilot UX audit (phase 1 of the redesign)

Branch `design/ux-audit` (from develop `18a3735`). Screenshots: `docs/design/audit-screenshots/`. Nothing in the product code was changed.

## How this was captured, and what it does not cover

- A throwaway database with synthetic content for one restaurant ("E2E Paid Kitchen": 3 categories, 14 items with variants and add-ons, 1 deal, orders in 6 statuses, 2 customers, 2 conversations). **No item has an image**, so every image slot shows its empty state; real menus with photos will look different (better in places, worse where photo sizes vary).
- Two apps: `webui` (the customer storefront, port 5198) and `frontend` (owner dashboard, port 5199), both driven by Playwright at **390x844 (phone)** and **1440x900 (desktop)**.
- Measured per screen: tap targets under 44px, text under 14px / 12px, uppercase text, cheap contrast checks (text colour against nearest opaque background), and how many distinct corner radii, shadows and colours appear. These numbers are rough. Contrast in particular is an estimate, not a WCAG audit.
- Customer order placement, tracking and the owner order board all worked end to end against the disposable backend (an `APP_KEY` missing in my temporary environment caused a 500 on first try; that was my setup, not a product defect).

**Not captured or not looked at closely (be aware of these gaps):**

| Gap | Why |
|---|---|
| Table-QR hub (`?table=&table_token=`) | Needs a table token I did not have. |
| `/order/:id/success` as a customer sees it | The page needs the browser's own saved order token; opened fresh it shows "Order not found". The order-received view after placing did render (on the tracking page) and is captured. |
| Phone order-detail drawer | The click was blocked (the alert panel covers it, and the order sits in a column off screen). Desktop order detail is captured. |
| Kitchen, Customers, Broadcast, Knowledge, KDS, Signup, Forgot password, Onboarding | Screenshots and metrics exist, but I did **not** inspect them visually. Their numbers are in the tables; I make no claims about their layout. |
| Dark mode, Urdu/RTL, slow networks, real photos, other verticals (salon, clinic, agency) | Out of scope for this pass. |

## Measured summary

| | webui phone | webui desktop | dashboard phone | dashboard desktop |
|---|---|---|---|---|
| Screens measured | 6 | 7 | 12 | 12 |
| Tap targets under 44px | 59% (63 of 106) | 72% | 46% (219 of 473) | 64% (306 of 475) |
| Text under 14px, per screen | 7 | 9 | 47 | 48 |
| Text under 12px, per screen | 2 | 2 | 18 | 20 |
| Distinct corner radii on one screen (max) | 7 | 7 | 7 | 8 |
| Distinct shadows on one screen (max) | 6 | 4 | 5 | 6 |
| Distinct background colours on one screen (max) | 11 | 12 | 24 | 26 |
| Low-contrast text blocks, per screen | 2 | 1 | 21 | 22 |
| Horizontal overflow | none | none | none | none |

Font family everywhere: Inter. The sidebar group labels ("Operations", "Restaurant Mode") measure 2.6:1 and 3.3:1 against their background. The densest screens for tiny text are Menu (100 on phone), Dashboard (75) and Settings (67).

## Screen by screen

Severity: **blocker** stops a task, **major** slows or misleads, **minor** polish.

### A. Customer storefront (webui)

| Screen | What the customer is trying to do | Problems | Severity |
|---|---|---|---|
| First load (`webui-*` before menu) | See the menu | A card says "Resolving tenant. Hostname: localhost. Matching the public store against the route contract." This is developer wording shown to a customer, and it shows for several seconds on a cold load. | major |
| Menu home, phone (`webui-menu-home-390`) | Find a dish and add it | Every dish is a full-width card with a large image slot, one per row: 14 items make a **5,951px scroll**. With no photo the slot is a grey box with a fork icon taking about 60% of each card. No descriptions in the list. Category chips are cut off with a small ">" button. Add buttons are 40x40. Phone number link is 20px high. | major |
| Menu home, desktop | Same | Three columns plus a sticky cart on the right, but the cart panel shows "Subtotal / Delivery / Tax" in three cramped columns, Tax always "Rs. 0", and a lot of empty space below it. The restaurant "E" logo is a green square. One big "Exclusive Deals" tile for a single deal. | minor |
| Search and category switch | Narrow the list | Works. Chip row scrolls sideways on phone with no visible end. Empty search state is a blank area (`webui-menu-search-empty`). | minor |
| Item customization dialog (`webui-item-customization-viewport-390`) | Choose size and extras | The dialog spends about 250px on an empty image, then the size options, then the extras heading, and the footer (quantity, price, Add to Cart) takes the bottom third. On a phone the extras list itself is **not visible without scrolling a tiny area**, so a customer can see "0 of 3 selected" and no choices. Radio inputs have **no accessible name** (screen readers read nothing). "Add to Cart" looks disabled (washed green) until a size is picked, with no hint why. | major |
| Cart (phone) | Review and change items | On phone the Cart tab opens the checkout form directly; there is no separate cart to adjust quantity or remove items from. On desktop the sticky cart has plus/minus/remove per line (fine). | major (phone) |
| Checkout form (`webui-checkout-*`) | Enter details, pay, place order | The **Place Order button is disabled with no explanation** until every required field is valid. Errors appear only after a field is touched. A phone number of "123" showed no message in my run. The delivery fee line reads "Enter delivery address", the total shows without it, then jumps by Rs. 150. Reassurance text: "Your order details are reviewed before confirmation", unclear what that means. | major |
| Order received / tracking (`webui-order-result-390`) | Know the order went through and follow it | A clear "Order received" header, order number, and a vertical progress list. But the **bottom Menu / Deals / Cart bar stays on the page** (it floats over the progress list in the capture), and "Cart" is meaningless after ordering. The "WhatsApp Confirmation" button has no explanation. | minor |
| Store unavailable (`webui-store-unavailable-390`) | Learn when to come back | "This restaurant is not taking online orders right now." No restaurant name, no opening hours, no phone number, no next-open time, no link back. A dead end. | major |
| Store not found, tracking with a wrong order id | Recover | Generic messages. Opening `/order/does-not-exist/track` made the **server return HTTP 500** (see bugs). | major |
| Table-QR hub | Order from a table | Not captured (see gaps). | n/a |

### B. Owner dashboard (frontend)

| Screen | What the owner is trying to do | Problems | Severity |
|---|---|---|---|
| **Every screen: "3 things need your action" panel** (`dash-dashboard-viewport-*`, `dash-order-detail-1440`, `dash-menu-item-edit-1440`) | Act on new orders without losing their place | A floating panel sits bottom right on desktop and covers **more than half of a phone screen**. It overlaps the KPI cards, the order board, the inbox conversation, the Save button in the Edit Menu Item dialog, the Confirm button of the order drawer, and chart cards. It also **intercepted my clicks** (phone order detail and customer detail could not be opened). It repeats actions that exist on each order card, in a different style. | **blocker** |
| Login (`dash-login-390`) | Sign in | Clean. Copy: "Log in to Workspace" (jargon), field labels in all caps. Wrong-password message exists. | minor |
| Overview (`dash-dashboard-*`) | See how the day is going | Four KPI cards with icon chips; "7 orders / New activity / vs yesterday", "PKR 0 / 0%". The "New activity" pill and "0% vs yesterday" add noise. Revenue is PKR 0 with 7 orders because only settled orders count, with no explanation on the card. The "Recent WhatsApp Activity" card is partly hidden by the alert panel. Phone shows a red "Offline" pill beside the bell. | major |
| Orders board (`dash-orders-*`) | Move orders through stages | Kanban columns need sideways scrolling; on desktop the Ready column is partly off screen, on phone only the first column is visible. Source/Type/View filters plus Active/Completed chips and a Board/Table switch fill the top. The primary action buttons are navy ("Confirm") while the alert panel's "Confirm" is green: **the same action in two colours**. | major |
| Order detail drawer (`dash-order-detail-1440`) | Review items and act | Good information (customer, address, payment). The alert panel covers items, totals and the primary action. Small caps section labels ("PAYMENT DETAILS", "ORDER ITEMS"). | major (because of the panel) |
| Menu catalog (`dash-menu-*`) | Edit prices and availability | Six header actions (Manage Deals, Manage Categories, Manage Add-ons, Import CSV, Upload Flyer, Add Menu Item) in three different colours (amber, mint, outline, green). On phone the item names break one word per line and the table keeps seven columns. 100 text blocks under 14px on phone. | major |
| Edit menu item (`dash-menu-item-edit-1440`) | Change a dish | A tidy dialog, but "AI Details (Optional)" is collapsed with no hint of what it changes, and the Save button is under the alert panel. The Deal editor's labels were present in the page at the same time (a hidden dialog is always mounted). | minor |
| Inbox (`dash-inbox-*`) | Reply to customers | Conversation list is good (avatar, preview, "AI Handled"). On phone the alert panel hides the lower half. 20 of 40 interactive elements on the open conversation are under 44px. | major |
| Analytics (`dash-analytics-1440`) | Understand performance | "AI Automation Rate **100%**" next to "0% Takeover" and "2 WhatsApp sessions", the same confident-zero pattern as before. The orders chart is an empty grid labelled 0 to 8 with no "no data yet" message. "N/A" for average order value. | major |
| Settings (`dash-settings-1440`) | Change store details | One very long form: profile, logo, hours, delivery, timezone, currency, channels, voice alerts, then delivery zones, under 7 tabs. All field labels are small caps. The alert panel covers the email and address fields. | major |
| Wallet and Billing (`dash-billing-390`) | Understand money | Clear: balance, pending top-up, charges, activity. The green hero card and the small grey "Your features" link at the bottom are inconsistent with the rest of the app. | minor |
| Signup, forgot password, onboarding, kitchen, customers, broadcast, knowledge, KDS | not reviewed visually | See gaps. | n/a |

## Top 20 problems, worst first

1. The floating "3 things need your action" panel covers content and blocks clicks on every owner screen (dashboard).
2. The customer menu on phone is a 5,951px column of full-width image cards with no photos (webui).
3. Place Order is disabled with no reason given; errors only show after touching fields (webui).
4. Item customization on phone hides the extras list and gives no hint why Add to Cart looks disabled (webui).
5. The customer sees "Resolving tenant ... route contract" on load (webui).
6. Store unavailable is a dead end with no restaurant name, hours or contact (webui).
7. Phone Cart goes straight to checkout; there is no way to edit the cart on a phone (webui).
8. Confirmation actions are inconsistent: green and red in the alert panel, navy on the order card (dashboard).
9. Tap targets: 44 to 72 percent of controls are under 44px in both apps (both).
10. Tiny text: an average of 47 text blocks under 14px per phone screen in the dashboard, 100 on Menu (dashboard).
11. Settings is one huge form under seven tabs, with all-caps labels (dashboard).
12. Menu catalog header has six competing buttons in four styles; item names wrap one word per line on phone (dashboard).
13. The orders board needs sideways scrolling and hides stages on phone (dashboard).
14. Analytics shows "100%" and "0" figures with empty charts and no explanation (dashboard).
15. Overview revenue shows PKR 0 with 7 orders and no explanation (dashboard).
16. Order tracking keeps the shop's bottom Menu/Deals/Cart bar after ordering (webui).
17. Item customization radios have no accessible names (webui).
18. Every card and badge uses a different radius, shadow or tint: up to 8 radii, 6 shadows and 26 background colours on one screen (both).
19. All-caps small labels as section and field headings in almost every dashboard screen (dashboard).
20. Sidebar group labels and several pills fail contrast (2.6:1 to 3.3:1) (dashboard).

## Shared root causes versus per-screen issues

**Shared (fix once, improves most screens):**

- **No real design tokens.** `webui` has none: 416 hard-coded hex colours in class names across 12 files (the green is `#196E19` typed out each time) and zero brand classes. `frontend` has tokens in `tailwind.config.js` but they are bypassed: 729 arbitrary `[#hex]` colours in 70 files, 813 raw hex literals in 73 files, 696 direct Tailwind green/emerald/teal classes in 114 files, next to 1,320 `brand-*` uses in 56 files.
- **Two unrelated styling stacks.** `frontend` is Tailwind 3 with a small shadcn-style kit (13 components); `webui` is Tailwind 4 with a separate `ui/` folder. There is no shared source of truth, so the two apps already differ in radius, green and button feel.
- **Radius, shadow and size sprawl.** 17 distinct `rounded-*` values and 18 distinct `shadow-*` values in `frontend` (1,936 and 472 uses); 840 `text-[Npx]` arbitrary text sizes. Cards are the default container for everything.
- **Type scale is too small by default.** The dashboard leans on 10 to 13px text for labels, statuses and table cells.
- **The alert panel is a global overlay** mounted in the app shell, not a page-level pattern.
- **Empty and error states are inconsistent** (placeholders, "N/A", "0%", developer wording).
- **Copy** reads like the system, not the user ("Resolving tenant", "Log in to Workspace", "Silence 2 min").

**Per screen:** the webui menu layout, customization dialog, checkout validation messaging and store-unavailable page; the dashboard orders board, menu header, settings length and analytics empty states.

## What the redesign must define first (and where it is used today)

| Token or component | Evidence it is needed |
|---|---|
| Colour roles: surface, text, muted text, action, danger, warning, success, line | 1,320 brand uses, 696 raw greens, 4,269 slate/gray uses, 729 arbitrary hex classes in `frontend`; 416 hex classes in `webui` |
| Type scale with a 14px floor for body | 840 `text-[Npx]` uses; 47 text blocks under 14px per phone screen |
| Radius scale (2 or 3 values) | 17 distinct values in `frontend`, 9 in `webui` |
| Elevation (1 or 2 levels) | 18 distinct shadows in `frontend`, 11 in `webui` |
| Spacing and tap-target minimum (44px) | 44 to 72 percent of controls under 44px |
| Button (one primary per view, one danger, one quiet) | Confirm/Reject appear in three styles; six header buttons in four styles on Menu |
| Field with label, hint and inline error, and a visible reason when a primary action is disabled | Checkout, settings, menu item form |
| Page header with one primary action | Orders, Menu, Settings, Billing all differ |
| Data table that turns into a list on phone | Menu catalog, orders table, customers |
| Dialog and bottom sheet with a scrollable body and fixed footer | Customization dialog, item edit, order drawer |
| Status label (one style for new / preparing / ready / done / cancelled) | Orders board, order detail, tracking page |
| Empty, loading and error states | Analytics, search, store unavailable, tracking not found |
| Notification pattern that does not cover content | Replaces the global alert panel |

## What a per-restaurant theme would have to touch

Proposed owner choices: accent colour, one of 3 curated fonts, corner style (sharp / soft / round), banner and logo, light or dark surface.

- **Storage:** no new database column is needed. `business.metadata` already carries `logo_url` and `banner_url` and the storefront menu endpoint already returns them (`StorefrontController` reads `$meta`). A theme object could live there with a small save endpoint and a field in the storefront payload.
- **webui (customer):** this is where the theme matters most. The accent is hard-coded: 416 hex colour classes across 12 files, 131 `rounded-*` and 63 `shadow-*` uses, only 3 font references. It needs CSS variables for accent, surface, text and radius, and the app must read the theme before first paint. Today the whole app would have to be edited file by file.
- **Dashboard (owner):** the brief says the OrderPilot brand stays, so the theme should only change the owner's storefront and, if wanted, one accent in the dashboard. In `frontend` that means making `brand.primary` a CSS variable and removing the 729 arbitrary hex and 696 direct green classes that bypass it.
- **Contrast safety:** owner-picked colours can fail contrast. The theme editor needs to compute readable text colours and refuse or adjust unreadable pairs.
- **Dark surface:** `frontend` has only 17 `dark:` usages and `webui` none, so dark mode is effectively missing today.

## Functional bugs found while capturing

1. **Unknown order id returns HTTP 500 instead of 404.** Open `/order/does-not-exist/track` on the storefront. The backend log shows `SQLSTATE[22P02] invalid input syntax for type uuid: "does-not-exist"` in `select * from restaurant_orders where id = ... and source in (qr_menu, web)`. A malformed id reaches PostgreSQL unchecked.
2. **React "Maximum update depth exceeded" warning from `MenuItemForm`** (`frontend/src/features/catalog/MenuItemForm.tsx` around line 41) on every visit to `/menu` and again on other pages that mount it. This is a render loop warning (a state update in an effect with an unstable dependency). It did not visibly freeze the page here, but it wastes renders and can degrade on slower phones.
3. **Hidden dialogs stay mounted:** the Deal editor's fields were present in the DOM while the Edit Menu Item dialog was the one open. Not visible to users, but it adds to the load of the page and confuses screen readers.
4. **The global alert panel intercepts pointer events** over the content it covers (phone order detail and customer detail could not be clicked).
5. **`GET /kds/session` returns 401 when a signed-in owner opens `/kds`** (console error on each visit). It may be expected (kitchen displays use their own session), but the page should say so instead of logging an error.
6. **Customer success page opened without the order's saved token shows "Order not found"** even for a real order. That is likely by design, but the message gives no way to recover (no phone lookup, no link to the restaurant).

Environment note, not a product bug: placing an order failed with 500 until I gave the throwaway API an application key.

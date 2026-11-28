# Dashboard redesign, Part 1: Home and Orders

Branch `design/dashboard-home-orders`. Frontend only. No API, permission, polling or realtime behaviour changed. No new dependencies.

Built on the dashboard design foundation (`FOUNDATION_DASHBOARD.md`) and the findings in `UX_AUDIT.md`.

## What the screens are for

**Home** answers one question: what do I do right now?

1. What needs your action (a ruled list, one button per row, nothing listed when nothing is waiting).
2. Today (sales, orders, customers) as one calm group.
3. Recent orders (compact, tap to open).
4. Recent WhatsApp chats (compact, tap to open).

**Orders** treats an order as a kitchen chit (the paper slip, "parchi"): number and age, customer, place, the first two item lines, payment, total, and **one** obvious next action.

## Plan and critique

| Problem found in the audit | What was done |
| --- | --- |
| Home was four KPI cards plus a table: generic, and it answered "how is the day" before "what do I do" | Action list first, then Today, then two short lists |
| Placeholder comparisons and a "New activity" pill with no baseline | A comparison is shown only when the server sent a finite, non-zero percentage, and it names the baseline ("12% more than yesterday") |
| Greeting with an exclamation mark | "Assalam-o-Alaikum, Ayesha": the owner's greeting is kept, without the exclamation mark and emoji |
| Order cards with many equal buttons | One filled primary button, the rest are 44px bordered icon buttons with accessible names |
| Eight filter controls always visible | Search always visible, one "Filters (n)" button, an active-filter summary, "Clear filters" |
| Board lanes in tinted palette colours, upper-case tracked headings | Flat lanes, sentence-case headings with a tabular count |
| Phone board with horizontal scrolling lanes | One lane at a time with a 44px stage switcher |
| List view was a table on phones | Table on desktop, chit list on phones |
| Order drawer scrolled the primary action out of view | Full-height sheet, primary action pinned at the bottom with safe-area padding, call and copy buttons at 44px |
| Status shown as coloured pills | A dot and a word. Colour only where it means something: accent = action, warning = waiting, danger = problem, success = done |

## Slop check (unslop)

Checked against the "signs" and "tokens" lists of **unslop** by Damir Sokolovsky (CC BY 4.0, https://github.com/heydamir/unslop). Read only, nothing copied.

| Sign | Result |
| --- | --- |
| Uppercase tracked labels | Removed in all ten files |
| Icon chips and coloured pills | Removed. Status is a dot and a word |
| Greeting headline with exclamation or hype | Removed |
| Fake or placeholder comparisons | Only real, non-zero server percentages are shown |
| Sparkline stat cards | None |
| `transition-all`, hover scaling, glow, gradients | None |
| One-off pixel values (`text-[11px]` and similar) | None |
| Mixed icon sets and sizes | One set (lucide), 16px in buttons |
| 4px grid, nested radii | Radii map to the two foundation values; measured 3 distinct radii on screen |

These are enforced by `dashboardPart1Tokens.test.ts`, which scans the ten source files for hex colours, palette classes, `bg-white`, `uppercase`, `tracking-wide*`, `transition-all`, `text-[Npx]`, gradients, `hover:scale-`, `shadow-[`, emoji, and (Home only) exclamation marks.

## What changed, by screen

### Home (`RestaurantDashboard.tsx`, new `homeModel.ts`)
- `buildHomeActions` turns real data into rows: WhatsApp disconnected, payments to verify, new orders waiting, customers waiting for a person. It reuses `deriveAlerts`, the same logic as the alert strip, and the same React Query cache.
- Today shows sales, orders and customers. If there is no real comparison, Orders shows "N in progress" instead.
- Loading, error and forbidden states are kept and worded plainly.

### Orders page (`OrdersPage.tsx`)
- Title, connection line, Board/List switch, "New order", search, one Filters control with panel (Source, Type, Show, or Stage in list view), active summary, counts.

### Board and cards (`OrdersKanban.tsx`, `OrderBoardCard.tsx`)
- Chit card with a dashed top edge (`.chit`), "+N more" for items beyond the first two, details when expanded.
- Lanes: "Awaiting receipt", "Payment verification", "Payment rejected", "Payment failed" and the five stages, sentence case.
- Phone: stage switcher (`aria-pressed`, 44px), "No orders in this stage." empty state.
- Drag-and-drop, polling and the existing action policies (`getOrderActions`, `nextBoardAction`) are unchanged.

### List (`OrdersTable.tsx`)
- Desktop table: Order, Customer, Source and type, Items, Total, Payment, Stage. Phone: `orders-chit-list`.

### Order sheet (`OrderDetailDrawer.tsx`, new `OrderSheetParts.tsx`)
- Header: number, stage, five-step progress (labels wrap, nothing truncated).
- Scrolling body: Customer (call, copy number, copy address), Items, Payment, History (real `statusEvents`, newest first, absent when none), Cancellation.
- Pinned footer with the primary action.

### Shared
- `orderStatusUi.tsx`: one source for stage names ("In the kitchen", "Delivered"/"Collected" by fulfilment type), tone and the dot-and-word label.
- `TableRequestsPanel.tsx`: colours moved to tokens, uppercase and tracking removed. Nothing else changed.

## Measured result (mocked data, 390px phone)

Screenshots are in `dashboard-part1-screenshots/` (kept untracked, see its README). Metrics are in `metrics.json` next to them.

| Measure | Audit baseline (phone) | Now |
| --- | --- | --- |
| Controls under 44px | 46% of controls | 1 control per screen (not identified, see gaps) |
| Text blocks under 14px | about 47 per screen | 11 (Home), 14 (board), 25 (list), 20 (sheet): meta text at 12px |
| Distinct border radii | up to 7 to 8 | 3 |
| Distinct shadows | 5 to 6 | 2 (3 with the sheet open) |
| Horizontal overflow | | none |
| Page errors | | none |

At 1440px the dense desktop rule keeps controls at 36px on purpose, so the under-44 count there is not meaningful. Before-screenshots are in `docs/design/audit-screenshots/` of the audit worktree.

## Tests

New: `dashboardPart1Home.test.tsx`, `dashboardPart1Orders.test.tsx`, `dashboardPart1Tokens.test.ts`.
Updated for intentional copy and structure changes (assertions replaced, none removed to make a test pass): `ordersBoardCards.test.tsx`, `ordersKanbanSource.test.ts`, `ordersQuickViews.test.tsx`.

## Known gaps

- The global alert strip still repeats some of what the Home action list says. The strip's logic was out of scope for this part.
- One control under 44px on every phone screen comes from the shell, not these screens. Not identified yet.
- `QuickOrderModal` ("New order") was not redesigned. `TableRequestsPanel` only had its tokens migrated.
- The shared `StatusBadge` component is unchanged (other screens still use it).
- Analytics, Menu, Customers, Conversations, Settings are untouched (later parts).
- 12px is still used for meta text (time, counts), as intended, which is why "under 14px" is not zero.

## What could not be verified

- Everything was seen against **mocked** API responses (Playwright with system Chrome and `page.route`). Not run against a real backend, Docker or staging.
- Real phones were not used. The 390px check is a desktop Chrome viewport.
- No screen reader pass. Accessible names, roles and `aria-current`/`aria-pressed` are covered by tests only.
- Contrast was checked by token choice (foundation tokens are AA), not measured per element.
- `settingsIndependentSaveOptionalMinimums` #10 fails when run alone and passes in the full suite. No settings file was touched here, so it was left alone.

## Part 1b: the known gaps, closed (`b84ce62`, `805c5df`)

- **New order** (`QuickOrderModal`): a full-height sheet. The form scrolls; the bill and Place order stay pinned at the bottom. Delivery or pick-up and the payment method are named radio groups, targets are 44px, labels are sentence case. Pressing Place order with something missing puts the error under each field, lists the problems at the button and focuses the first one. The button is disabled only while the server's delivery quote loads or when it cannot be placed at all, and then it says why (no payment method, no delivery fee, below the minimum). No total is shown before an item is added. Payload, idempotency key, delivery quote and totals are unchanged.
- **Alert strip on Home**: on the restaurant Home page the strip keeps its one-line count ("listed below") and the sound controls, with no Review list, because the Home action list already shows the same items with their actions. Alerting, sound, silence and dismissal are unchanged; every other page (and the dashboard of a non-restaurant business) keeps Review.
- **The control under 44px**: the WhatsApp status link in the top bar (65x30 on phones). Now 44px on phones, 36px from `sm`, with its full state as its accessible name and no pinging dot. After the fix the capture run measured 0 controls under 44px on all 11 captured phone screens.
- **StatusBadge**: one table onto the four badge tones (neutral, success, warning, danger), sentence case, no coloured dots or pulsing; unknown statuses read as words. Props unchanged.
- **Table and order requests**: a ruled list, one row per request, one filled button for the next step and quieter ones for the rest, 44px buttons. The reject reason is now a proper dialog with its error tied to the field.
- **Mock fixture fixed**: the first Part 1 order sheet showed subtotal PKR 1,550 + delivery PKR 150 = total PKR 1,550 because the fixture hard-coded the total. The UI shows server values and computes nothing; the fixture now adds up like the server.

Measured (mocked data, 390px): Home 0 of 32 controls under 44px, board 0/34, order sheet 0/41, New order 0/52 to 0/54; text under 14px 10 to 19 per screen (12px meta text); 3 radii; 2 to 5 shadows (the sheet overlay adds them); no horizontal overflow; no page errors.

Tests added: `dashboardPart1bNewOrder.test.tsx`, `dashboardPart1bAlertStripOnHome.test.tsx`, `dashboardPart1bStatusBadge.test.tsx`, `dashboardPart1bTopbarTarget.test.ts`, `dashboardPart1bInboxDetails.test.tsx`. Updated for copy only: `tableRequestsPanel.test.tsx` (sentence case: "Table 07", "Reject request").

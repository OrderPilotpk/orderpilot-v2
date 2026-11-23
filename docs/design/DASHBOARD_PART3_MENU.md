# Dashboard Part 3: Menu (and three inbox follow-ups)

Branch `design/dashboard-home-orders`, on top of Part 1, 1b and 2. Frontend only: no API contract, payload or behaviour change.

## What the screen is for

The owner edits the menu between orders, usually on a phone: mark a dish sold out, fix a price, add a dish, check what a dish includes.
So the screen answers one question, "what is on my menu and can people order it?", and makes the three common edits one tap away:
the availability switch, Edit, and Add item.

## Plan and critique

Plan: one header with the page name, a one-line summary from real counts, one primary action (Add item) and every other tool behind a
single More menu; a Dishes / Deals switch instead of two competing views; category chips with counts; search and a sort select in
words; dishes as one ruled list (never a table); the dish editor as a full-height sheet with sections and Save pinned; only the
editor that is open is mounted.

Critique against the audit and the generic template look, and what changed because of it:
- The old screen's problem was not the colour of six buttons but having six. Restyling them would have been a default; they are now
  one primary action and a menu.
- A responsive table that collapses on phones is the template answer. A menu is a list of dishes, so it is a ruled list everywhere;
  desktop gets the same rows with the controls on one line.
- Pills for dietary type, spice and serving size (one per attribute) are the template look. They became one quiet meta line:
  "Burgers · 2 sizes · 1 add-on · Medium · 15 min".
- "AI Details (Optional)" with a sparkle said nothing about what it changes. It is now "Details for the assistant", with one line
  saying the WhatsApp assistant uses them to answer questions.
- The flame icon on "Manage Deals" (with a pulse) and the sparkle icons are the template look and are gone.

Slop check (the "slop signs" of unslop by Damir Sokolovsky, CC BY 4.0), now enforced by `dashboardPart3Tokens.test.ts` on all eight
catalog files: no uppercase tracked labels, no raw hex or palette classes, no `transition-all`, no arbitrary pixel text, no gradients,
glows, coloured shadows or hover scaling, no emoji, no flame or sparkle icons, no decorative pulse.

## What changed

**Menu page** (`MenuPage.tsx`)
- Header: "Menu", a summary line ("13 dishes in 4 categories · 1 sold out"), **Add item** as the only primary action, and **More**
  (Categories, Add-ons, Import from CSV, Upload a menu flyer) as one accessible Radix menu.
- Dishes / Deals switch (tabs). Only the open view is mounted: this fixes the audit finding that the deal editor's fields were in the
  page under the item dialog. The CSV, category and add-on dialogs and the dish sheet are also mounted only while open.
- Category chips with dish counts counted from the same list the page shows (add-ons excluded).
- Search plus a sort select in words (Newest first, Name A to Z, Price low to high, Sold out first...). Same sort logic as before.
- Rows: select box (44px label), small photo only when the dish has one, name, one meta line, price in tabular figures, availability
  switch named "<dish> available to order" with a 44px tap area, Edit and Delete named after the dish. A dish sold only by size shows
  "From PKR 1,400" with "From" on its own line, so the name keeps its width on phones.
- Selection bar only when something is selected; bulk delete and undo toast unchanged.
- States: loading skeleton rows, "Your menu is empty" with Add item and Import from CSV, "No dish matches ..." with Clear search,
  "No dishes in <category> yet" with Show all dishes, and a load error with Try again.

**Dish editor** (`MenuItemForm.tsx`): a full-height sheet (right sheet, full width on phones) instead of a centred dialog.
- Sections: Basics, Price and sizes, Add-ons, Picture, Available to order, Details for the assistant.
- Save is pinned outside the scrolling form, never silently disabled. Pressing it with missing fields puts the message next to each
  field (aria-invalid + aria-describedby), lists them above Save (role=alert) and focuses the first problem. Name, category and
  price are required, as before (they were native `required` attributes before).
- Every size and add-on control is named ("Size 2 price", "Remove size Large", "Remove Raita").
- The payload sent to the API is unchanged (test).

**Categories** (`CategoryFormModal.tsx`): add/edit form and a ruled list ("Burgers, 4 dishes") with 44px select, edit and delete,
select all and bulk delete. Copy in sentence case.

**Deals** (`DealsManagementSection.tsx`), restyled, not restructured:
- The duplicate header (its own Back to Menu button and title) is gone: the Dishes / Deals switch does that job.
- Amber as a second accent, all `dark:` variants (there is no dark mode) and four class names that do not exist in the theme were
  replaced by tokens. Those missing classes meant the deal save toast had no background (white text on white): fixed.
- Labels in sentence case ("Dishes in this deal", "Price without the deal (optional)", "Words customers use for it").
- Group chips match the dish category chips; deal cards stack on phones (name, group under it, controls on their own line, prices
  never broken mid-number); switches, checkboxes, edit and delete are 44px on phones and named after the deal.

**Other catalog dialogs** (`AddOnsManagementModal`, `ManageDealGroupsModal`, `CSVImportDialog`, `MenuFlyerUploader`): mechanical token
migration (`scripts/migrate-tokens.py`, then a reviewed script for the remaining amber, slate and sky classes), no uppercase, no tiny
pixel text, no coloured or arbitrary shadows, no emoji. Their layouts were not redesigned.

**Shared pieces touched**
- `ListPagination`: tokens, 44px buttons on phones (the page numbers were 32px wide).
- `NotificationPopover`: the bell was 32px wide on phones; now 44px; its badge no longer pulses.

## Inbox follow-ups (from the Part 2 screenshots)
1. **Filter chips cut off on desktop:** the five chips (All, Unread, Pinned, Archived, Blocked) now wrap onto a second line instead of
   scrolling out of sight with a hidden scrollbar.
2. **Sidebar WhatsApp badge:** it was not a real count. The sidebar showed a hard-coded "12" and a dot that never changed. There is
   no unread-total endpoint, and adding one would be an API and polling change, so the invented number is removed rather than made
   more visible. The inbox list shows the real unread count per chat.
3. **Phone conversation header truncated the name:** on phones only the options and details buttons stay next to the name; search
   and select move into the options menu ("Search messages", "Select messages"). Every action is still reachable, and desktop is
   unchanged.
4. Also fixed while measuring: the copy button on a message was hover-only (invisible on touch) and 37x16; on phones it is shown with
   a 44px target that does not make the bubble taller.

## Measured (mocked data, Playwright with system Chrome, 390x844)

| Screen | Controls | Under 44px | Text blocks under 14px | Distinct radii | Overflow |
| --- | --- | --- | --- | --- | --- |
| Menu, top | 75 | 0 | 10 | 2 (8, 12px) | no |
| Menu, one category | 43 | 0 | 10 | 2 | no |
| Menu, search with no match | 31 | 0 | 9 | 2 | no |
| More menu open (menu only) | 4 | 0 | 10 | 2 | no |
| New dish, Save pressed empty (sheet only) | 13 | 0 | 10 | 2 | no |
| Edit dish (sheet only) | 22 | 0 | 10 | 2 | no |
| Categories (dialog only) | 19 | 0 | 10 | 2 | no |
| Deals | 46 | 0 | 34 | 2 | no |
| Empty menu | 28 | 0 | 9 | 2 | no |
| Inbox conversation, staff replying | 29 | 0 | 23 | 2 | no |

Audit (before): Menu had six header actions in four styles, a seven-column table on phones and about 100 text blocks under 14px on a
phone; 46% of phone controls were under 44px after the foundation (32% excluding the two menu screens). No text block is under 12px on
any captured screen; the remaining under-14px text is 12px meta text (counts, hints, timestamps, the sidebar group labels).
Desktop (1440) counts of controls under 44px are not zero on purpose: from 640px up the kit allows 36-40px controls.

## Tests
- `dashboardPart3Menu.test.tsx` (17): one primary action and the More menu items, summary from real counts, rows not a table, meta
  line and From price, picture only when present, availability switch name and 44px tap area and its API call, named row actions,
  category counts, sort, empty menu and no-match states, only one editor mounted (dish view vs deal editor, sheet only while open),
  Save pinned outside the form and never disabled, field errors next to fields and at Save with focus, unchanged payload, sections and
  named size/add-on controls.
- `dashboardPart3Tokens.test.ts` (35): the slop and token guards on the eight catalog files, the inbox filter wrap, the phone header
  moving search and select into the menu, and no invented unread count in the sidebar.
- `dashboardPart2Inbox.test.tsx` (+1): on phones search is reached from the options menu and still opens message search.
- No existing test was weakened; existing menu and deal tests pass unchanged (their button-name regexes are case-insensitive).

Totals: tsc clean, vitest 140 files / 1,349 tests (was 138 / 1,295), build passes.

## Known gaps
- Deals and the four other catalog dialogs were restyled, not redesigned: the deal form is still a long inline form beside the list
  (not a sheet), and Deals still has the most small text on the page (34 blocks of 12px meta).
- Categories cannot be reordered: there is no reorder API, so no control was added.
- Dish photos in the screenshots are generated placeholders (no real photos available).
- Unmocked endpoints in the capture (orders, WhatsApp connection, subscription, customers) returned empty lists; screens that depend
  on them were not part of this pass.

## What could not be verified
- Mocked API only (no backend, Docker or staging), desktop Chrome at phone size, no real phone and no screen reader.
- The bulk delete undo flow and CSV import were not exercised in the browser (unchanged code paths, covered by existing tests).

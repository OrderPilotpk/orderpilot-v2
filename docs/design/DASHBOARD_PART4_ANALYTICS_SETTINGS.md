# Dashboard Part 4: Analytics, Settings and the Deals editor

Branch `design/dashboard-home-orders`, frontend only. No API contract or behaviour changes, no new dependencies. The Wallet & Billing hub files were not touched.

## What the audit said

- Analytics (`UX_AUDIT.md` items 14 and row `dash-analytics-1440`): "AI Automation Rate 100%" next to "0% Takeover" and "2 WhatsApp sessions"; empty charts with no explanation.
- Settings (item 11, row `dash-settings-1440`): one very long form under seven tabs, all-caps labels, small text.
- Deals (Part 3 open issue): the editor and list shared one long page; Save scrolled away; errors arrived as toasts.

## A. Analytics

`features/analytics/analyticsModel.ts` holds the rules, so they are testable without rendering:

- `assistantShare(ai, human)` returns a share only when both are numbers that add up to 100. The backend sends `null` when no chat got a reply; the screen then says "N WhatsApp chats had messages today, but no reply was sent yet." instead of a rate. Under 10 chats a small-sample note is shown.
- `comparisonNote` compares only when the server sent a real, non-zero change and the period has a previous one (never for "All time", `new_activity` or `zero_activity`).
- `averageOrder` divides revenue by settled orders only; with none it shows "—".

`RestaurantAnalytics.tsx` now has a plain summary (Sales, Orders, Average order, each with its period and basis), one dominant chart (orders over time; bars use `--accent`, no animation), a ranked channel list with CSS bars, a WhatsApp replies sentence and a best-selling dishes list. Every panel has an empty state that says why it is empty and what to try. `KPIStatCard` and icon chips are no longer used here.

## B. Settings

- One level of navigation. Desktop: a 15rem rail beside the open section. Phones: the section list (label plus one-line hint, 56px rows) and, once a section is chosen (`?tab=`), only that section with an "All settings" back button. Deep links keep working.
- Sentence case labels ("Business profile", "AI preferences", "OrderPilot billing", "Save payment settings"...). Emoji removed from the sound test buttons.
- Each section has its own sticky save bar with a `SaveStatus` line: "Saved" (`role=status`) or the server's reason (`role=alert`). Switching sections clears it. The page-level banners were removed.
- Disconnect WhatsApp and Remove logo now ask first (`ConfirmModal`, danger variant). Remove-table is always visible with a 44px target and a named label.
- Switches got accessible names. The shared `Switch` has a `::before` hit area making the target 44px tall without changing its look; `WeeklyHoursEditor` rows and time inputs are 44px on phones.
- Token migration on `SettingsPage`, `KitchenDisplaysSection`, `StorefrontCustomDomainSection` and `DeliveryZonesManager`: no uppercase/tracking, no green/emerald classes, no `transition-all`, no raw hex (except the printed QR standee `<style>`, which is a separate window without the app stylesheet), `text-xs` raised to `text-sm` outside pills and mono text.

## C. Deals

- The list is the page: group chips, Manage groups, search, select all, bulk delete, rows with price, group, dish count, savings, an availability switch and named Edit/Delete buttons. Empty states: "Create your first deal" and "No deal matches".
- The editor opens in a `Sheet` (New deal or Edit). Sections: Basics, Dishes in this deal (inline picker, 44px quantity steppers), Price (with a preview of original price and savings), On WhatsApp.
- Save is pinned in a footer outside the scrolling form (`form="deal-form"`). Missing fields get a message under the field (`aria-invalid`, `aria-describedby`), a summary next to Save, and focus moves to the first problem. No toast for validation.

## Tests

New `src/__tests__/dashboardPart4.test.tsx` (27 tests): analytics model rules, analytics screen empty and full, deals list-first, pinned Save and field errors, deals empty state, settings phone list → detail → back, per-section Saved and failed, confirm before logo removal and WhatsApp disconnect, token guards on the 7 Part 4 files. Existing tests changed only where copy or structure moved (sentence-case names, New deal opens the editor); none were weakened.

## Screenshots

`dashboard-part4-screenshots/` (mocked API, see its README): 12 screens at 390 and 1440. On all 12 phone screens: 0 controls under 44px, no horizontal overflow, 3–4 border radii.

## Open issues

- A failed save shows both the existing sonner toast and the save-bar line (the toast predates this part; left to avoid changing shared behaviour).
- Some Title Case copy remains deeper in Settings (gateway names, a few helper headings).
- The analytics period control is still the top-bar date filter.
- The "Cash on Delivery" switch label was kept because an existing test uses it.
- The shared `Switch` and `WeeklyHoursEditor` changes affect other screens (bigger hit area only; visuals unchanged).
- `settingsIndependentSaveOptionalMinimums` test #10 fails intermittently when its file runs alone; reproduced on the base commit, so pre-existing. It passes in full-suite runs.
- Mocked API only. No real device, no screen reader pass.

Design approach informed by the unslop skill (Damir Sokolovsky, CC BY 4.0).

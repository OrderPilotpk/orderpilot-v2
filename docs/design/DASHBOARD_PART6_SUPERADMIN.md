# Dashboard Part 6: SuperAdmin

Branch `design/dashboard-home-orders`, committed locally on top of `07468d2`, not pushed. Frontend only: no API contract,
backend or dependency changes. Screenshots were taken against a mocked API (no backend); see
`dashboard-part6-screenshots/README.md`.

| Group | Commit | Status |
| --- | --- | --- |
| S1 Shell and platform overview (+ checkbox accent, login logo) | `331bc38` | Done |
| S2 Businesses list and Business 360 | `27c3a80` | Done (Business 360 restyled and re-navigated, not rewritten) |
| S3 Users, Business issues, Activity logs | `464086d` | Done |
| S4 WhatsApp, AI Monitoring, Platform settings, Plans | `6b91e5b` | Done (settings and plans: tokens, not redesigned) |
| S5 Finance (token pass only) | `2aa42c5` | Done (meaning-dependent colours left, below) |
| S6 Token sweep of the rest | `ff1ecd6` | Done (safe rows only) |
| Browser-pass fixes | `b308eef` | Done |

Final checks after the last code commit: `tsc --noEmit` clean, `vitest run` 147 files / 1,536 tests passing,
`npm run build` passes.

## S1 Shell and platform overview

- Sidebar: paper surface, sentence-case groups (Management, Platform, Audit, System), 44px rows, the active item marked
  by an accent bar; count badges are named ("2 waiting"). Phone header with the logo and a named 44px menu button.
- Shared parts: `AdminHeader` (one title, one subtitle, one primary action), `AdminDataTable` (ruled table; under 768px
  each row becomes a labelled card; named 44px pager), `FilterBar` (search always visible, the rest behind one Filters
  control, with a "Showing: ..." summary and Clear filters), `StatusBadge` (sentence-case labels from one map; unknown codes
  are humanised, not shouted), `AdminStatCard` (a plain number; clickable cards are buttons).
- Overview: "Needs attention" first (wallet top-ups to verify, sign-ups to approve, open issues, ended trials), each
  item with one action; then the platform figures, the sign-up chart only when the server sent history, the type split as
  a ranked list, recent businesses. Removed: the invented fallback donut and activity data, and the date and type selectors
  that changed nothing.
- App-wide: native checkboxes, radios, ranges and progress bars use the accent (`accent-color`), not browser blue
  (measured `rgb(21, 128, 61)` on the login and settings checkboxes). The sign-in logo is 56px on phones and 64px on
  desktop (was 40px).

## S2 Businesses and Business 360

- List: only filters the API actually applies (type and status, as labelled selects). The plan, WhatsApp, AI and
  onboarding filters filtered nothing server-side and were removed. Rejecting a sign-up now asks first. The row menu is a
  real menu; destructive items (suspend or activate, archive, delete permanently) sit apart at the end. The AI switch is
  named per business with its state.
- Business 360: the seven `?tab=` sections are kept (deep links and tests depend on them) as one underline nav with
  `aria-current`. Header actions: View as business, Suspend or Reactivate, Approve and start free trial, and More actions
  for archive and delete. Owner details are a definition list; the trial-expired banner is a status heading.

## S3 Users, Business issues, Activity logs

- Users: the pager now pages (it said "page 2 of 3" while every user stayed on screen). Role and status filters with a
  summary; named View details buttons.
- Activity logs: the kind of event in words, no emoji; honest empty states ("No activity has been recorded yet." versus
  "Nothing matches these filters."); Refresh in the header.
- Business issues: tokens, sentence case, a status line instead of a coloured banner, 44px controls, "business" instead of
  assuming a restaurant.

## S4 WhatsApp, AI Monitoring, Platform settings, Plans

- WhatsApp: Needs attention lists only disconnected connections or ones with failed messages, each with Open connection;
  figures as a definition list; a connection without a recorded method says "Not recorded" (it used to claim "QR Code").
- AI Monitoring: "Internal only" beside Refresh; Businesses and Diagnostics as one underline nav.
- AI panels, Platform settings, Plans & Billing, Edit plan: colours onto tokens, all-capitals labels removed. Their copy is
  largely locked by source-reading tests and was left.

## S5 Finance

Token pass only, as asked: no change to structure, copy, labels, financial logic, data flow or test assertions; every
Finance test passes unchanged (31 files / 356 tests in isolation).

- `migrate-tokens.py` (safe rows) over 27 Finance files. One class is kept as it was because a test asserts it:
  `text-rose-700` on a negative available figure in PAYG restaurants.
- Text under 12px raised to 12px; controls with an explicit `h-6` to `h-9` get `min-h-11 sm:min-h-0` (44px on phones,
  desktop height kept); Finance nav items are 44px on phones.
- Not done: the broader decorative-family rules (blue, purple, sky to neutral) were not applied to Finance. Those colours
  tell provider modes and transaction kinds apart, so mapping them is a design decision, not a mechanical one.
- Not done: 12px body text inside Finance was not raised to 14px line by line (only sub-12px text was fixed).

## S6 Token sweep

`migrate-tokens.py --dry-run` over `features/superadmin` outside Finance found only three files, all unrouted and
unimported (`GatewayMonitorPage`, `SuperAdminDashboard`, `TenantsManagementPage`); they were swept and are otherwise left.

Remaining per file (raw palette classes / hex / text under 12px / `uppercase` / deprecated `brand-*` aliases, which
resolve to tokens):

| File | Raw | Hex | <12px | Upper | brand-* |
| --- | --- | --- | --- | --- | --- |
| pages/Business360DetailPage.tsx | 0 | 0 | 0 | 0 | 282 |
| modals/AddBusinessModal.tsx | 0 | 0 | 0 | 0 | 48 |
| modals/UserDetailModal.tsx | 0 | 0 | 0 | 0 | 40 |
| modals/SupportTicketModal.tsx | 0 | 0 | 0 | 0 | 27 |
| modals/DeleteBusinessModal.tsx, SuspendBusinessModal.tsx, WhatsAppErrorDetailsModal.tsx | 1 / 0 / 2 | 0 | 0 | 0 | 19 each |
| modals/ResetWhatsAppModal.tsx | 0 | 0 | 0 | 0 | 12 |
| components/AgentBotCard.tsx, FeatureAccessRow.tsx | 0 | 0 | 0 | 0 | 15 / 9 |
| components/CommercialOrderDrawer.tsx | 3 | 0 | 0 | 2 | 1 |
| finance/* (22 files) | 118 | 0 | 0 | 31 | 2 |
| GatewayMonitorPage, SuperAdminDashboard, TenantsManagementPage (unrouted) | 1 / 1 / 0 | 0 | 5 / 11 / 12 | 4 / 5 / 6 | 0 |
| Total | 126 | 0 | 28 | 48 | 493 |

Every routed screen outside Finance has 0 raw palette classes, 0 hex and 0 text under 12px. Finance's 118 raw classes are
the blue/purple/sky/emerald meaning colours described in S5; its 31 `uppercase` are column labels left by the
no-copy-or-structure rule.

## Browser pass

Fixed after viewing the screenshots: phone table cells with two lines spread across the row; dashboard and table links
were bare inline text on phones; AI Monitoring's date range overflowed the phone; Platform settings showed skeletons for
ever when its request failed (the error state was unreachable); Business 360 printed "Invalid Date" and blank order
counts; "last message in Yesterday". Each has a test where a test can hold it.

## Open issues

- Business 360 still has Title Case card headings ("Recent Operations", "View All") and tinted order-count tiles; much of
  its copy is locked by source-reading tests.
- Finance: decorative blue/purple/sky colours and all-capitals column labels remain; populated Finance screens were not
  captured (the screenshots show its error state, because its endpoints were not mocked).
- The three unrouted files above are dead code and could be deleted in a separate change.
- Mocked-API screenshots only; no real backend, screen reader or real phone pass.

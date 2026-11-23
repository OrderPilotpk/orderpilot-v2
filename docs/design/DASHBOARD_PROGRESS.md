# Dashboard redesign: progress log

One row per section. Updated when a section is committed. Commits are local on their own branch until the owner says push.

| Section | Branch | Status | Commit | Tests | Known gaps |
| --- | --- | --- | --- | --- | --- |
| Foundation (tokens, kit, shell, alert strip) | `design/foundation` | Committed | `9397a13` | see `FOUNDATION_DASHBOARD.md` | |
| Part 1: Home and Orders | `design/dashboard-home-orders` | Committed locally, not pushed | `bb3d3ce` | tsc clean; vitest 131 files / 1,248 tests; build passes | Gaps closed in Part 1b (below) |
| Part 1b: Part 1 gaps + browser pass | `design/dashboard-home-orders` | Committed locally, not pushed | `b84ce62`, `805c5df` | tsc clean; vitest 138 files / 1,295 tests; build passes; 0 controls under 44px on 11 captured phone screens | Mocked-API screenshots only; 4 old Part 1 screenshots not re-taken (see their README); no screen reader or real phone pass |
| Part 2: Inbox (WhatsApp conversations) | `design/dashboard-home-orders` | Committed locally, not pushed | `4462c45` (+ fixes in `805c5df`) | tsc clean; vitest 133 files / 1,272 tests; build passes | Screenshots taken in Part 1b (`dashboard-part2-screenshots/`, mocked API, 0 controls under 44px on phones); bubble copy button is hover/focus only on touch screens; non-restaurant customer-context adapters and shared SearchInput not restyled; media players only re-tokened |
| Part 3: Menu (+ inbox follow-ups) | `design/dashboard-home-orders` | Committed locally, not pushed | e054936 | tsc clean; vitest 140 files / 1,349 tests; build passes; 0 controls under 44px on 12 captured phone screens | Deals and four catalog dialogs restyled, not redesigned; no category reorder (no API); sidebar WhatsApp badge removed (it was a hard-coded 12); mocked-API screenshots only |
| Customers | | Not started | | | |
| Part 4: Analytics, Settings and Deals editor | `design/dashboard-home-orders` | Committed locally, not pushed | `7c3384a` | tsc clean; vitest 141 files / 1,376 tests; build passes; 0 controls under 44px on 12 captured phone screens | Wallet & Billing hub not touched; a failed save shows a toast and the save-bar line; some Title Case left deep in Settings; analytics period is still the top-bar filter; shared Switch and WeeklyHoursEditor hit areas changed app-wide; mocked-API screenshots only, no screen reader or real phone pass |

Details: `DASHBOARD_PART1_HOME_ORDERS.md` (including the Part 1b section), `DASHBOARD_PART2_INBOX.md`, `DASHBOARD_PART3_MENU.md`, `DASHBOARD_PART4_ANALYTICS_SETTINGS.md`.

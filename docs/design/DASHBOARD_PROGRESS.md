# Dashboard redesign: progress log

One row per section. Updated when a section is committed. Commits are local on their own branch until the owner says push.

| Section | Branch | Status | Commit | Tests | Known gaps |
| --- | --- | --- | --- | --- | --- |
| Foundation (tokens, kit, shell, alert strip) | `design/foundation` | Committed | `9397a13` | see `FOUNDATION_DASHBOARD.md` | |
| Part 1: Home and Orders | `design/dashboard-home-orders` | Committed locally, not pushed | first commit on this branch | tsc clean; vitest 131 files / 1,248 tests; build passes | Alert strip repeats part of the Home action list; one shell control under 44px on phones; New order modal not redesigned; mocked-API screenshots only |
| Part 2: Menu | | Not started | | | |
| Part 3: Customers and Conversations | | Not started | | | |
| Part 4: Analytics and Settings | | Not started | | | |

Details for Part 1: `DASHBOARD_PART1_HOME_ORDERS.md`.

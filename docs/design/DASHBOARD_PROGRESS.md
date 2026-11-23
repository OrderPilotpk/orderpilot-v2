# Dashboard redesign: progress log

One row per section. Updated when a section is committed. Commits are local on their own branch until the owner says push.

| Section | Branch | Status | Commit | Tests | Known gaps |
| --- | --- | --- | --- | --- | --- |
| Foundation (tokens, kit, shell, alert strip) | `design/foundation` | Committed | `9397a13` | see `FOUNDATION_DASHBOARD.md` | |
| Part 1: Home and Orders | `design/dashboard-home-orders` | Committed locally, not pushed | `bb3d3ce` | tsc clean; vitest 131 files / 1,248 tests; build passes | Alert strip repeats part of the Home action list; one shell control under 44px on phones; New order modal not redesigned; mocked-API screenshots only |
| Part 2: Inbox (WhatsApp conversations) | `design/dashboard-home-orders` | Committed locally, not pushed | `4462c45` | tsc clean; vitest 133 files / 1,272 tests; build passes | No screenshots or measured metrics (drive C: under 0.15 GB, run skipped); bubble copy button is hover/focus only on touch screens; vertical customer-context adapter and shared SearchInput not restyled; media players only re-tokened |
| Part 3: Menu | | Not started | | | |
| Part 4: Customers | | Not started | | | |
| Part 5: Analytics and Settings | | Not started | | | |

Details: `DASHBOARD_PART1_HOME_ORDERS.md`, `DASHBOARD_PART2_INBOX.md`.

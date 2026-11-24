# Part 6 screenshots (SuperAdmin)

Taken with system Chrome via Playwright against the Vite dev server on port 5196, with every `/api/v1/**` call mocked. No
backend. Widths 390x844 (phone) and 1440x900 (desktop), full-page, reduced motion. The PNGs and `metrics.json` are not
committed.

Mock data is synthetic and consistent: 5 businesses (Burger Barn active, Karachi Grill in trial, Glow Salon trial expired,
City Clinic waiting for approval, Chai Corner suspended), 6 users, 4 WhatsApp connections (2 connected, Glow Salon
disconnected, City Clinic setup pending, Karachi Grill with 3 failed messages), 2 open business issues, 1 wallet top-up of
PKR 5,000.00 waiting, 2 AI usage rows. Endpoints that were not mocked answer 404, so a screen that depends on them shows
its error state; that is the case for Finance (see below).

| File | Shows |
| --- | --- |
| `login-*` | Login: larger logo (64px desktop / 56px phone), "Keep me logged in" checkbox in the accent green |
| `s1-dashboard-*` | Platform overview: Needs attention list (top-up, approval, issues, ended trial), the platform figures, sign-ups chart, type split, recent businesses |
| `s2-businesses-*` | Businesses list; on phones each row is a labelled card |
| `s2-business-360-*` | Business 360 overview with the single-level section nav |
| `s3-users-*`, `s3-issues-*`, `s3-activity-*` | Users, Business issues, Activity logs |
| `s4-whatsapp-*` | WhatsApp: Needs attention, figures, connections table ("Not recorded" where no method was sent) |
| `s4-ai-monitoring-*` | AI Monitoring, Businesses section |
| `s4-plans-*`, `s4-settings-*` | Plans & Billing; Platform settings (General) |
| `s5-finance-*` | Finance shell and nav after the token pass; the overview is in its error state (not mocked) |

Measured (`metrics.json`), phone screens (390): 0 controls under 44px on 11 of 13 screens; the other 2 (login, settings)
have 1 each, a checkbox whose whole label row is the target. No horizontal overflow, no page errors, no text under 12px
anywhere. Text under 14px on phones: 0 on login; 10-64 on SuperAdmin screens (table column labels, badges, dates and
captions at 12px). Desktop controls are 36-40px by design (`sm:min-h-10`).

What was seen and fixed in this pass: the dashboard figure links and table links were bare inline text on phones (now
44px rows); AI Monitoring's date range overflowed the phone width (now wraps, 44px inputs); Platform settings showed
skeletons for ever when its request failed (the error state existed but could not be reached); Business 360 printed
"Invalid Date" for a non-date "last active" value and showed blank order counts when a count was missing; stacked phone
cells with two lines (name and slug, owner and email) spread the lines across the row (now a label column and a value
column); "last message in Yesterday" on WhatsApp now reads "Last message: Yesterday".

Seen and left: Business 360 still has Title Case card headings and tinted order-count tiles (copy is locked by tests);
Finance was only captured in its error state; full-page shots draw the sticky sidebar only viewport-high.

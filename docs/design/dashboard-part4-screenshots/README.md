# Part 4 screenshots (Analytics, Settings, Deals)

Taken with system Chrome via Playwright against the Vite dev server, with every `/api/v1/**` call mocked. No backend. Widths 390x844 (phone) and 1440x900 (desktop), full-page.

Mock data is consistent: 14 orders today = 12 completed + 2 in progress; sales PKR 16,600 over 12 settled orders = PKR 1,383 average; channels 9 WhatsApp + 3 web + 2 table QR = 14; assistant 83% / staff 17% of 23 chats. Deal "Family Feast": 2 Zinger (650) + Large fries (480) + 2 Cola (150) = 2,080 at item prices, owner-set original 2,190, deal 1,950.

| File | Shows |
| --- | --- |
| `analytics-*` | Summary, one orders chart, channels, WhatsApp replies, best sellers |
| `analytics-empty-*` | A quiet day: every panel explains why it is empty; no % or average shown |
| `settings-list-*` | Phones: the section list. Desktop: rail plus Business profile |
| `settings-profile-*` | Business profile with the sticky save bar |
| `settings-whatsapp-*` | Connected WhatsApp; Disconnect asks first |
| `settings-payments-saved-*` | "Saved" next to Save payment settings |
| `settings-payments-error-*` | Server reason next to Save after a 500 |
| `deals-list-*` | The deals list as the page |
| `deal-editor-new-*` | New deal sheet with pinned Save |
| `deal-editor-errors-*` | Save with nothing filled: errors under Name, Dishes and Price |
| `deal-editor-edit-*` | Editing Family Feast |
| `deals-empty-*` | No deals yet |

Measured (`metrics.json`), phone screens: 0 controls under 44px on all 12, no horizontal overflow, 3–4 distinct radii. Text under 14px is 9–10 elements per screen (12px meta and sidebar group labels), 20 on analytics (chart axis ticks). Desktop controls are 36–40px by design.

Known capture artefacts: full-page shots show the sticky save bar where the viewport ended, and the sheet is only viewport-high.

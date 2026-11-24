# Part 5 screenshots (sign-in, kitchen, customers, broadcast, knowledge, billing)

Taken with system Chrome via Playwright against the Vite dev server, with every `/api/v1/**` call mocked. No backend.
Widths 390x844 (phone) and 1440x900 (desktop), full-page; the kitchen display also at 1280x800 (landscape tablet).
The PNGs and `metrics.json` are not committed.

Mock data is synthetic and adds up: the restaurant is "Burger Barn" in Hyderabad. Kitchen: 5 tickets (2 to prepare, 2
preparing, 1 ready) aged 3 to 31 minutes. Customers: 8 customers; Farhan Ali has 6 orders worth PKR 9,450, of which the 3
recent ones shown total PKR 5,400. Billing: wallet balance PKR 4,500.00 minus PKR 250.00 held = PKR 4,250.00 available;
ledger -250.00, +5,000.00 (4,750.00), -250.00 (4,500.00); this month 3 charged orders, PKR 250.00 commission, no refunds.

| File | Shows |
| --- | --- |
| `login-*`, `login-errors-*`, `login-server-error-*` | Login, empty-submit field errors, server error notice |
| `signup-*`, `signup-errors-*`, `signup-password-*`, `signup-received-*` | Sign up, all errors in one press, suggested password, "Registration received" |
| `forgot-*`, `forgot-code-*` | Reset password: email step, code and new password step |
| `verify-email-link-*`, `verify-email-broken-*` | Verify email ready, broken link with resend |
| `onboarding-*`, `onboarding-errors-*`, `onboarding-review-*` | Two-step first run: details, errors, check and finish |
| `kitchen-*`, `kitchen-ticket-*`, `kitchen-empty-*` | Kitchen lanes with ages (Waiting long / Late), ticket sheet, empty lanes |
| `kds-*` (incl. `kds-1280x800`) | Kitchen display board |
| `kds-pairing-owner-*` | Pairing screen with the note for a logged-in owner (the 401 explained) |
| `kds-offline-*` | Display offline, Try again |
| `customers-*`, `customers-search-empty-*` | Ruled customer list; a search with no match |
| `customer-detail-*`, `customer-edit-*` | Detail sheet with Call / Copy number / Open chat / Edit details and order chits; edit form |
| `broadcast-locked-*` | Broadcast "coming soon" lock |
| `knowledge-*`, `knowledge-empty-*`, `knowledge-faq-edit-*` | Knowledge with data, empty FAQs and web page, FAQ edit dialog |
| `billing-*` | Wallet & Billing hub after the token and size pass |

Measured (`metrics.json`), phone screens (390): 0 controls under 44px on 26 of 29 screens; the 3 sign-up screens have 2
each, the inline Terms and Privacy links inside a sentence. No horizontal overflow anywhere, nothing animated, no page
errors, 1-3 distinct radii. Text under 14px: 0 on every auth, onboarding and KDS screen; 4-15 on logged-in screens (the
shell's sidebar group labels, VIP / status chips and 12px meta such as dates); 22 on billing (ledger dates and captions).
Desktop controls in the shell are 36-40px by design.

What was seen: auth screens read as one plain surface each; kitchen tickets show age in words and the one next step;
the KDS is readable at arm's length on 1280x800; the customer list columns line up with their header at 1440 and stack
on phones; Knowledge shows "Not set" instead of blank boxes; billing keeps its layout with tokens. The wallet card still
has its green gradient (kept on purpose, see the Part 5 doc). Full-page shots of sheets are only viewport-high.

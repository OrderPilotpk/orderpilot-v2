# Dashboard Part 5: the remaining owner-side screens

Branch `design/dashboard-home-orders`, committed locally on top of `818b75c`, not pushed. Frontend only: no API contract,
backend or dependency changes. Screenshots were taken against a mocked API (no backend); see
`dashboard-part5-screenshots/README.md`.

| Group | Commit | Status |
| --- | --- | --- |
| G1 Sign-in and first run | `756605e` | Done |
| G2 Kitchen and kitchen display | `b2f2549` | Done |
| G3 Customers | `0cc1a7d` | Done |
| G4 Broadcast and Knowledge | `899f5ef` | Done |
| G5 Wallet & Billing hub (tokens and sizes only) | `d70ffd5` | Done |
| G6 Token sweep | `9371ab6` | Done (safe rules only; leftovers listed below) |

Final checks after the last code commit: `tsc --noEmit` clean, `vitest run` 146 files / 1,482 tests passing,
`npm run build` passes.

## G1 Sign-in and first run

Files: `features/auth/AuthShell.tsx` (new), `LoginPage`, `SignupPage`, `ForgotPasswordPage`, `VerifyEmailPage`,
`features/onboarding/OnboardingWizard.tsx`.

- One shared shell (`AuthShell`, `AuthField`, `AuthNotice`): counter background, the logo, one paper surface, an `h1`,
  sentence-case labels with "(required)", help and error text tied to the field with `aria-describedby`, errors in words
  under the field.
- Login: "Log in to OrderPilot", a show/hide password button that is named and pressed-state aware, a "Keep me logged in on
  this device" checkbox, server errors in a notice with `role="alert"`.
- Sign up: two fieldsets (your restaurant, your login), strength meter on tokens without emoji, "Suggest a password", and
  every error appears in one press (before, business name and address errors showed only on a second press).
  The "Registration received" screen explains the email step and what happens next.
- Reset password and verify email: one title per step, plain buttons ("Send reset code", "Save new password",
  "Send a new link"), and specific broken / expired link copy.
- Onboarding: two steps (details, then "Check and finish"). The cuisine, preparation time and channel inputs were
  removed because they were never saved; the payload sent is the same as before.

## G2 Kitchen and kitchen display

Files: `features/kitchen/*` (new `kitchenTicketUi.ts`), `features/kds/KdsPage.tsx`, `components/shared/SearchInput.tsx`.

- Tickets are chits: order number and age on top, table / pick-up / delivery, item lines with variants, add-ons, deal
  contents and special instructions, and exactly one next step (Start preparing / Mark ready).
- Age reads "Just in", "7 min", "1 h 05 min"; tickets still being worked on turn "Waiting long" at 10 minutes and "Late" at
  20 in words, colour and a coloured left edge. Nothing pulses.
- Kitchen page: plain summary line, lanes named with counts, no inner scroll (it cut tickets off on phones).
- `/kds`: light board, 24px order numbers, 18px items, 48px actions on a landscape tablet, named 44px sound / full
  screen / refresh buttons. **The /kds 401 for a signed-in owner:** the kitchen display uses its own pairing session, not
  the owner's login, so `/kds/session` returns 401 until the display is paired. A logged-in owner now sees a note saying
  exactly that above the pairing code field, instead of only a 401 in the console.

## G3 Customers

Files: `features/customers/CustomersPage.tsx`, `CustomerDetailDrawer.tsx`.

- A ruled list instead of the seven-column template table: customer and phone, area, orders, total spent, last order
  (tabular figures, header aligned to the rows). On phones each row stacks the same facts. The chat button is a named 44px
  target and only exists when a chat exists.
- Filters "All", "VIP", "Repeat (2+ orders)" with `aria-pressed` (the star emoji is gone); a named search; empty states
  that say whether the search, the filter or the business has no customers; "Try again" on error.
- Detail sheet: name and phone as title and description, then Call (`tel:`), Copy number, Open chat and Edit details,
  all 44px. Spend and completed orders, location (the vertical label shown in sentence case), labelled staff notes, and
  recent orders as tappable chits.
- `customersHardening.test.ts` now finds the edit button by role and name (it used the old Title Case tooltip) and uses
  the sentence-case labels; its assertions are otherwise unchanged.

## G4 Broadcast and Knowledge

Files: `features/broadcast/BroadcastPage.tsx`, `features/knowledge/KnowledgePage.tsx`,
`components/shared/PremiumFeatureGuard.tsx`.

- Broadcast is always locked as "coming soon" (`premiumLockFor` returns `unavailable`; there is no backend). The lock
  screen shared with Knowledge and Analytics is one flat surface with a plain heading; copy unchanged.
- The composer behind the lock no longer shows invented audience sizes (342/180/95/48), no longer fakes a "dispatched"
  banner and no longer calls the create endpoint that always throws. It drafts and previews only, with a disabled Send.
- Knowledge: business details as a ruled list with "Not set" for blanks, web page / FAQs / assistant instructions as
  flat sections, named 44px FAQ and source actions, honest empty states, labelled dialog fields. The claim that
  instructions are "enforced in real time" was removed. Operators no longer see disabled edit/delete icons.

## G5 Wallet & Billing hub

Files: `features/billing/BillingPage.tsx` and the eleven hub components in `features/settings/components/`.
Structure, copy, arithmetic and API use unchanged; the 37 billing test files (430 tests) pass unmodified.

- Colour classes moved to tokens (script plus a short manual list for sky "info" boxes, emerald-900, rose-900,
  slate-900 and the gradient end).
- Body text that was 11-12px is 14px; the four uppercase tracked labels are sentence case at 14px (same words); the
  wallet Refresh, back link, held-for-orders pill and "Your features" link are 44px.

## G6 Token sweep

`scripts/migrate-tokens.py` applied to every owner-side feature folder except `features/superadmin`, plus
`components/layout` and `components/shared` (never `components/ui`): 35 files, 881 swaps. Remaining raw colour classes
(mostly blue / indigo / violet / sky status colours that need a human decision), 94 in 21 owner-side files:

| File (under `frontend/src/`) | Remaining |
| --- | --- |
| `features/clinic/AppointmentsPage.tsx` | 11 |
| `features/ecommerce/EcommerceOrdersPage.tsx` | 9 |
| `features/inquiries/InquiryDetailDrawer.tsx` | 8 |
| `features/inquiries/InquiriesPage.tsx` | 8 |
| `features/ecommerce/EcommerceOrderDetailDrawer.tsx` | 8 |
| `features/clinic/ClinicAppointmentDetailDrawer.tsx` | 8 |
| `features/salon/BookingsPage.tsx` | 7 |
| `features/ecommerce/ProductCsvImportModal.tsx` | 7 |
| `features/salon/BookingDetailDrawer.tsx` | 6 |
| `features/settings/components/WalletBillingSettings.tsx` | 2 (the overdrawn rose gradient a test asserts) |
| `features/salon/ServicesPage.tsx` | 2 |
| `features/ecommerce/ProductsPage.tsx` | 2 |
| `features/dashboard/SalonDashboard.tsx` | 2 |
| `features/dashboard/OtherDashboard.tsx` | 2 |
| `features/dashboard/EcommerceDashboard.tsx` | 2 |
| `features/dashboard/ClinicDashboard.tsx` | 2 |
| `features/dashboard/AgencyDashboard.tsx` | 2 |
| `features/clinic/ClinicServicesPage.tsx` | 2 |
| `components/shared/DeleteUndoToast.tsx` | 2 |
| `features/settings/SettingsPage.tsx` | 1 |
| `features/orders/TableBillDialog.tsx` | 1 |

(`components/layout/SuperAdminLayout.tsx` also has 2, but it is SuperAdmin and out of scope.) The sweep only swaps
colours; the non-restaurant vertical screens still have their old layout, uppercase labels and small text.

## Tests added

`dashboardPart5Auth`, `dashboardPart5Kitchen`, `dashboardPart5Customers`, `dashboardPart5Knowledge` (behaviour and
accessibility names), and `dashboardPart5Tokens`, a source guard over the 18 redesigned files: no raw hex or palette
classes, no `bg-white`, no uppercase or tracking-wide labels, no `transition-all`, one-off pixel text sizes, pulse / ping
/ bounce, gradients, hover scaling or one-off shadows, and no emoji or exclamation marks in copy. The checklist follows
the "slop signs" of unslop by Damir Sokolovsky (CC BY 4.0).

## Open issues

- The wallet card keeps its gradient and coloured shadow: `phase8BillingUi` asserts the `from-rose` overdrawn gradient.
  Making it flat needs that test changed on purpose.
- Delivery zones (`settings/components/DeliveryZonesManager`, shown inside Knowledge) are not restyled: Title Case
  buttons, "Rs" chips and 11px labels remain.
- The shared validation messages in `lib/validations.ts` ("Please enter a valid…") are unchanged.
- Sign-up's inline Terms and Privacy links are under 44px tall (links inside a sentence).
- Desktop controls in the shell are 36-40px by design; phone screens measured 0 controls under 44px apart from the item
  above.
- Customer "last order" is the server's display string ("2 days ago", "Today"); it is shown as is.
- Mocked-API screenshots only; no screen reader, real phone or real backend pass.

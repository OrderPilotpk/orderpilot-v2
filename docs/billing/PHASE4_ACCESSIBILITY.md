# Phase 4 accessibility and contrast pass (workstream E)

Scope: every new financial interface of monthly billing plus the app-shell additions of this workstream.

## Method

- Automated: `@axe-core/playwright` (added as a devDependency) runs axe-core with the tags `wcag2a, wcag2aa, wcag21a, wcag21aa`
  (this includes `color-contrast`: 4.5:1 for text, 3:1 for large text and UI) against the REAL backend (no interception) in
  `frontend/e2e/ui-consistency/a11y-real.spec.ts`. The spec fails on any `serious` or `critical` violation. Every finding of every
  impact level is written to `docs/billing/phase4-a11y-axe.json` together with the list of screens scanned and the keyboard checks.
- Keyboard contract, automated per dialog (`keyboardCheck`): focus moves into the dialog on open; 14 Tab and 4 Shift+Tab presses never
  leave it; it has a dialog role and an accessible name; axe is run while it is open; Escape closes it; focus returns to the trigger.
- Manual checklist items that automation cannot judge (read from the code and the rendered pages): labelled controls, `aria-live`
  status regions, meaning never carried by colour alone (every state badge, banner and chip has text and an icon).

## Screens covered (26 axe scans in the final run)

Owner: Billing page with the shell banner and chip in the active, grace, expired, cancelled and trial states; AI settings with the
usage indicator; locked feature (not in plan; subscription inactive); pay-invoice dialog (open).
SuperAdmin: subscription payments queue; payment detail sheet; exceptions; Business 360 subscription card; cancel, complimentary,
schedule-plan-change and assign dialogs; billing-model transitions panel (ready and blocked) and switch dialog; Plan Builder list and editor.
Onboarding: sign-up plan step (empty, validation notice, chosen with consent); approval dialog.

## Result of the final run

Zero axe violations at any impact level on all 26 scans; keyboard checks passed for 9 dialogs/sheets
(see `keyboardChecks` in the JSON). Earlier runs of this work found and fixed the following:

| Finding | Where | Fix |
| --- | --- | --- |
| axe `label-content-name-mismatch` (serious): the chip's accessible name did not contain its visible text (WCAG 2.5.3) | shell validity chip | the accessible name now always begins with the visible text (`monthlyChipView`); Vitest `monthlyShellA11y.test.tsx` |
| Focus left behind the modal when the payment accounts had not loaded yet when the pay dialog opened (the focus target did not exist) | owner pay-invoice dialog | focus falls back to the dialog itself and moves to the first account when it arrives; Vitest regression (see limits) |

Other changes made for consistency that also help accessibility: the wallet wording "wallet app" in the pay dialog became "mobile
money app".

## Remaining limitations (honest)

- No screen-reader testing (NVDA, JAWS, VoiceOver, TalkBack) was done. Only axe plus keyboard automation and code reading.
- axe finds roughly a third of WCAG issues; it cannot judge reading order, meaningful link text in context or reflow. Not covered:
  zoom to 200 percent/400 percent reflow, forced-colours mode, reduced-motion behaviour.
- The approval dialog's focus return was not asserted (it opens from a row action menu that unmounts); Tab trapping and Escape were.
- The sidebar is a `complementary` landmark rather than a `nav`; axe reports no violation, but a labelled `nav` would be better. Not changed here
  (shared with PAYG; out of scope).
- Colour contrast was checked only for the default theme tokens and the rendered states in the seeded data; a restaurant-specific accent theme is not scanned.
- The Vitest focus regression was not proven to fail without the fix (no red run recorded); the Playwright keyboard check did fail before the fix.
- Scans ran at one desktop viewport (1360 or 1440 wide); the mobile layout was not scanned.

# Release UAT checklist

## Manual UAT

Automated runs cannot open the browser's native print dialog (headless Chrome has none). `frontend/e2e/audit/audit6.spec.ts` only proves that the PDF bytes reach the hidden print frame and that `print()` is called. These steps are NOT yet tested; a human fills in the tester and result columns.

| Step | Expected | Tester | Result |
|---|---|---|---|
| Billing > open an invoice detail > press Print (desktop Chrome) | Native print preview opens and shows the one-page branded invoice (logo, number, line items, totals, payment instructions) | | |
| Open a paid invoice > Receipt tab > press Print (desktop Chrome) | Native print preview shows the one-page branded receipt (receipt number, amount, payment reference) | | |
| Repeat the invoice print on desktop Safari or Edge | Same one-page branded invoice; no blank second page | | |
| Mobile Chrome (Android): invoice Print, then receipt Print | Print preview opens with the one-page invoice or receipt; layout not cropped | | |
| Mobile Safari (iOS): invoice Print, then receipt Print | Print preview or the share/print sheet opens with the one-page document | | |
| Cancel the print dialog (invoice, then receipt) | Dialog closes, the invoice detail stays open, and keyboard focus returns to the Print button | | |

## Browser compatibility and accessibility UAT (not yet tested)

Only desktop Chrome (headless, Playwright) and a 390px viewport in Chrome were exercised. Results are blank until a human tests them.

| Step | Expected | Tester | Result |
|---|---|---|---|
| Firefox desktop: Billing page, invoice detail, Change plan dialog, PAYG/monthly transition dialog | Layout intact, dialogs trap and restore focus, PDF download works | | |
| Safari desktop and iOS Safari: same screens, plus login pending-terms consent card | Same; no horizontal overflow at 390px; checkbox and buttons operable by touch | | |
| Screen reader (NVDA or VoiceOver): login > pending-terms card, including the choose-a-restaurant list | Heading announced on arrival, list items named by restaurant, accept button state and the confirmation message are announced | | |
| Keyboard only: Change plan, transition and consent dialogs | Tab order logical, Escape closes or returns, focus returns to the opener | | |
| Focus ring and disabled-button contrast (measured, not only visual) | Focus ring >= 3:1, disabled controls clearly distinguishable | | |
| Zoom 200% and prefers-reduced-motion on the Billing page and consent card | No clipped content; no essential motion | | |
| Pending-terms consent in two browser tabs for the same two restaurants (stale fingerprint) | Second tab gets the "terms changed" message, reloads, asks again | | |

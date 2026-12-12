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

# SuperAdmin Finance — backend contract gaps

Status: proposal for a separate backend ticket. Written alongside the frontend redesign of SuperAdmin Finance (branch `feat/superadmin-finance-redesign`). **Nothing here has been implemented.** All items are read-only API additions; none changes a financial calculation, a ledger rule, or a write path.

The redesigned UI currently works around each gap in an honest way (it never filters one page and presents it as complete, never merges lists, never invents totals). Each item below says what the UI does today and what the API addition would let it do.

| # | Gap | Where | UI today | Proposed read-only addition | Priority |
|---|---|---|---|---|---|
| 1 | Wallet transactions have no type or date filter | `GET businesses/{id}/wallet/transactions` takes only `per_page` | Shows the full ledger, paged, with a note that filtering is unavailable. Nothing is filtered client-side. | `type[]`, `from`, `to` (UTC), optionally `order_number`/`reference` search. | High |
| 2 | No platform-wide money-movement ledger | none | Transactions & Audit requires choosing a restaurant. Without one it shows platform policy history only. | A paginated cross-restaurant ledger read with the same filters as item 2 and a `business_id` filter, or at minimum a daily aggregate by type. | Medium |
| 3 | PAYG list rows lack commission cap and source | `prepaid/restaurants` returns `commission: {current_basis_points, after_trial_basis_points}` only | The list shows the rate; the cap, source and effective dates appear on the restaurant profile (from `prepaid-detail`). | Return the same `CommissionTerms` object (rate, min/max fee, components, source, effective dates) per row. | Medium |
| 4 | AI costs list has no "has activity" filter | `GET superadmin/ai/businesses` (AiBillingController::adminBusinesses) | Idle restaurants are hidden per page, so the UI cannot say how many active restaurants exist in total. | `has_activity=1` (calls > 0 or uncalculated calls > 0) with a correct `meta.total`. | Medium |
| 5 | Minimum top-up can only change together with commission | `PATCH setup/payg-pricing` | Wallet Funding shows the minimum read-only and links to Commission Pricing. | Either a separate audited endpoint for the minimum top-up, or keep as is and treat as intended. Needs a product decision. | Low |
| 6 | Payment-method eligibility is not exposed | `config('wallet.topup_methods')` | The method filter lists the platform defaults (bank transfer, JazzCash, Easypaisa); Wallet Funding derives available methods from active receiving accounts. | Expose the configured top-up methods in the existing wallet/config read. | Low |
| 7 | Access policy and feature flags are config-only | `prepaid/config` | Shown read-only in Access & Features and Advanced. | None needed unless product wants SuperAdmin-editable policy; that is a separate, approved financial/policy change. | — |
| 8 | Independently verified Meta billing ownership does not exist | `whatsapp-usage` returns recorded owners only | UI says "Recorded as billed to …, not verified with Meta". | Out of scope here: the ownership-verification task is deliberately deferred (needs migrations and Graph calls). | Deferred |
| 9 | WhatsApp usage list has no pagination | `GET whatsapp-usage` | One request per UTC month (current/previous), cached 60 s, no polling. Returns every restaurant with usage for the period; the server caps a period at 366 days. | Pagination plus a `business_id`/search filter if restaurant count grows large. | Low, revisit with real volume |

## Notes for whoever picks this up

- Items 1 and 3 remove the most workarounds: item 1 makes the per-restaurant ledger useful for dispute work (find all reversals, or one week's holds), and item 3 lets the restaurant list show the commission cap and source without opening each profile.
- All proposed endpoints should be SuperAdmin-only, tenant-explicit, paginated with a hard `per_page` cap, and covered by cross-tenant leak tests (see Phase 9 test notes in the master plan).

## Legacy weekly billing: frontend removed, backend intentionally kept

The weekly-billing UI has been removed from SuperAdmin Finance (nothing is launched, so there is no real restaurant or obligation on it): no Legacy area, no weekly payments or bills screens, no weekly policy editor, no Restaurants billing-model switch, and no weekly receivables or claims on the Overview, sidebar badge, notifications or dashboard. Old links (`?section=payments`, `?section=legacy`, `model=legacy`) land on the Overview or the pay-as-you-go list. A restaurant that is not on pay-as-you-go opens a profile that shows its identity and one sentence saying weekly billing has been retired, with no financial controls.

The **backend, tables, routes, notification payload and migrations for weekly billing are intentionally still present**, pending a separate, approved decommission migration (plan Phase 10: dry-run report per business, archive of statements and payment proofs, rollback by reversal rather than delete). Because the server still accepts and returns that data, the admin API client keeps only what the remaining screens use; the frontend notification type still tolerates a `pending_payments` field if the server sends it.

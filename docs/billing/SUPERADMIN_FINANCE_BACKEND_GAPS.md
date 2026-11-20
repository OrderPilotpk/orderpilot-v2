# SuperAdmin Finance — backend contract gaps

Status: proposal for a separate backend ticket. Written alongside the frontend redesign of SuperAdmin Finance (branch `feat/restaurant-wallet-billing-ux`). **Nothing here has been implemented.** All items are read-only API additions; none changes a financial calculation, a ledger rule, or a write path.

The redesigned UI currently works around each gap in an honest way (it never filters one page and presents it as complete, never merges lists, never invents totals). Each item below says what the UI does today and what the API addition would let it do.

| # | Gap | Where | UI today | Proposed read-only addition | Priority |
|---|---|---|---|---|---|
| 1 | No billing-model filter or merged restaurant list | `GET superadmin/commercial-billing/businesses` (legacy list) vs `prepaid/restaurants` (PAYG list) | Restaurants has a "Pay-as-you-go / Legacy weekly" switch; each model is read from its own endpoint. There is no "All restaurants" view and no cross-model search. | One paginated directory endpoint (or a `billing_mode` filter plus PAYG fields on the `businesses` list) returning billing model, trial state, commission terms, wallet or amount due, and attention flags. | High |
| 2 | Wallet transactions have no type or date filter | `GET businesses/{id}/wallet/transactions` takes only `per_page` | Shows the full ledger, paged, with a note that filtering is unavailable. Nothing is filtered client-side. | `type[]`, `from`, `to` (UTC), optionally `order_number`/`reference` search. | High |
| 3 | No platform-wide money-movement ledger | none | Transactions & Audit requires choosing a restaurant. Without one it shows platform policy history only. | A paginated cross-restaurant ledger read with the same filters as item 2 and a `business_id` filter, or at minimum a daily aggregate by type. | Medium |
| 4 | PAYG list rows lack commission cap and source | `prepaid/restaurants` returns `commission: {current_basis_points, after_trial_basis_points}` only | The list shows the rate; the cap, source and effective dates appear on the restaurant profile (from `prepaid-detail`). | Return the same `CommissionTerms` object (rate, min/max fee, components, source, effective dates) per row. | Medium |
| 5 | AI costs list has no "has activity" filter | `GET superadmin/ai/businesses` (AiBillingController::adminBusinesses) | Idle restaurants are hidden per page, so the UI cannot say how many active restaurants exist in total. | `has_activity=1` (calls > 0 or uncalculated calls > 0) with a correct `meta.total`. | Medium |
| 6 | Minimum top-up can only change together with commission | `PATCH setup/payg-pricing` | Wallet Funding shows the minimum read-only and links to Commission Pricing. | Either a separate audited endpoint for the minimum top-up, or keep as is and treat as intended. Needs a product decision. | Low |
| 7 | Payment-method eligibility is not exposed | `config('wallet.topup_methods')` | The method filter lists the platform defaults (bank transfer, JazzCash, Easypaisa); Wallet Funding derives available methods from active receiving accounts. | Expose the configured top-up methods in the existing wallet/config read. | Low |
| 8 | Access policy and feature flags are config-only | `prepaid/config` | Shown read-only in Access & Features and Advanced. | None needed unless product wants SuperAdmin-editable policy; that is a separate, approved financial/policy change. | — |
| 9 | Independently verified Meta billing ownership does not exist | `whatsapp-usage` returns recorded owners only | UI says "Recorded as billed to …, not verified with Meta". | Out of scope here: the ownership-verification task is deliberately deferred (needs migrations and Graph calls). | Deferred |
| 10 | WhatsApp usage list has no pagination | `GET whatsapp-usage` | One request per UTC month (current/previous), cached 60 s, no polling. Returns every restaurant with usage for the period; the server caps a period at 366 days. | Pagination plus a `business_id`/search filter if restaurant count grows large. | Low, revisit with real volume |

## Notes for whoever picks this up

- Items 1, 2 and 4 remove the most workarounds and would let the Restaurants directory offer a single "All" view with server-side sort across both models.
- Item 2 also makes the per-restaurant ledger useful for dispute work (find all reversals, or one week's holds).
- All proposed endpoints should be SuperAdmin-only, tenant-explicit, paginated with a hard `per_page` cap, and covered by cross-tenant leak tests (see Phase 9 test notes in the master plan).
- Legacy weekly billing is intentionally still fully reachable in the UI (Legacy weekly billing area and restaurant profile). Decommissioning it is a separate, approval-gated migration (plan Phase 10), not part of these items.

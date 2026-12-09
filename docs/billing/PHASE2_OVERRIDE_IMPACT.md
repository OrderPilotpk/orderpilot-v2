# Phase 2 override impact: overrides that were ignored before and now restrict

Status: evidence from a **seeded disposable SQLite database** (no production access, no production data was read or changed). The
numbers below describe the fixture, not production. The production answer needs the read-only audit command (below) run on a copy of
production data, and a decision per row.

## How this was produced

```
APP_ENV=local DB_DATABASE=<disposable file>           # never a shared or production database
php artisan migrate --force
php artisan dev:seed-override-audit-fixtures          # local-only seeder (refuses outside APP_ENV=local|testing)
php artisan commercial:audit-feature-overrides --json # read-only; output saved as PHASE2_OVERRIDE_AUDIT_OUTPUT.json
```

The seeder creates one restaurant per (business model x override shape): 14 shapes x 3 cohorts (PAYG, legacy weekly, monthly) = 42, each
carrying that shape for six features, plus one restaurant with a stale key and a technical key: 43 restaurants, 254 stored overrides.
The audit command now decides with the **real entitlement resolver** (not by guessing from the stored shape), so odd shapes are reported
exactly when they restrict. The raw output is `docs/billing/PHASE2_OVERRIDE_AUDIT_OUTPUT.json`.

## What Phase 2 changed

Only features that gained an enforcement point can newly restrict. Compared with the Phase 1 code (`git grep` of the Phase 1 branch):

| Feature key | Surface that did NOT look at an override before | Surfaces that already honoured it (unchanged) |
|---|---|---|
| `web_ordering` | public web ordering page and new web orders (`StorefrontController`) | none: the key did not exist as a gate |
| `menu_flyer_processing` | flyer upload (`MenuFlyerController@store`), WhatsApp flyer sending (`MenuDeliveryService`; the customer gets the text menu instead) | none |
| `knowledge_faqs` | assistant knowledge/FAQ search and retrieval (`KnowledgeCapability`, `SearchKnowledgeTool`, `FaqSearchService`, `VectorSearchService`) and the knowledge indexing job | dashboard `knowledge/*` routes (`premium:knowledge_faqs`) |
| `order_placement` | assistant checkout of a draft (`CheckoutService`) | the ordering capability and cart tools (`hasFeature`) |
| `table_ordering` | the public menu's "table ordering enabled" flag | table order intake and QR sessions (`hasFeature`) |

Not on the list, on purpose: `analytics` (dashboard routes already had `premium:analytics`) and `voice_ordering` (already guarded in the
chatbot engine and prompt). A switch-off on them restricted the same things before and after. The old audit list wrongly included both; it
no longer does (`AuditFeatureOverridesCommand::NEWLY_ENFORCED`).

## Override shapes that were ignored before and now restrict

Feature keys: `web_ordering`, `menu_flyer_processing`, `knowledge_faqs`, `order_placement`, `table_ordering`. "Restricts" is the result of
the real resolver in the seeded database (`PHASE2_OVERRIDE_AUDIT_OUTPUT.json`).

| Stored value at `metadata.feature_overrides.<key>` | PAYG | Legacy weekly | Monthly |
|---|---|---|---|
| `{"enabled": false, "reason": "...", "updated_at": "..."}` (what the SuperAdmin UI writes) | restricts | restricts | restricts |
| `{"enabled": false, "reason": ""}` and `{"enabled": false}` | restricts | restricts | restricts |
| scalar `false`, `0`, `"0"` (old flat form) | restricts | restricts | restricts |
| `{"enabled": 0}` | no effect | **restricts** | no effect |
| `{"enabled": "0"}` | no effect | **restricts** | no effect |
| `{"enabled": "false"}` (string) | no effect | no effect (the string is truthy: the legacy path reads it as ON) | no effect |
| `{"enabled": true ...}`, scalar `true`, `{"enabled": null}`, `[]` | no effect | no effect | no effect |

**Inconsistency found (decision needed):** the legacy weekly path reads an override through `Business::getFeatureOverride()`, which coerces
`0` / `"0"` to false; the PAYG and monthly paths require a strict boolean `false`. So `{"enabled": 0}` and `{"enabled": "0"}` restrict
legacy weekly restaurants only. The SuperAdmin UI never writes these shapes (it writes a real boolean), so they can only come from manual or
old data. This was not changed here: either clean such rows to an explicit boolean, or align the resolver, but that is a product decision.

What the owner or customer sees when an override restricts:

- `web_ordering`: the online ordering page shows as unavailable and new web orders are refused as a paused web channel.
- `menu_flyer_processing`: flyer upload answers 403 (`FEATURE_NOT_AVAILABLE`); the assistant sends the text menu; stored files are kept.
- `knowledge_faqs`: the assistant answers without searching the knowledge base; new knowledge sources are not indexed (uploads stay).
- `order_placement`: a draft at checkout is kept and the customer is told the team will help; no order is created. Accepted orders are untouched.
- `table_ordering`: the public menu stops advertising table ordering (new table orders were already refused).

## Remediation and decisions needed (nothing below was applied)

1. **Run the audit on a production copy** (or via the read-only inventory process, `MONTHLY_BILLING_PRODUCTION_INVENTORY.sql`). Every row in
   `switch_offs_newly_enforced` is a restaurant whose behaviour changes when the gates ship. For each, the SuperAdmin decides:
   keep it (the restriction is now real and intended) or clear the override through the SuperAdmin UI (audited, with a reason).
2. **Legacy-only shapes `{"enabled": 0}` / `{"enabled": "0"}`:** decide between a one-off cleanup to explicit booleans and a resolver change.
3. **Overrides without a reason** (198 of 254 in the fixture because the fixture seeds many reasonless shapes; production count unknown): add a
   reason on the next edit; no data is changed automatically.
4. **Stale keys** (e.g. a typo such as `web_odering`): inert today; clear them through the UI. New stale keys can no longer be written.
5. **Release order:** ship the gates only after step 1 has been reviewed, so no restaurant is surprised. The gates stay narrow: a legacy plan
   that never included a feature is not newly refused, PAYG keeps its core features (`PaygLegacyRegressionMatrixTest`).

# Plan Builder API (Phase 2 contract)

Status: Phase 2 contract between the backend and the SuperAdmin Plan Builder UI. Nothing here activates a monthly customer, takes a
payment or issues an invoice. Plans have no subscribers yet, so every subscriber figure is `null` ("not tracked yet"), never `0`.

All SuperAdmin endpoints live under `/api/v1/superadmin/commercial-billing` (`EnsureSuperAdmin` + 2FA, like the rest of Finance).
Success responses use the existing envelope `{ "data": ... }` (plus optional `meta`). Errors use the existing envelope
`{ "error": { "code": "PLAN_FEATURE_DEPENDENCY_MISSING", "message": "…", "request_id": "…", "details": { … } } }` with the HTTP status noted per case
(422 validation, 409 state conflicts, 404 unknown plan); request-validation failures use the same envelope: `422 { "error": { "code": "VALIDATION_ERROR", "message": "…", "details": { "field": ["…"] } } }`.
Money is an integer in minor units (`price_minor`, PKR paisa). There are no plan names, prices or feature lists in the frontend: everything
below comes from the API.

## Catalog (the only source of feature and limit lists)

`GET /plan-catalog`

```json
{ "data": {
  "currency": "PKR", "interval": "month",
  "features": [ { "key": "ai_bot", "label": "WhatsApp AI assistant", "description": "…",
                   "class": "configurable", "depends_on": ["meta_cloud_api", "catalog_sync"],
                   "plan_selectable": true, "always_included": false, "implemented": true,
                   "advertised": true, "unavailable_reason": null } ],
  "limits":   [ { "key": "ai_daily_runs", "label": "AI assistant replies per day", "description": "…", "unit": "runs per day",
                   "min": 1, "max": 100000, "selectable": true } ]
} }
```

`publication_enabled` (boolean, added to the object above next to `currency`/`interval`) mirrors the rollout control
`COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED` (default **false**). While false, drafts can be created and edited, but `publish` answers
`409 PLAN_PUBLICATION_DISABLED` and the public API returns an empty `plans` list. The UI must disable "Publish" with an explanation in that case.

`class` is one of `mandatory | configurable | included | opt_in | unavailable`:

| class | in the editor |
|---|---|
| `mandatory` | shown as "Always included", locked on |
| `configurable` | a toggle, only when `plan_selectable` is true; otherwise shown disabled with "Not available to choose yet" and the reason; it is NOT part of any plan (a monthly plan only has what it lists) |
| `included` | locked on, not a choice. When `advertised` is false (voice ordering) it is shown as "Not offered yet" with the reason and never as part of a plan |
| `opt_in` | shown as "Set per restaurant by the platform team", locked off, never plan-granted |
| `unavailable` | shown disabled "Not available yet", never advertised |

`advertised` (boolean) is true only for implemented `mandatory`/`configurable` features: those may be named to customers. `included` (voice ordering),
`opt_in` and `unavailable` features are never shown in the builder preview or the public plans API. `unavailable_reason` is `null` for a choice
and for mandatory features, otherwise `{ "code", "message" }` explaining why the feature cannot be chosen: `not_yet_enforced` (configurable but not
released: some gate is missing), `opt_in` (set per restaurant, never plan-granted), `unavailable` (not built) or `not_offered` (exists but is not
offered to customers, e.g. voice ordering because the assistant does not transcribe voice notes). The editor shows that message next to the disabled
switch; a dependency that cannot be chosen is derived by the editor from `depends_on`.

`depends_on` lists catalog keys that must be present (or always included) for the feature to be published.

## Plans

A plan has presentation fields (edited on the plan, audited) and versions (price, features, limits; immutable once published).

`GET /subscription-plans?status=draft|published|archived`  (all when omitted)

```json
{ "data": [ {
  "id": "uuid", "slug": "string", "internal_name": "string",
  "status": "draft|published|archived", "visibility": "public|private",
  "display_order": 1, "is_recommended": false,
  "current_version": { "id": "uuid", "version": 3, "name": "string", "description": "string|null", "price_minor": 500000,
                       "currency": "PKR", "interval": "month", "features": ["ai_bot"], "limits": { "ai_daily_runs": 500 },
                       "status": "published|superseded|draft", "published_at": "iso", "change_reason": "string" } ,
  "draft_version": { "...same shape, status draft..." },
  "subscribers": null, "updated_at": "iso" } ] }
```

`GET /subscription-plans/{plan}` – the same plan plus `versions: [ ...all versions, newest first... ]` (history). Each version carries `subscribers: null`.

`POST /subscription-plans`  `{ "slug": "kebab-case", "internal_name": "…", "visibility": "public|private", "display_order": 1,
"draft": { "name": "…", "description": "…", "price_minor": 500000, "features": ["…"], "limits": { "…": 1 } } }` → 201, plan with a draft version.
`slug` is unique, lowercase kebab-case, and cannot be changed after the first publish.

`PUT /subscription-plans/{plan}/draft`  `{ name, description, price_minor, features, limits, change_reason }` – creates or replaces the single
open draft version. Editing a published plan's price, features, limits or name this way never touches the published version.
Draft validation (422) covers types and registry membership only; dependency and price rules are checked at publish (but the editor may show them live from the catalog).

`PATCH /subscription-plans/{plan}`  `{ internal_name?, visibility?, display_order?, is_recommended?, reason }` – presentation only; `reason` is required.
Setting `is_recommended: true` clears the flag on every other plan atomically (at most one recommended published public plan).

`POST /subscription-plans/{plan}/publish`  `{ "version_id": "uuid", "reason": "…" }` – the draft becomes the plan's current published version; the previous current
version becomes `superseded`. 422 (409 where stated) with `error.code` and `error.details`:

| code | meaning |
|---|---|
| `PLAN_PRICE_INVALID` | price must be a positive whole number of minor units |
| `PLAN_FEATURE_NOT_SELECTABLE` | a feature is unknown, unavailable, opt-in, or not released for plans (`error.details.features`) |
| `PLAN_FEATURE_DEPENDENCY_MISSING` | `error.details.missing`: `[ { "feature": "knowledge_faqs", "requires": ["ai_bot"] } ]` |
| `PLAN_LIMIT_INVALID` | unregistered, not selectable, or out of range (`error.details.limits`) |
| `PLAN_NAME_REQUIRED` | a customer-facing name is required |
| `PLAN_VERSION_NOT_DRAFT` | that version is not the open draft (409; includes a concurrent publish of the same draft) |
| `PLAN_ARCHIVED` | restore the plan first (409) |

`POST /subscription-plans/{plan}/archive`  `{ reason }` – removes the plan from the public API and clears `is_recommended`; versions are kept.
`POST /subscription-plans/{plan}/restore`  `{ reason }` – back to `published` (when it has a current version) or `draft`.
`DELETE /subscription-plans/{plan}` – only a plan that was never published (409 `PLAN_ALREADY_PUBLISHED` otherwise).

Every mutation writes an audit record (actor, old and new values, reason) and bumps the public `revision` when public output could change.

## Public API (no authentication; no marketing-site integration in Phase 2)

`GET /api/v1/public/subscription-plans` – throttled; only `published` + `public` plans with their current version, ordered by `display_order`.
`Cache-Control: public, max-age=300`, `ETag: "<revision>"`; a matching `If-None-Match` returns `304`.

```json
{ "data": { "currency": "PKR", "revision": 42, "plans": [ {
  "slug": "…", "version": 3, "name": "…", "description": "…",
  "price": { "amount_minor": 500000, "currency": "PKR", "interval": "month" },
  "features": [ { "key": "ai_bot", "label": "WhatsApp AI assistant" } ],
  "limits": [ { "key": "ai_daily_runs", "label": "AI assistant replies per day", "value": 500, "unit": "runs per day" } ],
  "is_recommended": false, "display_order": 1 } ] } }
```

`features` lists the plan's chosen features plus the always-included ones; unavailable, opt-in and unreleased features are never listed.
No internal names, ids, subscriber counts or private plans are exposed.

# Phase 7: Modular SaaS experience

Date: 2026-12-10. Every rollout control stays off; nothing is merged, deployed or notified.

## Modules and dependencies (`FeatureCatalog`)
| Module (key) | Depends on | Plan choice |
|---|---|---|
| **WhatsApp connection** (`meta_cloud_api`, now a choice) | none | yes |
| **WhatsApp inbox** (`whatsapp_gateway`, now a choice) | `meta_cloud_api` | yes |
| WhatsApp AI assistant (`ai_bot`) | connection, inbox, menu | yes |
| WhatsApp AI ordering (`order_placement`) | `ai_bot` | yes |
| Knowledge and FAQs (`knowledge_faqs`), Menu flyers | `ai_bot` / menu | yes |
| **Public restaurant page** (`public_storefront`, new) | menu | yes |
| **Website customization** (`website_customization`, new) | `public_storefront` | yes |
| Online ordering (`web_ordering`) | `public_storefront` (was: menu) | yes |
| Table QR ordering (`table_ordering`) | `public_storefront` (was: menu) | yes |

Always on for every monthly plan, whatever the package: the menu, billing, orders and their history. The WhatsApp connection and inbox are now plan choices, so a completely WhatsApp-free QR + Web package exists. A version published before this change that lists any WhatsApp feature keeps both (implied); switching the connection off takes the inbox and AI with it (`FEATURE_DEPENDENCY_UNMET`). Stored conversations and connection state stay readable; sending, taking over and connecting are refused (`premium:whatsapp_gateway`, `meta_cloud_api` checks in the controllers).

The Plan Builder refuses a package whose choices miss a dependency (`PLAN_FEATURE_DEPENDENCY_MISSING`), so a customer can never buy half a module. Arbitrary packages work: WhatsApp only, QR + Web only, premium, or any custom mix (for example a branded menu page with no ordering).

**Existing published versions are immutable.** A version published before the page became its own module lists only web ordering or Table QR; the resolver therefore treats `public_storefront` as implied by either of them (one way only). Weekly (legacy) and PAYG restaurants never consulted a plan and keep every module.

## Enforcement (backend is the authority)
| Surface | Rule |
|---|---|
| `PUT /website-settings`, banner upload and delete | `premium:website_customization`; reads stay open (saved values are history) |
| Table QR settings change, token rotation | existing table-ordering availability rules (`TABLE_ORDERING_UNAVAILABLE`); reads stay open |
| Storefront domain change and verify | `premium:public_storefront` |
| Public page (`/storefront/{slug}/menu`) | 404 (same as an unknown restaurant) when the plan has no public page or OrderPilot switched it off. A lapsed subscription does not close it: the menu stays readable and new orders pause by their existing rules |
| Public look (colours, banners, announcement) | the default look while the module is off; saved values are kept and come back with the module |
| New web and QR orders | unchanged (`web_ordering`, `table_ordering`, expiry pause) |

A refusal is 403 `FEATURE_NOT_ENTITLED` (code unchanged) with `error.details.cause` and `feature`.

## After expiry (contract MA-3) and upgrade consent
- An expired subscription whose plan included the WhatsApp connection and inbox keeps the **manual inbox** (read, reply, take over) and the connection. AI automation (`ai_bot`) and new orders (`order_placement`, web/QR) stop. A plan that never included WhatsApp has no inbox; a suspended account has nothing. Resolver exception sits before the inactive branch; test: `MonthlyPhase7/ExpiredInboxContractTest`.
- Upgrade requests follow the plan-change policy: the owner's accepted price is the recorded consent reference (`upgrade-request:<id>`); approval schedules the existing plan change at the next renewal boundary (no immediate change, no proration). If the plan price changed after the request, approval is refused (`UPGRADE_PRICE_CHANGED`) and the owner asks again.

## Four causes, told apart
`subscription_inactive` (paid period ended), `not_in_plan` (plan never included it), `admin_restricted` (account restricted or switched off by OrderPilot), `unavailable` (not built). Backend: `BusinessAccessPolicy::denialCause`. Dashboard: the monthly lock screen already worded each separately; only a plan exclusion offers plans, expiry points to Billing.

## Dashboard
Table & QR and Website stay in the sidebar and in the mobile bottom bar / More sheet with a lock when not entitled. The locked screen lists the benefits, then the published plans that include the feature and everything it needs (read live from the published plans, cheapest first, so a newly published package appears by itself). A restaurant that has not been told anything (older server, PAYG) is never locked out of these two tabs.

## Upgrade requests (no new approval or renewal policy)
`GET billing/subscription/recommendations?feature=`, `POST/GET/DELETE billing/subscription/upgrade-requests` (owner asks, manager reads), SuperAdmin `GET/POST superadmin/subscription-billing/upgrade-requests[/{id}/resolve]`. A request alone changes nothing. In Finance > Subscription Payments > Upgrade requests a SuperAdmin sees the pending queue (restaurant, current and requested plan, price difference), approves (this calls the EXISTING scheduled plan change: first renewal boundary after the notice period, price difference confirmed, lock version checked) or rejects with a reason, and later sees whether the change is scheduled or active. Mutations are servicing-gated like every other money-adjacent action; one pending request per feature.

## Flaky `websiteTab` test: confirmed real defect, fixed
Cause: the colour text box was initialised to `''` and filled by an effect after the first paint, so the page briefly showed an empty colour field. The test (and a fast user) could read it in that window. Reproduced deterministically by recording every DOM state of the field (`['', '#6b21a8']`). Fix: the box shows the draft colour directly and keeps typed text separately. Regression test added.

## Remaining gaps
- Public plan descriptions on the marketing site list the new modules only after the website repo branch is pushed and deployed.
- The earlier owner decisions and production gates are unchanged (see RELEASE_CHECKLIST_MONTHLY_BILLING.md).

## Self-service plan change (supersedes the request-then-approval flow for new changes)
`POST billing/subscription/plan-change` `{plan_version_id, accepted_price_minor, consent:true}` and `DELETE billing/subscription/plan-change` (owner only, servicing-gated, throttled). The target must be a **published, public** plan version offered by the Change plan window; the accepted price must equal the current price (else 409 `SUBSCRIPTION_TERMS_CHANGED`). The change is scheduled by the existing `schedulePlanChange` at the first renewal boundary (trial expiry and paid coverage preserved, no immediate change, no proration, no refund); it is refused while cancelling, while another change is scheduled, for PAYG/legacy restaurants, and when the next invoice is already issued (`PLAN_CHANGE_TOO_EARLY`, owner told to pay and choose again). Consent reference `owner-self-service:<user>:<version>:<price><currency>` is in the audit record. Any pending legacy request of that restaurant is marked withdrawn (history kept). The owner can withdraw a scheduled change until an invoice carries the new plan. No SuperAdmin approval is involved.
Legacy requests: `commercial_billing.subscription.upgrade_requests_enabled` (env `COMMERCIAL_UPGRADE_REQUESTS_ENABLED`, default true) controls only creation of NEW requests (`POST upgrade-requests` answers 410 `UPGRADE_REQUESTS_RETIRED` when off). Listing, withdrawal and SuperAdmin approve/reject of existing requests keep working so none is lost or silently approved. The dashboard no longer creates requests. Open: the PostgreSQL race suite for requests (`PostgresMonthlyUpgradeRequestRaceTest`) is unchanged and still exercises the legacy path; turning the flag off in production is a later, separate decision.

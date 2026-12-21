# OrderPilot Security Route Matrix

Source: `backend/routes/api.php` (558 lines) at develop `49fe704d`, plus `backend/bootstrap/app.php` (global/route middleware) and `backend/routes/web.php`, `routes/console.php`. Static read only. All routes below sit under `/api` (Laravel api prefix). `v1` routes are `/api/v1/...`.

Global middleware on every API request (`bootstrap/app.php:25-37`): `SetTokenFromCookie` (cookie -> Bearer, validated by Sanctum), `StorefrontCustomDomainCors`, `throttleApi('api')` (600/min per token hash or 1200/min per IP; see SEC-013), trusted proxies = private ranges + ALB header.

Middleware legend:
- `public` = no authentication.
- `auth` = `auth:sanctum`.
- `T+M` = `auth` + `tenant` (SetTenantContext: header `X-Business-Id` / `X-Workspace-Id` / `?business_id`) + `business.member` (active membership, business active, trial/billing access; SuperAdmin bypasses and acts as owner).
- `role(x)` = `business.role:x` (SuperAdmin bypasses; `platform_*` roles bypass).
- `cap(x)` = `capability:x`; `prem(x)` = `premium:x`.
- `SA` = `auth` + `EnsureSuperAdmin` (is_superadmin AND, when `SUPERADMIN_2FA_REQUIRED`, 2FA enrolled).
- Verdict: OK = protection matches what the handler does (handler tenant-scoped); NOTE = acceptable with a remark; FINDING = see register ID.

## A. Public routes (no authentication)

| Route | Protection | Handler scoping | Verdict |
|---|---|---|---|
| GET `v1/whatsapp/meta-webhook` | throttle 60/min; verify token `hash_equals`, fail-closed if unset | n/a | OK |
| POST `v1/whatsapp/meta-webhook` | throttle 1200/min; HMAC `X-Hub-Signature-256` over raw body, fail-closed if app secret unset; message dedupe by id per business | tenant resolved from `phone_number_id` only (ambiguous => ignored) | OK (connect side: SEC-002) |
| POST `v1/auth/signup` | throttle 10/min/IP; `PUBLIC_SIGNUPS` setting; password policy; business created `pending` | n/a | NOTE SEC-008/009 |
| POST `v1/auth/login` | 10/min/IP + 5 failures/15 min per email+IP | uniform 401 | NOTE SEC-008/010 |
| POST `v1/auth/2fa/verify` | 10/min/IP; ticket (48 chars, 5 min, 5 attempts) + 10 guesses/15 min/user; TOTP replay-protected | n/a | OK |
| POST `v1/auth/logout` | 10/min/IP; revokes current token if any | n/a | OK |
| POST `v1/auth/forgot-password` | 10/min/IP; neutral response | n/a | NOTE SEC-008/009 |
| POST `v1/auth/reset-password` | 10/min/IP; 5 failed/15 min per email; code bcrypt, 15 min | revokes all tokens on success | OK |
| POST `v1/auth/email/verify/{id}/{hash}` | 10/min/IP; signed URL (60 min) + sha1(email) hash | n/a | OK |
| POST `v1/auth/email/resend` | 10/min/IP; 3/5 min per email, 10/5 min per IP; uniform response | n/a | OK |
| POST `v1/kds/pair` | 10/min/IP; 8 char code from 32 symbols, 5 min TTL, HMAC digest | issues 30 day station cookie (path `/api/v1/kds`, HttpOnly, Lax, Secure in prod/staging) | OK |
| GET `v1/kds/session`, GET `v1/kds/orders`, POST `v1/kds/orders/{id}/start-preparing`, POST `v1/kds/orders/{id}/mark-ready` | `kds.station` cookie credential (hash lookup, not revoked, not expired, business active) | `business_id = station.business_id` on every query | OK |
| GET `v1/media/menu-items/{id}`, GET `v1/media/menu-deals/{id}` | throttle 1200/min; public by design (UUID) | `withoutGlobalScopes()->find($id)`: any dish picture by id | NOTE (intended; nosniff set) |
| GET `v1/media/business-logos/{id}` | throttle 1200/min; public by design | CSP `sandbox`, nosniff | OK |
| GET `v1/storefront/resolve` | throttle 120/min | host -> business, only approved/active | OK |
| GET `v1/storefront/{slug}/menu` | named limiter `storefront-menu` 240/min per normalised slug + IP (Dec 2026) + trial-active middleware | slug/host resolver; public menu incl. bank details of enabled methods (intended) | OK |
| GET `v1/storefront/{slug}/table/validate` | 60/min + trial | table token HMAC (reviewed earlier) | OK |
| POST `v1/storefront/{slug}/table/session/resolve` | 30/min + trial | session token binding (reviewed earlier) | OK |
| GET `v1/storefront/{slug}/table/session` | 60/min + trial | session token | OK |
| POST `v1/storefront/{slug}/table/session/requests`, `.../order-requests` | 20/min + trial | session token | OK |
| POST `v1/storefront/{slug}/orders`, `.../web-orders` | size guard + `storefront-order`: 120/min per normalised slug + IP, 30/min per table-session token, 300/min per IP across all restaurants (Dec 2026) + trial; server-side pricing | reviewed earlier | OK |
| POST `v1/storefront/{slug}/delivery-quote` | `storefront-quote` 120/min per normalised slug + IP + trial | n/a | OK |
| GET `v1/storefront/orders/{orderId}/status` | `ThrottlePublicOrderTracking`; tracking token | reviewed earlier | OK |
| POST `v1/storefront/orders/{orderId}/payment-receipt` | `payment-receipt` (10/min per order+IP) + `payment-receipt-ip` (60/min) | tracking token, magic bytes, private storage (reviewed earlier) | OK |
| POST `internal/v1/whatsapp/events` | throttle 1200/min; `X-Gateway-Secret` `hash_equals`, fail-closed | session_id -> tenant | NOTE SEC-018 (network exposure) |
| GET `internal/v1/health` | none | static JSON | OK |
| GET `/up` (framework health) | none | framework page | OK |
| GET `/` (web.php) | none | welcome view | NOTE (remove in prod) |

## B. Authenticated, no tenant context

| Route | Protection | Verdict |
|---|---|---|
| GET `v1/auth/me` | auth | OK (SuperAdmin may pass any business id; read only) |
| PATCH `v1/auth/me` | auth; current password required for password change; revokes other tokens | OK |
| POST `v1/auth/2fa/setup`, POST `v1/auth/2fa/enable` | auth + is_superadmin check in handler | FINDING SEC-003 (TOFU, no throttle beyond `api`) |

## C. SuperAdmin routes (`auth` + `EnsureSuperAdmin`, prefix `v1/superadmin`)

All rows: SA. No role/tenant needed. Verdict OK unless noted. Mutations marked (M).

| Routes | Notes |
|---|---|
| GET overview, notifications, businesses, businesses/{id}, system-health, bot-health, business-issues, gateway-sessions, ai-usage, ai-quality-evaluation, activity, users, plans, settings | read |
| POST businesses (M create), POST businesses/{id}/approve, /reject, /toggle-status, /toggle-ai, /restore, /whatsapp/disconnect, /whatsapp/reconnect, /whatsapp/generate-qr, /features, /assign-plan; DELETE businesses/{id}; DELETE businesses/{id}/purge (hard delete); POST businesses/{id}/impersonate; PATCH plans/{id}; POST settings; POST users/send-password-reset; POST business-issues/{incident}/resolve | (M); NOTE SEC-004 no audit trail for impersonate/purge/toggle/settings; SEC-016 purge S3 gap |
| `commercial-billing/*`: setup/policy (GET, PATCH), setup/receiving-accounts (GET, POST, PATCH {account}), setup/audit, setup/payg-pricing (GET, PATCH, POST impact), overview, contribution, contribution/businesses/{business}, ai-provider-invoices (GET, POST t30), whatsapp-usage, whatsapp-usage/businesses/{business}, businesses/{business}/whatsapp-numbers/{phoneNumberId}/billing-owner (GET, POST t30), whatsapp-rates (GET, POST t60), businesses/{business}/entitlements, addon-catalog, prepaid/overview, prepaid/restaurants, prepaid/config, businesses/{business}/prepaid-detail, businesses/{business}/access-lifecycle, finance-incidents (+acknowledge, resolve t30), businesses, statements, payments (+{payment}, /proof, /verify, /reject, /reverse), wallet-topups (+{topUp}, /proof, /verify, /reject, /reverse), businesses/{business} (+wallet, wallet/transactions, wallet/summary, orders/{order}/commission-refund t30, billing-status, account-limit, restriction, pricing-versions (GET, POST, supersede), orders, orders/{entry}, statements (GET, POST, {statement}, pdf, finalize), adjustments (GET, POST, {adjustment}/reverse), statements/{statement}/collections, collections/{collection}/reverse, audit, reminders) | money-moving mutations are SuperAdmin only; billing audit records exist (`CommercialAuditRecord`); lane of the billing auditor |
| `ai/*`: overview, businesses, diagnostics, models, models/discover (POST), models/{model}/default (PATCH), managed-credential (GET), managed-credential/test (POST t5), settings/managed-fee (GET, PATCH), fx, statements, statements/{statement}; businesses/{business}/ai/usage, ai/provider (PATCH), ai/billing (PATCH), ai/credential (PUT, DELETE), ai/credential/test (POST t5), ai/budget-entries, ai/statements/{statement}/collections (+reverse), /waive, /void | credential endpoints store BYOK keys encrypted (`BusinessAiCredential` encrypted cast, hidden) |

## D. Tenant routes (`auth` + `tenant` + `business.member`)

All inherit T+M. SuperAdmin passes every role/capability check (see SEC-003).

### Billing and wallet (`role(owner,manager)` unless stated)

| Route | Extra | Verdict |
|---|---|---|
| GET billing/receiving-accounts, overview, reminders, notifications, orders, orders/{order}, whatsapp-usage, access, summary, entitlements, addons, statements, statements/{statement}, statements/{statement}/pdf, payments, payments/{payment}, payments/{payment}/proof | owner,manager | OK (queries filtered by tenant; PDF filtered `where business_id`) |
| POST billing/payments, POST billing/payments/{payment}/proof | owner,manager (no owner-only) | NOTE: a manager can submit payment claims; proof validated by magic bytes, private disk |
| POST billing/addons/{sku}/purchase | role(owner) + throttle 10 | OK |
| GET billing/wallet, wallet/transactions, wallet/topups, wallet/topups/{topUp}, wallet/topups/{topUp}/proof | owner,manager | OK |
| POST billing/wallet/topups | role(owner) + throttle 20 | OK |

### AI usage / subscription / workspace

| Route | Extra | Verdict |
|---|---|---|
| GET ai/usage, provider, models, provider-calls, statements, statements/{statement} | owner,manager | OK |
| PATCH ai/provider, PUT ai/credential, DELETE ai/credential | role(owner) | OK |
| GET subscription, subscription/plans | owner,manager | OK |
| GET workspace | members | OK |
| PATCH workspace | owner,manager; owner-only fields (`name,currency,timezone,payment_methods,payment_settings,ai_active`) enforced in handler (`WorkspaceController.php:215`) | OK; NOTE SEC-017 (`logo_url`) |
| POST workspace/logo | owner,manager | OK (image content checked, SVG rejected, private disk, CSP sandbox on serve) |
| GET kitchen-stations; POST kitchen-stations; POST kitchen-stations/{station}/pairing-code; POST kitchen-stations/{station}/revoke | owner,manager; `where business_id` | OK |

### Table ordering and domain

| Route | Extra | Verdict |
|---|---|---|
| GET table-ordering/settings, GET table-ordering/domain | members | OK |
| PUT table-ordering/domain, POST table-ordering/domain/verify | owner,manager | NOTE SEC-007 |
| PUT table-ordering/settings, POST table-ordering/tables/{tableNumber}/rotate-token | owner,manager; table ids `^[A-Za-z0-9_-]{1,16}$`; removing saved tables needs `confirm_table_removal=true`, else 409 `TABLE_REMOVAL_NOT_CONFIRMED` listing only the caller's tables | OK |

### WhatsApp connection

| Route | Extra | Verdict |
|---|---|---|
| GET whatsapp/connection, GET whatsapp/meta-config | members | OK |
| POST whatsapp/connect, GET whatsapp/connection/qr, POST whatsapp/reconnect, DELETE whatsapp/connection, POST whatsapp/meta-connect, POST whatsapp/switch-baileys | role(owner) + throttle 15 | FINDING SEC-002 (meta-connect) |

### Inbox (`cap(inbox)`)

| Route | Extra | Verdict |
|---|---|---|
| GET conversations, conversations/{id}, /messages, /messages/search, /search-messages, /messages/{messageId}/context, /active-order, /presence, /profile-picture | members | OK (all via `getConversation` with `business_id`) |
| GET conversations/{id}/messages/{messageId}/media | members | FINDING SEC-001 |
| POST conversations/test | owner,manager + 10/min | OK |
| POST conversations/{id}/messages (60/min), /takeover (30), /return-to-ai (30), /pause-ai (30), /resume-ai (30), /read, /unread, /pin, /unpin, /archive, /unarchive | members | OK (operators may reply and take over by design) |
| POST conversations/{id}/block, /unblock (20/min), /clear (10/min), /messages/bulk-delete (20/min) | owner,manager | OK |

### Customers (`cap(customers)`)

| Route | Extra | Verdict |
|---|---|---|
| GET customers, customers/{id}; POST customers; PATCH customers/{id}, customers/{id}/notes | members; validated fields only | OK (no delete/export endpoint exists) |

### Menu (`cap(menu)`, prefix `restaurant`)

| Route | Extra | Verdict |
|---|---|---|
| GET menu, menu/items, menu/categories, menu/deals, menu/deals/groups, menu/{id}, menu-flyers | members | OK |
| POST menu/deals, menu/deals/groups, menu/deals/bulk-delete, menu/deals/groups/rename, menu/deals/groups/delete, menu/deals/{id}/image (POST, DELETE), PATCH menu/deals/{id}, DELETE menu/deals/{id}, PATCH menu/deals/{id}/availability; POST menu/categories/bulk-delete, menu/items/bulk-delete, menu/bulk-import, menu/add-ons/detach, /attach, /delete-by-name, menu/categories (POST), PATCH/DELETE menu/categories/{id}; POST menu, POST menu/{id}/image, DELETE menu/{id}/image, PATCH menu/{id}, DELETE menu/{id}; POST menu-flyers, DELETE menu-flyers/{id} | role(owner,manager); every service query filtered by `business_id`; category/add-on references verified to belong to the business | OK; NOTE SEC-017 (bulk import no cap), SEC-021 (flyers business id) |

### Orders (`cap(orders)`; each route registered twice: `restaurant/*` and top-level alias)

| Route | Extra | Verdict |
|---|---|---|
| GET restaurant/table-requests, table-sessions, table-sessions/{session}/bill, order-change-requests, kitchen/orders (+ top-level kitchen/orders, table-sessions, table-sessions/{session}/bill) | role(owner,manager,operator) | OK |
| POST restaurant/table-sessions/{session}/settle-and-close (+ alias), order-change-requests/{id}/acknowledge, /reject, /resolve, table-requests/{id}/acknowledge, /resolve | role(owner,manager,operator) | OK |
| GET orders, orders/{id}; POST orders; POST delivery-quote | members | OK |
| GET orders/{id}/receipt | role(owner,manager) | OK |
| PATCH orders/{id}/status; POST orders/{id}/confirm, /unconfirm, /start-preparing, /mark-ready, /complete, /cancel, /verify-payment, /settle-cash, /reject-payment | members at route level; per-action permission enforced in `RestaurantOrderActionService::assertPermission` via `RestaurantRbacService` (verify/reject payment, unconfirm, cancel paid = owner,manager) | OK (server-side; null actor allowed only for the KDS station) |

### Knowledge (`cap(knowledge)` + `prem(knowledge_faqs)`)

| Route | Extra | Verdict |
|---|---|---|
| GET knowledge/faqs, knowledge/sources | members | OK |
| POST knowledge/faqs; PUT/PATCH/DELETE knowledge/faqs/{id}; POST knowledge/sources/website; POST knowledge/sources/{id}/resync; DELETE knowledge/sources/{id} | role(owner,manager); explicit `business_id` comparison after `withoutGlobalScopes()->findOrFail` (fail-open only when no business id, which cannot occur behind `business.member`); website fetch via `SafeExternalUrlValidator` | OK (NOTE SEC-014 pattern) |

### Analytics

| Route | Extra | Verdict |
|---|---|---|
| GET analytics/overview, GET restaurant/analytics | cap(analytics) + prem(analytics) + role(owner,manager) | OK |

## E. Counts

Public: 26 routes (incl. health). Auth-only: 5. SuperAdmin: about 140 (all behind one `EnsureSuperAdmin` group). Tenant: about 125 distinct (orders and aliases double counted in the file). Every non-public route sits behind `auth:sanctum` (verified by reading the group structure at `api.php:116`, `125`, `271`); no route inside the tenant group lacks `tenant` + `business.member`. No debug, telescope, tinker or phpinfo routes exist (`routes/web.php` has only `/`).

## F. Gaps relative to the brief

- "Staff management", "payment methods" (separate endpoint), "refunds" and "exports/data deletion" endpoints do not exist as separate routes: payment methods are fields of `PATCH workspace` (owner-only fields enforced server-side), order cancel/verify/reject enforce role in the service, refunds are SuperAdmin-only (`commission-refund`), there is no customer/data export endpoint, and no staff invitation endpoint (SEC-022).

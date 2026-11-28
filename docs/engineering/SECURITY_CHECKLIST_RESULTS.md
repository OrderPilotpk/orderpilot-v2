# OrderPilot Security Checklist Results (6 areas)

Read-only static audit, 2026-11-26, develop `49fe704d`. "Verified" means read in code; nothing was executed. IDs refer to `SECURITY_RISK_REGISTER.md`; per-route verdicts in `SECURITY_ROUTE_MATRIX.md`.

Overall verdict: no P0. One P1 (SEC-001, stored XSS via inbound WhatsApp media). Tenant isolation, auth and money-adjacent authorization are consistently implemented; weaknesses are at edges (media serving, Meta connect, superadmin governance, edge headers).

---

## 1. Authentication

| Check | Result | Evidence |
|---|---|---|
| Login brute force | PASS with note | `AuthController.php:274-309` 5 failures/15 min per email+IP, plus 10/min/IP on `auth/*` (`api.php:63`). Note SEC-010 (no per-account ceiling across IPs). |
| Account enumeration (responses) | PASS for login/reset/resend, FAIL for signup | login uniform 401 (`AuthController.php:302-306`); forgot/resend uniform; signup reveals registered email/phone (`:169-170`) SEC-008 |
| Timing enumeration | FAIL (low) | unknown user returns before `Hash::check` (`AuthService.php:206-210`); reset mail sent synchronously for existing users only (`:349`) SEC-008 |
| Email verification | PASS | signed temporary URL 60 min + `sha1(email)` + handler checks (`AuthService.php:129-149`, `AuthController.php:602-652`); login blocked until verified (`AuthService.php:233-237`) |
| Password reset | PASS with note | 6 digit `random_int` code, bcrypt-hashed, 15 min expiry, 5 failed attempts/15 min per email, code deleted and all tokens revoked on success (`AuthService.php:325-415`). Nuisance issues SEC-009. |
| Password policy | PASS (signup/reset/profile), gap on SuperAdmin-created users | `Password::min(8)->mixedCase()->numbers()->symbols()`; `SuperAdminController.php:1056` `min:8` SEC-010 |
| SuperAdmin 2FA | PASS for login, gap for enrollment | TOTP with ±1 step window, replay protection via `two_factor_last_step`, 8 hashed single-use recovery codes, ticket 5 min/5 attempts, 10 guesses/15 min/user, secret encrypted (`SuperAdminTwoFactorService.php`, `Totp.php:47-62`, `User.php:41`). SEC-003: tenant routes not gated for un-enrolled superadmin. |
| Sanctum tokens: lifetime | PASS | per-token expiry 7 days (24 h without "remember me"), superadmin 12 h (`AuthService.php:194,212`); global `expiration` 10080 (`sanctum.php`) |
| Token abilities | NOTE | all tokens are `['*']` (`AuthService.php:194,249`); acceptable as there is a single SPA client |
| Token revoke | PASS | logout deletes current token (`AuthController.php:554-564`); password change revokes others (`:527-534`); reset revokes all (`AuthService.php:410`); 2FA emergency reset revokes all (`SuperAdminTwoFactorService.php:73`); business suspension/membership checked on every request (`EnsureBusinessMember.php`), so a stale token cannot reach a suspended tenant |
| Cookie flags | PASS with note | `orderpilot_token` HttpOnly, SameSite=Lax, host-only, Secure only in `production` (`AuthController.php:246-257,404-415`) SEC-011; dashboard keeps no token in localStorage (only `removeItem` in `frontend/src`); response body also carries the token (SEC-011) |
| CSRF | PASS (by SameSite) | cookie-authenticated state changes are POST/PATCH/PUT/DELETE; Lax blocks cross-site; no GET mutates; sibling-subdomain exposure via CORS SEC-012 |
| Session fixation | N/A | stateless bearer/cookie token, no server session on API |
| Impersonation | FAIL (governance) | no token minted; superadmin addresses any tenant via `X-Business-Id` as owner (`EnsureBusinessMember.php:94-100`); `impersonateToken` returns context only (`SuperAdminController.php:1164-1190`); no audit trail SEC-004; only SuperAdmin can do it (route inside `EnsureSuperAdmin` group), expiry equals the 12 h superadmin token |
| Default/seeded credentials | PASS | `DatabaseSeeder` seeds plans only; no `Hash::make` in migrations/seeders; no committed `.env` or key files (git history grep of added files) |
| Debug routes | PASS | `routes/web.php` only `/`; no telescope/debugbar; `spatie/laravel-ignition` is `require-dev` and the image uses `composer install --no-dev` (`Dockerfile.aws:33-34`) |
| Health endpoints | PASS | `/up`, `internal/v1/health` static; `superadmin/system-health` is SA-only and returns PHP version/driver (acceptable behind SA) |
| Public signup abuse | NOTE | signup creates a pending business and sends one verification mail per new address (mail-bomb vector limited to 10/min/IP) SEC-009 |

## 2. Authorization

| Check | Result | Evidence |
|---|---|---|
| Route map | DONE | `SECURITY_ROUTE_MATRIX.md`: no authenticated route outside `auth:sanctum`; tenant group always `tenant`+`business.member` |
| Tenant membership check | PASS | `EnsureBusinessMember.php:37-48` membership by `(business_id,user_id,is_active)`; `SetTenantContext.php:28` `Business::find` of the header id happens before membership but nothing is read until membership passes |
| Role enforcement server-side | PASS | route middleware `business.role` for catalog, billing, settings, WhatsApp connect (owner), AI credentials (owner); order actions enforced in `RestaurantOrderActionService.php:513` via `RestaurantRbacService` (payment verification and paid cancel owner/manager only); owner-only workspace fields enforced in `WorkspaceController.php:215` |
| Staff management / refunds / exports | N/A | no staff or export endpoints exist; refunds are SuperAdmin (`commission-refund`); SEC-022 |
| Mass assignment | PASS with note | `$guarded = []` only on `CommercialNotificationDelivery` and `WhatsAppMessageBillingEvent` (system-written); no `update($request->all())` on models; controllers use `validate()` and explicit arrays; `User::$fillable` has `is_superadmin` (SEC-015, latent) |
| `withoutGlobalScopes()` sites | PASS | 281 occurrences: console commands, domain billing services (always `where business_id`/ids), SuperAdmin cross-tenant reads, public media by UUID (dish/logo, intended). Tenant controller sites (`KnowledgeController.php:141,171,217,258,283`; `CommercialBillingController.php:90`; `RestaurantTableSettlementController.php:45`; `RestaurantOrderChangeRequestController.php:45`; `RestaurantTableServiceRequestController.php:25,32`) re-apply an explicit business filter or ownership comparison |
| Raw SQL from input | PASS | all `whereRaw`/`orderByRaw` use bound parameters; `$direction` whitelisted (`PrepaidAdminReadService.php:166-170`); `CommercialAdminReadService.php:286` sort via map, direction not validated (SuperAdmin only, 500 on bad value) |
| Uploads: logo | PASS | extension from content (`SafeUploadExtension`), SVG rejected despite the `mimes` list, stored private under `business-logos/<id>/`, served with nosniff and `sandbox` CSP (`BusinessLogoService.php:70-74`) |
| Uploads: dish/deal images | PASS | `getimagesize` + 6000px cap + 5 MB, uuid names, private visibility, nosniff (`MenuItemImageService.php`) |
| Uploads: menu flyers | NOTE | content-derived extension, pdf allowed, no private visibility flag, path not tenant-prefixed (`MenuFlyerService.php:36-45`), 5 per business; public by design (sent to customers) |
| Uploads: payment proofs (billing, wallet) | PASS | magic-byte detection, 10 MB, private disk enforced (public disk throws), nosniff, uuid path (`CommercialPaymentProofStorageService.php`) |
| Uploads: customer receipts | PASS | reviewed earlier (not repeated) |
| Uploads: inbound WhatsApp media | FAIL | no content validation, sniffed Content-Type served, blob opened by UI: SEC-001 |
| Imports (CSV/XLSX) | PASS | parsed in the browser by `xlsx 0.20.3` (CDN tarball, integrity pinned) then sent as JSON; server validates rows; no server-side spreadsheet parser or export, so no server formula injection (grep `csv|xlsx|fputcsv` in `backend/app` found nothing); NOTE no row cap SEC-017 |
| Path traversal | PASS | media paths come from server-written metadata; `InboundMediaStorage::read` rejects `..`; table ids regex-restricted; `showMedia` builds paths from stored `media_path` only |
| ZIP/XLSX bombs | PASS (server) | none parsed server-side; client-side XLSX parse is the owner's own browser |
| PDF generation | PASS | dompdf `isRemoteEnabled=false` (`CommercialStatementPdfService.php:206`); values escaped |

## 3. Tenant isolation as a system property

| Check | Result | Evidence |
|---|---|---|
| Context resolution | PASS | `SetTenantContext` (header/query/default business) + `EnsureBusinessMember` membership; KDS stations set context from the credential (`AuthenticateKitchenStation.php`); storefront resolves by slug/host and approved status (`StorefrontTenantResolver.php`) |
| Global scopes | NOTE SEC-014 | `BelongsToBusiness` filters only when a context is set (`:28-32`); jobs/webhooks/commands never set it and filter manually; 40 models without the trait (list in SEC-014); `TenantIsolationRouteAuditTest` exists (not run) |
| Cache keys | PASS | `MenuCache::remember($businessId, ...)` (`MenuCache.php:22,42`), avatar `whatsapp_avatar:{business}:md5`, rate/lock keys by user/email/IP; no tenant data cached under a shared key (grep of all `Cache::` uses) |
| Queue jobs | PASS | jobs carry ids and re-load with explicit `business_id` (`GatewayEventProcessor.php` filters every query; `IndexKnowledgeSource` loads by source id from the controller after ownership check) |
| Broadcast/notifications | UNVERIFIED | `ShouldBroadcast` events on `private business.<id>` but no channel auth routes or broadcasting config (register section 4 item 7) |
| Search indexes | N/A | no Scout/external index; knowledge chunks carry `business_id` and are queried with it (`KnowledgeController::sourceMetadata`) |
| Exports | N/A | none |
| Scheduled commands | PASS | commands iterate with explicit business ids or are global by design (billing, pruning); `PurgeAllBusinessesCommand` unguarded SEC-016 |
| Cross-tenant relations | PASS (sampled) | add-on/category/variant references are validated against the same business (`MenuService.php:119-125,159-164,222+`); order item snapshots; knowledge `source_id` rule is business-scoped |
| WhatsApp asset ownership | FAIL (narrow) | SEC-002 |
| AI tool binding | PASS | `ToolContext` is server-owned ("Tenant identity comes only from here, never from model-supplied arguments", `ToolContext.php`); `GetOrderStatusTool` filters by business and the conversation's customer; legacy `AiToolRegistry` passes `$context` separate from model `$args` (`AiToolRegistry.php:95-110`) |

## 4. Webhooks and integrations

| Check | Result | Evidence |
|---|---|---|
| Meta webhook signature | PASS | HMAC-SHA256 over raw body with `hash_equals`, fail-closed when `META_APP_SECRET` missing (`MetaWebhookController.php:103-121`); GET verify fail-closed (`:70-95`) |
| Replay | PASS | no timestamp in Meta signatures; replayed events are dropped by per-business message-id dedupe (`GatewayEventProcessor.php:274`) |
| Gateway webhook | PASS with note | `X-Gateway-Secret` `hash_equals`, fail-closed (`WhatsAppEventWebhookController.php:20-23`); internet-routable SEC-018 |
| Other inbound webhooks | N/A | no payment-provider or AWS inbound webhooks; payments are manual proofs |
| SSRF | PASS | only user-influenced outbound fetch is knowledge website sync, via `SafeExternalUrlValidator::safeFetch` (scheme allowlist, hostname deny, all resolved IPs validated incl. IPv4-mapped IPv6, CGNAT, link-local, DNS pinned with `CURLOPT_RESOLVE`, manual redirect re-validation, 5 MB cap, 10 s timeout). Meta calls use fixed `graph.facebook.com` host; `waba_id` path interpolation unvalidated SEC-002. Logo/media/webhook URLs are not fetched server-side (logo is uploaded). |
| Custom domain verification | NOTE | SEC-007 |
| AWS credentials | PASS (as far as visible) | env/secret based (`config/filesystems.php`), GitHub OIDC for deploy, execution vs task role split asserted in workflow (`deploy-backend-aws.yml:134`); IAM scope UNVERIFIED |
| Mail header injection | PASS | recipients are stored, validated emails; HTML mail bodies escaped with `htmlspecialchars` (`ResetPasswordMail.php`, `VerifyEmailMail.php:38`); plain-text views for ops mails. Framework advisory status UNVERIFIED. |
| LLM prompt injection impact | PASS (cross-tenant) | an end customer's message can at most drive the tools bound to its own business/conversation (browse/search menu, cart, place order after consent classification, request staff follow-up, status of its own orders). No tool takes a business/customer id from model arguments; no tool reads other customers' data or internal config. In-tenant risk (customer talks the bot into a discount or leaks the system prompt) is a product risk, not an isolation break. |

## 5. Secrets and config

| Check | Result | Evidence |
|---|---|---|
| Hard-coded secrets | PASS | regex sweep for AKIA/`sk-`/`AIza`/`EAA`/`ghp_`/private keys over tracked files found only test fixtures; no real credentials; Meta public app/config ids exist as legacy constants (`MetaConnectController.php:~365`, not secrets) |
| Committed env files | PASS | only `.env.example`/`docs/deployment/backend.production.env.example`/`whatsapp-gateway/.env.example`/`webui/.env.example`; `.dockerignore` excludes `.env*` |
| APP_DEBUG | PASS | `config/app.php:42` default false; ECS task definitions set `APP_DEBUG=false` and `APP_ENV=production` (`backend-api-task-definition.json:174-182`); dev `.env.example` has `true` (dev only) |
| Mailer in prod template | FAIL (config) | SEC-005 |
| Error responses | PASS | custom JSON renderers; PostgreSQL uuid errors mapped to 404 (`bootstrap/app.php`); no stack traces with debug off; minor raw message SEC-020 |
| Logging of sensitive data | PASS with note | `SensitiveDataRedactor` (API keys, bearer, DB URLs, Google keys, phones) and `forLog` (emails) used on external/exception text (34 files); nginx access log hides query when it contains token/signature/secret/password/code (`docker/nginx.conf:19-24`); reset code not logged. Note: `message.received` payload `raw` is stored in DB, not logs. |
| Security headers: API | PASS | nginx adds nosniff, HSTS (1 year, includeSubDomains), Referrer-Policy, Permissions-Policy, `server_tokens off`, `expose_php=Off` (`docker/nginx.conf`, `docker/php.ini`) |
| Security headers: dashboard/storefront (CloudFront/S3) | UNVERIFIED | not defined in repo, SEC-006 |
| CORS | NOTE | SEC-012 (verified basics earlier) |
| Cookies | NOTE | SEC-011 |
| Rate limiter inventory | RECORDED | auth group 10/min/IP; login 5 fails/15 min per email+IP; resend 3/5 min per email + 10/5 min per IP; reset 5 fails/15 min per email; 2FA 5/ticket + 10/15 min/user; KDS pair 10/min; storefront menu 240, resolve 120, table validate 60, session resolve 30, session hub 60, service/change requests 20, orders/web-orders/delivery-quote 30, receipt 10/order+IP and 60/IP, tracking custom middleware; media 1200/min; Meta webhook 1200 (POST), 60 (GET); gateway events 1200; authenticated writes have per-route limits on WhatsApp (15/min), conversations (10-60/min), billing mutations (5-60/min). Public endpoints with only the global limiter: none found (every public route above has its own). Global limiter weakness SEC-013. |
| GitHub workflows | NOTE | prod deploys are manual (`workflow_dispatch`), OIDC to AWS, `permissions: id-token: write, contents: read`; ci.yml no `permissions`; tag-pinned actions; no audit step SEC-019 |
| Dependencies | UNVERIFIED | lockfile versions read (register section 4 item 5); `xlsx` is a CDN tarball with integrity hash pinned (`frontend/package-lock.json`, `resolved cdn.sheetjs.com/xlsx-0.20.3`, version 0.20.3); no advisory lookup |
| Container | NOTE | Dockerfile `--no-dev`, `.dockerignore` for secrets; no explicit non-root `USER` visible (UNVERIFIED) |

## 6. Frontend

| Check | Result | Evidence |
|---|---|---|
| `dangerouslySetInnerHTML`, `eval`, `new Function`, `innerHTML` | PASS | none in `frontend/src` or `webui/src` |
| `document.write` | PASS | single use: printable table-QR page (`SettingsPage.tsx:1710`); interpolated values are table numbers constrained to `[A-Za-z0-9_-]{1,16}` server-side (`TableIdentifier.php:10-12`), QR data URLs generated locally, origin string; no user HTML |
| Token storage | PASS | auth token is HttpOnly cookie; dashboard never writes it to localStorage; localStorage holds `orderpilot_business_id`, session-active flag, impersonation flag (flag is UI-only; server decides) |
| Storefront localStorage | NOTE | order tracking token and table session token in localStorage (`webui/src/lib/tableSessionStorage.ts:15-17`, `saveOrderTracking`); these are bearer secrets for one order/table only; acceptable, but an XSS on the storefront origin would expose them |
| Open redirects | PASS | `window.location.href` targets are fixed paths with encoded message (`http.ts:149,207`); `/login?error=` text is rendered by React (escaped) |
| postMessage | PASS | none (only Meta embedded-signup listener is not present in grep; Meta SDK handled elsewhere: not reviewed) |
| `window.open` of blobs | FAIL | SEC-001 |
| Authenticated requests to foreign origins | PASS | `isTrustedApiUrl` guard before sending credentials (`http.ts` apiBlob) |
| Source maps | PASS | `build.sourcemap` not set in either `vite.config.ts` (Vite default is off) |
| `VITE_*` secrets | PASS | only `VITE_API_URL` and a dev storefront slug (`webui/.env.example`, deploy workflows) |
| Third-party scripts | PASS | none in `index.html` |
| Dashboard framing/CSP | UNVERIFIED | SEC-006 |

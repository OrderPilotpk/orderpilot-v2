# OrderPilot Security Risk Register (Roadmap phase 2: security engineering)

Audit date: 2026-11-26. Launch: Saturday 2026-11-28. Worktree `orderpilot-eng-wt`, develop at `49fe704d`.
Method: READ-ONLY static review (Read/Grep/Glob, read-only git). Nothing was executed: no server, test, build, Docker, `composer audit` or `npm audit`. Every "CONFIRMED" below means "confirmed by reading the code path end to end", not "reproduced at runtime". Rounds 1-3 QA (PRs #141-#143) and the two earlier read-only security reviews are NOT repeated here (public receipt upload, receipt serving headers, public order status, server-side pricing/`source`, route middleware on new routes, table bill/settle scoping, wallet keys, CORS config basics, table session tokens were taken as verified).

Severity: P0 critical (security, data loss, financial integrity); P1 high; P2 medium; P3 low / hardening.

## Summary

| Severity | CONFIRMED (code-read) | POTENTIAL | UNVERIFIED | Informational | Total |
|---|---|---|---|---|---|
| P0 | 0 | 0 | 0 | 0 | 0 |
| P1 | 1 (SEC-001) | 0 | 0 | 0 | 1 |
| P2 | 3 (SEC-002, 003, 004) | 2 (SEC-005, 007) | 1 (SEC-006) | 0 | 6 |
| P3 | 12 (SEC-008-013, 015-020) | 1 (SEC-014) | 0 | 2 (SEC-021, 022) | 15 |

Total: 22 findings (SEC-001 .. SEC-022), plus 8 unverifiable items (section 4). Findings are listed by ID in sections 1 and 2; section 3 only cross-references the potential ones.

Launch blockers (conservative): SEC-001 (fix is a few lines, exploit is by any anonymous WhatsApp contact), SEC-005 (verify the real production MAIL_MAILER value; if it is `log`, signup verification and password reset do not work at all), SEC-003 (operationally: confirm every superadmin account is enrolled in 2FA before launch). Everything else can ship and be scheduled.

What is solid (checked, no finding): login/2FA brute-force controls, TOTP replay protection, reset-code hashing/expiry/attempt limit, token revocation on password change/reset, role enforcement in services (RestaurantRbacService), SSRF validator for knowledge website fetch (DNS pinning, redirect re-validation), payment-proof validation (magic bytes, private disk), logo/menu image handling (extension from content, SVG rejected, CSP sandbox on logo), webhook signatures (Meta HMAC fail-closed, gateway secret fail-closed), AI tool tenant binding (tenant comes from server-owned `ToolContext`), cache key namespacing, KDS station credential (HMAC digest, 40-bit pairing code, 5 minute TTL), no seeded credentials, no secrets committed, production task definitions set `APP_DEBUG=false`.

---

## 1. CONFIRMED defects

### SEC-001 (P1) Stored XSS in the dashboard origin from an anonymous WhatsApp contact (inbound media served with sniffed Content-Type, then opened as a blob)
- Module: Inbox / inbound WhatsApp media, backend + frontend.
- Evidence:
  - `backend/app/Services/GatewayEventProcessor.php:405-425`: an inbound "image" payload (base64 from the Baileys gateway or from Meta download) is written to disk as `image_*.jpg|png|webp|gif` with NO check that the bytes are an image. The extension comes from the sender-declared mime type only (`default => 'jpg'`).
  - `backend/app/Http/Controllers/Api/V1/ConversationController.php:279` `$mimeType = mime_content_type($filePath)` (content sniffing by libmagic) and `:294-298` returns `Content-Type: $mimeType` with `X-Content-Type-Options: nosniff` and NO `Content-Disposition` and NO CSP. Only `audio` messages get their type overridden (`:282-292`). A file named `.jpg` that contains HTML or SVG is therefore served as `text/html` / `image/svg+xml`.
  - `frontend/src/features/inbox/SecureMedia.tsx:98` `URL.createObjectURL(blob)` (blob type = the response Content-Type) and `:194` `onClick={() => (onClick ? onClick() : window.open(mediaSrc, '_blank'))`; `frontend/src/features/inbox/WhatsAppInbox.tsx:2139` renders `<SecureImagePreview ... />` without an `onClick`, so clicking the image calls `window.open(blobUrl)`. A `blob:` URL of type `text/html` opened in a new tab runs script with the dashboard origin.
- Exploit path: (1) an anonymous person messages the restaurant number with a hand-crafted `imageMessage` whose bytes are an HTML/SVG document declared as `image/jpeg` (the Baileys library, or any modified client, can do this; E2E encryption means WhatsApp cannot inspect it); (2) the gateway delivers it, it is stored as `image_<biz>_<wamid>.jpg`; (3) staff opens the conversation (the thumbnail `<img>` does not execute) and clicks the image to enlarge; (4) the script runs on `app.orderpilot.pk` with the staff session cookie (HttpOnly, so not readable, but every API call is made as the staff member): read all customers and orders, change bank/JazzCash account numbers in settings (owner), cancel orders, etc.
- Not verified: whether Meta's Cloud API path would deliver non-image bytes as `type: image` (the Baileys/QR transport is the realistic path; `baileys_gateway` is a supported transport). No browser test was run.
- Business impact: any member of the public can take over a restaurant owner session by sending one message; payment-detail swap means direct financial loss for the restaurant, and cross-conversation PII exposure.
- Remediation: (a) serve inbound media with a fixed Content-Type derived from the stored `message_type`/extension allowlist (`image/jpeg|png|webp`, `audio/*`, `application/pdf`), never from `mime_content_type`; add `Content-Disposition: attachment` for documents and `Content-Security-Policy: sandbox; default-src 'none'`; (b) validate magic bytes (and `getimagesize`) at ingest in `GatewayEventProcessor`, reject/quarantine others; (c) in `useSecureMediaUrl`, rebuild the blob with an allowlisted type (`new Blob([blob], {type: safeType})`) and never `window.open` a blob of unknown type; open images in an in-app lightbox instead.
- Required regression tests: backend feature test that an inbound image whose bytes are `<html><script>` is rejected or served with `Content-Type: application/octet-stream` plus `attachment`; test that `showMedia` ignores sniffed type; frontend unit test that `useSecureMediaUrl` produces a blob with an allowlisted type.
- Dependencies: none. Touches `GatewayEventProcessor`, `ConversationController::showMedia`, `SecureMedia.tsx`.

### SEC-002 (P2) Meta Cloud connect trusts a bare `waba_id`/`phone_number_id` when no sign-in token is sent (platform system-user token fallback, no ownership proof) and interpolates them unvalidated into Graph API URLs
- Module: WhatsApp connect (tenant isolation of WhatsApp assets).
- Evidence: `backend/app/Http/Controllers/Api/V1/MetaConnectController.php:23-31` accepts `waba_id`, `phone_number_id` as `nullable|string`; `:95-98` if the caller sends neither `code` nor `access_token`, the platform `META_SYSTEM_USER_TOKEN` is used; `:166-211` that platform token is used to read the number; `:296` the connection is saved with `meta_access_token = null`, so every later send uses the platform token (`MetaCloudGateway.php:24-32` `tokenFor`). Ownership is only checked against other rows that are `status = 'connected'` (`:138-155`, `:242-260`). `waba_id` is interpolated into `https://graph.facebook.com/{ver}/{waba_id}/phone_numbers` and `/subscribed_apps` (`:175`, `:332`) with no pattern validation (path segments such as `../` are not rejected).
- Exploit path: any restaurant owner whose plan has `meta_cloud_api` (default true: `Business.php:353`, `PlanSeeder.php:48,72`) POSTs `/api/v1/whatsapp/meta-connect` with `{"waba_id": "<victim waba>", "phone_number_id": "<victim phone id>"}` and no token. If the platform system user can see that asset and the victim's connection is not currently `connected` (never finished, switched to Baileys, disconnected), the attacker's workspace becomes the owner of the number: inbound customer messages are attributed to the attacker (`MetaWebhookController::resolveConnection`) and replies go out from the victim's number using the platform token. The attacker needs the victim's Meta numeric IDs (not secret, but not enumerable by a normal user), hence P2.
- Business impact: WhatsApp number hijack / cross-tenant conversation interception in a narrow window; platform token blast radius.
- Remediation: require the owner's own sign-in token (code exchange) for tenant self-service connects and restrict the platform-token path to SuperAdmin-initiated connects; validate `waba_id`/`phone_number_id` as `regex:/^\d{5,30}$/`; use the `debug_token` granular scopes (already implemented in `resolveWabaFromToken`) to assert the supplied WABA is in the signed-in person's grant; refuse to re-point an asset that has ever been connected to another business without SuperAdmin action.
- Required regression tests: tenant owner without token cannot connect an arbitrary WABA; non-numeric `waba_id` rejected (422); asset held by another business in any status is refused.
- Dependencies: WhatsApp/devops auditor (Meta app configuration), product decision on SuperAdmin-assisted onboarding.

### SEC-003 (P2) SuperAdmin 2FA enrollment gate covers `/superadmin/*` only; a not-yet-enrolled superadmin token has full cross-tenant access to every workspace route
- Module: Auth / SuperAdmin.
- Evidence: `AuthService.php:215-229` issues a full `['*']` 12 hour token to a superadmin without 2FA enabled; `EnsureSuperAdmin.php:28-34` is the only place `two_factor_required` is enforced; `EnsureBusinessMember.php:42-48,94-100`, `EnsureBusinessRole.php:28-30`, `RequireCapability.php:25-27` all let any superadmin through for any `X-Business-Id` (superadmin acts as the business owner). `auth/2fa/setup` and `auth/2fa/enable` (`api.php:121-122`) are reachable with that token, so enrollment is trust-on-first-use.
- Exploit path: an attacker who learns a superadmin password before that account is enrolled gets a token, enrolls their own authenticator (locking the real admin out), and reads/modifies any restaurant through the tenant routes (even without ever passing 2FA). Once a superadmin IS enrolled, login requires the code (`AuthService.php:219-227`), so the exposure is the enrollment window only.
- Business impact: platform-wide takeover if a superadmin account is created with a password and left un-enrolled at launch.
- Remediation: apply the same `two_factor_required && !hasTwoFactorEnabled` check inside `EnsureBusinessMember`/`SetTenantContext` for superadmins (reject everything except `auth/me` and `auth/2fa/*`); create superadmins with enrollment performed immediately, out-of-band; consider requiring the emergency command (`ResetSuperAdminTwoFactorCommand`) pattern for first enrollment.
- Required regression tests: superadmin without 2FA gets 403 `TWO_FACTOR_SETUP_REQUIRED` on `GET /conversations` with `X-Business-Id`; enrolled superadmin passes.
- Operational (pre-launch): confirm all superadmin accounts show `two_factor_confirmed_at` set and that `SUPERADMIN_2FA_REQUIRED` is not overridden to false in the secret store.

### SEC-004 (P2) No audit trail for superadmin impersonation ("view as business"), cross-tenant writes, or destructive superadmin actions
- Module: Auth / SuperAdmin governance.
- Evidence: `SuperAdminController.php:1164-1190` `impersonateToken` returns the business and owner (name, email) and logs nothing; no token is minted: the dashboard simply sends `X-Business-Id` and the superadmin is treated as owner (`EnsureBusinessMember.php:94-100`), so every owner action by a superadmin looks like an action by the superadmin user with no impersonation marker. `purgeBusiness` (`:845-1030`) hard-deletes business, users and billing tables with only an error log on failure; `destroyBusiness`, `toggleBusinessStatus`, `updateSettings`, `sendUserPasswordReset` (`:2019`) are likewise unrecorded (the only structured security logs are 2FA ones in `SuperAdminTwoFactorService.php:59,105,152`). Commercial billing mutations do write `CommercialAuditRecord` (separate, not covered here).
- Business impact: cannot answer "who looked at / changed restaurant X" after an incident or dispute; no deterrent against insider misuse.
- Remediation: write an append-only audit record (actor, target business, route, method, ip, at) from a middleware when a superadmin addresses a business they are not a member of; add explicit audit rows for purge/delete/restore/toggle/settings; surface in `activityLogs`.
- Required regression tests: impersonation read and a write by superadmin each produce an audit row; purge produces one with the actor id.
- Dependencies: DB auditor (table).

### SEC-005 (P2) Production env template sets `MAIL_MAILER=log`
- Module: Config / auth flows. Classification note: the repo file is CONFIRMED; the real production value lives in AWS Secrets Manager and is UNVERIFIED.
- Evidence: `docs/deployment/backend.production.env.example:44` `MAIL_MAILER=log`; ECS task definitions read `MAIL_MAILER` from secrets (`infra/aws/ecs/backend-api-task-definition.json:140-141`, worker, scheduler). Signup requires verified email (`AuthService.php:233-237`) and password reset delivers a 6 digit code by mail (`AuthService.php:349`). With the `log` mailer and `LOG_LEVEL=info` (same template) the message is not delivered and, at debug level, would have written the reset code in plaintext to CloudWatch.
- Impact: if the template was copied: nobody can verify email or reset a password (launch-breaking); if logging is raised to debug: reset codes/verification links are readable by anyone with log access (account takeover for any user).
- Remediation: set `MAIL_MAILER=ses` (or smtp) in the secret; change the template; assert in the entrypoint that `MAIL_MAILER` is not `log|array` when `APP_ENV=production`.
- Required test: smoke test on staging that a signup produces a delivered verification mail; boot assertion test.
- Launch action: read the actual secret value before Saturday.

### SEC-006 (P2, UNVERIFIED) Dashboard and storefront SPA responses carry no security headers defined in the repository (no CSP, frame-ancestors/X-Frame-Options, HSTS, Referrer-Policy)
- Evidence: SPA is deployed with `aws s3 sync` + CloudFront invalidation (`.github/workflows/deploy-frontend-aws.yml:70-90`, `deploy-webui-aws.yml`); neither `frontend/index.html` nor `webui/index.html` has a CSP meta; `frontend/vercel.json` contains only a rewrite; `infra/` has only ECS task definitions (no CloudFront response-headers policy). The API does set nosniff/HSTS/Referrer-Policy (`backend/docker/nginx.conf:46-52`) but not CSP/frame options (acceptable for JSON).
- Impact: the staff dashboard can be framed (clickjacking on payment verification buttons) and has no CSP second line against XSS such as SEC-001.
- Remediation: attach a CloudFront Response Headers Policy to both distributions (CSP with `frame-ancestors 'none'` for the dashboard, `default-src 'self'; connect-src` the API origin; HSTS; nosniff; Referrer-Policy; Permissions-Policy), and commit it to `infra/`.
- Test: header smoke test in `scripts/smoke/public-smoke.sh`.

### SEC-007 (P2) Custom domain claim is first-come with CNAME-to-target proof only (squatting and dangling-CNAME takeover), and verified custom domains get credentialed CORS on storefront routes
- Evidence: `StorefrontDomainProvisioningService.php:108-140` any tenant can claim any hostname not yet taken (`DOMAIN_ALREADY_IN_USE` for the loser); verification is "DNS points at the OrderPilot target" (`:261-340`) and, for the CloudFront provider, ACM validation (`StandardCloudFrontDomainProvider.php`); there is no per-claim TXT challenge. `StorefrontCustomDomainCors.php:60-80` then reflects `Origin` with `Allow-Credentials: true` for any active verified domain.
- Scenarios: (1) squatting: tenant A claims `order.victim.pk` first, the real owner is blocked; (2) dangling record: a restaurant leaves OrderPilot but keeps its CNAME; another tenant claims it and serves its storefront under that domain once the target resolves (for the CloudFront provider ACM validation CNAMEs are per account+domain and can be reused by a later claimant; not verified). Impact is phishing/brand abuse on a domain the victim controls DNS for; the storefront endpoints are public so the CORS credential header exposes no session.
- Remediation: per-claim TXT token (`_orderpilot-challenge.<host>`) that must match before `is_verified=true`; release domains on tenant deactivation; support-assisted reclaim.
- Test: claim by tenant B without the TXT record never verifies even when CNAME resolves.

---

## 2. CONFIRMED hardening items (P3)

### SEC-008 (P3) Account enumeration and timing
- `AuthController.php:73-77,169-170` signup answers "This email address is already registered" / "phone number is already registered"; `AuthService.php:206-210` login returns before `Hash::check` for unknown emails (timing difference); `AuthService.php:312-358` forgot-password only sends mail synchronously for existing users (response time differs). The login and reset-password responses themselves are uniform. Remediation: dummy `Hash::check` for unknown users, queue the reset mail, accept that signup must reveal existing emails (or move to "check your inbox" flow). Test: response-time parity unit test is not meaningful; assert identical bodies.

### SEC-009 (P3) Reset-code handling allows nuisance attacks
- `AuthService.php:325-345` every `forgot-password` call overwrites the active code, so an anonymous caller can keep invalidating a victim's code; `AuthService.php:362-374,385-399` five wrong guesses per email lock resets for that email for 15 minutes (lockout DoS by a stranger); mail volume per target is limited only by the 10/min/IP route throttle (`api.php:63`), so a botnet can mail-bomb an address through forgot-password and signup (`AuthController.php:32`, one verification mail per new email). Brute force of the 6 digit code itself is correctly bounded (5 attempts/15 min/email, 15 minute expiry, bcrypt-hashed). Remediation: per-email cooldown (do not regenerate within 60 seconds), per-email daily cap on mail.

### SEC-010 (P3) Password guessing is only throttled per (email, IP)
- `AuthController.php:274` key is `login:<email>|<ip>`; 5 failures per 15 minutes per pair. A distributed attacker has no per-account ceiling. Password policy (min 8, mixed, number, symbol) is enforced on signup, reset and profile change but not on SuperAdmin-created owners (`SuperAdminController.php:1056` `min:8` only). Remediation: add a second per-email (not per-IP) counter with a higher threshold and alert; reuse `Password::min(8)->mixedCase()...` in `storeBusiness`.

### SEC-011 (P3) Auth cookie `Secure` flag only in `APP_ENV=production`; token also returned in the JSON body
- `AuthController.php:252,410` `config('app.env') === 'production'`; staging (APP_ENV=staging, which the KDS cookie does treat as secure at `KdsController.php:30`) sends the session cookie without `Secure`. `AuthController.php:242,397` returns the plain token in the response body although the dashboard stores nothing in localStorage (verified: only `removeItem` of `orderpilot_token` in `frontend/src`), so the body copy only helps an XSS reader. Remediation: `app()->environment(['production','staging'])`; drop `token` from the body for browser clients.

### SEC-012 (P3) CORS allows `http://` and every single-label subdomain of orderpilot.pk with credentials
- `backend/config/cors.php` `allowed_origins_patterns` `^https?://(?:[a-z0-9-]+\.)?orderpilot\.pk$` plus `supports_credentials: true`. Tenant storefronts live on `<slug>.orderpilot.pk` (`StorefrontTenantResolver.php:38-43`), so an XSS or subdomain takeover on any of them is same-site with the session cookie and CORS-trusted. Remediation: https only; explicit list (`app`, `admin`, `staging`, `orderpilot.pk`); if wildcard subdomains must stay, drop credentials for them.

### SEC-013 (P3) The global `api` rate limiter can be reset by sending a random Bearer value
- `AppServiceProvider.php:114-120` keys the bucket on `sha1($request->bearerToken())` when a token header is present without checking that it is valid; unauthenticated callers can rotate fake tokens for a fresh 600/min bucket each. Route-specific limits (login/forgot/signup/public endpoints) still apply per IP, so this only defeats the global ceiling. Remediation: key on user id only after authentication, otherwise on IP.

### SEC-014 (P3) Tenant global scope is opt-in by request context (fails open); 40 models have no tenant scope
- `BelongsToBusiness.php:28-32`: the scope only filters when `CurrentBusinessResolver::id()` is set. Queue jobs, webhooks and console commands never set it (grep: only `SetTenantContext`/`AuthenticateKitchenStation` call `set`), so isolation there depends on manual `where('business_id', ...)`. I sampled `GatewayEventProcessor` (consistently filtered), the AI tools (tenant from `ToolContext`), `KnowledgeController`, flyers, KDS, settlement, billing reads and found no cross-tenant leak. `SetTenantContext.php:39-45` clears the static only on normal return (no `try/finally`). Models without `BelongsToBusiness`: MenuDeal, MenuDealGroup, MenuDealItem, Cart, CartItem, Subscription, BusinessStorefrontDomain, BusinessAddonPurchase, AgentConfirmationRequest, AgentTransaction, AiToolCall, RestaurantOrderItem, CommercialStatementDocument, BusinessBillingMode, BusinessCommercialAccess*, CommercialFinanceIncident and platform tables. Remediation: make the scope throw (or return no rows) when no context in an HTTP tenant route; wrap the middleware in `try/finally`; keep `TenantIsolationRouteAuditTest` (exists) extended to the models above.

### SEC-015 (P3) `User::$fillable` includes `is_superadmin`
- `backend/app/Models/User.php:23`. No current code path mass-assigns request data into `User` (checked `AuthController`, `SuperAdminController`), so latent only; any future `User::create($request->all())`/`update` becomes a privilege escalation. Remediation: remove from `$fillable`, set via `forceFill` in a console command. Test: attempt `PATCH auth/me {"is_superadmin":true}` leaves the flag false.

### SEC-016 (P3) Destructive purge paths lack a production guard and leave S3 objects behind
- `PurgeAllBusinessesCommand.php:24-44` (`business:purge-all --force`) has no `app()->environment()` guard; `SuperAdminController.php:885-893` purge deletes logos/flyers from the `public` disk only, not from S3 (`FILESYSTEM_DISK=s3` in production), so customer media and payment proofs survive a "purge" (privacy/erasure gap) and the purge also hard-deletes billing statements. Remediation: refuse in production without an explicit env flag; delete via the recorded `*_disk` values.

### SEC-017 (P3) Workspace `logo_url` accepts any string; bulk import has no item cap
- `WorkspaceController.php:148` `'logo_url' => 'sometimes|nullable|string'` is stored and rendered as an image URL on the public storefront (external tracking pixel/mixed content/`javascript:` URLs do not run in `<img>`, but the field should be our own media URL or empty). `RestaurantMenuController.php:306` `items` array has no `max` (owner-only DoS). Remediation: restrict to own media URL or http(s) with length cap; add `max:500`.

### SEC-018 (P3) Internal WhatsApp events webhook is internet-routable and protected only by a shared secret
- `api.php:557` `POST /api/internal/v1/whatsapp/events` (throttle 1200/min) with `X-Gateway-Secret` compared in constant time (`WhatsAppEventWebhookController.php:20-23`, fail-closed when unset). The gateway side compares with `!==` (`whatsapp-gateway/src/index.ts:34`). A leaked secret allows forged inbound messages for any tenant (`session_id` selects the tenant). Remediation: ALB listener rule/WAF or nginx `allow` for the gateway task only; rotate the secret; `timingSafeEqual` in the gateway.

### SEC-019 (P3) CI/CD hygiene
- `.github/workflows/ci.yml` has no `permissions:` block (default token scope); actions are pinned by tag (`@v4`, `@v7`) not commit SHA; no dependency audit step (`composer audit`, `npm audit`); `deploy-*.yml` prod workflows are `workflow_dispatch` only (good) and use OIDC (good). Remediation: add `permissions: contents: read`, pin SHAs, add audit steps.

### SEC-020 (P3) Raw upstream exception text returned to the client
- `MetaConnectController.php:233` returns `'Could not connect to Meta Graph API: '.$e->getMessage()`. Low content risk (tokens go in headers) but it reveals transport internals. Remediation: generic message plus logged detail.

### SEC-021 (P3) Platform-level hardening notes (no exploit found)
- `StorefrontTenantResolver.php:25-27` an `X-Storefront-Host: localhost` header switches resolution to route-slug mode in production (public data only, but it is a test-only convenience that should be `local/testing` gated); `SetTenantContext.php:19-21` accepts `?business_id=` as a tenant selector on every route (membership still enforced); `MenuFlyerController.php:23-27,56-60` derives the business id from `X-Business-Id` header or a non-existent request attribute instead of the resolved tenant (works only when the header is used; with `X-Workspace-Id`/`?business_id=` it falls back to an empty id, a functional bug not a leak).

### SEC-022 (P3) Role model reality check (informational)
- Only `owner` members can be created today (`AuthService.php:71`, `SuperAdminController.php:1091`); there is no staff invitation/management endpoint, so `manager`/`operator` restrictions are enforced (route middleware plus `RestaurantRbacService`, `RestaurantOrderActionService.php:513`, `WorkspaceController.php:215`) but not reachable without DB edits. When staff management is built, add tests for each role. Note `assertPermission` returns early when `$actor` is null (KDS station path, intentional).

---

## 3. POTENTIAL risks (need a decision or environment fact)

(Listed here for completeness; their IDs are above: SEC-002 exploit depends on the attacker knowing Meta IDs; SEC-007 depends on the configured domain provider; SEC-014 is systemic, no concrete leak found.)

## 4. UNVERIFIED concerns (could not be verified from the repository)

1. CloudFront/S3/WAF configuration for dashboard, storefront and API (response headers, S3 public access block, flyer prefix visibility, `AWS_URL`). `infra/` has only ECS task definitions.
2. Real production secret values: `MAIL_MAILER`, `SUPERADMIN_2FA_REQUIRED`, `TRUSTED_PROXIES`, `STOREFRONT` provider, `CORS_ALLOWED_ORIGINS`, `SESSION_*`.
3. Client IP derivation: `trustProxies(... HEADER_X_FORWARDED_AWS_ELB)` (`bootstrap/app.php:17-24`) is right for ALB-direct; if CloudFront sits in front of the API, every client would share edge IPs and per-IP limits (login 10/min) would collapse onto them.
4. Whether Meta's Cloud API ever delivers non-image bytes as an `image` message (affects likelihood, not existence, of SEC-001 on the Meta transport).
5. Dependency advisories: Laravel `v11.56.1`, Sanctum `v4.3.3`, dompdf `v3.1.6`, vite 6.4.3 / 8.1.4, react-router 6.30.6 / 7.18.7 and `xlsx 0.20.3` (CDN tarball, integrity hash pinned in `frontend/package-lock.json`; 0.20.3 is past the known SheetJS prototype-pollution and ReDoS fixes) were read from lockfiles only; no advisory database was consulted and no audit command was run, including the Laravel email CRLF advisory the brief mentions (addresses are validated by the `email` rule, which rejects CR/LF, and `Mail::to($user->email)` uses stored values).
6. IAM task role scope (S3/SES/Bedrock/Secrets) and ECS container user (Dockerfile.aws has no `USER` line; nginx drops to `www-data` but PHP-FPM/supervisor identity not verified).
7. Broadcasting: `ConversationUpdated`/`MessageCreated` implement `ShouldBroadcast` on `PrivateChannel("business.<id>")` (`app/Events/*.php:20-23`) but there is no `routes/channels.php`, no `config/broadcasting.php` and no broadcast auth route; if broadcasting is ever switched on, channel authorization must be added first.
8. Nothing was tested dynamically; no browser reproduction of SEC-001.

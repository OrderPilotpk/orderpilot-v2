# OrderPilot — QA & Hardening Tracker

Last updated: 2026-10-29 · Baseline: `origin/develop` @ `0e9e8a4` · Source: 6 parallel read-only code audits (auth, public surface, data/money, performance, bot, frontend/infra/CI), then the lead re-checked the highest-impact claims by reading or running the code.

This file is the single list of everything still to fix before the project is "wound up". **Every fix updates its own row in the same session** (status, branch, commit, test evidence) and adds a line to the Change log at the bottom.

## How to read this file

| Word | Meaning |
|---|---|
| **Status** | `OPEN` not started · `WIP` being fixed · `BRANCH` fixed on a branch, not merged · `DECISION` needs a product/owner decision first · `DONE` merged and checked · `WONTFIX` closed with a reason |
| **Confidence** | `VERIFIED` the lead re-read or ran it · `AUDITOR` an auditor read the code path, not re-checked yet · `CHECK` suspected, needs a quick check (the Details say what) |
| **Priority** | `P0` before production · `P1` soon after, within the first month · `P2` when convenient |
| **Effort** | `S` hours · `M` 1–3 days · `L` a week or more (estimates, not measured) |

Recount progress any time (from the repo root):

```bash
for p in P0 P1 P2; do for s in OPEN WIP BRANCH DECISION DONE WONTFIX; do printf "%s %-8s %s\n" $p $s "$(grep -c "^| [A-Z]*-[A-Z0-9]* | $p | .*| $s |" docs/QA_TRACKER.md)"; done; done
```

## Progress (update after each fix)

| | OPEN | WIP | BRANCH | DECISION | DONE | Total |
|---|---|---|---|---|---|---|
| **P0** | 3 | 0 | 18 | 1 | 0 | 22 |
| **P1** | 27 | 0 | 26 | 2 | 0 | 55 |
| **P2** | 35 | 0 | 3 | 0 | 0 | 38 |
| **All** | 65 | 0 | 47 | 3 | 0 | **115** |

## Already finished before this audit (merged into `develop`)

| PR | What |
|---|---|
| #47–#48 | Kernel conversation quality; concise WhatsApp replies for all tones and lengths |
| #49 | Receipt preview for S3-stored receipts; saved payment instructions reach the bot |
| #50 | Digital payments (JazzCash / EasyPaisa / Bank) always require a receipt; toggle removed; historical codes and receipt states handled |
| #51 | Menu page title and image preview |
| #52 | WhatsApp confirmation loop fixed (Roman Urdu consent, closed restaurant explained once) |

Not merged yet: routing fix `a4fe904` (SES-1), Phase A local tooling + local recipient guard (SES-11).

## Decisions needed from the owner (these block planning)

1. **SES-3 Voice notes** — keep voice on the old bot, or build it into the Kernel?
2. **SES-4 Which AI model serves which restaurant** — old bot is on Nova Lite, BYOK restaurants use Gemini. Count the BYOK restaurants, then decide.
3. **DAT-H1 Spend limits** — is the AI "hard stop / prepaid balance" supposed to stop the bot? Today it never does.
4. **Production values to read once** (they live in AWS secrets, not the repo): `QUEUE_CONNECTION`, `CACHE_STORE`, `FILESYSTEM_DISK`, `BROADCAST_CONNECTION`, ECS `desiredCount`. Items PRF-D2, D7, D8, D9 and SES-15 depend on them.

## Master list (sorted by priority)

| ID | Pri | Severity | Effort | Status | Confidence | Title | Ref |
|---|---|---|---|---|---|---|---|
| SES-1 | P0 | Critical | S | BRANCH | VERIFIED | Webhook routing fix: exact phone number decides the tenant, stored IDs never overwritten | `fix/meta-webhook-connection-routing` @ `a4fe904` |
| SES-2 | P0 | High | L | BRANCH | VERIFIED | Phase B: Kernel for all eligible restaurants (rollout mode, safe migration, rollback) | `feat/kernel-rollout-mode` @ `1eb2f42` (in `release/qa-batch-2`) |
| SES-3 | P0 | High | M | BRANCH | VERIFIED | Voice notes: Kernel says "not supported", old bot handles voice | `feat/voice-note-fallback` @ `d9e8756` (in `release/qa-batch-2`) |
| SES-4 | P0 | High | M | OPEN | VERIFIED | Not all text is Sonnet: old bot on Nova Lite, BYOK on Gemini, BYOK count unknown (owner decided 2026-10-31: every restaurant uses Haiku only; remove other model/API systems) | |
| SES-5 | P0 | High | M | BRANCH | VERIFIED | Every live test used one 9-item fake menu; real menus never tested | `fix/large-menu` @ `0a45594`, `fix/language-menu-template` @ `4fc223c` (in `release/qa-batch-2`) |
| SEC-A1 | P0 | High | S | BRANCH | VERIFIED | Cookie login ignores token expiry, and logout does not revoke the token | `fix/sec-a1-cookie-token-expiry` @ `f86d44f` |
| SEC-B1 | P2 | Low | S | BRANCH | VERIFIED | Logo/flyer upload takes the file extension from the client name; nginx runs any `.php` | `fix/sec-b1-upload-extension` @ `3af2c1f` |
| DAT-H1 | P0 | High | M | DECISION | VERIFIED | AI spend hard-stop / prepaid balance is not enforced at runtime | |
| PRF-D2 | P0 | High | S | BRANCH | VERIFIED | Worker `--timeout=90` equals queue `retry_after=90`; the bot job has no tries/timeout/failed() | `fix/prf-d2-queue-timing` @ `4536152` |
| PRF-D3 | P0 | High | S | BRANCH | VERIFIED | Bedrock client has no HTTP timeout | `fix/prf-d3-bedrock-timeout` @ `6975d80` |
| OPS-F1 | P0 | High | M | OPEN | VERIFIED | Laravel 11 has no patched release for 4 advisories; plan the move to 12.x | |
| OPS-F2 | P0 | High | S | BRANCH | VERIFIED | Vulnerable `symfony/http-foundation`, `league/commonmark`, `symfony/mime` | `fix/ops-f2-composer-security` @ `268b531` |
| OPS-F2b | P1 | High | L | DECISION | VERIFIED | Laravel 11.56 has 5 open advisories with no 11.x fix; needs Laravel 12 (>=12.69) | |
| OPS-F5 | P1 | Medium | S | BRANCH | VERIFIED | GitHub Actions minutes at 90% (1,803 of 2,000): every merged PR runs the same tests 3 to 4 times | `ci/save-actions-minutes` @ `0363009` |
| BOT-C1 | P0 | High | M | BRANCH | VERIFIED | Bedrock calls are never priced (cost_status always unresolved), so the bot's own AI cost does not exist in rupees | `feat/bedrock-cost-pricing` @ `9e2a62c` (in `release/qa-batch-2`) |
| BOT-C2 | P1 | Medium | M | BRANCH | VERIFIED | Bot input tokens are re-sent in full on every model call (system prompt and tools are about 58% of them) | `feat/bedrock-prompt-caching` @ `7e380ff` (in `release/qa-batch-2`) |
| BOT-Q1 | P1 | Medium | M | BRANCH | VERIFIED | Haiku 5.5 asks permission before adding, does not take "g" as yes, and misses Roman Urdu availability words | `fix/haiku-prompt-tuning` @ `890e224` (in `release/qa-batch-2`) |
| BOT-Q2 | P1 | Low | S | BRANCH | VERIFIED | Switch to the cheaper bot model one business at a time (feature override `ai_efficient_model`) | `feat/per-business-bot-model` @ `0c35b92` (in `release/qa-batch-2`) |
| UX-A1 | P1 | Medium | M | BRANCH | VERIFIED | New orders do not appear live on the Orders page; the alert sound plays once or twice, files missing, easy to miss | `fix/order-alerts` @ `ca652bb`-line (in `release/qa-batch-2` @ `775ff2d`) |
| UX-S1 | P1 | Medium | M | BRANCH | VERIFIED | Sign-up showed plan prices that were never charged, asked too much, and hours/days could not be changed after sign-up (Settings had one opening and one closing time for every day) | `fix/signup-and-hours` (in develop, batch 4) |
| UX-O1 | P1 | Medium | M | BRANCH | VERIFIED | The Orders board was complex: payment states hidden behind quick-view tabs, tall always-open cards, and no way to move an order except dragging (confirmed could not go straight to ready) | `fix/orders-board-simplify` (in develop) |
| UX-M1 | P1 | Medium | S-M | BRANCH | VERIFIED | A big menu (150+ items) was answered with only a category list, then details item by item; the customer wanted the whole menu in a good format at once | `fix/menu-full-text` (in develop, b6f7a43 and f5a6087): the text menu goes out in full as several ordered messages (split between categories, each within the WhatsApp limit, long categories continue with their heading, a closing line says how to order); over 8 messages still gives the category summary. |
| BOT-P0 | P1 | High | S | FIXED | VERIFIED | A dish, option or deal with price 0 or empty could be ordered (free order, zero commission); the text menu printed Rs 0 | `fix/zero-price-guard` (in develop): add_to_order and the cart refuse it (PRICE_NOT_SET, the bot offers a staff follow-up), free add-ons still allowed, the text menu says price on request, the Menu page warns which items have no price. Manual staff orders are not blocked. |
| UX-D1 | P1 | Medium | S | BRANCH | VERIFIED | After every deploy, an open tab broke on the next page change (error loading dynamically imported module) because the deploy deleted the old hashed files; the router showed its raw error screen | `fix/stale-chunk-reload` (in develop; also in the production frontend workflow) |
| OPS-P1 | P0 | High | M | BRANCH | VERIFIED | The production workflow had no bot settings (assistant stays off), no database migration step (RUN_MIGRATIONS=false), printed login token claims and waited for each service in turn | `chore/production-workflow-prep` (in develop, `854c9c4`). Never run yet; first run must be dry_run. See docs/PRODUCTION_LAUNCH.md |
| BIL-P1 | P1 | Medium | S | BRANCH | VERIFIED | A newly approved restaurant had no commercial pricing: the platform pricing template was only displayed, so someone had to add the price by hand or its orders stayed 'pricing not configured' | `fix/auto-pricing-on-approval` (in develop, batch 4) |
| BIL-P2 | P0 | High | S | BRANCH | VERIFIED | Changing a restaurant's commission failed with COMMERCIAL_PRICING_VERSION_IMMUTABLE as soon as it had one billed order (found on White Meat), so the real rate could never be set after launch | `fix/pricing-supersede-used-version` (in develop) |
| BOT-W1 | P0 | High | S | BRANCH | VERIFIED | White Meat's Meta token was invalidated (code 190 subcode 460) on 2 Nov evening: every bot reply failed while the WhatsApp tab said Connected and the only sign was a small failed icon. Now the connection is marked META_TOKEN_INVALID, a red banner with Reconnect shows on every page, and the failed-send log has the Meta error and a masked phone | `fix/meta-token-invalid-detection` (in develop) |
| BOT-L1 | P1 | Medium | S | BRANCH | VERIFIED | The bot answered in English to Roman Urdu customers when their message had no strict marker word (salam; an address order with 'main' and 'or'), even with Roman Urdu enabled | `fix/neutral-language-default` (in develop) |
| BIL-T1 | P0 | High | S | BRANCH | VERIFIED | A business whose trial expired (White Meat, 29 Oct) still gets WhatsApp bot replies on staging; AI cost is ours | `fix/trial-expired-bot` (in develop) |
| OPS-FX1 | P0 | High | S | OPEN | VERIFIED | The USD to PKR rate is a manual record (fx:record-rate); staging has 276 until 2026-12-01. After that every new AI call stays unconverted (pkr stays 0, customers are not billed) until a new rate is recorded. Production needs the same before launch; consider auto-fetching the rate or a monthly reminder | not started |
| BOT-F1 | P2 | Low | S | OPEN | VERIFIED | After a failed AI call (403) the chat keeps the Needs Attention flag and system alert even though later replies succeed | not started |
| BOT-F2 | P2 | Low | S | OPEN | CHECK | Order summary appears to be sent twice in a row (bot reply plus summary message); check after confirm | not started |
| OPS-S1 | P1 | Medium | S | BRANCH | VERIFIED | Staging workflow forced the kernel off and Sonnet; rollout, caching, pricing now come from GitHub variables, Haiku default | `fix/staging-agent-env` in develop `d29745f` |
| BUG-H1 | P1 | Medium | S | BRANCH | VERIFIED | Opening/closing time in Settings never saves, and the time boxes show `--:--` | `fix/business-hours-save` @ `f3b34ca` |
| FEAT-H2 | P2 | Low | M | BRANCH | VERIFIED | Optional setting: AI answers only while the business is open (default off) | `feat/ai-only-during-open-hours` @ `f13b9a2` (stacked on BUG-H1) |
| OPS-F3 | P0 | High | S | BRANCH | VERIFIED | Frontend deploy runs build only: no tests, no CI gate | `fix/ops-f3-frontend-deploy-gate` @ `53eb117` |
| BOT-E1 | P0 | High | S | BRANCH | VERIFIED | Outbound send failures are silent, never retried, owner not alerted | `fix/bot-e1-send-retry` @ `b309870` |
| BOT-E2 | P0 | High | M | BRANCH | VERIFIED | A job retry reruns the whole Kernel turn (duplicate cart changes, or silence) | `fix/bot-e2-crash-retry` @ `7c27034` (in `release/qa-batch-2`) |
| BOT-E5 | P0 | Medium | S-M | BRANCH | VERIFIED | English orders ("I want 2 chicken biryani") are detected as Roman Urdu | `fix/bot-e5-language-detection` @ `50d5acb` |
| BOT-E7 | P0 | High | M | BRANCH | VERIFIED | No per-business or per-customer limit on managed AI usage | `feat/bot-e7-ai-limits` @ `f6b3c0f` (in `release/qa-batch-2`) |
| SEC-A3 | P1 | Medium | M | FIXED (branch fix/superadmin-2fa, 17fc128, not yet in develop) | AUDITOR | No per-account login lockout; superadmin has no 2FA | Authenticator 2FA + recovery codes, superadmin area closed until set up, login pause per email+IP, 10-guess limit per account, 12h superadmin sessions, `superadmin:reset-2fa` command. |
| SEC-A4 | P1 | Medium | S-M | OPEN | AUDITOR | Account enumeration on signup; login timing differs for unknown users | |
| SEC-A5 | P1 | Medium | S | OPEN | AUDITOR | Reset-code lockout can be used against a victim; no per-email throttle on forgot-password | |
| SEC-B2 | P1 | High | M | BRANCH | VERIFIED | Raw inbound WhatsApp payloads stored in plaintext; phone numbers logged; no retention | `fix/sec-b2-gateway-data` (in develop) |
| SEC-B3 | P1 | Medium | S | OPEN | AUDITOR | Provider responses (OAuth, Graph, signed media URLs) logged on error | |
| SEC-B4 | P1 | Medium | S-M | OPEN | AUDITOR | Inbound media: no size cap, no magic-byte check, unsanitised id in file name, audio stored in DB row | |
| SEC-B5 | P1 | Medium | S | BRANCH | VERIFIED | nginx: no security headers, no edge rate limit, 20 MB body limit on every route | `fix/sec-b7-b5-throttles` (in develop, batch 3) |
| SEC-B6 | P1 | Medium | S | OPEN | AUDITOR | Order-tracking throttle ignores web orders; token also accepted in the query string | |
| SEC-B7 | P1 | Medium | S | BRANCH | VERIFIED | Missing throttle on public menu GETs and both webhook endpoints | `fix/sec-b7-b5-throttles` (in develop, batch 3) |
| SEC-B9 | P1 | Low | S | OPEN | AUDITOR | Meta `permissions`/`catalog` callbacks point at `/api/webhooks/whatsapp`, which does not exist | |
| SEC-B10 | P1 | Medium | S | BRANCH | VERIFIED | `trustProxies(at: '*')` trusts any X-Forwarded-For, so a client can change its address per request and slip past every address-based limit (and the audit trail shows the wrong address). Needs the real front door: ALB only, or Cloudflare/CloudFront in front. Then trust only that range | `fix/sec-b10-trusted-proxies` (in develop, batch 3). After deploy check the limit is per real client |
| DAT-H2 | P1 | High | S-M | BRANCH | VERIFIED | AI balance snapshot loads every provider-call row into PHP inside a lock | `fix/dat-h2-ai-balance` (in develop) |
| DAT-H3 | P1 | High | S | BRANCH | VERIFIED | Commercial fee is lost if the billing job is missed for more than 72 h | `fix/dat-h3-billing-watermark` (in develop) |
| DAT-M1 | P1 | Medium | M | OPEN | AUDITOR | Cancelling a paid order leaves `payment_status=paid`, no refund state | |
| DAT-M2 | P1 | Medium | S-M | OPEN | AUDITOR | COD orders never become `paid`; reports re-derive it with special SQL | |
| DAT-M3 | P1 | Medium | S | OPEN | AUDITOR | Web orders skip the restaurant minimum order; idempotency key optional | |
| DAT-L2 | P1 | Low-Med | M | OPEN | AUDITOR | No retention for messages, AI logs, receipts (only gateway events are pruned) | |
| PRF-D1 | P1 | High | M | OPEN | VERIFIED | No Anthropic prompt caching on Bedrock (cached tokens = 0) | |
| PRF-D4 | P1 | High | M | BRANCH | VERIFIED | Menu re-queried on every storefront hit and every bot catalog call, no cache | `fix/prf-d4-menu-cache` (in develop, batch 3) |
| PRF-D5 | P1 | Med-High | M | OPEN | AUDITOR | `browse_catalog` returns the whole menu into the model context every time | |
| PRF-D7 | P1 | Medium | S | OPEN | CHECK | `ShouldBroadcast` events queue wasted jobs while no broadcaster is configured | |
| PRF-D9 | P1 | Medium | S | OPEN | CHECK | Cache, session and queue default to the database driver; confirm production uses Redis | |
| PRF-D12 | P1 | Low-Med | S | OPEN | AUDITOR | php-fpm untuned (default 5 workers); `event:cache` and gzip missing | |
| PRF-D15 | P1 | Medium | S-M | BRANCH | AUDITOR | Catalog `LIKE` is case-sensitive on PostgreSQL, so searches can miss items; no index | `fix/catalog-search-case` @ `17769c5` (in `release/qa-batch-2`) |
| OPS-F4 | P1 | Medium | S | BRANCH | VERIFIED | Backend image has no `.dockerignore`, worker has no `stopTimeout` | `fix/ops-f4-container-hardening` @ `53ee480` |
| OPS-F4b | P1 | Medium | S | DECISION | VERIFIED | Backend image runs supervisor, entrypoint and the queue worker as root | |
| OPS-F5 | P1 | Medium | S | OPEN | AUDITOR | No health check on worker/scheduler; no read-only filesystem; API sized 512 CPU / 1 GB | |
| OPS-F6 | P1 | Medium | M | OPEN | VERIFIED | Frontend has no ESLint config or lint/typecheck scripts; loose TS settings | |
| OPS-F7 | P1 | Medium | M | OPEN | AUDITOR | Vulnerable JS dependencies, including `xlsx` with no fix | |
| OPS-F8 | P1 | Medium | S | OPEN | VERIFIED | Deploy workflow prints OIDC claims, hard-codes account IDs; `checkout@v7` unconfirmed | |
| OPS-F9 | P1 | Medium | M | BRANCH | VERIFIED | Backend deploy takes ~20 min: sequential steps, no image build cache | `fix/ops-f9-deploy-speed` (in develop, batch 3) |
| BOT-E3 | P1 | Medium | S | OPEN | AUDITOR | AI job is dispatched inside the DB transaction (rarely loses a message) | |
| BOT-E4 | P1 | Medium | S-M | BRANCH | AUDITOR | Reactions, stickers, locations get an error reply and flag the chat | `fix/non-text-messages` @ `c35d820` (in `release/qa-batch-2`) |
| BOT-E6 | P1 | Medium | S | BRANCH | VERIFIED | Kernel never expires idle sessions or stale carts | `fix/kernel-idle-session` (in develop) |
| BOT-E8 | P1 | Medium | S-M | OPEN | AUDITOR | Any image is attached as a payment receipt when an order is waiting; caption ignored | |
| BOT-E9 | P1 | Medium | M | OPEN | AUDITOR | Media is downloaded inside the synchronous webhook, uncapped | |
| BOT-E10 | P1 | Med-Low | S-M | OPEN | AUDITOR | Failed/suppressed replies stay in the model's history; failure notice hides the reason | |
| BOT-E16 | P1 | Medium | M | OPEN | VERIFIED | Test gaps for the risky paths above (send failure, retry, non-text, language, idle session) | |
| SES-6 | P1 | Medium | M | OPEN | VERIFIED | No load test; Bedrock quota/throttling for Sonnet never measured | |
| SES-7 | P1 | Medium | M | BRANCH | VERIFIED | No alerts or dashboard for Kernel errors, latency, Bedrock throttling | `feat/eval-release-gate` @ `0252aaa` (in `release/qa-batch-2`) |
| SES-8 | P1 | Medium | S | BRANCH | VERIFIED | No release gate: the ~134 live scenarios are not run as a pass/fail check before rollout | `feat/eval-release-gate` @ `0252aaa` (in `release/qa-batch-2`) |
| SES-15 | P1 | Medium | S-M | OPEN | CHECK | Logo uploads use the local `public` disk and the image has no `storage:link` | |
| SEC-A6 | P2 | Low-Med | M | OPEN | AUDITOR | Token also returned in JSON next to the cookie; every token has full abilities | |
| SEC-A7 | P2 | Low-Med | M | OPEN | CHECK | Superadmin tenant access, purge, impersonate: no audit trail seen | |
| SEC-A8 | P2 | Low | S | OPEN | AUDITOR | CORS: wildcard `*.orderpilot.pk` with credentials, plain `http` allowed | |
| SEC-A9 | P2 | Low | S-M | OPEN | AUDITOR | Tenant scope fails open when no tenant is set; Knowledge actions skip the check when id is null | |
| SEC-A10 | P2 | Low | S | OPEN | AUDITOR | Internal gateway webhook: one shared secret, no throttle, public ingress | |
| SEC-A11 | P2 | Low | M | OPEN | AUDITOR | Table QR tokens never expire (may be by design) | |
| SEC-A2 | P2 | Low | S | OPEN | VERIFIED | Client-IP trust is safe only if the API is reachable solely through the ALB with one proxy hop; confirm the ECS security group (original claim "trustProxies * is spoofable" was wrong, see notes) | |
| SEC-B8 | P2 | Low-Med | M | OPEN | AUDITOR | Meta webhook crashes (500) on a signed payload missing an id | |
| SEC-B11 | P2 | Low | S | OPEN | AUDITOR | Cookie-auth middleware runs on public routes (extra DB lookup, stale cookie authenticates) | |
| SEC-B12 | P2 | Low | S | OPEN | AUDITOR | Bearer token sent to a media URL taken from the provider response, no host allowlist | |
| DAT-M4 | P2 | Medium | S | OPEN | CHECK | Statement number uses `count()+1` (race / reuse) | |
| DAT-M5 | P2 | Medium | S-M | OPEN | AUDITOR | Order creation locks the whole Business row; first order number loads all history | |
| DAT-M6 | P2 | Medium | S | OPEN | AUDITOR | Customer metrics recalculated from all orders inside the order transaction | |
| PRF-D6 | P2 | Medium | M | OPEN | AUDITOR | Profile, hours, payment methods, delivery zones recomputed on every tool call | |
| PRF-D8 | P2 | Medium | M | OPEN | CHECK | One generic worker for AI turns, sends, indexing and PDFs; no priorities | |
| PRF-D10 | P2 | Medium | M | OPEN | AUDITOR | Dashboard analytics heavy, uncached, polled every 15 s | |
| PRF-D11 | P2 | Medium | M | OPEN | VERIFIED | Aggressive polling (3–10 s) on kitchen, KDS, inbox, super admin | |
| PRF-D13 | P2 | Low | S | OPEN | CHECK | `env()` used outside config files (works on ECS only because secrets are real env vars) | |
| PRF-D14 | P2 | Low-Med | M | OPEN | CHECK | JSON-path filters on messages cannot use an index | |
| PRF-D16 | P2 | Low-Med | S | OPEN | AUDITOR | Every knowledge question pays a fresh embedding call; no cache | |
| OPS-F11 | P2 | Low | S | OPEN | AUDITOR | Frontend still reads a legacy token from localStorage; signup returns a token | |
| BOT-E11 | P2 | Low-Med | M | OPEN | AUDITOR | Rapid messages each get their own turn and reply | |
| BOT-E12 | P2 | Low | S | OPEN | AUDITOR | Order size not capped cumulatively | |
| BOT-E13 | P2 | Low | S | OPEN | AUDITOR | Prompt-injection hygiene uneven (description uncapped, menu results unlabelled) | |
| BOT-E14 | P2 | Low | S | OPEN | AUDITOR | Phone numbers and provider responses written to logs | |
| BOT-E15 | P2 | Low | S | OPEN | CHECK | Conversation metadata can be overwritten by a stale in-memory copy | |
| SES-9 | P2 | Low | S | OPEN | VERIFIED | Meta app has 9 extra webhook fields subscribed (originally `messages` only) | |
| SES-10 | P2 | Low | S | OPEN | VERIFIED | `verify-staging.ps1` compares callback URLs but not subscribed fields | |
| SES-11 | P2 | Low | S | BRANCH | VERIFIED | Phase A local tooling + local recipient guard | `chore/local-sonnet-whatsapp-dev` @ `5023cbb`, `test/local-e2e-sonnet-whatsapp` @ `b00b0cb` |
| SES-12 | P2 | Low | S | OPEN | VERIFIED | `local:whatsapp-test-tenant` prints "Access token stored: NO" even when the `.env` token is used on purpose | |
| SES-13 | P2 | Low | S | OPEN | VERIFIED | Old worktree folders (`WhatsappAgent` main, `payments`, `menu`, `confirm-loop`) are obsolete; clean up with `git worktree remove` | |
| SES-14 | P2 | Low | S | OPEN | VERIFIED | Local test database holds real senders' messages; delete when done | |
| SES-16 | P2 | Low | S | OPEN | VERIFIED | `MetaCloudGateway::disconnect()` unsubscribes the WABA and revokes the token; dangerous if a local DB holds real credentials | |
| SES-17 | P2 | Low | S | OPEN | VERIFIED | The Meta system-user token has no WABA assigned in Business Manager (works only through direct access) | |

## Caching & optimisation opportunities (the "make it cheaper and faster" list)

| Opportunity | Where | Suggested cache / change | Items |
|---|---|---|---|
| **Prompt caching** (biggest AI saving) | `BedrockLlmClient` | Add a cache point after the static system prompt and after the tool list; put per-turn parts last; make metering read cache-read/write tokens. A typical order turn re-bills ~15–25k identical input tokens today (estimate; confirm from `ai_provider_calls`). | PRF-D1 |
| **Menu cache** | storefront menu + bot catalog tools | `Cache::remember("menu:v{ver}:{business}:{category}", 300)`; bump a per-business version counter from model observers (item, category, variant, add-on, deal, flyer). Add `Cache-Control` + ETag to the public menu route. | PRF-D4, D5 |
| **Smaller menu in model context** | `browse_catalog` | Return categories with names and prices only, page by category (about 25 items per call). | PRF-D5 |
| **Business profile cache** | profile, payment methods, zones | Cache the static parts for 10 minutes with a version bump on change; never cache "is open now", compute it from cached hours. | PRF-D6 |
| **Analytics cache** | `AnalyticsController` | 30–60 s cache per business and range; durations in SQL; poll every 60 s instead of 15 s. | PRF-D10 |
| **Embedding cache** | knowledge search | Cache by model + normalised query for a day. | PRF-D16 |
| **Stop wasted work** | broadcasting, polling | No `ShouldBroadcast` jobs without a broadcaster; back off polling; conditional GETs. | PRF-D7, D11 |
| **SQL instead of PHP loops** | billing snapshot, customer metrics, analytics | `SUM()` / aggregates instead of loading every row. | DAT-H2, DAT-M6, PRF-D10 |
| **Runtime tuning** | php-fpm, config cache | `pm.max_children`, `event:cache`, gzip; Redis for cache and queue; separate queues (ai / sends / bulk). | PRF-D8, D9, D12 |
| **Search** | catalog `LIKE` | `ILIKE` + `pg_trgm` index, or search the cached menu in memory. | PRF-D15 |
| **Deploy speed** | CI | Build image in parallel with validation, registry/GHA build cache, deploy services in parallel, drop frontend steps from backend validation. | OPS-F9 |

## Suggested fix order

1. **Batch 1, small and urgent (about 2 days):** SES-1 merge, SEC-A1, SEC-A2, PRF-D3, PRF-D2, BOT-E1, BOT-E5, OPS-F2, OPS-F3, SEC-B1 (+ nginx `try_files`/deny rule), OPS-F4.
2. **Batch 2, decisions and rollout safety:** SES-3, SES-4, DAT-H1 decisions; then BOT-E7, BOT-E2, SES-5 (real menus), SES-2 (Phase B).
3. **Batch 3, cost and speed:** PRF-D1, PRF-D4/D5, DAT-H2, PRF-D12, PRF-D7, PRF-D15.
4. **Batch 4, security hygiene:** SEC-A3–A5, SEC-B2–B7, SEC-B9, OPS-F5, OPS-F8.
5. **Batch 5, platform:** OPS-F1 (Laravel 12), OPS-F9, OPS-F6/F7, SES-6/7/8.
6. **Later (P2):** everything else, in order of the master list.

## Details

Format: **Where** · **Problem** · **Fix**. File paths are under `backend/` unless stated.

### P0

**SES-1 Routing fix.** Where: `app/Http/Controllers/Api/V1/MetaWebhookController.php`. Problem: connection was found by `phone_number_id OR waba_id` and the stored IDs were then overwritten from the event, so an unlinked number in a linked WABA could be processed as that tenant and re-point its number, and a lifecycle event could disconnect it. Fix: done on `fix/meta-webhook-connection-routing` (12 regression tests, 5 fail on the old code). Needs: review and merge. Note: a connection whose stored WABA already disagrees with its real one will ignore events until re-linked.

**SES-2 Phase B.** Problem: `AgentKernelRouting` serves only one configured business and allowlisted numbers. Fix: a server-controlled rollout mode (disabled / pilot / all eligible), never moving a legacy conversation that has a cart or pending confirmation, keeping pinned Kernel conversations, safe suspend and rollback. Depends on SES-3 and SES-4.

**SES-3 Voice.** Where: `app/Domain/Agent/Integration/AgentKernelConversationHandler.php:142` (replies `voice_unsupported`). Problem: the old bot transcribes voice through Gemini; moving a restaurant to the Kernel removes voice ordering. Decision: keep voice on the old bot for now (simplest), or build voice into the Kernel.

**SES-4 Model coverage.** Problem: on managed restaurants the old bot runs Nova Lite (`ai.bedrock.managed_model` default); BYOK restaurants run Gemini by design. "Sonnet everywhere" is not true until both are handled. Do first: count BYOK restaurants (read-only query), then decide per group.

**SES-5 Real menus.** Problem: all live tests used the 9-item fixture. Large menus, Urdu names, variants and deals are untested; tool results over 12,000 characters are rejected with a "too large" message, so a big menu may force degraded answers. Fix: run the live suites on 2–3 real exported menus (staging copy) and tune `browse_menu` output size.

**SEC-A1 Cookie auth.** Where: `app/Http/Middleware/SetTokenFromCookie.php:40-46`, `AuthController::logout`. Problem: the middleware finds the token with `findToken()` (no expiry check) and force-sets the user, so Sanctum never checks `expires_at`; `currentAccessToken()` is null on that path so logout deletes nothing. A leaked cookie works forever. Fix: only inject the `Authorization` header and let Sanctum validate (or check `expires_at` and attach the token), and delete the token on logout. **Fixed on branch `fix/sec-a1-cookie-token-expiry` (@ `f86d44f`):** the middleware now lets the Sanctum guard resolve the user (expiry checked, token attached, logout deletes it). 7 new tests (3 fail on the old code), 219 related tests pass. Side effect: a browser holding a cookie for an already-expired token is logged out once. Needs: review and merge.

**SEC-B1 Upload extension.** Where: `WorkspaceController.php:198-200`, `app/Domain/Restaurant/Services/MenuFlyerService.php:33-36`, `docker/nginx.conf` (`location ~ \.php$`). Problem: extension comes from `getClientOriginalExtension()`; validation checks content type only; nginx hands any `.php` under `public/` to PHP-FPM with no `try_files $uri =404` and no deny rule for uploads. Exposure depends on `/storage` being served (see SES-15), so this may be latent. Fix: derive the extension from the detected type, add `try_files` and a deny rule for `.php` under `/storage/`. (SVG is not a risk: Laravel's `image` rule rejects it.) **Re-rated P0 to P2 and fixed on branch `fix/sec-b1-upload-extension` (@ `3af2c1f`):** tests showed Laravel's `mimes` rule already refuses PHP client names (`shouldBlockPhpUpload`), so a `.php` upload was not possible; what remained was a client-chosen extension on a real image. Now `App\Support\SafeUploadExtension` takes the extension from the detected content (allow-list), and nginx returns 404 for `.php` under `/storage/` and uses `try_files $uri =404`. 19 tests (10 fail on old code), full suite 1924 passed. Other storage sites checked: payment proofs and inbound WhatsApp media already derive the extension from the MIME type. Needs: merge, then 3 staging checks (logo upload, flyer upload, API still answers). Not touched: old files already stored (owner to check storage for `*.php` under `business-logos/` and `menu-flyers/`).

**DAT-H1 Spend gate.** Where: `app/Domain/AI/Accounting/AiSpendAuthorizationService.php:31-34`. Problem: `authorizeManagedRuntime()` always returns "authorized"; the real `authorize()` has no runtime callers; the Bedrock client has no spend check. Prepaid balance and hard-stop settings do not stop anything. Decision: enforce (call a real check per request) or remove the promise from UI/docs. Related: BOT-E7.

**PRF-D2 Queue timing.** Where: `infra/aws/ecs/backend-worker-task-definition.json` (`--tries=3 --timeout=90`), `config/queue.php` (`retry_after` default 90), `app/Jobs/ProcessConversationMessage.php` (no `$tries/$timeout/failed()`), lock `Cache::lock(…,120)`. Problem: a slow bot turn hits the worker timeout exactly when the job becomes visible again, so it can run twice; after 3 tries the customer gets nothing. Fix: `retry_after` ≥ 180, worker timeout ~150, job `$timeout`, `$tries=2`, `failed()` that sends the fallback notice and flags the chat. Check prod `REDIS_QUEUE_RETRY_AFTER`. **Fixed on branch `fix/prf-d2-queue-timing` (@ `4536152`):** job `timeout=150`, `failOnTimeout`, `tries=3`/`maxExceptions=1`, `failed()` sends the fallback and flags the chat; busy-lock messages are released, not failed; `retry_after` defaults 90 to 180; lock TTL 170. 7 new tests (all fail on the old code), 282 related tests pass. Found on the way: `IndexKnowledgeSource` and `GenerateCommercialStatementPdf` (120 s) already exceeded the old 90 s `retry_after`; fixed by the same change. Deploy note: if prod sets `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` explicitly, raise it to at least 180. The ECS worker command and `stopTimeout` are untouched (see OPS-F4). Needs: review and merge.

**PRF-D3 Bedrock timeout.** Where: `app/Domain/AI/Clients/BedrockLlmClient.php:89-93`. Problem: the client is built with `retries=0` and no `http` timeouts. Fix: `'http' => ['connect_timeout' => 5, 'timeout' => 40]` and keep the whole turn inside the job timeout. **Fixed on branch `fix/prf-d3-bedrock-timeout` (@ `6975d80`):** connect 5 s / total 60 s, configurable (`BEDROCK_CONNECT_TIMEOUT`, `BEDROCK_TIMEOUT`), never switched off; a timed-out call is not retried. 4 new tests (one uses the real SDK against a socket that never answers), 182 related tests pass. Still needed for the full picture: PRF-D2 (job timeout above the worst case turn). Needs: review and merge.

**OPS-F1 Laravel 11.** Where: `composer.lock` (`laravel/framework v11.56.1`). Problem: `composer audit --locked` lists 4 framework advisories (critical TokenGuard bypass, high CRLF in email rule, medium signed-URL path confusion, low debug-page XSS) with no 11.x fix. The critical one needs the `token` guard, which this app does not use (guards are session + Sanctum), so it is not exploitable here. Fix: plan the upgrade to 12.x; check whether the signed-URL and email-rule issues touch the email-verification and password-reset flows.

**OPS-F2 Packages.** Problem: `composer audit` also reports `symfony/http-foundation` (header ReDoS), `league/commonmark`, `symfony/mime`. Fix: `composer update` those, and run `composer audit --locked` in CI. Re-check the exact list when fixing (the lead confirmed only the Laravel lines). **Fixed on branch `fix/ops-f2-composer-security` (@ `268b531`):** only `composer.lock` changed: symfony/http-foundation and symfony/mime 7.4.18 to 7.4.22, league/commonmark 2.10.1 to 2.10.4 (plus nette and polyfill helpers). Full backend suite 1880 passed. `composer audit --locked` now lists only `laravel/framework` (5 advisories). CI audit gate not added yet because it would fail on the Laravel lines until OPS-F2b is done. Needs: review and merge.

**BUG-H1 Business hours do not save.** Reported by the owner (staging); reproduced locally, so it is a code bug, not a staging problem. Cause 1: the Business Profile form sends `opening_time` / `closing_time`, but `WorkspaceService::updateWorkspace` only deleted the old metadata copy and never wrote `business_hours`, so every refresh brought the previous hours back. Cause 2: the API returns `12:00 PM` while `<input type="time">` needs `12:00`, so the boxes showed `--:--` next to a correct chip. **Fixed on branch `fix/business-hours-save` (@ `f3b34ca`):** both times are parsed (09:30, 9:30:00, 12:00 PM) and written to every day's `business_hours` row; a day marked closed stays closed; a business with no rows gets 7 open days; both fields required together, real times, must differ; blank leaves hours alone; overnight closing works. Response adds `opening_time_24h` / `closing_time_24h`; the form uses them. 12 backend tests (11 fail on old code), 2 frontend tests (1 fails on old code); suites 1917 / 709 passed. Limit: one pair of times for all open days (no per-day editor yet).

**FEAT-H2 AI only while open.** Requested by the owner. New setting `ai_only_during_open_hours`, default off, switch in Settings > AI Preferences. When on and the business is closed by its saved hours, the bot does not run (no model call) and the customer gets the owner's `fallback_message`, or a short default in the chat language with today's hours; at most once an hour per chat; unknown or invalid hours never block the bot; applies to Kernel and legacy bot and every vertical. **On branch `feat/ai-only-during-open-hours` (@ `f13b9a2`), stacked on `fix/business-hours-save`** (merge BUG-H1 first). 8 backend tests (5 fail without the feature), 1 frontend test; suites 1925 / 710 passed. Note: `fallback_message` was stored before but never used by the bot; this is its first use.

**BOT-C1 Bedrock cost accounting.** Found while checking the owner's pricing question: `ProviderCallPricingService` marked every Bedrock call `unresolved` ("Bedrock pricing is not enabled in Phase 2"), so tokens were recorded but no dollar or rupee cost, which also blocks the margin report and any spend limit (DAT-H1). **Fixed on branch `feat/bedrock-cost-pricing` (@ `9e2a62c`):** `BedrockProviderCostCalculator` + rate table `ai.bedrock.pricing` (AWS price list: Sonnet 5.5 $2/$10, Haiku 5.5 $0.10/$0.50 with cache read $0.01 / write $0.125 and long-context tier, Nova Lite/Micro), behind `AI_BEDROCK_PRICING_ENABLED` (default off, no behaviour change until switched on), plus `ai:price-bedrock-calls` to price old calls. Unknown models stay unresolved, never guessed. The runtime spend gate always authorizes, so pricing cannot block the bot. 10 tests, suite 2015 passed. To use: set the flag in the environment, restart workers, then run the backfill. Model comparison that motivated this: see change log entry of 2026-10-30.

**BOT-C2 Prompt caching.** Measured on Haiku 5.5 (134-scenario harness, ordering + consent + restaurant suites, 56 scenarios): with `AI_BEDROCK_PROMPT_CACHING=true` the cost fell from $0.2295 to $0.0823 (64% less) with the same pass count (53/56 both times); about 80% of input tokens were served from the cache. Cache checkpoints go after the tools, the system prompt and the last message (Claude only). Default off. A turn costs about Rs 0.14 instead of Rs 0.40, so 25 turns is about Rs 3.5. Entries last about 5 minutes. To enable: set the flag, restart workers.

**BOT-Q1 Haiku prompt tuning.** From the 134-scenario model comparison (Sonnet 5.5 131, Haiku 5.5 125 at 5% of the cost): Haiku asked "shall I add it?" after the customer had named the item, asked again instead of confirming on "g", opened an English chat with "Ji zaroor", and `milegi`/`aaj` were not Roman Urdu markers (Sonnet shared that one). Fixed with general rules in the ordering guidance and reply-language line plus about 25 Roman Urdu words in `CustomerLanguageResolver`; examples in the prompt were first copied from test scenarios and were replaced by generic ones (commit 890e224). Final run with the Sonnet judge: 127/134 (94.8%), 0 zero-tolerance violations; the 7 failures were caused by the laptop sleeping during the run (one call took 3 hours, 10 provider calls failed) and all 7 pass when rerun, so about 134/134 on one sample. Run-to-run variation is about 2 scenarios. Facts suite: the Haiku judge was noisy (25/32), the Sonnet judge gives 32/32; use the Sonnet judge (default) for comparisons. Not done: held-out scenarios that never take part in tuning.

**BOT-Q2 Per-business efficient model.** Env `AGENT_KERNEL_EFFICIENT_MODEL` (default empty = nobody switched) plus the existing superadmin feature override `ai_efficient_model` per business (`POST /superadmin/businesses/{id}/features`). Managed (Bedrock) Kernel only; BYOK and everyone else keep `AGENT_KERNEL_MODEL`. 5 tests. **Held-out measurement** (new suite `kernel_heldout`, 14 scenarios in wording no tuning has seen, `26acb53`): Haiku 5.5 with caching 13/14 at $0.0148, Sonnet 5.5 14/14 at $0.236 (16 times the cost). The one Haiku miss, `h05` ("Looks right, go ahead." did not place the order), passed 4 of 5 repeats (Sonnet 3 of 3): an occasional missed confirmation, never a wrong order. Do not tune against `kernel_heldout`; write a new batch after any prompt change.

**Owner decisions of 2026-10-31.** SES-3: no voice for now; a voice note gets a reply the owner writes in Settings > AI Preferences ("Voice Note Reply"), default text otherwise; done on `feat/voice-note-fallback` @ `d9e8756` (2 backend tests, 1 frontend test); voice later with another model, Haiku cannot hear audio. SES-4: all restaurants use Haiku only; no other model or API system; wherever BYOK/Gemini/model choice exists in admin or owner screens it is to be removed properly. **Inventory (nothing removed yet):** backend routes `superadmin/ai/{models,models/discover,models/{model}/default,managed-credential,...}` and `businesses/{business}/ai/{provider,credential,credential/test}`, owner routes `ai/{provider,models,credential}`; `AiBillingController`, `BusinessAiCredential*`, `ManagedGeminiCredentialService`, `GeminiLlmClient`, `GeminiEmbeddingClient`, `ModeAware*Client`, `GeminiProviderCallRecorder`, `GeminiProviderCostCalculator`, Gemini catalog/pricing sync commands, `AiModel`, `BusinessAiSetting.provider_mode`; frontend `features/superadmin/ai/*` (model catalog, business usage API panel, diagnostics), `features/settings/api/aiUsageApi.ts`, finance cost views. Gemini is also used for embeddings and the transitional voice model, and the billing/metering code is shared with the managed path, so removal is staged: (1) lock every business to managed/Haiku and hide the screens, (2) remove dead endpoints and code after a quiet period; no data or tables are dropped. DAT-H1 (rupee hard stop): owner agreed it is not needed now, daily turns are enough. OPS-F2b Laravel 12: yes if nothing breaks, after launch blockers. OPS-F4b non-root container: later.

**Launch work of 2026-10-31 (owner: only what is required to launch).** SES-2: `agent.rollout.mode` (`AGENT_ROLLOUT_MODE` off|opt_in|all, default off) plus per-business `ai_kernel` override; works in production; a conversation is assigned on its first message when the old bot has nothing in progress and stays with the kernel; 7 tests. BOT-E4: reactions and stickers ignored, a shared location becomes text with a maps link, unreadable types get one polite note and no flag; 4 tests. SES-5: new fixture `restaurant_large` (163 items, 18 categories, 8 deals), suite `kernel_largemenu` (14 scenarios) and tool tests; the live run found two real gaps (Roman Urdu words such as `mil`/`jaye` not detected so the reply came in English, and the long-menu category summary was always English), both fixed; after that Haiku 14/14 and Sonnet 14/14 (the language markers were added after seeing that failure, so that one scenario is no longer held out). SES-8: `ai:eval --min-pass-rate` exits with an error below the minimum, on a blocked model or on a zero-tolerance violation. SES-7 (minimal): `bot:health` command and `GET /superadmin/bot-health` (turns, failure rate, stuck runs, delay, throttling, flagged chats, notices); no alerting service yet. Haiku 5.5 is now the default `AGENT_KERNEL_MODEL` (68dcb25). Steps for the owner and for the rollout: `docs/LAUNCH_CHECKLIST.md`. Still not done and not required for launch: real-restaurant menu from the owner, BOT-E6/E8/E9/E10, alert routing for `bot:health`, Haiku-only cleanup.

**PostgreSQL regression check (2026-10-31, `release/qa-batch-2` @ `a8a65e3`):** the full PostgreSQL suite (`phpunit.pgsql.xml`, 61 tests) shows the same 6 failures as `develop`, all in `PostgresFinancialCycleTest` (old Gemini billing cycle, not touched by these changes), and no new failure; the other 55 pass, including concurrency, knowledge, commercial billing and the new catalog search test. Those 6 failing tests are an open question (stale tests or a real regression in the old Gemini billing path) for after launch.

**UX-A1 Order alerts (reported by the owner during local testing).** Causes: Orders page polling was off without a date filter (no live orders); the alert hook watched the inbox with polling off; an empty list was taken as the baseline so a reload made every order look new and ring; `/sounds/*.mp3` were never shipped so every alert was a robot voice, and an error handler plus a catch could both speak it (the double sound). Fix: `OrderAlertCenter` (AppShell) derives what needs the owner from current server state and shows a bottom-right popup (full width on phones) with Confirm / Reject with reason / View for orders, Verify / Reject for payments, Open chat / Dismiss for chats; it stays until the owner acts, the chime repeats every 15 s and rings at once for each new item, "Silence 2 min" mutes the sound but keeps the popup, and a blocked-sound banner asks for one tap. Chimes are generated with Web Audio (one per kind), never overlap. Orders page refreshes every 5 s (3 s with a date range). 31 new frontend tests, suite 742 passed. Not done: a real push channel (websocket/FCM) so alerts also work with the dashboard closed; no "Hold" action exists in the order model.

**OPS-F2b Laravel 12.** Laravel 11 is end of life: every open advisory (critical TokenGuard bypass, high/low/medium mail, signed URL, debug page XSS) is fixed only in 12.69+ or 13.30+. The critical TokenGuard one does not apply to us (Sanctum is used, see OPS-F1), the rest are low exposure. Decision pending from owner: when to schedule the 11 to 12 upgrade (own branch, full regression, staging soak). After it, add `composer audit --locked` to CI.

**OPS-F3 Frontend deploy.** Where: `.github/workflows/deploy-frontend-aws.yml`. Problem: on push it runs `npm ci` and `npm run build` only, then syncs to S3 and invalidates CloudFront; no tests, no dependency on CI, no concurrency group. Fix: add `npm test` and `tsc`, require CI to pass, add `concurrency`, use an approval environment. **Fixed on branch `fix/ops-f3-frontend-deploy-gate` (@ `53eb117`):** production workflow now runs `npm test` before the build and has a `concurrency` group (no cancel). `tsc` was already part of `npm run build`. Staging unchanged (saves Actions minutes). 3 static tests (2 fail on the old workflow). Not done: GitHub approval environment (owner can add required reviewers under Settings > Environments, then add `environment: production` to the job) and a hard dependency on the CI workflow. Will first run on the next push to `main`.

**BOT-E1 Silent send failures.** Where: `MetaCloudGateway.php:223-260` returns `success=false` on any error; `SendWhatsAppMessage.php:195-216` marks the message `failed` without throwing. Observed live this session: one failure, no retry, no alert. Fix: throw on retryable errors (429, 5xx, timeout) so `$tries/$backoff` apply; on final failure flag the conversation and alert the owner. **Fixed on branch `fix/bot-e1-send-retry` (@ `b309870`):** the Meta gateway marks 429, 5xx and connection failures `retryable`; the send job hands itself back with the existing 2/5/10 s backoff (message stays queued), and the last attempt or a permanent failure marks it failed and sets the chat to `needs_attention` (also for disconnected WhatsApp and disabled transport). A reply that follows a checkout summary waits while the summary is being retried. 12 new tests (7 fail on the old code), 199 related tests pass. Trade-off: after a timeout Meta may rarely have accepted the message, so a retry can duplicate it. Not done: a push/email alert to the owner (only the existing `needs_attention` flag); the log lines still contain phone numbers (BOT-E14, SEC-B3). Needs: review and merge.

**BOT-E2 Retry reruns a turn.** *Partly mitigated by PRF-D2 (a timed-out or failed turn is no longer re-run); the idempotency key for draft changes is still open.* Problem: if a worker dies after a cart change, the retry re-executes the turn on the same inbound; `add_to_order` has no idempotency key, so "2 biryani" can become 4; if all tries fail the AiRun stays `running`. Fix: key draft changes on inbound id + call id; set timeouts (PRF-D2/D3); add `failed()`. Check prod `retry_after`. **Fixed on branch `fix/bot-e2-crash-retry` (@ `7c27034`, stacked on `release/qa-batch-2` because it uses PRF-D2's `failed()`):** reproduced (retry made "2 zinger" into 4 in the cart). The tracker's idea of a key on the model's tool-call id would not work, since those ids differ on every attempt. Instead, before the bot runs, a leftover `running` AiRun for the same message (the conversation lock proves it is a dead attempt) is checked: if the cart or order draft was touched after it started, the turn is not repeated, the customer gets the fallback reply and the chat is flagged `needs_attention`; if nothing changed, the dead run is closed and the message is answered normally. No migration. 4 tests (2 fail on old code), backend suite 1996 passed. Limit: staff continues the chat; the bot does not resume mid-order by itself.

**BOT-E5 Language detection.** Where: `app/Domain/AI/Services/CustomerLanguageResolver.php:218-260`, switch rule in `app/Domain/Agent/ConversationLanguage.php`. Verified by running it: "I want 2 chicken biryani please", "can I order a karahi", "add 2 biryani and a naan" all return `roman_urdu`. Problem: food names (biryani, karahi, naan…) are counted as Roman Urdu markers and ties go to Roman Urdu; the Kernel switches language on any message of 3+ words and stores it. Fix: remove food names and ambiguous words from the markers, add English function words, break ties toward the previous language. **Fixed on branch `fix/bot-e5-language-detection` (@ `50d5acb`):** dish names and English homographs (`main`, `per`, `sir`, `boss`, `ham`) are no longer markers, English markers gain everyday ordering words, clear Roman Urdu words added, a tie keeps the conversation's current language (no context: Roman Urdu as before). Short real-chat markers (`de`, `do`, `da`, `ap`, `ha`, `han`) deliberately stay because existing staging regression tests need them. 25 new tests (11 fail on the old code), 474 related tests pass. Also explains why live scenario `q02` failed (SES-8). Known limit: a one-word English message in an established Roman Urdu chat does not switch (3-word rule, unchanged). Needs: review and merge.

**BOT-E7 AI usage limits.** Problem: one Kernel turn can make up to 7 Sonnet calls plus a classifier call; inbound text length is not capped; there is no per-customer rate limit and no per-business token cap. Fix: per-conversation message rate limit, inbound length cap, per-business daily call/token budget with a graceful notice. Related: DAT-H1. **Fixed on branch `feat/bot-e7-ai-limits` (@ `f6b3c0f`, in `release/qa-batch-2`):** new `agent.limits` config, all checked before any model call: the model reads at most `max_inbound_chars` (2000) of one message and of each history message (stored text untouched); more than `conversation_messages` (20) customer messages in `conversation_window_minutes` (10) give one notice per window and no bot turn (0 = off); `business_daily_turns` (default 0 = off) stops the bot for the day, sends the owner fallback message once an hour per chat and flags the chat. Env: `AGENT_MAX_INBOUND_CHARS`, `AGENT_CONVERSATION_MESSAGES`, `AGENT_CONVERSATION_WINDOW_MINUTES`, `AGENT_BUSINESS_DAILY_TURNS`. 8 tests (6 fail without it), suite 2005 passed. Not done: token-based budget and AI spend hard-stop (DAT-H1, owner decision); the consent classifier call still reads the uncapped text. Found on the way: FEAT-H2 closed-hours notice crashed ("Array to string") when the chat language was recorded by the bot and the owner had no fallback message; fixed in `release/qa-batch-2` @ `2bca879` with a regression test.

### P1

**SEC-A3** `AuthController.php:250`, `AuthService.php:172-193`: only a per-IP throttle protects login (weak because of SEC-A2); superadmin gets a full token with no MFA. Fix: per-email + per-IP failure counter; TOTP for superadmin.
**SEC-A4** `AuthController.php:68-70, 156-157`: signup says "email/phone already registered"; unknown-user login returns before `Hash::check`. Fix: dummy hash check; neutral signup response.
**SEC-A5** `AuthService.php:276-358`: 5 bad reset codes lock a victim out for 15 min; forgot-password has only a per-IP throttle. Fix: per email+IP throttle.
**SEC-B2** `GatewayEventProcessor.php:117-125, 628+`: `sanitizePayload` strips only base64/QR, so message text, phone, push name and the whole Meta object are stored in `whatsapp_gateway_events`; `SensitiveDataRedactor` is not applied; phones logged at `:73-77`. Note: the "payload received" INFO log seen in an old local log no longer exists on `develop` (verified). Fix: whitelist stored fields, mask phones in logs, add retention (DAT-L2).
**SEC-B3** `MetaConnectController.php:72-75,144-147,174-177,290-293`, `MetaCloudGateway.php:238-243,294-310`: full Graph/OAuth responses and signed media URLs logged. Fix: log status and error code only.
**SEC-B4** `GatewayEventProcessor.php:383-447`, `MetaCloudGateway.php:324-333`: no size cap or magic-byte check on inbound media, message id used in a file name, whole audio kept as base64 in `messages.metadata`. Fix: cap, validate, sanitise the id, store by path.
**SEC-B5** `docker/nginx.conf`: no `add_header` (HSTS, nosniff, frame-ancestors), no `limit_req`, `client_max_body_size 20m` everywhere. Check CloudFront/ALB first. Fix: headers, `limit_req` on `/api/v1/auth`, small default body size.
**SEC-B6** `ThrottlePublicOrderTracking.php`: valid-token check only covers `qr_menu`, web orders fall into a shared invalid bucket (30/min per IP); also reads `?tracking_token=`. Fix: include `web`, drop the query fallback.
**SEC-B7** `routes/api.php:43-44,78-79,440+`: `storefront/resolve`, `{slug}/menu`, the Meta webhook and the internal events route have no throttle; no default API limiter. Fix: `throttle:120,1` on public GETs, looser limit on webhooks.
**SEC-B9** The Meta app's `permissions` and `catalog` callbacks go to `https://api.orderpilot.pk/api/webhooks/whatsapp`; no such route exists, so those callbacks return 404. Fix: repoint to the real webhook or remove the subscriptions.
**DAT-H2** `BusinessAiBillingAccountService.php:46,56`: prepaid snapshot reads all history rows into PHP inside the spend lock. Fix: SQL `SUM()` or a running balance.
**DAT-H3** `RestaurantOrderActionService.php:218`, `CommercialOrderBillingReconcileCommand.php`: dispatch failure is only logged; reconcile looks back 72 h and handles 100 rows. Fix: watermark instead of lookback, alert on completed orders with no billing entry older than 1 h.
**DAT-M1** `RestaurantOrderActionService.php:258-274`: cancelling a paid order keeps `payment_status=paid`. Fix: `refund_pending` / `refunded` states.
**DAT-M2** COD stays `pending` after completion; analytics and customer metrics re-derive "paid" separately (`cod` only, not `cash`). Fix: mark paid on completion or centralise one scope.
**DAT-M3** `StorefrontController.php:966`: web order checks only the zone minimum (null for pickup); idempotency key optional. Fix: shared minimum check, required/derived key.
**DAT-L2** Only `whatsapp:prune-gateway-events` exists; messages, `ai_*` logs, receipts, payment proofs grow forever and keep PII. Fix: per-table retention commands.
**PRF-D1** `BedrockLlmClient.php:125,131`: `system` and `toolConfig` sent with no cache point; confirmed cached tokens = 0 in the live evaluation report. Fix: see the caching table; check metering/pricing handle cache read/write tokens.
**PRF-D4** `CatalogSearchService.php:249-289`, `StorefrontController` menu: 8–15 queries per request, no cache, no HTTP caching. Fix: versioned cache + ETag.
**PRF-D5** `browse_catalog` dumps every item with variants and add-ons into the model context; repeated across later calls. Related to SES-5. Fix: compact, paged output.
**PRF-D7** `MessageCreated`, `ConversationUpdated`, `WhatsAppConnectionUpdated` implement `ShouldBroadcast`; no `config/broadcasting.php` in the repo, so each event may queue a job. Check prod `BROADCAST_CONNECTION`. Fix: `ShouldBroadcastNow` / remove, or wire a real broadcaster.
**PRF-D9** `config/cache.php` / `config/queue.php` default to `database`; prod values are secrets. Check, then switch to Redis if needed.
**PRF-D12** `docker/supervisord.conf` starts bare `php-fpm`; default `pm.max_children` is small (5), which polling can exhaust; entrypoint lacks `event:cache`; no gzip. Fix: tune the pool and size the task.
**PRF-D15** `CatalogSearchService.php:37-55`, `AddToCartTool.php:385-397`, `AddDealToCartTool.php:156-158`: `LIKE '%q%'` is case-sensitive on PostgreSQL (SQLite hides this in tests) and unescaped. Fix: `ILIKE` + trigram index, or in-memory search of the cached menu. (Merges DAT-L1.)

**PRF-D15 fixed on branch `fix/catalog-search-case` (@ `17769c5`, in `release/qa-batch-2`):** menu, category, add-on and deal lookups now use `App\Support\CaseInsensitiveLike` (`LOWER(CAST(col AS TEXT)) LIKE`), valid on PostgreSQL JSON columns and case-insensitive everywhere. Tests run SQLite in PostgreSQL's case-sensitive LIKE mode: 3 of 5 fail on the old code (category, add-on and plain item search missed). **Verified on a real PostgreSQL 16 server (disposable test container, 2026-10-31):** plain `LIKE '%biryani%'` misses "Chicken Biryani", the helper and the catalog search find dishes, categories, add-ons and aliases in any case (`tests/PostgresConcurrency/PostgresCatalogSearchTest`). Correction: an earlier note said LIKE on a JSON column is invalid on PostgreSQL; the real server accepts it, only the case sensitivity was a bug.
**OPS-F4** `Dockerfile.aws` has no `USER`; no `.dockerignore`; worker has no `stopTimeout` so 90 s jobs are killed at deploy. In CI the checkout has no `.env`, so a baked-in secret is unlikely; the root user and missing ignore file are the real issues. Fix: `.dockerignore`, `USER www-data`, `stopTimeout` 120. **Part 1 fixed on branch `fix/ops-f4-container-hardening` (@ `53ee480`):** `backend/.dockerignore` (no `.env*`, `.git`, local `vendor`, logs, caches, tests in the image) and worker `stopTimeout` 120 (Fargate maximum). 3 static tests (fail on old files), full suite 1908 passed. **OPS-F4b (non-root) deliberately not done:** nginx and php-fpm workers already run as `www-data`; only supervisor, the entrypoint (`chown`, `artisan` caches, migrations) and the queue worker/scheduler are root. Switching to `USER www-data` touches all of those and cannot be tested here (no Docker), so a mistake would break a production deploy. Do it once Docker is available or as a staging-only trial. Needs: merge; no manual test needed except that the next staging deploy still goes green.
**OPS-F5** Worker and scheduler have no health check; no read-only root filesystem; API is 512 CPU / 1 GB for nginx + FPM. Fix: `pgrep` checks, explicit FPM pool, resize.
**OPS-F6** `frontend/package.json` has no `lint`/`typecheck` scripts; ESLint 9 finds no config (confirmed); `noUnusedLocals` off; many `any`. Also confirm the GitHub default branch matches the CI branch filters (`main`/`develop`).
**OPS-F7** `npm audit` (lock files): frontend 12 issues (6 high), webui 13 (9 high); `xlsx` has no fix and parses user files in the browser. Fix: replace `xlsx` (e.g. `exceljs`/`papaparse`), `npm audit fix`, bump `zod`.
**OPS-F8** `deploy-backend-aws.yml` "Debug GitHub OIDC claims" step prints decoded claims; account ID and bucket IDs hard-coded; `id-token: write` at workflow level; `actions/checkout@v7` in `deploy-webui-staging.yml` needs confirming. Fix: remove debug step, narrow permissions, pin actions.
**OPS-F9** Estimated split of the ~20 min: validation (full test suite + frontend builds) 3–5, uncached image build 5–8, three ECS services deployed one after another 3–4 each. Not measured; check step timings of a real run. Fix: see the caching table.
**BOT-E3** `GatewayEventProcessor.php:136,500`: `ProcessConversationMessage::dispatch` inside `DB::transaction`, `after_commit=false`, so the worker can run before the message exists and exit silently. Fix: `afterCommit()`.
**BOT-E4** `MetaWebhookController.php:208-228`, `AgentKernelConversationHandler.php:158-160`: reaction/sticker/location/contacts get the "unsupported" notice and `needs_attention`. Fix: ignore reactions and stickers silently; pass location details as text.
**BOT-E6** `ensureActiveSession` is only called by the old engine; the Kernel keeps the draft cart and last 12 messages forever. Fix: expire idle sessions and drafts in the Kernel path.
**BOT-E8** `PaymentReceiptIntake.php:54-62`: when an order awaits payment, any inbound image/document is treated as the receipt and the caption never reaches the model. Fix: use the caption, confirm with the customer when unclear.
**BOT-E9** `MetaWebhookController.php:233-266`: `downloadMedia` runs inside the webhook request with no size limit; `audio_base64` stored on the message row. Fix: queue the download, store paths.
**BOT-E10** `ContextBuilder.php:131-136`: replies that failed or were suppressed are still in the model's history; the failure notice does not reflect that the cart changed; staff follow-up reason is not stored on the conversation. Fix: filter to delivered, store the reason.
**BOT-E16** No tests found for: `gateway_send_failed`, lock timeout, `unsupported_modality`, language tie-break, retry of a Kernel turn, idle expiry, dispatch before commit, non-text webhook types, image with caption. Add them alongside the fixes above.
**SES-6** No load or quota test. Fix: replay N concurrent conversations on staging; read Bedrock quota for the Sonnet inference profile.
**SES-7** No alerting on Kernel failures. Fix: CloudWatch metric filters / dashboard for provider errors, `needs_attention` count, send failures, p95 turn time.
**SES-8** Fix: define pass thresholds and run all live suites (`kernel`, `kernel_consent`, `kernel_facts`, `kernel_menu`, `kernel_ordering`, `kernel_quality`, `kernel_restaurant`) before each rollout step. Known: `q02` fails because of BOT-E5, not the bot.
**SES-15** Logos are stored with `storeAs(…, 'public')` (local disk) and the image has no `storage:link`, so uploaded logos are either not served or lost on every deploy and not shared between API tasks. Check: upload a logo on staging and open its URL. Fix: use the durable disk (S3) like receipts.

### P2

**SEC-A6** `AuthController.php:230,308`, `AuthService.php:185,213`: token also in the JSON body; all tokens `['*']`; cookie is `SameSite=Lax` only. Fix: stop returning it, scope abilities, rotate.
**SEC-A7** `EnsureBusinessMember.php`, `SuperAdminController.php` (impersonate, purge): no audit record seen (not fully read). Fix: audit log + re-auth for purge.
**SEC-A8** `config/cors.php`: `^https?://(?:[a-z0-9-]+\.)?orderpilot\.pk$` with credentials. Fix: explicit https hosts.
**SEC-A9** `BelongsToBusiness.php:25-29`, `KnowledgeController.php:141-283`: scope adds no filter when no tenant is set; null business id skips the check. Fix: fail closed outside console.
**SEC-A10** `Api/Internal/WhatsAppEventWebhookController.php:20-27`: single shared secret, public ingress, no throttle. Fix: network restriction + HMAC with timestamp.
**SEC-A11** `Support/TableToken.php`: static HMAC token valid until rotated; accepted by design? Decide.
**SEC-A2** `bootstrap/app.php:15` `trustProxies(at: '*')`. Checked in `vendor/.../TrustProxies.php`: in this Laravel version `'*'` trusts only the calling IP (the immediate peer), not every proxy. Behind one ALB the client IP is the address the ALB appended, so `X-Forwarded-For` spoofing does not work. It would work only if the API is reachable directly (not through the ALB), and a second hop (for example CloudFront in front of the ALB) would make all users share one IP. Check: the ECS service security group allows only the ALB, and the topology has exactly one proxy hop. No code change needed unless that check fails.
**SEC-B8** `MetaWebhookController.php`: `$msg['id']`, `$echo['id']`, `$statusUpdate['id']` used unchecked; a signed but malformed payload returns 500. Fix: null guards, respond 200 fast.
**SEC-B11** `bootstrap/app.php:19-21`: `SetTokenFromCookie` prepended globally. Fix: apply to auth groups only (pairs with SEC-A1).
**SEC-B12** `MetaCloudGateway.php:~315`: bearer token sent to the download URL from the Graph response. Fix: host allowlist (`*.fbcdn.net`, `lookaside.fbsbx.com`).
**DAT-M4** `CommercialStatementService.php:277`: `count()+1` numbering; check for a lock/retry around `:55`.
**DAT-M5** `RestaurantOrderService.php:72,373,657`, `StorefrontController`: all order creation locks the `Business` row; first sequence reads all numbers. Fix: lock only `RestaurantOrderSequence`.
**DAT-M6** `CustomerMetricsService.php`: loads all of a customer's orders on each status change inside the order transaction. Fix: SQL aggregates or an after-commit job.
**PRF-D6** `BusinessInfoTool.php:50`, `SearchKnowledgeTool.php`, `NativeChatbotEngine.php:60`: 3–6 extra queries per tool call for near-static data. Fix: versioned cache; compute "open now" from cached hours.
**PRF-D8** One `queue:work` for everything. Fix: `ai`, `sends`, `bulk` queues and scaling (check live `desiredCount`).
**PRF-D10** `AnalyticsController.php`, `RestaurantDashboard.tsx:175`: 10–20 queries every 15 s per tab. Fix: 30–60 s cache, SQL durations, 60 s poll.
**PRF-D11** KDS/Kitchen 3 s, table requests 5 s, inbox 4–10 s, super admin 5–10 s ×8 queries. About 10–30 requests/min per tab. Fix: back off, conditional GETs, broadcasting later. (Merges OPS-F12.)
**PRF-D13** `env('META_SYSTEM_USER_TOKEN')` etc. in `MetaCloudGateway`, `MetaWebhookController`, `MetaConnectController`, mail and auth services. With `config:cache` (the entrypoint runs it) `.env`-file values are not read; it works on ECS because secrets are real environment variables (assuming php-fpm keeps them: the official image sets `clear_env = no`; confirm on staging). Fix: move to `config('services.*')`.
**PRF-D14** JSON-path predicates (`metadata->source_message_id`) cannot use a plain index. Fix: real indexed column or GIN index; confirm with `EXPLAIN` on staging.
**PRF-D16** `VectorSearchService.php:61,108`: one embedding call per question. Fix: day-long cache keyed by model + normalised query.
**OPS-F11** `frontend/src/api/http.ts:160` reads a legacy `orderpilot_token`; signup returns `token` (`auth.api.ts:112`). Fix: remove both.
**BOT-E11** One job and one reply per inbound message; no debounce. Fix: 2–3 s debounce or skip superseded jobs.
**BOT-E12** Per-call caps only; carts can grow across calls. Fix: cap total lines and quantity.
**BOT-E13** Business description uncapped in the system prompt; menu tool results not labelled as data; consent wrapper `<<<…>>>` can be broken by `>>>`. Fix: cap, label, escape.
**BOT-E14** Phones and provider bodies in logs. Fix: mask and trim.
**BOT-E15** `ConversationLanguage.php:248`, `PaymentReceiptIntake.php`: `array_merge($conversation->metadata, …)->save()` from a copy loaded at job start. Fix: targeted JSON update.
**SES-9** Meta added 9 fields on top of `messages`: `account_alerts`, `account_review_update`, `account_update`, `calls`, `message_template_quality_update`, `message_template_status_update`, `phone_number_name_update`, `phone_number_quality_update`, `security`. Fix: turn them off in the Meta dashboard if not needed.
**SES-10** Add a fields comparison (warning) to `scripts/local-dev/verify-staging.ps1`.
**SES-11** Local-only tooling: `local:whatsapp-test-tenant`, `local:bedrock-check`, `local-dev.ps1`, `verify-staging.ps1`, the local recipient guard, runbook. Needs review and merge (the guard only acts when `APP_ENV=local`).
**SES-12** Cosmetic: wording of the token line in the report.
**SES-13** Run `git worktree remove` (never delete the folders by hand) for obsolete worktrees; `payments`/`menu` have a `vendor` junction into another checkout.
**SES-14** Delete `backend/storage/local-dev/local-dev.sqlite` in the local-dev worktree after testing (contains three real senders' messages).
**SES-16** `MetaCloudGateway::disconnect()` calls Meta to unsubscribe the WABA and revoke the token. Never press Disconnect in a local dashboard that holds real credentials.
**SES-17** Business Manager shows no assets assigned to the system user; API access works through the app. Assign the WABA to the system user for cleaner permissions.

## Audit notes (what was downgraded, rejected or left unchecked, and why)

- **Downgraded:** SEC-A2 (P0 to P2: this Laravel version trusts only the calling proxy for `'*'`, verified in the vendor code); OPS-F1 (advisory is "critical" but the vulnerable `token` guard is unused here); OPS-F4 (CI checkout has no `.env`, so a baked-in secret is unlikely); PRF-D13 (works on ECS because secrets are real environment variables); SEC-B1 (code defect confirmed, exposure depends on `/storage` being served).
- **Rejected:** "stored XSS through SVG logo" (Laravel's `image` rule rejects SVG); the OPS audit's remark about a `master` branch (that was a different repository; CI filters are `main`/`develop`, confirm the GitHub default branch under OPS-F6); the "payload received" INFO log (exists only in an old log, absent from `develop`).
- **Not checked by any auditor:** live AWS settings (ALB, WAF, CloudFront, IAM, secrets, ECS counts), real query plans, load behaviour, `SuperAdminController` in depth (about 2,000 lines), `StorefrontController` table-session logic, the Node WhatsApp gateway service, the legacy bot's voice path, cart concurrency on dashboard/storefront paths, `NativeKnowledgeIndexer` website fetching (possible SSRF), and webui/frontend CloudFront headers. Add these as new rows when someone looks.

## Change log

| Date | Change |
|---|---|
| 2026-10-29 | Tracker created from six audits (91 items: 18 P0, 40 P1, 33 P2). SES-1 and SES-11 already on branches; SES-3, SES-4 and DAT-H1 waiting for decisions. |
| 2026-10-29 | SEC-A1 fixed on branch `fix/sec-a1-cookie-token-expiry` @ `f86d44f` (cookie token expiry enforced, logout revokes). |
| 2026-10-29 | SEC-A2 re-scoped from P0 to P2 after reading the framework code: the claim was wrong; only a "reachable without the ALB" check remains. No code change. |
| 2026-10-29 | PRF-D3 fixed on branch `fix/prf-d3-bedrock-timeout` @ `6975d80` (Bedrock connect/total timeouts). |
| 2026-10-29 | PRF-D2 fixed on branch `fix/prf-d2-queue-timing` @ `4536152` (bot job timeout/failOnTimeout/failed(), retry_after 180, lock outlives job). BOT-E2 partly mitigated. |
| 2026-10-29 | BOT-E1 fixed on branch `fix/bot-e1-send-retry` @ `b309870` (send retries with backoff, final failures flag the chat). |
| 2026-10-29 | BOT-E5 fixed on branch `fix/bot-e5-language-detection` @ `50d5acb` (English ordering text no longer detected as Roman Urdu). |
| 2026-10-29 | OPS-F2 fixed on branch `fix/ops-f2-composer-security` @ `268b531` (symfony/commonmark lock update). New item OPS-F2b (Laravel 12 upgrade) added as DECISION. |
| 2026-10-29 | PR #53 (OPS-F2) and #54 (BOT-E5) merged to develop by the owner. |
| 2026-10-29 | OPS-F5 added: Actions minutes at 90%. Branch `ci/save-actions-minutes` @ `0363009` (cancel older runs, skip docs-only, no second CI run on develop push). Not changed yet: `deploy-staging.yml` validation job repeats all tests (owner decision). Remaining 5 fixes (SES-1, SEC-A1, PRF-D3, PRF-D2, BOT-E1) combined in `integration/qa-batch-1` @ `d1461ff`, full suite 1947 passed, so one PR costs one CI + one deploy. |
| 2026-10-29 | SEC-B1 re-rated P0 to P2 (Laravel already blocks PHP names) and fixed on branch `fix/sec-b1-upload-extension` @ `3af2c1f`. |
| 2026-10-29 | OPS-F4 part 1 fixed on branch `fix/ops-f4-container-hardening` @ `53ee480` (.dockerignore, worker stopTimeout 120). OPS-F4b (non-root) added as DECISION. |
| 2026-10-29 | BUG-H1 (business hours do not save) fixed on `fix/business-hours-save` @ `f3b34ca`; FEAT-H2 (AI only while open, default off) on `feat/ai-only-during-open-hours` @ `f13b9a2`, stacked on BUG-H1. |
| 2026-10-29 | `docs/PR_MERGE_ORDER.md` added: 2 PRs only (`ci/save-actions-minutes`, then `release/qa-batch-2` @ `718c7f7`, all fixes combined, backend 1989 / frontend 710 passed). |
| 2026-10-29 | OPS-F3 fixed on branch `fix/ops-f3-frontend-deploy-gate` @ `53eb117` (production frontend deploy runs tests, concurrency group). Owner allowed Claude to merge PR 1 and PR 2 after 2026-11-01. |
| 2026-10-29 | BOT-E2 fixed on branch `fix/bot-e2-crash-retry` @ `7c27034` (crashed worker no longer repeats a turn that changed the cart); now part of `release/qa-batch-2` @ `7c27034`. |
| 2026-10-29 | Local test branch `test/local-qa-batch-2` @ `38565c4` (local branch + release batch + `local:dashboard-user` / `local:chat`), guide `docs/LOCAL_TEST_QA_BATCH_2.md` on that branch. Backend suite 2010 passed. |
| 2026-10-30 | BOT-E7 (AI usage limits) on `feat/bot-e7-ai-limits` @ `f6b3c0f`; FEAT-H2 closed-notice language bug fixed @ `2bca879`; `release/qa-batch-2` now at `f6b3c0f`. |
| 2026-10-30 | Model comparison (134 live scenarios, 7 suites): Sonnet 5.5 131 pass, Haiku 5.5 125 (5% of the cost), gpt-oss-120b 111 (2 zero-tolerance violations), Nova Lite 65, Qwen3 32B 53; report in `backend/storage/app/ai-evaluation/qa-model-comparison` (local only). BOT-C1 (Bedrock pricing) added on `feat/bedrock-cost-pricing` @ `9e2a62c`. |
| 2026-10-30 | BOT-C2 prompt caching measured (-64% cost, same pass rate) and added to `release/qa-batch-2` @ `7e380ff`. |
| 2026-10-31 | BOT-Q1 Haiku prompt tuning in `release/qa-batch-2` @ `890e224`; Haiku 5.5 final 127/134 raw, 134/134 after rerunning 7 sleep-affected scenarios. |
| 2026-10-31 | BOT-Q2 per-business efficient model in `release/qa-batch-2`; held-out suite added; Haiku 13/14 vs Sonnet 14/14 on it. |
| 2026-10-31 | PRF-D15 case-insensitive catalog search fixed on `fix/catalog-search-case` @ `17769c5`; in `release/qa-batch-2`. |
| 2026-10-31 | Owner decisions: SES-3 voice fallback (built, `d9e8756`), SES-4 Haiku only (removal inventory written, work OPEN), DAT-H1 not now, OPS-F2b after launch blockers, OPS-F4b later. |
| 2026-10-31 | Launch work: SES-2 rollout mode, BOT-E4 non-text messages, SES-5 large-menu fixture and fixes, SES-7 `bot:health`, SES-8 release gate, Haiku default; `release/qa-batch-2` @ `68dcb25`; `docs/LAUNCH_CHECKLIST.md`. |
| 2026-10-31 | PostgreSQL 16 check on the disposable test container: no new failures vs develop; PRF-D15 verified on real PostgreSQL. `release/qa-batch-2` @ `a8a65e3`. |
| 2026-11-01 | UX-A1 order alert popup and live orders in `release/qa-batch-2` @ `775ff2d`. |
| 2026-11-02 | Staging deployed from develop (`be0112d`, then `d29745f`); verify-staging all PASS; first live kernel order on staging works with Haiku. Found: BIL-T1, BOT-F1, BOT-F2; IAM role needed Haiku (done in AWS by owner). |
| 2026-11-03 | BIL-T1 fixed in develop (`isAiEnabled()` now checks the trial); staging cost measured: 43 messages = $0.0197 (about 0.13 PKR each). Opening-hours setting verified working (tester error). PKR cost column is 0 in staging (check before production). |
| 2026-11-03 | Staging FX rate recorded (1 USD = 276 PKR, 2026-10-01 to 2026-12-01); pkr cost now fills in (43+ messages = about 6 PKR). 104 older calls (before 1 Oct) stay unresolved_fx, test data only. Added OPS-FX1. |
| 2026-11-03 | DAT-H3 in develop: reconcile recovers all completed orders without a billing entry (90 day window, oldest first, every 15 min) and fails loudly on any still unbilled after 60 min. Retention for messages decided: 90 days (for SEC-B2). |
| 2026-11-03 | SEC-B2 in develop (`7aca307`): audit events and logs no longer hold customer text, names, raw objects or full phones; 90 day message retention (scrub, rows kept). After deploy run once: `php artisan whatsapp:scrub-gateway-events`. Still open under DAT-L2: AI logs (prompts/replies), receipts and payment proofs have no retention yet. |
| 2026-11-03 | DAT-H2 in develop: AI balance snapshot uses SQL SUM plus an index; same queries for 3 or 300 calls; checked on SQLite and PostgreSQL. |
| 2026-11-03 | PRF-D4 on branch `fix/prf-d4-menu-cache` (menu cache, version token per business). To save Actions minutes, fixes now stay on branches and go to develop in one batch. |
| 2026-11-03 | OPS-F9 on branch `fix/ops-f9-deploy-speed` (backend deploy: no frontend/webui build, composer cache, docker layer cache, one ECS wait). The same changes are still to be copied to the production workflow before launch. |
| 2026-11-03 | SEC-B7 and SEC-B5 on branch `fix/sec-b7-b5-throttles`. Done: limits on public menu, Meta webhook and the internal route; API-wide ceiling; nginx headers, version hidden, timeouts. Not done on purpose: nginx limit_req (it would count the load balancer as one client until SEC-B10 is solved) and a smaller nginx body limit (several routes need 20 MB uploads; Laravel validates each upload). Added SEC-B10. |
| 2026-11-03 | SEC-B10 on branch `fix/sec-b10-trusted-proxies`. DNS export confirms api and staging-api are CNAMEs to the ALB with the Cloudflare proxy off, so the real client address is the last entry of X-Forwarded-For. |
| 2026-11-03 | Batch 3 pushed to develop in one push (`release/qa-batch-3`): PRF-D4, OPS-F9, SEC-B7, SEC-B5, SEC-B10; 2110 backend tests pass. BOT-E8 postponed by the owner (owner verifies payments by hand). |
| 2026-11-03 | UX-S1 on branch `fix/signup-and-hours`: owner decisions were no plan cards (free trial only), a short form, a per-day hours editor. Note: Ebad's `codex/monthly-billing-on-develop` also rewrites SignupPage (billing model and monthly plan choice); merging it later needs a manual merge of that page. |
| 2026-11-03 | Batch 4 pushed to develop (`c176380`): UX-S1 signup and weekly hours, BIL-P1 pricing applied at approval (rate 0 during the trial, template rate after). 2126 backend and 760 frontend tests pass. Next: walk the whole billing cycle on staging with the owner. |
| 2026-11-03 | UX-S1 follow-up in develop (`253d3a0`): opening hours removed from sign-up by the owner's choice. New accounts start with a flagged default week (12:00 PM to 12:00 AM) because order creation refuses a restaurant with no hours; Settings tells the owner these are starting hours. The old test that forbade default hours was changed on purpose. Backend deploy now takes about 6 minutes (OPS-F9 worked: 26 min before). |
| 2026-11-03 | BIL-P2 found while testing billing on staging and fixed in develop: a billed pricing version can now be ended (after its last billed order) so supersede works; what was charged stays frozen. |
| 2026-11-03 | BOT-W1 in develop: invalid Meta token is now detected and shown to the owner. Still open: Meta delivery 'failed' statuses (after Meta accepted a message) do not store Meta's reason, because the raw status is removed from audit events; and a way to alert us (not only the owner) when a connection token fails. |
| 2026-11-03 | BOT-L1 in develop: neutral first messages. Greetings and four or more words without any marker are Roman Urdu (if enabled); one or two neutral words stay English; a guess made without evidence is replaced by the first clear message. WhatsApp token for White Meat was reconnected by the owner (BOT-W1). |
| 2026-11-04 | BOT-E6 in develop: owner chose 6 hours (session) and 3 hours (unfinished cart); active orders limited to the last 24 hours. Found on the way: a checkout summary already expired after 15 minutes (AGENT_ORDERING_CONFIRMATION_TTL), so a late yes never confirmed an issued summary; the new window covers carts without a summary. |
| 2026-11-04 | UX-O1 in develop: payment lanes on the board, compact cards, forward arrows, one View menu. Seen only through tests (792 pass); the owner checks the look on staging. |
| 2026-11-04 | UX-D1 in develop: hashed files are kept between deploys (frontend staging and production workflows) and an old tab reloads itself once. Note: the S3 bucket now grows with every deploy; clean assets/ older than a few months by hand now and then. |
| 2026-11-04 | Production launch plan written (docs/PRODUCTION_LAUNCH.md). Step 1 done: production workflow (OPS-P1). Next: IAM, GitHub variables, secret check, Meta app decision, dry run, DB snapshot. Pilot menu: Pizza Max on staging first. |

# Performance baseline (audit of develop @ 49fe704d, 2026-11-26)

Repository-only. Nothing measured. All figures below labelled ESTIMATE are reasoning, not measurements.

## 1. Hot-path analysis
- Orders list: unbounded when no `limit`/`page` is sent (`RestaurantOrderController.php:107-111`), eager loads customer, items, statusEvents (PERF-001). N+1 conversation lookup per order without `conversation_id` (`:712-716`, PERF-002).
- Conversations: paginated, per_page capped at 50 (`ConversationController.php:25-51`); the no-parameter variant is unbounded but the frontend passes parameters.
- Kitchen/KDS: bounded by active statuses; polled every 3 s.
- Storefront menu: menu body cached by `MenuCache` (600 s TTL, version bump on model save). Profile/hours/payments/access decision recomputed per request (PERF-008).
- Table hub: about 8-10 queries per call, polled every 5 s per guest.
- Images: served through PHP via `/api/v1/media/*` (PERF-003).
- Analytics: per-request aggregates (`AnalyticsController.php:310-330, 480-500`), not polled by default.
- Heavy synchronous work: webhook media download (WA-004). Statement PDFs and PAYG notifications are queued; AI calls run in the queue.
- No Horizon or Octane: plain FPM, default 5 children per task. Queue `retry_after` 180 above job timeout 150 (correct).
- Frontend: dashboard lazy-loads routes; storefront is one chunk (PERF-007). Bundle sizes UNVERIFIED (no build output stored). Images: 8 `loading=lazy` occurrences in webui, no explicit dimensions on dish images.
- Static caching: hashed assets immutable; non-hashed dashboard files also 1 year (OPS-011).

## 2. Polling per open client (ESTIMATE, requests per minute)
| Client | Calls | Per minute |
|---|---|---|
| Owner dashboard, any page | OrderAlertCenter orders limit 100 every 5 s and conversations every 5 s (both in background, even hidden tab); popover orders unbounded every 3 s while visible; subscription 5 min | about 44 |
| plus Orders page | orders 5 s (3 s with date filter) | +12 to 20 |
| plus open tables and table requests panels | 5 s x 3 | +36 |
| plus Inbox | conversations 5 s, thread 4 s, others 8 s and 10 s | +40 |
| Kitchen page / KDS tablet | 3 s | 20 each |
| Table guest page | hub 5 s | 12 |
| Storefront first load | menu, resolve, about 1 image request per dish through the API | burst |

Busy owner (Orders, tables, Inbox): about 90-130 per minute. Server `api` limiter is 600/min per token (`AppServiceProvider.php:114-119`).

## 3. Capacity statement (ESTIMATE)
Assumptions: about 100 ms average API time; 5 FPM workers on a 0.5 vCPU task, so about 15-25 rps per task. At about 60 requests/min per open client, one task supports roughly 15-25 concurrent owner dashboards. 100 restaurants with 2 open clients each is about 200 rps, needing 8-13 tasks. The single worker process handles about 4-20 bot turns per minute (3-15 s per turn assumed). Realistic pilot ceiling today: about 10-20 restaurants on 2 API tasks and 3 workers. With the unbounded orders list, per-request cost grows without bound as data accumulates.

## 4. Proposed load-test plan (staging only; do not run on production; after OPS-001 and PERF-001 fixes)
| Test | Endpoints | Ramp | Pass thresholds |
|---|---|---|---|
| A Dashboard polling | `GET /restaurant/orders?limit=100`, `/conversations?per_page=50`, `/restaurant/kitchen/orders`, open-table endpoints | 50 to 200 virtual dashboards over 10 min, about 60 req/min each, tenant with 5,000 orders | p95 < 400 ms, errors < 1%, no 429, FPM busy < 80% |
| B Storefront | `GET /storefront/{slug}/menu`, 40 `media/menu-items/*`, table hub every 5 s | 50 to 300 concurrent guests over 20 slugs | menu p95 < 500 ms, media p95 < 300 ms, 0 x 5xx; probe 429 behind one IP |
| C Webhook and bot | signed `POST whatsapp/meta-webhook` text, voice, image, duplicate ids, two parallel first messages | 5 to 30 msgs/min over 10 businesses, mocked Bedrock 2 / 10 / 60 s | webhook p95 < 1 s, queue wait p95 < 30 s with 3 workers, zero lost messages, no duplicate reply |
| D Provider outage | Bedrock mock throttles/timeouts 10 min | 10 msgs/min | breaker opens, fallback < 5 s, queue recovers < 5 min |
| E Soak | A + B + C | 2 h at 60% peak | memory flat, no worker restarts, no failed-jobs growth |

## 5. Related findings
PERF-001 (P1), PERF-002, PERF-003 (P1), PERF-004, PERF-005, PERF-006, PERF-007, PERF-008, WA-002 (P1), WA-004. Details in `RISK_REGISTER_INTEGRATION_DEVOPS_PERF.md`.

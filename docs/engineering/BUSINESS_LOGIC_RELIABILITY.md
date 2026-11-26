# Business logic reliability (read-only audit)

Scope: roadmap phase 4, plus the race analysis of phase 5. Static review at `49fe704d`; nothing was run. Statuses: IMPLEMENTED, PARTIAL, MISSING, UNVERIFIED.

## 1. State machines as implemented

The class `RestaurantOrderStateMachine` declares a transition table (`:11-19`) and `canTransition()`/`assertCanTransition()`, but nothing calls them (search of `app/`). The
real rules are the guards inside each method of `RestaurantOrderActionService` (BIZ-006). The tables below are what those guards allow.

### 1.1 Order `status`

| From | To | Action (method, line) | Who (`RestaurantRbacService::PERMISSION_ROLE_MAP`) | Extra rules |
|---|---|---|---|---|
| `new`, `pending` | `confirmed` | `confirm` (34) | owner, manager, operator | `assertCanAdvanceStatus`: a manual-online order (JazzCash, Easypaisa, bank transfer) in `awaiting_receipt`/`verification_pending`/`rejected`/`failed` cannot advance |
| `new`, `pending` | `confirmed` (automatic) | `verifyPayment` (375) via `statusAfterPaymentVerification` | owner, manager | after a receipt is verified |
| `confirmed` | `new` | `unconfirm` (71) | owner, manager | reason required; refused once preparing |
| `confirmed` | `preparing` | `startPreparing` (109), also KDS station | owner, manager, operator, kitchen station | payment gate as above |
| `preparing` | `ready` | `markReady` (152), also KDS | same | |
| `ready` | `completed` | `complete` (190) | owner, manager, operator | wallet settlement in the same transaction when the order holds funds |
| `new`, `pending`, `confirmed`, `preparing`, `ready` | `cancelled` | `cancel` (290) | `orders.cancel_unpaid`: owner, manager, operator; `orders.cancel_paid`: owner, manager | reason required; releases the wallet hold once |
| `completed`, `cancelled` | any | none | none | terminal; `cancel` of a completed order throws `TERMINAL_STATE_LOCKED` |

Each action locks the order row, treats "already in the target state" as success (idempotent replay), and rejects any other source state. There is no
`out_for_delivery` / `delivered` / `refunded` order status although the first migration comment lists them; delivery is part of `ready` and `completed`.
The status `rejected` is referenced by wallet and billing code (`WalletOrderLifecycle.php:43`, `BillingModeService.php:133`) but no code sets it. The default in the DB is `pending`; every creation path writes `new`.

Permission checks are skipped when the `$actor` argument is null (`assertPermission`, `:507-516`): system and queue callers pass no actor. The controllers pass the authenticated user. (Authorisation proper is the security auditor's lane.)

### 1.2 Order `payment_status`

`pending` (cash or non-receipt methods) -> `paid` (`settleCash`, or `verifyPayment` for non-manual methods); `awaiting_receipt` -> `verification_pending` (receipt upload, `StorefrontController::submitPaymentReceipt`, locked at `:1112-1113`) -> `paid` (`verifyPayment`, owner/manager) or `rejected` (`rejectPayment`) -> `verification_pending` again on a new receipt. Terminal orders cannot be verified or rejected. `settleCash` is allowed after completion on purpose: a dine-in order is "completed" when served and paid at the end of the visit; only dine-in cash orders qualify and a cancelled order never does. Cash on delivery for delivery orders has no settle step and is considered paid for analytics when the order completes (`CustomerMetricsService`, `AnalyticsController.php:176-190`). The values are free strings (no DB check); `failed` and `verified` appear in guards but no writer sets them.

### 1.3 Wallet objects

| Object | States and transitions | Guard |
|---|---|---|
| `wallet_reservations.status` | `active` -> `settled` (debit) or `released`; terminal | row lock plus Eloquent hook (`WalletReservation.php:42-58`) |
| `wallet_topups.status` | `pending_verification` -> `verified` or `rejected`; `verified` -> `reversed` (`WalletTopUp.php:27-28`) | top-up row lock; verifier must be a SuperAdmin and not the submitter |
| `order_billing_entries.billing_status` | `pending` / `excluded` / `charged`; a pending entry can later be re-evaluated | unique per order |
| `business_billing_modes` | no row (legacy weekly) -> `prepaid_payg`; never back | `assertPrepaid`, `assertLegacyBilling` |

### 1.4 Table sessions and requests

`restaurant_table_sessions`: created `active` (`active_slot = 1`) by the first QR order at a table -> `closed` (`active_slot = NULL`) only by `settleAndClose`. The close is blocked by any
order still `new`/`pending`/`confirmed`/`preparing`, any non-cash or non-dine-in order, any `payment_status` other than `pending`/`paid`, and any open change request on a non-cancelled order (`RestaurantTableSettlementService.php:246-268`).
Guests re-enter with the session token (hash compared with `hash_equals`); a second device without the token gets `TABLE_SESSION_ACTIVE_REQUIRES_RESUME`. There is no expiry and no idle close (BIZ-004).
`restaurant_order_change_requests`: `requested` -> `acknowledged` -> `resolved`, or `rejected`; one open request per order (DB unique). Service requests: `requested` -> `acknowledged` -> `resolved`.

## 2. Write paths: transactions, locks, idempotency and races

Legend for the verdict column: SAFE (refuted after reading locks and constraints), RISK (see finding).

| # | Write path | Transaction | Lock order | Idempotency / replay | Races examined | Verdict |
|---|---|---|---|---|---|---|
| 1 | AI order creation `createFromCart` | one `DB::transaction` (`:80`) | business -> cart -> order insert -> wallet (via resolver: business again) | key re-read under the business lock; unique `(business_id, idempotency_key)`; unique violation handler returns the existing order (`:329-340`); hold replay via `existingHold` | two simultaneous identical requests: second waits on the business lock and returns the first. Parallel orders racing one wallet: wallet lock + availability check; `PostgresWalletConcurrencyTest.php:308`, `PostgresCommissionConcurrencyTest.php:58` | SAFE. Cost: all order creation of one restaurant serialises on the business row for the whole transaction (BIZ-010). |
| 2 | QR order (`placeOrder`) and web order (`placeWebOrder`) | one transaction each | business -> session -> sequence -> order -> wallet | same key logic; supplemental orders of an open visit take the same path | table-session acquire is under the business lock, backed by `restaurant_table_sessions_active_unique` | SAFE. Pricing code is a copy of the AI/manual paths (BIZ-001). |
| 3 | Manual order (`createManualOrder`) | one transaction (`:436`) | business -> customer -> order | key re-read; unique-violation handler | customer `firstOrCreate` under the business lock; never takes a wallet hold | SAFE |
| 4 | Status moves confirm, prepare, ready | one transaction each | order row | already-in-state returns the order | two staff taps; KDS vs dashboard; `PostgresOrderConcurrencyTest.php:134` | SAFE |
| 5 | Complete + commission settle | one transaction | order -> billing entry -> reservation -> wallet | order already `completed` returns; reservation closes; unique debit; queued job is a second idempotent pass | double tap, cancel racing complete (`PostgresWalletConcurrencyTest.php:322, :339`) | SAFE. A prepaid order that cannot be settled cannot complete (FIN-004). |
| 6 | Cancel / release | one transaction | order -> reservation -> wallet | `cancelled` returns; reservation `active` check | duplicate cancels release once (`PostgresWalletConcurrencyTest.php:339`) | SAFE. Funds-held orders that nobody cancels keep the funds (FIN-003). Commission can be avoided by cancelling a served order (FIN-007). |
| 7 | Top-up submit | one transaction; the proof file is written inside it and deleted on failure (`:97`, `:115`) | business -> advisory lock (reference) | unique `(business, idempotency_key)`; same key and different claim refused | the same reference sent by two restaurants: `PostgresWalletConcurrencyTest.php:174` | SAFE. A crash between storing the file and the commit can leave an orphan file in private storage (no DB effect). |
| 8 | Top-up verify / reject / reverse | one transaction | top-up -> wallet | status gate; credit key `wallet_topup:{id}:credit`; unique credit per source | verify vs reverse vs reject at once: `PostgresWalletConcurrencyTest.php:146, :196` | SAFE |
| 9 | Commission refund | one transaction | business -> order -> wallet | audit key unique per restaurant (partial index); one reversal per debit | parallel refunds, same key on two orders, refund vs new orders: `PostgresCommissionConcurrencyTest.php:90, :113, :148` | SAFE |
| 10 | Table settle-and-close | one transaction | business -> session -> orders (FOR UPDATE) -> per-order locks (re-entrant) -> wallet | closed session returns the summary; `settleCash` returns if already paid | double tap, guests ordering during the close (the new order needs the business lock and the session) | SAFE for money. All-or-nothing: one failing order (FIN-004) blocks the whole close. Broadcast and message rows created before a later rollback (DB-007). |
| 11 | Receipt upload / verify / reject | order row lock | order | status gate | verify vs reject, cancel vs verify: `PostgresOrderConcurrencyTest.php:53, :98` | SAFE |
| 12 | Cart pricing and edits (AI cart) | `RestaurantCartService` transactions (`:37`, `:762`) with cart row locks and a `version` counter | cart | version bump | whether two jobs can edit one conversation's cart at once is the WhatsApp/AI auditor's lane (UNVERIFIED here); the cart row lock and version counter cover it at the database level | SAFE as far as read. Cart total is recomputed under lock at order time (`createFromCart:215-217`). |
| 13 | Stock / availability | there is no stock counting; availability is a boolean checked at order time (`createFromCart:271-282`, storefront item lookups `where is_available`) | none | n/a | An item switched off between cart and order is caught by the check under the business lock. | SAFE (no overselling concept exists) |
| 14 | Customer upsert from WhatsApp (`GatewayEventProcessor::handleInboundMessage`) | one transaction per gateway event (`:136`), but read-then-create without a lock | none | event id unique; message dedupe is a read check; `UNIQUE (business_id, phone)` | two simultaneous first messages: the second `Customer::create` raises a unique violation, the event fails and is retried (benign). A customer known only by JID/LID (phone NULL) has no unique key, so duplicates are possible (DB-006). | RISK |
| 15 | Menu edits and cache | model events bump a per-business version token (`InvalidatesMenuCache`); bulk deletes bump explicitly (`MenuService.php:418, :439, :459`); TTL 600 s as safety net | n/a | n/a | the bump happens inside the transaction, before commit (DB-010) | Mostly SAFE |
| 16 | Deal pricing | `menu_deals.price`, `original_price` nullable; `DealListPrice::unit` snapshots the list price into `restaurant_order_items.list_price` at order time; deal components are re-validated at order time (available, same business, variants) | n/a | n/a | commission "before discount" basis uses the snapshot; null snapshot counts the paid line (`EligibleOrderValueCalculator.php:24-45`) | SAFE. Orders created before the 2026-11-26 migration have no snapshot and are therefore charged on the paid line even under "before discount" (documented in the class comment). |
| 17 | Scheduled commands | `schedule:work` in exactly one ECS task; every entry in `routes/console.php` has `withoutOverlapping(n)` and `onOneServer()` | n/a | commands are idempotent (reconcile, prune, scrub) | two schedulers would rely on the shared cache store for `onOneServer`; `CACHE_STORE` comes from a secret (UNVERIFIED value) | SAFE as designed |
| 18 | Queue jobs and `afterCommit` | `CommercialOrderBillingJob`, `SendWhatsAppMessage` are dispatched `->afterCommit()` inside the order paths | n/a | the billing job calls `process()`, which returns the existing entry; 5 tries | queue connection `after_commit` is false for all drivers (`config/queue.php:58-88`); broadcast events `MessageCreated`/`ConversationUpdated` are not marked after-commit and are fired inside transactions (`RestaurantOrderActionService.php:587-588`) | RISK (DB-007) |

Deadlock analysis: the only multi-lock sequences are the ones in the Lock order column, all in the same direction (business, session, order, billing entry, reservation, wallet). Top-up flows take
top-up then wallet and never touch an order. I found no reverse order. `CustomerMetricsService::recalculate` updates the `customers` row inside order transactions; no path locks a customer before an order.

## 3. Business rules reviewed

| Area | Finding | Status |
|---|---|---|
| Order numbering | `OP-0001` style, per business, from `restaurant_order_sequences` under the business lock; unique constraint backstop. Existing numbers are respected when the sequence is first created. | IMPLEMENTED |
| Catalogue and variants | Storefront and AI paths treat `price_override > 0` as the base price; the manual path uses `price_override ?? price` (a 0 override would price a variant at 0 only in the manual path). The storefront code also reads `$variant->price_adjustment`, a column that does not exist in any migration, so it is always 0 (dead branch). | PARTIAL (BIZ-001) |
| Add-ons | Duplicate ids refused; every id must belong to the item and be available (`StorefrontController.php:631-653`). Manual path silently ignores unknown add-on ids (`RestaurantOrderService.php:528-538`). | PARTIAL |
| Deals | Components re-validated at order time; price snapshot and `deal_snapshot` stored; `menu_deal_items.menu_item_id` is RESTRICT, so a component cannot be deleted while used (service pre-check `MenuService.php:395-399` gives a friendly error). | IMPLEMENTED |
| Delivery zones / fees | `DeliveryZoneService::quote` is called under the business lock for AI, manual and web paths; a missing or ineligible zone refuses the order. | IMPLEMENTED |
| Opening hours and timezone | Business timezone with fallback `Asia/Karachi`; supports overnight intervals and yesterday's overnight spill; one interval per weekday (unique `(business_id, day_of_week)`), so no split shifts; identical open and close time means open 24 h; `accept_orders_when_closed` override; invalid times yield `is_open = null` which the callers treat as closed. Reports use business-day windows converted to UTC. | IMPLEMENTED (limits in BIZ-007) |
| Customers | Phone normalised to `+92...` for Pakistani numbers only (`PhoneNormalizer`). Non-Pakistani numbers fall back to the raw string in dashboard create/update and are rejected on the storefront. Unique per `(business_id, phone)`. No merge feature, no deletion, no export. | PARTIAL (BIZ-002, BIZ-003) |
| Staff and roles | Roles owner, manager, operator plus platform roles; permission map above; sensitive workspace fields owner-only. Invites: no invite endpoint found in `routes/api.php` (search "invite") - UNVERIFIED how staff are added (signup / SuperAdmin). | UNVERIFIED |
| Notifications | Customer WhatsApp status messages are built inside the order transaction (`notifyCustomerOnStatusChange`); the send is queued `afterCommit`, the `Message` row and broadcast events are not. Failures are caught and logged, never failing the order. | PARTIAL (DB-007) |
| Data retention | `messages:scrub-old` (default 90 days, text and voice replaced by a placeholder, rows kept), `whatsapp:prune-gateway-events`, `whatsapp:prune-billing-events` (400 days). Customer PII, delivery addresses and order history are kept indefinitely; there is no customer erasure or export. | PARTIAL (BIZ-003) |
| Business deletion | `destroyBusiness` archives (soft delete, tokens revoked, restorable). `purgeBusiness` (SuperAdmin) and `business:purge-all` hard-delete (DB-005). | PARTIAL |
| Imports / exports | `menu/bulk-import` runs in one transaction with an idempotency key and an import log (`MenuService.php:537-557`); no row-count cap and no price upper bound (BIZ-008). No export endpoints exist (search of `routes/api.php`). | PARTIAL |

## 4. What could not be established statically

- Behaviour under real concurrency on PostgreSQL beyond what the supplied suites show (the suites passed except the listed failures; of those, `SuperAdminRestaurantWalletTest` and `CommercialAdminReceivablesAndOverviewTest` touch wallet/admin read models, and `CommercialAccountRestrictionTest ...deterministic_checkout...` touches order intake. I did not investigate them and cannot say they are unrelated to money correctness; none is an order-state, wallet-ledger or table-settlement test).
- Whether production runs the rollout flags (`COMMERCIAL_PREPAID_BILLING_ENABLED`, `COMMERCIAL_ACCESS_LIFECYCLE_MODE`, `COMMERCIAL_ACCESS_GRACE_HOURS`, `COMMERCIAL_PAYG_COMMISSION_V2`) in the intended state (FIN-001).
- The value of `CACHE_STORE`, `QUEUE_CONNECTION` and the queue worker concurrency in production (secrets).
- How staff accounts are invited or created.
- Whether anything force-closes a table session without settling it.

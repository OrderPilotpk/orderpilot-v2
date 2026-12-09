# Phase 3 workstreams and shared seams

Source of truth: `docs/superpowers/specs/2026-12-09-monthly-billing-design.md` §8-§10, §13-§17, §21, §25 and `docs/billing/BILLING_POLICY_CONTRACT_V1.md` §17.
Schema (already committed): migrations `2026_12_11_000001/2` (subscriptions, periods, invoices, payments, exceptions, refunds, transitions, grants, DB guards) and models in `app/Models`.
Do not edit the two migrations; if a column is missing, add a NEW migration with a later timestamp and an exact `down()`.

## Ownership (each workstream lives in its own namespace/files; do not edit another stream's files)
| Stream | Owns | Namespace / paths |
|---|---|---|
| W1 Lifecycle and entitlements | state derivation, calendar arithmetic, `SubscriptionPeriodWriter` implementation, subscription creation/cancel/complimentary/scheduled change, real `PlanEntitlementSource`, resolver monthly branch (spec §10.1), grants, access policy for expiry, jobs `subscriptions:reconcile`, owner subscription read endpoint | `Subscriptions\{SubscriptionCoverage,SubscriptionService,SubscriptionState,PeriodWriter,SubscriptionPlanEntitlementSource}`, `Entitlements\*` (resolver only), `BusinessAccessPolicy` |
| W2 Invoices | issuance (initial, renewal, reactivation), numbering, snapshots, one-open-invoice, `subscriptions:issue-invoices`, void, PDFs (invoice + receipt), document endpoints | `Subscriptions\Invoices\*` |
| W3 Payments | submission, proof storage, consent, verify/reject/reverse, exceptions, refunds, cross-path reference protection incl. the symmetric check in `WalletTopUpService`, payment endpoints (owner + SuperAdmin) | `Subscriptions\Payments\*` |
| W4 Notifications | listener recording `SubscriptionLifecycleEvent` into the existing `commercial_notification_events` outbox, due reminders, dedupe and stale-event guards, delivery OFF | `Subscriptions\Notifications\*` |

## Shared seams (already committed; implement against them)
- `SubscriptionPeriodWriter` (interface): W3 calls `activateForPayment` / `voidForPayment` inside its verification/reversal transaction. W1 implements and binds it in `AppServiceProvider`. W3 tests with a test double until W1 is merged.
- `SubscriptionLifecycleEvent`: raised after commit by W1/W2/W3 services; only W4 listens.
- `PlanEntitlementSource` (existing, Phase 2): W1 replaces the `NullPlanEntitlementSource` binding with the subscription-backed class.

## Rules every stream follows
1. **Lock order** (spec §17): business row -> advisory reference lock (`ReferenceClaimLock`) -> subscription row -> invoice row -> payment row. Never take them in another order. `lockForUpdate` is a no-op on SQLite: concurrency is proven on PostgreSQL.
2. **Money** is integer minor units (PKR). No floats. No tax fields and no tax-compliance wording anywhere (invoices and receipts say "Invoice" / "Payment receipt" only).
3. **Time**: store UTC; derive state from coverage periods and the clock at read time, never from a status column or whether a job ran. Half-open intervals `[starts_at, ends_at)`. Tests at t-1s, t, t+1s.
4. **Rollout controls stay OFF**: `config('commercial_billing.monthly.servicing_enabled')` gates every job and every owner/SuperAdmin mutation of subscription money state (409 `SUBSCRIPTION_SERVICING_DISABLED` when off; reads still work). `notices_mode` gates notification delivery (`off` = nothing recorded as deliverable; `observe` = recorded only; delivery stays disabled until copy is approved). No endpoint makes a restaurant monthly or creates a subscription from the UI (Phase 4); services and tests may create subscriptions for restaurants whose model history already says monthly (`tests/Feature/MonthlyPhase1/MonthlyFixtures`).
5. **Existing PAYG/legacy behaviour must not change.** Anything touching shared code (resolver, access policy, `WalletTopUpService`, `isAiEnabled`) gets explicit PAYG/legacy-unchanged tests.
6. Reuse existing infrastructure: receiving accounts (`CommercialReceivingAccountService`), proof storage pattern (`CommercialPaymentProofStorageService`), `ReferenceClaimLock`, `CommercialAuditService` (business-scoped, immutable), `CommercialPlatformPolicyAuditService`, `commercial_notification_events` outbox.
7. Errors use `ApiResponse::error(code, message, status, details)`; success `{data}`. Stable codes from the spec (`SUBSCRIPTION_PAYMENT_ALREADY_PENDING`, `SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH`, `SUBSCRIPTION_TERMS_CHANGED`, `SUBSCRIPTION_PAYMENT_INVALID_TRANSITION`, ...).
8. Tenant isolation and roles: owner/manager routes under `/api/v1/billing/subscription*` (tenant + member + `role:owner,manager`; POST = owner only); SuperAdmin routes under `/api/v1/superadmin/subscription-billing/*` (EnsureSuperAdmin + 2FA). A restaurant can never read or pay another restaurant's invoice.
9. Tests: SQLite feature tests under `backend/tests/Feature/MonthlyPhase3/<Stream>/`; PostgreSQL concurrency tests under `backend/tests/PostgresConcurrency/PostgresMonthly*Test.php` (NAMED `PostgresMonthly...` so they run after `PostgresBillingMigrationRollbackTest`: the append-only history cannot be cleaned and the shared PG database is not refreshed). Use `bash scripts/disposable-pg-test.sh phpunit.pgsql.xml --filter X`.
10. Setup in a fresh worktree: copy `backend/.env.example` to `backend/.env`, run `php artisan key:generate`, copy `vendor` from `D:/Orderpilot-dashboard/orderpilot-new/.claude/worktrees/monthly-billing-phase-1/backend/vendor` and `composer dump-autoload`. Commit messages end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`. Never push, open PRs, merge or touch other worktrees.

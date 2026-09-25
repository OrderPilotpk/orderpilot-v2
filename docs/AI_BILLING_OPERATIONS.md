# AI Billing Operations

OrderPilot uses Laravel 11 scheduling from `backend/routes/console.php`. The effective schedule timezone is `APP_TIMEZONE`, which defaults to `UTC` in `backend/config/app.php`.

## Automated scheduler work

| Command | Cadence | Safety rule |
| --- | --- | --- |
| `ai:financialize-provider-calls` | Every 5 minutes | Reconciles only finalized, USD-costed calls in pending/unresolved financial states. Prepared/incomplete calls remain excluded. |
| `ai:release-stale-reservations` | Every 5 minutes | Expires only active past-TTL reservations not linked to prepared/incomplete provider attempts. |
| `ai:generate-billing-statements` | Daily at 01:00 | Generates or refreshes drafts only. The schedule never passes `--finalize`. |

Each scheduled command uses `withoutOverlapping()` and `onOneServer()`. Production must use the configured shared Redis cache/lock store; local database cache is suitable only for local development, not multi-instance coordination.

## Intentionally manual or deployment-time work

| Command | Policy |
| --- | --- |
| `ai:sync-pricing-catalog` | Deployment step after code/catalog changes; it reads checked-in catalog data and makes no external pricing request. |
| `ai:pricing-readiness` | Manual diagnostic before enabling/after catalog changes. |
| `fx:record-rate` | Manual authorized operation only; no automatic FX ingestion or invented rate. |
| `ai:list-incomplete-provider-calls` | Manual reconciliation visibility only; never auto-releases or fabricates provider usage. |
| `ai:billing-readiness` | Manual configuration diagnostic; never auto-configures a business. |

## Production process requirement

Run exactly one scheduler service with:

```bash
php artisan schedule:work
```

The existing AWS MVP deployment design also requires a separate queue worker:

```bash
php artisan queue:work redis --sleep=1 --tries=3 --timeout=90 --memory=256
```

The scheduled billing commands run synchronously and do not dispatch queue jobs. Queue workers remain required for normal conversation processing.

Verify registration with `php artisan schedule:list` after deployment.

## Deployment checklist

1. Run additive migrations through a single controlled migration task.
2. Run `php artisan ai:sync-pricing-catalog` after approved catalog code changes.
3. Confirm the managed Gemini credential is configured in backend runtime secrets.
4. Record a valid authorized FX snapshot with `fx:record-rate`.
5. Run `ai:pricing-readiness` and `ai:billing-readiness` and resolve failures explicitly.
6. Confirm the scheduler and queue worker are running against shared Redis locks.

Statement finalization, collections, FX recording, incomplete-attempt reconciliation, and billing-configuration changes remain explicit operator actions.

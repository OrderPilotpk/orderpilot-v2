# AI and Commercial Billing Operations

Commercial Billing is the customer-billing source of truth. It snapshots eligible order totals against an immutable commercial-pricing version, supports explicit adjustments and statement lifecycle operations, and never derives historical amounts from current catalog data. AI & Platform Costs is an internal operations surface only: it reports real provider calls, tokens, latency and calculated provider costs; it does not create customer receivables.

## Automated scheduler work

| Command | Cadence | Safety rule |
| --- | --- | --- |
| `ai:financialize-provider-calls` | Every 5 minutes | Reconciles finalized provider calls with calculated provider costs, including `internal_only` calls. It never creates customer billing. |
| `ai:release-stale-reservations` | Every 5 minutes | Expires only active past-TTL reservations not linked to prepared/incomplete provider attempts. |
| `commercial:reconcile-order-billing` | Hourly | Reconciles eligible commercial order entries and preserves exclusion diagnostics for malformed totals. |
| `commercial:generate-statements` | Monthly, first day 00:15 | Idempotently generates the prior closed calendar-month commercial statement in each business timezone. It does not auto-finalize or collect. |

Every scheduled command uses shared-lock protections (`withoutOverlapping()` and `onOneServer()`). Production requires one ECS scheduler service running `php artisan schedule:work` and a shared Redis lock store. The API and queue-worker services must not run another scheduler.

`ai:generate-billing-statements` is retained only as a deprecated historical-data command and is deliberately not scheduled. The historical AI billing tables do not represent current customer billing.

## AI configuration and credentials

- Only SuperAdmin can select managed versus `business_api` (BYOK), select the global managed default model, or save/test/remove a business BYOK credential.
- Restaurant owner provider/model and credential mutations return `410 FEATURE_DISABLED`.
- The globally selected active model is the managed runtime default. A valid per-business model override is used only when configured.
- Managed Gemini credentials are read at runtime from AWS Secrets Manager. They are not generic platform settings, API response fields, logs, or audit payloads.
- BYOK values remain encrypted in `business_ai_credentials`; responses expose status/last-four and verification metadata only.

## Deployment checklist

1. Run additive migrations through one controlled ECS migration task.
2. Configure the managed Gemini secret in AWS Secrets Manager and grant the API, worker, and scheduler task roles access to it.
3. Create exactly one scheduler ECS service per environment from `infra/aws/ecs/backend-scheduler-task-definition.json`; set desired/min/max count to one.
4. Confirm all three services use the same shared Redis cache configuration.
5. Run `php artisan schedule:list` and verify the commercial statement/reconciliation jobs are present and legacy AI statement generation is absent.
6. Run `ai:pricing-readiness`, `ai:billing-readiness`, and any required FX validation manually. These commands never fabricate rates or configuration.

### Managed-key rotation runbook

Rotation remains an AWS operator action. Create a new version of the configured Secrets Manager secret, validate it with the Platform Settings **Test connection** action, then force a rolling restart of the API, worker, and scheduler services so each task receives the new version. Confirm the status card reports the new verification time. Never paste the key into platform settings, the database, logs, audit records, or repository memory.

Finalization, collection recording/reversal, pricing supersession, and manually generated in-progress statements remain authorized operator actions.

### Gemini provider model discovery

Run `php artisan ai:discover-gemini-models` or the SuperAdmin Models & Pricing sync action to import Google Models API metadata with the managed AWS Secrets Manager credential. This metadata-only sync never changes pricing versions or provider-call snapshots. Unknown IDs are discovered, disabled, and non-selectable; only approved chat/tool-compatible catalog models can be runtime defaults. Provider failures preserve the existing catalog and the key is never exposed.

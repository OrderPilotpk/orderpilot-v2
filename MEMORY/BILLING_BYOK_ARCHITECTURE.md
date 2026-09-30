# Billing and BYOK Architecture

## Current product boundary (2026-09-30)

- **Commercial Billing** is the exclusive customer-billing source of truth. It uses immutable commercial pricing versions, persisted order-billing entries, append-only adjustments and collections, and statement snapshots.
- **AI & Platform Costs** is internal operational observability. It reports actual provider calls, tokens, latency and calculated provider cost, including `internal_only` calls. It never becomes a customer receivable or commercial fee.
- Historical AI billing/accounting records are retained for audit and migration support only. The legacy AI statement generator is not scheduled and its customer-billing write endpoints return `410 FEATURE_RETIRED`.

## Commercial financial invariants

- Pricing changes supersede an effective version under a business lock; a referenced pricing version is immutable.
- Order entries snapshot eligible order value, source, calculation, and pricing version. Invalid order totals are excluded/pending with persisted reconciliation diagnostics rather than fabricated fees.
- Statements are period snapshots. Generation is idempotent; finalization, adjustments, collection, reversals and waivers are explicit audited SuperAdmin actions.
- Owner/Manager access is read-only and tenant-scoped. Commercial list filters/search/pagination execute on the server.
- Business-local commercial periods are converted to UTC before timestamp filtering, preserving orders at month boundaries across SQLite/PostgreSQL and business timezones.

## AI runtime and credentials

- Restaurant owner provider/model/BYOK mutations are disabled (`410 FEATURE_DISABLED`).
- SuperAdmin can set a business to `managed` or `business_api`, select an active managed global default model, set a business model override, and save/test/remove an encrypted BYOK credential.
- Managed runtime resolves the active global default model unless the business has a valid override. `business_api` runtime resolves that business's credential; it does not use managed budget/customer billing.
- The managed Gemini secret is supplied from AWS Secrets Manager at runtime. Generic settings, API responses, logs, audits, and repository memory never contain a secret value.
- Configuration changes create safe audit records without credential material.
- Business 360 separates AI Overview (real runs, provider calls, tool calls, latency and failures), Knowledge (real source/index/generation state), and AI Configuration (SuperAdmin controls). Gemini discovery is separate from pricing synchronization; unknown IDs default to discovered/disabled/non-selectable and only approved chat/tool-compatible models are runtime-selectable.

## Scheduler and deployment

- One dedicated ECS scheduler service per environment runs `php artisan schedule:work`; API and workers do not run scheduler processes.
- Shared Redis supports Laravel `onOneServer()` and overlap locks. ECS desired/min/max scheduler count is one.
- Scheduled work: provider financialization and stale-reservation cleanup every five minutes, commercial reconciliation hourly, and prior-month commercial statement generation monthly. No scheduled AI customer-statement generation remains.

## Primary implementation locations

- Commercial: `backend/app/Domain/CommercialBilling/`, `CommercialBillingController`, `CommercialBillingAdminController`.
- AI policy: `backend/app/Domain/AI/Runtime/BusinessAiRuntimePolicyResolver.php`, `GlobalAiModelService.php`, `ManagedGeminiCredentialService.php`.
- Admin UI: `frontend/src/features/superadmin/pages/CommercialBillingPage.tsx`, `AiUsageMonitoringPage.tsx`, and `BusinessUsageApiPanel.tsx`.
- Scheduler task: `infra/aws/ecs/backend-scheduler-task-definition.json`.

<?php

use Illuminate\Support\Facades\Schedule;

// AI billing recovery work is deliberately conservative: the commands are
// idempotent and preserve unresolved/incomplete records for manual handling.
// Statement finalization and FX recording require an explicit operator action.
Schedule::command('ai:financialize-provider-calls')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('ai-billing-financialization-reconciliation');

Schedule::command('ai:release-stale-reservations')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('ai-billing-stale-reservation-cleanup');

// Legacy AI customer statements are retained for historical reads only. Commercial
// pay-per-order statements are the authoritative customer billing lifecycle.
Schedule::command('commercial:generate-statements')
    ->dailyAt('00:15')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60)
    ->onOneServer()
    ->name('commercial-closed-week-statement-recovery');

// The e-mail log keeps 90 days (EmailLog::RETENTION_DAYS); older lines are removed.
Schedule::command('model:prune', ['--model' => [\App\Models\EmailLog::class]])
    ->dailyAt('02:30')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->name('email-log-pruning');

Schedule::command('whatsapp:prune-gateway-events')
    ->dailyAt('02:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('whatsapp-gateway-event-pruning');

// Phase 5: captured Meta billing facts are kept for a bounded period (services.meta.billing_capture_retention_days, default
// 400), never indefinitely. Only rows older than that are deleted.
Schedule::command('whatsapp:prune-billing-events')
    ->dailyAt('02:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('whatsapp-billing-event-pruning');

// Meta's own message counts (pricing_analytics) for connected numbers: the current month every hour (Meta's figures lag by a few
// hours), and the previous month too once a night so Meta's late corrections to it are picked up.
Schedule::command('whatsapp:sync-meta-usage')
    ->hourlyAt(17)
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('whatsapp-meta-usage-sync');

Schedule::command('whatsapp:sync-meta-usage --months=2')
    ->dailyAt('03:10')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('whatsapp-meta-usage-sync-previous-month');

// A chat the team took over and then left quiet goes back to the assistant after 30 minutes, so the customer is not left unanswered.
Schedule::command('conversations:return-idle-takeovers')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('conversations-return-idle-takeovers');

Schedule::command('messages:scrub-old')
    ->dailyAt('03:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60)
    ->onOneServer()
    ->name('message-retention-scrub');

Schedule::command('orderpilot:repair-knowledge')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('knowledge-state-reconciliation');

Schedule::command('commercial:reconcile-order-billing')
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('commercial-order-billing-reconciliation');

Schedule::command('commercial:recover-statement-pdfs')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('commercial-statement-pdf-recovery');

// Phase 7: records PAYG commercial access transitions caused by time (trial end without funds, grace elapsed) and repairs
// missed evaluations. Idempotent; a no-op while COMMERCIAL_ACCESS_LIFECYCLE_MODE is off. Enforcement never waits for it.
Schedule::command('commercial:reconcile-access-lifecycle')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('commercial-access-lifecycle-reconciliation');

Schedule::command('commercial:process-billing-reminders')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('commercial-billing-process-reminders');

// B2: PAYG billing notices (trial D-4/D-2/ended). A no-op while COMMERCIAL_PAYG_NOTIFICATIONS_MODE is off (the default); read-only
// detectors, idempotent events, leased delivery. Never touches wallets, orders or the AI.
Schedule::command('commercial:process-payg-notifications')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('commercial-payg-notifications');

// Monthly billing Phase 3: due reminders for open subscription invoices (3 and 1 days before due). A no-op unless servicing is enabled
// and COMMERCIAL_MONTHLY_NOTICES_MODE is not off. Records outbox rows only; nothing is delivered.
Schedule::command('subscriptions:notify-due')
    ->everyThirtyMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(25)
    ->onOneServer()
    ->name('subscriptions-notify-due');

// Monthly billing Phase 6: sends the recorded notices by e-mail. A no-op unless COMMERCIAL_MONTHLY_NOTICES_MODE=on AND
// COMMERCIAL_MONTHLY_NOTICES_EMAIL_ENABLED=true, and only for copy the owner approved (COMMERCIAL_MONTHLY_NOTICES_APPROVED_COPY).
Schedule::command('subscriptions:send-notices')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('subscriptions-send-notices');

Schedule::command('bot:alert')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('bot-alert');

// One summary a day for the platform owner (09:00 Pakistan time). A no-op unless ALERTS_DIGEST_ENABLED.
Schedule::command('platform:digest')
    ->dailyAt('09:00')
    ->timezone('Asia/Karachi')
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('platform-digest');

// FIN-002 / MON-004: re-derive every wallet from its ledger once a day and alert on any difference. Read-only.
Schedule::command('wallet:verify-integrity')
    ->dailyAt('04:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60)
    ->onOneServer()
    ->name('wallet-integrity-verification');

// MON-003: failed_jobs rows are kept for a week, then pruned (the bot alert reports fresh failures long before that).
Schedule::command('queue:prune-failed --hours=168')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->name('failed-jobs-pruning');

// Storefront banners that were uploaded but never saved into the Website settings (the owner left the page).
Schedule::command('website:purge-banners')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('website-purge-abandoned-banners');

// Menu import from image: stuck runs time out and uploaded pictures are deleted (finished runs at once, anything else after 24 h).
Schedule::command('menu:purge-image-imports')
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('menu-purge-image-imports');

// Monthly billing Phase 3 (invoices): initial, renewal and reactivation invoices, issued inside the lead window. A no-op unless
// COMMERCIAL_MONTHLY_SERVICING_ENABLED; idempotent and keyed per logical issuance, so overlapping runs never duplicate an invoice.
Schedule::command('subscriptions:issue-invoices')
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('subscriptions-issue-invoices');

// Monthly billing Phase 3: record subscription state changes (grace, expired, reactivated, cancelled) once each. The state is derived
// from coverage periods and the clock, so this job never decides access; it is a no-op while COMMERCIAL_MONTHLY_SERVICING_ENABLED is off.
Schedule::command('subscriptions:reconcile')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('subscriptions-reconcile');

// Monthly billing Phase 4: executes the scheduled monthly -> PAYG transitions whose paid period has ended. A no-op unless BOTH
// COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED and COMMERCIAL_MONTHLY_SERVICING_ENABLED are on (rows then simply stay scheduled). Every minute so
// the gap between the end of the paid period and the switch stays short. A transition that cannot run becomes `blocked`: never retried here.
Schedule::command('commercial:execute-transitions')
    ->everyMinute()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('commercial-execute-transitions');

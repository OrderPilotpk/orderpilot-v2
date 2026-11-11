<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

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

Schedule::command('whatsapp:prune-gateway-events')
    ->dailyAt('02:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('whatsapp-gateway-event-pruning');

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

Schedule::command('commercial:process-billing-reminders')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('commercial-billing-process-reminders');

Schedule::command('subscription:generate-renewal-invoices')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('subscription-renewal-invoice-generation');

Schedule::command('subscription:process-lifecycle')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30)
    ->onOneServer()
    ->name('subscription-lifecycle-processing');

Schedule::command('billing:process-notification-outbox')
    ->everyFiveMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('billing-process-notification-outbox');

Schedule::command('billing:reconcile-notification-outbox')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(15)
    ->onOneServer()
    ->name('billing-reconcile-notification-outbox');

<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Registers the monthly notice listener and the due-reminder command. Delivery is not wired anywhere. */
final class SubscriptionNotificationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(SubscriptionLifecycleEvent::class, RecordSubscriptionNoticeListener::class);
        if ($this->app->runningInConsole()) {
            $this->commands([NotifyDueInvoicesCommand::class, SendSubscriptionNoticesCommand::class]);
        }
    }
}

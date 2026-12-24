<?php
// LOCAL fixture only: the renewal invoice a real grace-period restaurant already has (issued 7 days before the period end).
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use Carbon\CarbonImmutable;

abort_unless(app()->environment('local'), 1, 'local only');
$b = Business::withoutGlobalScopes()->where('slug', 'like', 'int-loc-excactive-%')->firstOrFail();
$s = BusinessSubscription::query()->where('business_id', $b->id)->where('current_guard', BusinessSubscription::GUARD_CURRENT)->firstOrFail();
$inv = app(SubscriptionInvoiceService::class)->issueDue($s->id, CarbonImmutable::now());
echo $inv ? "issued {$inv->invoice_number} {$inv->kind} due {$inv->due_at}\n" : "nothing due\n";

<?php

namespace App\Domain\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

interface BillingDomainEventInterface extends ShouldDispatchAfterCommit
{
}


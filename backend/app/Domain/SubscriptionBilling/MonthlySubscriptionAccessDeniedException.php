<?php

namespace App\Domain\SubscriptionBilling;

use RuntimeException;

final class MonthlySubscriptionAccessDeniedException extends RuntimeException
{
    public const ERROR_CODE = 'MONTHLY_PAYMENT_REQUIRED';

    public const SAFE_MESSAGE = 'Ordering is temporarily unavailable while this restaurant renews its OrderPilot subscription.';
}

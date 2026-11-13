<?php

namespace App\Domain\CommercialBilling\Access;

use RuntimeException;

/** A new public (QR / web) order was refused because the restaurant's online ordering is paused by the access policy (Phase 7). */
final class CommercialAccessPausedException extends RuntimeException
{
    public const ERROR_CODE = 'ONLINE_ORDERING_PAUSED';

    /** Customer-safe: says nothing about the restaurant's wallet or billing. */
    public const SAFE_MESSAGE = 'This restaurant is not taking online orders right now. Please contact the restaurant directly.';

    public function __construct(public readonly string $channel = '')
    {
        parent::__construct(self::SAFE_MESSAGE, 403);
    }
}

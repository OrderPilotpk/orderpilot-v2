<?php

namespace App\Domain\Agent\Restaurant;

use RuntimeException;

/** A requested order change or checkout step that the backend refused, with a stable reason code. */
class DraftChangeRejected extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly string $reasonCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}

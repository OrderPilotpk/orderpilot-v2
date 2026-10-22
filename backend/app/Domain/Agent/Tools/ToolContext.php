<?php

namespace App\Domain\Agent\Tools;

use App\Models\Business;
use App\Models\Conversation;

/**
 * Server-owned execution context. Tenant identity comes only from here, never
 * from model-supplied arguments.
 */
final class ToolContext
{
    public function __construct(
        public readonly Business $business,
        public readonly Conversation $conversation,
        public readonly ?string $inboundMessageId = null,
    ) {}

    public function businessId(): string
    {
        return (string) $this->business->id;
    }
}

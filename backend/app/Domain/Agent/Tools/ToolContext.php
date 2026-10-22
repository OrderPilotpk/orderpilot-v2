<?php

namespace App\Domain\Agent\Tools;

use App\Domain\AI\Metering\AiProviderCallContext;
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
        // Lets a tool make its own metered model call (e.g. consent classification).
        public readonly ?AiProviderCallContext $metering = null,
    ) {}

    public function businessId(): string
    {
        return (string) $this->business->id;
    }

    public function conversationId(): string
    {
        return (string) $this->conversation->id;
    }
}

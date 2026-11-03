<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Capabilities\ResolvedCapabilities;
use App\Domain\AI\DTOs\AiMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;

final class AgentContext
{
    /** @param  array<int, AiMessage>  $history */
    public function __construct(
        public readonly Business $business,
        public readonly Conversation $conversation,
        public readonly Message $inbound,
        public readonly string $systemInstruction,
        public readonly array $history,
        public readonly ResolvedCapabilities $capabilities,
    ) {}
}

<?php

namespace App\Domain\AI\Contracts;

use App\Models\Conversation;
use App\Models\Message;

interface ChatbotEngine
{
    /**
     * Respond to an incoming conversation message.
     */
    public function respond(Conversation $conversation, Message $incomingMessage, array $options = []): array;
}

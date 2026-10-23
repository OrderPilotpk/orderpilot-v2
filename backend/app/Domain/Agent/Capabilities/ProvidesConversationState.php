<?php

namespace App\Domain\Agent\Capabilities;

use App\Models\Business;
use App\Models\Conversation;

/**
 * Optional for capability packs that own backend state: a short, factual view
 * of that state included in the model's context each turn.
 */
interface ProvidesConversationState
{
    public function conversationState(Business $business, Conversation $conversation): ?string;
}

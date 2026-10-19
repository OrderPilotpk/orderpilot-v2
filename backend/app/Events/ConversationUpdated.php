<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Conversation $conversation
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("business.{$this->conversation->business_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->conversation->id,
            'customer_id' => $this->conversation->customer_id,
            'status' => $this->conversation->status,
            'handling_mode' => $this->conversation->handling_mode,
            'unread_count' => $this->conversation->unread_count,
            'last_message_preview' => $this->conversation->last_message_preview,
            'last_message_at' => $this->conversation->last_message_at?->toISOString(),
        ];
    }
}

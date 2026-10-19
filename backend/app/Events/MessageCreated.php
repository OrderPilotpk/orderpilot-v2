<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// A message has already been persisted when this event is dispatched.  Keeping
// its websocket notification off the database queue prevents a broadcast job
// from competing with the serialized conversation worker for SQLite's single
// writer lock (and does not change the persisted-message/order path).
class MessageCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Message $message
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("business.{$this->message->business_id}"),
            new PrivateChannel("conversation.{$this->message->conversation_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.created';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'conversation_id' => $this->message->conversation_id,
            'direction' => $this->message->direction,
            'sender_type' => $this->message->sender_type,
            'content' => $this->message->content,
            'message_type' => $this->message->message_type,
            'status' => $this->message->status,
            'created_at' => $this->message->created_at->toISOString(),
        ];
    }
}

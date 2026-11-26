<?php

namespace App\Events;

use App\Models\WhatsAppConnection;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhatsAppConnectionUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * The name of the queue connection the job should be sent to.
     */
    public ?string $connection = null;

    public function __construct(
        public WhatsAppConnection $whatsAppConnection
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("business.{$this->whatsAppConnection->business_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'whatsapp.connection.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'status' => $this->whatsAppConnection->status,
            'phone' => $this->whatsAppConnection->display_phone_number,
            'qr_code' => $this->whatsAppConnection->qr_code,
            'last_connected_at' => $this->whatsAppConnection->last_connected_at?->toISOString(),
        ];
    }
}

<?php

namespace App\Domain\WhatsApp\Contracts;

use App\Models\WhatsAppConnection;

interface WhatsAppGateway
{
    /**
     * Connect to the WhatsApp network (e.g. initialize Baileys or verify Meta token).
     */
    public function connect(WhatsAppConnection $connection): array;

    /**
     * Disconnect the active WhatsApp session.
     */
    public function disconnect(WhatsAppConnection $connection): bool;

    /**
     * Reconnect the active session.
     */
    public function reconnect(WhatsAppConnection $connection): array;

    /**
     * Send a WhatsApp message to a phone number.
     */
    public function sendMessage(WhatsAppConnection $connection, string $toPhone, string $content, array $options = []): array;

    /**
     * Retrieve the current gateway connection status.
     */
    public function getConnectionStatus(WhatsAppConnection $connection): string;
}

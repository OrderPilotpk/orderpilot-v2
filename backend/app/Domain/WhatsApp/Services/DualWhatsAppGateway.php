<?php

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\WhatsAppConnection;

class DualWhatsAppGateway implements WhatsAppGateway
{
    public function __construct(
        private readonly BaileysWhatsAppGateway $baileysGateway,
        private readonly MetaCloudGateway $metaCloudGateway
    ) {}

    private function getGateway(WhatsAppConnection $connection): WhatsAppGateway
    {
        return $connection->isMetaCloud() ? $this->metaCloudGateway : $this->baileysGateway;
    }

    public function connect(WhatsAppConnection $connection): array
    {
        return $this->getGateway($connection)->connect($connection);
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        return $this->getGateway($connection)->disconnect($connection);
    }

    public function reconnect(WhatsAppConnection $connection): array
    {
        return $this->getGateway($connection)->reconnect($connection);
    }

    public function sendMessage(WhatsAppConnection $connection, string $toPhone, string $content, array $options = []): array
    {
        return $this->getGateway($connection)->sendMessage($connection, $toPhone, $content, $options);
    }

    public function getConnectionStatus(WhatsAppConnection $connection): string
    {
        return $this->getGateway($connection)->getConnectionStatus($connection);
    }
}

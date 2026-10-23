<?php

namespace Tests\Support;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\WhatsAppConnection;

/** Scripted Meta gateway: returns queued send results in order and records every send. */
class FakeWhatsAppGateway implements WhatsAppGateway
{
    /** @var array<int, array{to: string, content: string, client_message_id: ?string, options: array}> */
    public array $sent = [];

    /** @param  array<int, array<string, mixed>>  $results  One gateway result per send; the last repeats */
    public function __construct(private array $results = [['success' => true]]) {}

    public static function accepted(): array
    {
        return ['success' => true, 'status_code' => 200];
    }

    public static function rejected(): array
    {
        return ['success' => false, 'status_code' => 400, 'error' => 'recipient_not_allowed'];
    }

    public static function uncertain(): array
    {
        return ['success' => false, 'status_code' => 504, 'error' => 'upstream_timeout'];
    }

    public function sendMessage(WhatsAppConnection $connection, string $toPhone, string $content, array $options = []): array
    {
        $this->sent[] = ['to' => $toPhone, 'content' => $content, 'client_message_id' => $options['client_message_id'] ?? null, 'options' => $options];
        $result = count($this->results) > 1 ? array_shift($this->results) : $this->results[0];

        return $result + ($result['success'] ? ['message_id' => 'wamid.fake.'.count($this->sent)] : []);
    }

    public function connect(WhatsAppConnection $connection): array
    {
        return ['success' => true];
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        return true;
    }

    public function reconnect(WhatsAppConnection $connection): array
    {
        return ['success' => true];
    }

    public function getConnectionStatus(WhatsAppConnection $connection): string
    {
        return 'connected';
    }
}

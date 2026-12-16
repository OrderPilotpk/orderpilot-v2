<?php

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BaileysWhatsAppGateway implements WhatsAppGateway
{
    private string $baseUrl;

    private ?string $secret;

    public function __construct()
    {
        $this->baseUrl = (string) (config('services.whatsapp_gateway.url') ?: env('BAILEYS_GATEWAY_URL', 'http://localhost:3001'));
        $this->secret = config('services.whatsapp_gateway.secret') ?: env('GATEWAY_SECRET');
    }

    public function connect(WhatsAppConnection $connection): array
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(8)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/internal/sessions", [
                    'sessionId' => $sessionId,
                ]);

            if ($response->successful()) {
                return $response->json('data') ?? [];
            }

            Log::error('Baileys connect failed', [
                'business_id' => $connection->business_id,
                'gateway_http_status' => $response->status(),
                'error' => $response->json('error') ?? 'Failed to connect to WhatsApp gateway',
            ]);

            return [
                'status' => 'failed',
                'error' => $response->json('error') ?? 'Failed to connect to WhatsApp gateway',
            ];
        } catch (\Throwable $e) {
            Log::error('Baileys connect exception', [
                'business_id' => $connection->business_id,
                'gateway_base_url' => $this->baseUrl,
                'error' => $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'error' => 'Gateway unavailable',
            ];
        }
    }

    /**
     * Marks the customer's message as read and shows "typing..." to them while the bot works. Best effort: a short timeout, and any failure
     * only returns false; it can never delay or break the reply.
     */
    public function showTyping(WhatsAppConnection $connection, string $inboundWhatsAppMessageId): bool
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(3)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/internal/sessions/{$sessionId}/typing", ['messageId' => $inboundWhatsAppMessageId]);

            return $response->successful() && (bool) $response->json('data.shown');
        } catch (\Throwable $e) {
            Log::info('Baileys typing indicator failed', ['connection_id' => $connection->id, 'error' => class_basename($e)]);

            return false;
        }
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(6)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->delete("{$this->baseUrl}/internal/sessions/{$sessionId}");

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('Baileys disconnect exception', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public function reconnect(WhatsAppConnection $connection): array
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(8)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/internal/sessions/{$sessionId}/reconnect");

            return $response->json('data') ?? ['status' => 'reconnecting'];
        } catch (\Throwable $e) {
            Log::error('Baileys reconnect exception', ['error' => $e->getMessage()]);

            return ['status' => 'failed', 'error' => 'Gateway unavailable'];
        }
    }

    public function sendMessage(WhatsAppConnection $connection, string $toPhone, string $content, array $options = []): array
    {
        $sessionId = $connection->session_id ?? $connection->business_id;
        $target = $options['to_jid'] ?? $toPhone;

        try {
            $response = Http::timeout(12)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->post("{$this->baseUrl}/internal/sessions/{$sessionId}/messages", [
                    'toPhone' => $target,
                    'targetJid' => $target,
                    'content' => $content,
                    'mediaUrl' => $options['media_url'] ?? null,
                    'mediaType' => $options['media_type'] ?? null,
                    'mimeType' => $options['mime_type'] ?? null,
                    'originalName' => $options['original_name'] ?? null,
                    'caption' => $options['caption'] ?? null,
                    'clientMessageId' => $options['client_message_id'] ?? null,
                ]);

            if ($response->successful()) {
                $data = $response->json('data') ?? [];
                $msgId = $data['message_id'] ?? $data['messageId'] ?? null;

                return array_merge(['success' => true], $data, [
                    'message_id' => $msgId,
                    'messageId' => $msgId,
                ]);
            }

            return [
                'success' => false,
                'error' => $response->json('error') ?? 'Failed to send message',
            ];
        } catch (\Throwable $e) {
            Log::error('Baileys sendMessage exception', ['error' => $e->getMessage()]);

            return [
                'success' => false,
                'error' => 'Gateway unavailable',
            ];
        }
    }

    public function getConnectionStatus(WhatsAppConnection $connection): string
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(5)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->get("{$this->baseUrl}/internal/sessions/{$sessionId}");

            if ($response->successful()) {
                return $response->json('data.status') ?? $connection->status;
            }
        } catch (\Throwable) {
        }

        return $connection->status ?? 'disconnected';
    }

    public function getProfilePicture(WhatsAppConnection $connection, string $target): ?string
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(4)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->get("{$this->baseUrl}/internal/sessions/{$sessionId}/profile-picture", [
                    'target' => $target,
                ]);

            if ($response->successful()) {
                return $response->json('data.url');
            }
        } catch (\Throwable $e) {
            Log::debug('Failed to get profile picture from gateway', ['error' => $e->getMessage()]);
        }

        return null;
    }

    public function getPresence(WhatsAppConnection $connection, string $target): array
    {
        $sessionId = $connection->session_id ?? $connection->business_id;

        try {
            $response = Http::timeout(4)
                ->withHeaders(['X-Gateway-Secret' => $this->secret])
                ->get("{$this->baseUrl}/internal/sessions/{$sessionId}/presence", [
                    'target' => $target,
                ]);

            if ($response->successful()) {
                return $response->json('data') ?? ['presence' => 'unavailable', 'lastSeen' => null];
            }
        } catch (\Throwable $e) {
            Log::debug('Failed to get presence from gateway', ['error' => $e->getMessage()]);
        }

        return ['presence' => 'unavailable', 'lastSeen' => null];
    }
}

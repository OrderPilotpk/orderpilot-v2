<?php

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\WhatsAppConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaCloudGateway implements WhatsAppGateway
{
    private string $graphApiVersion;

    public function __construct()
    {
        $this->graphApiVersion = env('META_GRAPH_API_VERSION', 'v21.0');
    }

    public function connect(WhatsAppConnection $connection): array
    {
        if (empty($connection->meta_phone_number_id) || empty($connection->meta_access_token)) {
            return [
                'status' => 'disconnected',
                'error' => 'Missing Meta Cloud API credentials',
            ];
        }

        try {
            $response = Http::timeout(8)
                ->withToken($connection->meta_access_token)
                ->get("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}");

            if ($response->successful()) {
                $connection->update([
                    'status' => 'connected',
                    'coex_status' => 'linked',
                    'last_connected_at' => now(),
                    'connected_at' => $connection->connected_at ?? now(),
                ]);

                return [
                    'status' => 'connected',
                    'phone' => $connection->display_phone_number,
                    'waba_id' => $connection->meta_waba_id,
                ];
            }

            Log::error('Meta Cloud API connect check failed', [
                'connection_id' => $connection->id,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return [
                'status' => 'failed',
                'error' => $response->json('error.message') ?? 'Invalid Meta Cloud credentials',
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API connect exception', ['error' => $e->getMessage()]);
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        // If registered on Meta Cloud API, attempt to deregister from Meta's infrastructure
        if (!empty($connection->meta_phone_number_id) && !empty($connection->meta_access_token)) {
            try {
                $response = Http::timeout(10)
                    ->withToken($connection->meta_access_token)
                    ->post("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}/deregister");

                Log::info('Meta Cloud API deregister attempt on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'status' => $response->status(),
                    'body' => $response->json(),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Meta Cloud API deregister exception on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $connection->update([
            'status' => 'disconnected',
            'coex_status' => 'disconnected',
            'disconnected_at' => now(),
        ]);

        return true;
    }

    public function reconnect(WhatsAppConnection $connection): array
    {
        return $this->connect($connection);
    }

    public function sendMessage(WhatsAppConnection $connection, string $toPhone, string $content, array $options = []): array
    {
        $token = $connection->meta_access_token;
        if (empty($token) || str_starts_with((string)$token, 'meta_access_token_')) {
            $token = env('META_SYSTEM_USER_TOKEN');
        }

        if (empty($connection->meta_phone_number_id) || empty($token)) {
            return [
                'success' => false,
                'error' => 'Meta Cloud connection missing phone_number_id or access_token',
            ];
        }

        // Clean target phone number
        $cleanPhone = preg_replace('/[^0-9]/', '', $toPhone);

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $cleanPhone,
        ];

        // Handle template vs media vs plain text
        if (!empty($options['template_name'])) {
            $payload['type'] = 'template';
            $payload['template'] = [
                'name' => $options['template_name'],
                'language' => ['code' => $options['template_language'] ?? 'en_US'],
                'components' => $options['template_components'] ?? [],
            ];
        } elseif (!empty($options['media_url'])) {
            $mediaType = strtolower($options['media_type'] ?? 'image');
            if (!in_array($mediaType, ['image', 'document', 'audio', 'video'])) {
                $mediaType = 'image';
            }

            $payload['type'] = $mediaType;
            $payload[$mediaType] = [
                'link' => $options['media_url'],
            ];
            if (!empty($content) && in_array($mediaType, ['image', 'document', 'video'])) {
                $payload[$mediaType]['caption'] = $content;
            }
        } else {
            $payload['type'] = 'text';
            $payload['text'] = [
                'preview_url' => false,
                'body' => $content,
            ];
        }

        try {
            $response = Http::timeout(10)
                ->withToken($token)
                ->post("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}/messages", $payload);

            if ($response->successful()) {
                $messageId = $response->json('messages.0.id');
                return [
                    'success' => true,
                    'message_id' => $messageId,
                    'messageId' => $messageId,
                    'raw' => $response->json(),
                ];
            }

            Log::error('Meta Cloud API sendMessage failed', [
                'connection_id' => $connection->id,
                'to' => $cleanPhone,
                'http_status' => $response->status(),
                'response' => $response->json(),
            ]);

            return [
                'success' => false,
                'error' => $response->json('error.message') ?? 'Failed to send Meta Cloud message',
                'details' => $response->json('error'),
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API sendMessage exception', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function getConnectionStatus(WhatsAppConnection $connection): string
    {
        return $connection->status ?? 'disconnected';
    }

    /**
     * Download media binary content from Meta Graph API by media_id.
     *
     * @param string $mediaId
     * @param string|null $accessToken
     * @return array{base64: string, mimeType: string, file_size: int}|null
     */
    public function downloadMedia(string $mediaId, ?string $accessToken = null): ?array
    {
        $token = $accessToken;
        if (empty($token) || str_starts_with((string)$token, 'meta_access_token_')) {
            $token = env('META_SYSTEM_USER_TOKEN', 'mock_meta_system_user_token');
        }

        if (empty($mediaId) || empty($token)) {
            Log::warning('Meta downloadMedia failed: missing media_id or access_token', ['media_id' => $mediaId]);
            return null;
        }

        try {
            // Step 1: Request media URL from Meta Graph API
            $urlRes = Http::timeout(10)
                ->withToken($token)
                ->get("https://graph.facebook.com/{$this->graphApiVersion}/{$mediaId}");

            if (!$urlRes->successful()) {
                Log::error('Meta Cloud API downloadMedia URL lookup failed', [
                    'media_id' => $mediaId,
                    'status' => $urlRes->status(),
                    'response' => $urlRes->json(),
                ]);
                return null;
            }

            $downloadUrl = $urlRes->json('url');
            $mimeType = $urlRes->json('mime_type') ?? 'audio/ogg';

            if (empty($downloadUrl)) {
                Log::error('Meta Cloud API downloadMedia URL missing in Meta response', [
                    'media_id' => $mediaId,
                    'json' => $urlRes->json(),
                ]);
                return null;
            }

            // Step 2: Download raw binary media bytes from Meta CDN
            $fileRes = Http::timeout(20)
                ->withToken($token)
                ->get($downloadUrl);

            if (!$fileRes->successful()) {
                Log::error('Meta Cloud API downloadMedia binary fetch failed', [
                    'media_id' => $mediaId,
                    'status' => $fileRes->status(),
                ]);
                return null;
            }

            $binaryContent = $fileRes->body();
            if (empty($binaryContent)) {
                Log::error('Meta Cloud API downloadMedia returned empty binary content', ['media_id' => $mediaId]);
                return null;
            }

            return [
                'base64' => base64_encode($binaryContent),
                'mimeType' => $mimeType,
                'file_size' => strlen($binaryContent),
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API downloadMedia exception', [
                'media_id' => $mediaId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}

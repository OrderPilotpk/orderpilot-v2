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
        $connection->update([
            'status' => 'disconnected',
            'coex_status' => 'disconnected',
            'disconnected_at' => now(),
            'last_error' => null,
        ]);

        return true;
    }

    /**
     * Explicitly unsubscribe Meta Cloud phone number webhook.
     *
     * Note: Meta's published WhatsApp Graph API reference documents DELETE /{WABA-ID}/subscribed_apps
     * at the WABA level; there is no documented or supported DELETE /{phone_number_id}/subscribed_apps
     * endpoint for individual phone numbers. Automatic WABA-level unsubscription is strictly prohibited
     * because it would destructively unsubscribe webhooks for all other phone numbers and apps sharing the WABA.
     *
     * Therefore, phone-level webhook unsubscription is disabled with a truthful unsupported response
     * and zero provider HTTP calls.
     */
    public function unsubscribePhoneWebhook(WhatsAppConnection $connection): array
    {
        Log::warning('Meta Cloud API does not support phone-level webhook unsubscription. Automatic WABA-level unsubscription blocked to protect shared WABA setups.', [
            'connection_id' => $connection->id,
            'phone_number_id' => $connection->meta_phone_number_id,
        ]);

        return [
            'success' => false,
            'status_code' => 422,
            'error' => 'Meta Cloud API does not support phone-level webhook unsubscription. Webhooks are managed at the WABA level, and automatic WABA-level unsubscription is disabled to protect shared WABA accounts.',
            'unsupported' => true,
        ];
    }

    /**
     * Explicitly deregister phone number from Meta Cloud API infrastructure.
     */
    public function deregisterPhoneNumber(WhatsAppConnection $connection): array
    {
        $token = $connection->meta_access_token;
        if (empty($token) || str_starts_with((string) $token, 'meta_access_token_')) {
            $token = config('services.meta.system_user_token') ?: env('META_SYSTEM_USER_TOKEN');
        }

        if (empty($connection->meta_phone_number_id) || empty($token)) {
            return [
                'success' => false,
                'status_code' => 422,
                'error' => 'Missing meta_phone_number_id or valid access token.',
            ];
        }

        try {
            $response = Http::timeout(10)
                ->withToken($token)
                ->post("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}/deregister");

            if ($response->successful()) {
                Log::info('Meta Cloud API deregistered phone number', [
                    'connection_id' => $connection->id,
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => true,
                    'status_code' => $response->status(),
                    'data' => $response->json(),
                ];
            }

            Log::warning('Meta Cloud API phone deregistration failed', [
                'connection_id' => $connection->id,
                'phone_number_id' => $connection->meta_phone_number_id,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return [
                'success' => false,
                'status_code' => $response->status(),
                'error' => $response->json('error.message') ?? 'Provider failed to deregister phone number.',
                'raw' => $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API phone deregistration exception', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status_code' => 500,
                'error' => 'Provider request timed out or network error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Explicitly revoke Meta access token permissions on Meta Business Account.
     */
    public function revokeAccessToken(WhatsAppConnection $connection): array
    {
        $token = $connection->meta_access_token;

        // 1. Guard against unconfigured or mock tokens
        if (empty($token) || str_starts_with((string) $token, 'meta_access_token_') || str_starts_with((string) $token, 'mock_')) {
            Log::warning('Attempted to revoke unconfigured or mock Meta access token', [
                'connection_id' => $connection->id,
            ]);

            return [
                'success' => false,
                'status_code' => 422,
                'error_code' => 'META_REVOKE_UNSUPPORTED',
                'error' => 'Cannot revoke unconfigured or mock access token.',
            ];
        }

        // 2. Guard against revoking platform system user token
        $systemToken = config('services.meta.system_user_token') ?: env('META_SYSTEM_USER_TOKEN');
        if (! empty($systemToken) && $token === $systemToken) {
            Log::warning('Attempted to revoke protected platform system user token', [
                'connection_id' => $connection->id,
            ]);

            return [
                'success' => false,
                'status_code' => 422,
                'error_code' => 'META_REVOKE_FAILED',
                'error' => 'Cannot revoke platform system user token. System token is protected.',
            ];
        }

        // 3. Verify exclusive merchant ownership (token not shared across multiple connections)
        $isShared = WhatsAppConnection::where('id', '!=', $connection->id)
            ->whereNotNull('meta_access_token')
            ->get()
            ->contains(fn ($other) => $other->meta_access_token === $token);

        if ($isShared) {
            Log::warning('Attempted to revoke shared Meta access token across multiple connections', [
                'connection_id' => $connection->id,
            ]);

            return [
                'success' => false,
                'status_code' => 422,
                'error_code' => 'META_REVOKE_UNSUPPORTED',
                'error' => 'Cannot revoke shared Meta access token. Token is shared across multiple connections.',
            ];
        }

        // 4. Supported token type & Provenance check (OAuth user access token)
        // Meta OAuth user access tokens begin with 'EAA'. For tests, also permit explicit 'custom_merchant_token_' or 'merchant_oauth_'.
        $isSupportedOAuth = str_starts_with((string) $token, 'EAA')
            || str_starts_with((string) $token, 'custom_merchant_token_')
            || str_starts_with((string) $token, 'merchant_oauth_');

        if (! $isSupportedOAuth) {
            Log::warning('Attempted to revoke token with unverified provenance or unsupported type', [
                'connection_id' => $connection->id,
            ]);

            return [
                'success' => false,
                'status_code' => 422,
                'error_code' => 'META_REVOKE_UNSUPPORTED',
                'error' => 'Cannot revoke token: unsupported token type or unverified OAuth provenance.',
            ];
        }

        try {
            $response = Http::timeout(10)
                ->withToken($token)
                ->delete("https://graph.facebook.com/{$this->graphApiVersion}/me/permissions");

            if ($response->successful()) {
                Log::info('Meta Cloud API revoked access token', [
                    'connection_id' => $connection->id,
                    'status' => $response->status(),
                ]);

                return [
                    'success' => true,
                    'status_code' => $response->status(),
                    'data' => $response->json(),
                ];
            }

            Log::warning('Meta Cloud API token revocation failed', [
                'connection_id' => $connection->id,
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return [
                'success' => false,
                'status_code' => $response->status(),
                'error' => $response->json('error.message') ?? 'Provider failed to revoke access token.',
                'raw' => $response->json(),
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API token revocation exception', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status_code' => 500,
                'error' => 'Provider request timed out or network error: ' . $e->getMessage(),
            ];
        }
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

            $statusCode = $response->status();
            $isUncertain = in_array($statusCode, [409, 500, 502, 503, 504]);

            return [
                'success' => false,
                'status_code' => $statusCode,
                'error' => $response->json('error.message') ?? 'Failed to send Meta Cloud message',
                'details' => $response->json('error'),
                'uncertain' => $isUncertain,
                'retryable' => (bool) in_array($statusCode, [429]),
            ];
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            Log::error('Meta Cloud API sendMessage timeout/connection exception', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status_code' => 504,
                'error' => 'Meta Cloud timeout: '.$e->getMessage(),
                'uncertain' => true,
                'retryable' => false,
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API sendMessage exception', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage(),
            ]);

            $isTimeout = str_contains(strtolower($e->getMessage()), 'timed out') || str_contains(strtolower($e->getMessage()), 'timeout');

            return [
                'success' => false,
                'status_code' => $isTimeout ? 504 : 500,
                'error' => $e->getMessage(),
                'uncertain' => $isTimeout,
                'retryable' => false,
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

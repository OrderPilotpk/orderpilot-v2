<?php

namespace App\Domain\WhatsApp\Services;

use App\Domain\WhatsApp\Contracts\WhatsAppGateway;
use App\Models\WhatsAppConnection;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaCloudGateway implements WhatsAppGateway
{
    private string $graphApiVersion;

    public function __construct()
    {
        $this->graphApiVersion = env('META_GRAPH_API_VERSION', 'v21.0');
    }

    /**
     * The token for this connection: the restaurant's own if it has one, otherwise the platform's system user token,
     * read from the server's secrets every time (so a rotated secret takes effect without reconnecting anyone).
     */
    public function tokenFor(WhatsAppConnection $connection): ?string
    {
        $token = $connection->meta_access_token;
        if (empty($token) || str_starts_with((string) $token, 'meta_access_token_')) {
            $token = config('services.meta.system_user_token');
        }

        return empty($token) ? null : (string) $token;
    }

    public function connect(WhatsAppConnection $connection): array
    {
        $token = $this->tokenFor($connection);
        if (empty($connection->meta_phone_number_id) || empty($token)) {
            return [
                'status' => 'disconnected',
                'error' => 'Missing Meta Cloud API credentials',
            ];
        }

        try {
            $response = Http::timeout(8)
                ->withToken($token)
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
                'response' => SensitiveDataRedactor::metaBody($response->json()),
            ]);

            return [
                'status' => 'failed',
                'error' => $response->json('error.message') ?? 'Invalid Meta Cloud credentials',
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API connect exception', ['error' => SensitiveDataRedactor::forLog($e->getMessage())]);
            return [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    public function disconnect(WhatsAppConnection $connection): bool
    {
        $token = $this->tokenFor($connection);

        // 1. Unsubscribe App from WABA (Removes app integration on business.facebook.com)
        if (!empty($connection->meta_waba_id) && !empty($token)) {
            try {
                $unsubWaba = Http::timeout(10)
                    ->withToken($token)
                    ->delete("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_waba_id}/subscribed_apps");

                Log::info('Meta Cloud API unsubscribed WABA on disconnect', [
                    'waba_id' => $connection->meta_waba_id,
                    'status' => $unsubWaba->status(),
                    'body' => SensitiveDataRedactor::metaBody($unsubWaba->json()),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Meta Cloud API WABA unsubscribe exception on disconnect', [
                    'waba_id' => $connection->meta_waba_id,
                    'error' => SensitiveDataRedactor::forLog($e->getMessage()),
                ]);
            }
        }

        // 2. Unsubscribe App from Phone Number
        if (!empty($connection->meta_phone_number_id) && !empty($token)) {
            try {
                $unsubPhone = Http::timeout(10)
                    ->withToken($token)
                    ->delete("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}/subscribed_apps");

                Log::info('Meta Cloud API unsubscribed phone on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'status' => $unsubPhone->status(),
                    'body' => SensitiveDataRedactor::metaBody($unsubPhone->json()),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Meta Cloud API phone unsubscribe exception on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'error' => SensitiveDataRedactor::forLog($e->getMessage()),
                ]);
            }
        }

        // 3. Deregister Phone Number from Meta Cloud API infrastructure
        if (!empty($connection->meta_phone_number_id) && !empty($token)) {
            try {
                $deregRes = Http::timeout(10)
                    ->withToken($token)
                    ->post("https://graph.facebook.com/{$this->graphApiVersion}/{$connection->meta_phone_number_id}/deregister");

                Log::info('Meta Cloud API deregister attempt on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'status' => $deregRes->status(),
                    'body' => SensitiveDataRedactor::metaBody($deregRes->json()),
                ]);
            } catch (\Throwable $e) {
                Log::warning('Meta Cloud API deregister exception on disconnect', [
                    'phone_number_id' => $connection->meta_phone_number_id,
                    'error' => SensitiveDataRedactor::forLog($e->getMessage()),
                ]);
            }
        }

        // Deliberately NOT revoking the token (DELETE /me/permissions). A token is never ours alone to revoke: it can be
        // the platform's shared system user token, and revoking it silently stopped every restaurant that relies on it
        // ("Error validating access token: The user has not authorized application ...") until a new one was pasted in.
        // Disconnecting only unsubscribes this restaurant's account and forgets its own token.

        $connection->update([
            'status' => 'disconnected',
            'coex_status' => 'disconnected',
            'display_phone_number' => null,
            'phone_number_id' => null,
            'meta_waba_id' => null,
            'meta_phone_number_id' => null,
            'meta_access_token' => null,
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
        $token = $this->tokenFor($connection);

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
                $this->clearTokenInvalid($connection);
                // Counted the moment Meta accepts it. Counting must never turn an accepted message into a failed send (a retry would
                // send it twice), so nothing that goes wrong here is allowed to leave this block.
                try {
                    app(\App\Domain\WhatsApp\Billing\MetaSentMessageRecorder::class)->record($connection, is_string($messageId) ? $messageId : null, ! empty($options['template_name']));
                } catch (\Throwable) {
                    // MetaSentMessageRecorder already logs its own failures; this guards against any other failure of the call itself
                }

                return [
                    'success' => true,
                    'message_id' => $messageId,
                    'messageId' => $messageId,
                    'raw' => $response->json(),
                ];
            }

            $metaError = (array) $response->json('error');
            Log::error('Meta Cloud API sendMessage failed', [
                'connection_id' => $connection->id,
                'to' => SensitiveDataRedactor::maskPhone($cleanPhone),
                'http_status' => $response->status(),
                'meta_error_code' => $metaError['code'] ?? null,
                'meta_error_subcode' => $metaError['error_subcode'] ?? $metaError['subcode'] ?? null,
                'meta_error_type' => $metaError['type'] ?? null,
                'meta_error_message' => SensitiveDataRedactor::redact((string) ($metaError['message'] ?? '')),
            ]);

            // Meta no longer accepts this connection's token (expired, or the session was invalidated): every
            // reply fails until the restaurant reconnects, so say so where the owner will see it.
            if ((int) ($metaError['code'] ?? 0) === 190 || $response->status() === 401) {
                $this->markTokenInvalid($connection, (string) ($metaError['message'] ?? 'Authentication Error'));
            }

            return [
                'success' => false,
                'error' => $response->json('error.message') ?? 'Failed to send Meta Cloud message',
                'details' => $response->json('error'),
                'status_code' => $response->status(),
                // Worth another attempt: rate limited or a Meta-side error. Everything else (bad token, no
                // permission, outside the 24 h window, invalid number) will fail the same way every time.
                'retryable' => $response->status() === 429 || $response->status() >= 500,
            ];
        } catch (\Throwable $e) {
            Log::error('Meta Cloud API sendMessage exception', [
                'connection_id' => $connection->id,
                'error' => SensitiveDataRedactor::forLog($e->getMessage()),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
                // A connection failure or timeout. Meta may rarely have accepted the message, so a retry
                // can duplicate it; losing a customer's reply is worse.
                'retryable' => $e instanceof \Illuminate\Http\Client\ConnectionException,
            ];
        }
    }

    /**
     * Shows "typing…" in the customer's WhatsApp while the bot works on the reply, and marks their message as read.
     * Meta keeps the indicator until a message is sent or 25 seconds pass. Best effort: never throws, never delays
     * the reply for more than a few seconds.
     */
    public function showTyping(WhatsAppConnection $connection, string $inboundWhatsAppMessageId): bool
    {
        $token = $this->tokenFor($connection);
        if (empty($connection->meta_phone_number_id) || empty($token) || $inboundWhatsAppMessageId === '') {
            return false;
        }

        // The typing indicator is newer than the version used for sending; it needs a recent Graph API version.
        $version = env('META_TYPING_GRAPH_API_VERSION', 'v23.0');

        try {
            $response = Http::timeout(3)
                ->withToken($token)
                ->post("https://graph.facebook.com/{$version}/{$connection->meta_phone_number_id}/messages", [
                    'messaging_product' => 'whatsapp',
                    'status' => 'read',
                    'message_id' => $inboundWhatsAppMessageId,
                    'typing_indicator' => ['type' => 'text'],
                ]);

            // One line per call, so "no typing on the phone" can be told apart from "Meta refused" in the logs.
            Log::info($response->successful() ? 'Meta typing indicator sent' : 'Meta typing indicator was not accepted', [
                'connection_id' => $connection->id,
                'graph_version' => $version,
                'http_status' => $response->status(),
                'meta_error_code' => $response->json('error.code'),
                'meta_error_message' => SensitiveDataRedactor::redact(mb_substr((string) $response->json('error.message'), 0, 200)),
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::info('Meta typing indicator failed', ['connection_id' => $connection->id, 'error' => class_basename($e)]);

            return false;
        }
    }

    public const TOKEN_INVALID_PREFIX = 'META_TOKEN_INVALID';

    private function markTokenInvalid(WhatsAppConnection $connection, string $metaMessage): void
    {
        $error = self::TOKEN_INVALID_PREFIX.': '.SensitiveDataRedactor::redact(mb_substr($metaMessage, 0, 300));
        if ($connection->exists && $connection->last_error !== $error) {
            $connection->forceFill(['last_error' => $error])->save();
        }
    }

    private function clearTokenInvalid(WhatsAppConnection $connection): void
    {
        if ($connection->exists && is_string($connection->last_error) && str_starts_with($connection->last_error, self::TOKEN_INVALID_PREFIX)) {
            $connection->forceFill(['last_error' => null])->save();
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
            $token = config('services.meta.system_user_token');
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
                    'response' => SensitiveDataRedactor::metaBody($urlRes->json()),
                ]);
                return null;
            }

            $downloadUrl = $urlRes->json('url');
            $mimeType = $urlRes->json('mime_type') ?? 'audio/ogg';

            if (empty($downloadUrl)) {
                Log::error('Meta Cloud API downloadMedia URL missing in Meta response', [
                    'media_id' => $mediaId,
                    'json' => SensitiveDataRedactor::metaBody($urlRes->json()),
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
                'error' => SensitiveDataRedactor::forLog($e->getMessage()),
            ]);
            return null;
        }
    }
}

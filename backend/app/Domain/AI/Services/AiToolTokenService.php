<?php

namespace App\Domain\AI\Services;

use App\Models\Business;
use App\Models\Conversation;
use Illuminate\Support\Facades\Config;

class AiToolTokenService
{
    private const DEFAULT_ALLOWED_TOOLS = [
        'search_catalog',
        'browse_catalog',
        'get_business_info',
        'search_knowledge',
        'get_cart',
        'add_to_cart',
        'remove_from_cart',
        'update_quantity',
        'create_order',
    ];

    /**
     * Generate a signed, short-lived tool token (5 minutes).
     */
    public function generateToken(
        string $businessId,
        string $conversationId,
        array $allowedTools = self::DEFAULT_ALLOWED_TOOLS,
        int $ttlSeconds = 300
    ): string {
        $payload = [
            'bid' => $businessId,
            'cid' => $conversationId,
            'tools' => $allowedTools,
            'exp' => time() + $ttlSeconds,
            'iat' => time(),
        ];

        $encodedPayload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encodedPayload, $this->getSigningKey());

        return $encodedPayload . '.' . $signature;
    }

    /**
     * Verify and extract claims from the tool token.
     * Throws InvalidArgumentException or returns claims.
     */
    public function verifyToken(string $token, ?string $requiredTool = null): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            throw new \InvalidArgumentException('Malformed tool token.');
        }

        [$encodedPayload, $providedSignature] = $parts;

        $expectedSignature = hash_hmac('sha256', $encodedPayload, $this->getSigningKey());
        if (!hash_equals($expectedSignature, $providedSignature)) {
            throw new \InvalidArgumentException('Invalid tool token signature.');
        }

        $decoded = base64_decode(strtr($encodedPayload, '-_', '+/'));
        $payload = json_decode($decoded, true);

        if (!$payload || !isset($payload['bid'], $payload['cid'], $payload['exp'])) {
            throw new \InvalidArgumentException('Invalid tool token payload.');
        }

        if (time() > $payload['exp']) {
            throw new \InvalidArgumentException('Tool token has expired.');
        }

        if ($requiredTool !== null) {
            $allowed = $payload['tools'] ?? [];
            if (!in_array($requiredTool, $allowed, true)) {
                throw new \InvalidArgumentException("Tool '{$requiredTool}' is not permitted by this token.");
            }
        }

        return [
            'business_id' => $payload['bid'],
            'conversation_id' => $payload['cid'],
            'allowed_tools' => $payload['tools'] ?? [],
            'expires_at' => $payload['exp'],
        ];
    }

    private function getSigningKey(): string
    {
        $key = Config::get('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }
        return $key ?: 'orderpilot_default_secret_key_32_chars';
    }
}

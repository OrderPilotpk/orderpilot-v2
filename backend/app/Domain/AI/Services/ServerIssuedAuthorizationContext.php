<?php

namespace App\Domain\AI\Services;

use App\Models\Business;
use App\Models\Conversation;
use InvalidArgumentException;

/**
 * Server-issued authorization context for internal application operations.
 *
 * Cannot be constructed or forged from LLM tool arguments, model output,
 * inbound customer payloads, or arbitrary caller-supplied parameter arrays.
 * Scoped strictly to the specific business, conversation, and operation.
 */
final class ServerIssuedAuthorizationContext
{
    public const OP_DELIVERY_PROVENANCE = 'delivery_address_provenance';
    public const OP_SYSTEM_ORDER = 'system_order_creation';
    public const OP_CART_REPLY = 'authoritative_cart_reply';
    public const OP_ITEM_PROPOSAL_ACCEPT = 'item_proposal_accept';

    private function __construct(
        public readonly string $businessId,
        public readonly string $conversationId,
        public readonly string $operation,
        public readonly string $signature,
        public readonly int $issuedAt
    ) {}

    /**
     * Issue an authorization context strictly from trusted server internal code.
     */
    public static function issue(
        string|int $businessId,
        string|int $conversationId,
        string $operation = self::OP_DELIVERY_PROVENANCE
    ): self {
        $bizId = (string) $businessId;
        $convId = (string) $conversationId;

        if ($bizId === '' || $convId === '') {
            throw new InvalidArgumentException('Business ID and Conversation ID are required to issue authorization context.');
        }

        $issuedAt = time();
        $payload = self::buildPayload($bizId, $convId, $operation, $issuedAt);
        $signature = hash_hmac('sha256', $payload, (string) config('app.key'));

        return new self($bizId, $convId, $operation, $signature, $issuedAt);
    }

    /**
     * Verify whether an authorization context matches the expected business, conversation, and operation.
     */
    public function verify(
        string|int $expectedBusinessId,
        string|int $expectedConversationId,
        string $expectedOperation = self::OP_DELIVERY_PROVENANCE
    ): bool {
        $expBiz = (string) $expectedBusinessId;
        $expConv = (string) $expectedConversationId;

        if ($this->businessId !== $expBiz || $this->conversationId !== $expConv) {
            return false;
        }

        if ($this->operation !== $expectedOperation) {
            return false;
        }

        // Expire after 10 minutes (600 seconds)
        if (time() - $this->issuedAt > 600 || $this->issuedAt > time() + 60) {
            return false;
        }

        $expectedPayload = self::buildPayload($this->businessId, $this->conversationId, $this->operation, $this->issuedAt);
        $expectedSignature = hash_hmac('sha256', $expectedPayload, (string) config('app.key'));

        return hash_equals($expectedSignature, $this->signature);
    }

    private static function buildPayload(string $businessId, string $conversationId, string $operation, int $issuedAt): string
    {
        return "orderpilot_internal_auth|{$businessId}|{$conversationId}|{$operation}|{$issuedAt}";
    }
}

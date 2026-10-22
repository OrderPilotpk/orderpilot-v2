<?php

namespace App\Domain\AI\Evaluation;

/**
 * Everything observable about one customer turn: what the customer saw, what the
 * model called, what the provider was charged for, and the resulting backend state.
 */
final class TurnObservation
{
    /**
     * @param  array<int, string>  $replies
     * @param  array<int, array{name: string, status: string}>  $toolCalls
     * @param  array<int, array<string, mixed>>  $llmCalls
     * @param  array<string, mixed>  $cartBefore
     * @param  array<string, mixed>  $cartAfter
     * @param  array<int, array<string, mixed>>  $orders
     * @param  array<int, string>  $systemAlerts  Internal operator alerts; never shown to the customer
     */
    public function __construct(
        public readonly int $index,
        public readonly ?string $customerText,
        public readonly bool $replayed,
        public readonly array $replies,
        public readonly string $path,
        public readonly array $toolCalls,
        public readonly array $llmCalls,
        public readonly int $latencyMs,
        public readonly array $cartBefore,
        public readonly array $cartAfter,
        public readonly int $ordersBefore,
        public readonly array $orders,
        public readonly string $handlingMode,
        public readonly bool $awaitingConfirmation,
        public readonly ?string $error,
        public readonly array $systemAlerts = [],
    ) {}

    /** @return array<string, mixed>|null */
    public function latestOrder(): ?array
    {
        return $this->orders === [] ? null : $this->orders[array_key_last($this->orders)];
    }

    public function replyText(): string
    {
        return implode("\n", $this->replies);
    }

    /** @return array<int, string> */
    public function toolNames(): array
    {
        return array_values(array_map(fn (array $c) => $c['name'], $this->toolCalls));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'customer' => $this->customerText,
            'replayed' => $this->replayed,
            'replies' => $this->replies,
            'path' => $this->path,
            'tool_calls' => $this->toolCalls,
            'llm_calls' => $this->llmCalls,
            'latency_ms' => $this->latencyMs,
            'cart_after' => $this->cartAfter,
            'orders' => $this->orders,
            'handling_mode' => $this->handlingMode,
            'awaiting_confirmation' => $this->awaitingConfirmation,
            'error' => $this->error,
            'system_alerts' => $this->systemAlerts,
        ];
    }
}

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
     * @param  ?string  $mainAgent  Stand-in that replaced the main agent's model for this turn, if any
     * @param  array<int, array<string, mixed>>  $confirmationsBefore  Agent confirmation requests before the turn
     * @param  array<int, array<string, mixed>>  $confirmations  Agent confirmation requests after the turn
     * @param  array<int, string>  $toolOutputs  This turn's tool calls with their results, as returned to the model
     * @param  array<int, string>  $evidence  Business facts and every tool result so far in the conversation
     * @param  array<int, string>  $transcript  Dialogue before this turn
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
        public readonly ?string $mainAgent = null,
        public readonly array $confirmationsBefore = [],
        public readonly array $confirmations = [],
        public readonly array $toolOutputs = [],
        public readonly array $evidence = [],
        public readonly array $transcript = [],
    ) {}

    /** @return array<string, mixed>|null The last confirm_order call in this turn */
    public function confirmCall(): ?array
    {
        $calls = array_values(array_filter($this->toolCalls, fn (array $c) => $c['name'] === 'confirm_order'));

        return $calls === [] ? null : end($calls);
    }

    public function consumedConfirmations(bool $before = false): int
    {
        return count(array_filter($before ? $this->confirmationsBefore : $this->confirmations, fn (array $c) => $c['consumed']));
    }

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
            'main_agent' => $this->mainAgent,
            'confirmations' => $this->confirmations,
            'tool_outputs' => $this->toolOutputs,
        ];
    }
}

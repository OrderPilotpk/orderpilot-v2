<?php

namespace Tests\Support;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiToolCallDTO;
use App\Domain\AI\Metering\AiProviderCallContext;

/** Scripted provider: returns queued responses and records every request it receives. */
class ScriptedLlm implements AiLlmClient
{
    /** @var array<int, array{messages: array, tools: array, system: ?string, model: ?string}> */
    public array $requests = [];

    /** @param  array<int, AiLlmResponse|\Throwable>  $script */
    public function __construct(private array $script) {}

    public static function tool(string $name, array $args, string $id = 'call_1'): AiLlmResponse
    {
        return new AiLlmResponse(toolCalls: [new AiToolCallDTO($name, $args, $id)], provider: 'scripted', model: 'scripted', stopReason: 'tool_use');
    }

    /** @param  array<int, array{0: string, 1: array}>  $calls */
    public static function tools(array $calls): AiLlmResponse
    {
        $dtos = [];
        foreach ($calls as $index => [$name, $args]) {
            $dtos[] = new AiToolCallDTO($name, $args, 'call_'.($index + 1));
        }

        return new AiLlmResponse(toolCalls: $dtos, provider: 'scripted', model: 'scripted', stopReason: 'tool_use');
    }

    public static function text(string $text, string $stopReason = 'end_turn'): AiLlmResponse
    {
        return new AiLlmResponse(text: $text, provider: 'scripted', model: 'scripted', stopReason: $stopReason);
    }

    /** Appends responses for the next turn. */
    public function then(array $responses): self
    {
        array_push($this->script, ...$responses);

        return $this;
    }

    public function generateContent(array $messages, array $tools = [], ?string $systemInstruction = null, ?AiProviderCallContext $meteringContext = null): AiLlmResponse
    {
        $this->requests[] = ['messages' => $messages, 'tools' => array_map(fn ($t) => $t->name, $tools), 'system' => $systemInstruction, 'model' => $meteringContext?->requestedModel];
        $next = count($this->script) > 1 ? array_shift($this->script) : $this->script[0];
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function getModel(): string
    {
        return 'scripted';
    }

    /** Tool result payloads sent to the model in the given request. */
    public function toolResults(int $request): array
    {
        $results = [];
        foreach ($this->requests[$request]['messages'] as $message) {
            foreach ($message->parts as $part) {
                if ($part->type === 'tool_result') {
                    $results[] = $part->toolResult;
                }
            }
        }

        return $results;
    }

    /** The tool result payloads of the latest tool step in the given request. */
    public function lastToolResults(int $request): array
    {
        $messages = $this->requests[$request]['messages'];
        $last = end($messages);

        return array_values(array_map(fn ($p) => $p->toolResult, array_filter($last->parts, fn ($p) => $p->type === 'tool_result')));
    }
}

<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Integration\AgentUsageLimits;
use App\Domain\Agent\Tools\AgentTool;
use App\Domain\Agent\Tools\ToolArgumentValidator;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\Agent\Tools\ToolResult;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\DTOs\AiToolDefinition;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\AiResponseSanitizer;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Provider-independent, category-neutral agent loop.
 *
 * The model interprets the customer and chooses tools; the kernel only checks
 * that each call is to an exposed tool of an allowed tier with valid arguments,
 * executes it with server-owned context, and bounds the loop. It never rewrites
 * the model's reply: a turn either produces the model's own answer or a fixed
 * safe fallback.
 */
class AgentKernel
{
    public const FAILURE_PROVIDER = 'provider_error';

    public const FAILURE_STEP_LIMIT = 'tool_step_limit';

    public const FAILURE_EMPTY = 'empty_reply';

    public const FAILURE_TRUNCATED = 'truncated_reply';

    public function __construct(
        private readonly AiLlmClient $llm,
        private readonly ToolArgumentValidator $validator = new ToolArgumentValidator,
    ) {}

    public function respond(AgentContext $context, AiProviderCallContext $metering): AgentTurnResult
    {
        $tools = $context->capabilities->tools;
        $definitions = array_values(array_map(
            fn ($tool) => new AiToolDefinition($tool->name(), $tool->description(), $tool->parameters()),
            $tools
        ));
        // Tool-initiated model calls are metered under the same run, on a separate turn index.
        $toolContext = new ToolContext($context->business, $context->conversation, (string) $context->inbound->id, $metering->forTurn(100));

        $messages = $context->history;
        $messages[] = AiMessage::user(app(AgentUsageLimits::class)->cap((string) $context->inbound->content));

        $maxSteps = max(1, (int) Config::get('agent.kernel.max_tool_steps', 4));
        $maxCallsPerStep = max(1, (int) Config::get('agent.kernel.max_tool_calls_per_step', 4));
        $toolCalls = [];
        $signals = [];
        $modelCalls = 0;
        $provider = null;
        $model = null;
        $stopReason = null;

        // One extra model call is allowed after the last tool step so it can answer.
        // Tool definitions are always sent: providers reject tool results without them.
        for ($step = 1; $step <= $maxSteps + 1; $step++) {
            try {
                $response = $this->llm->generateContent(
                    $messages,
                    $definitions,
                    $context->systemInstruction,
                    $metering->forTurn($step),
                );
            } catch (Throwable $e) {
                Log::warning('Agent kernel provider call failed: '.SensitiveDataRedactor::redact($e->getMessage()), [
                    'conversation_id' => (string) $context->conversation->id,
                    'step' => $step,
                ]);

                return $this->fallback($toolCalls, $modelCalls, $stopReason, self::FAILURE_PROVIDER, $signals, $provider, $model);
            }

            $modelCalls++;
            $provider = $response->provider ?? $provider;
            $model = $response->model ?? $model;
            $stopReason = $response->stopReason;

            if (! $response->hasToolCalls()) {
                if ($response->isTruncated()) {
                    return $this->fallback($toolCalls, $modelCalls, $stopReason, self::FAILURE_TRUNCATED, $signals, $provider, $model);
                }

                $reply = trim((string) (AiResponseSanitizer::sanitize((string) ($response->text ?? '')) ?? ''));
                if ($reply === '') {
                    return $this->fallback($toolCalls, $modelCalls, $stopReason, self::FAILURE_EMPTY, $signals, $provider, $model);
                }

                return new AgentTurnResult($reply, $toolCalls, $modelCalls, $stopReason, null, $signals, $provider, $model);
            }

            if ($step > $maxSteps) {
                break;
            }

            $messages[] = $response->assistantMessage
                ?? AiMessage::assistant(array_map(fn ($c) => AiMessagePart::toolCall($c->name, $c->args, $c->id), $response->toolCalls));

            $resultParts = [];
            foreach (array_values($response->toolCalls) as $index => $call) {
                $result = $index < $maxCallsPerStep
                    ? $this->runTool($call->name, $call->args, $tools, $toolContext)
                    : ToolResult::rejected('Too many tool calls in one step; ask for fewer at a time.');

                foreach ($result->signals as $signal => $value) {
                    $signals[$signal][] = (string) $value;
                }

                $payload = $this->boundedPayload($result);
                $toolCalls[] = [
                    'name' => (string) $call->name,
                    // What the model actually received: an oversized result is recorded as rejected.
                    'status' => (string) ($payload['status'] ?? $result->status),
                    'tier' => isset($tools[$call->name]) ? $tools[$call->name]->tier()->value : null,
                    'arguments' => is_array($call->args) ? $call->args : [],
                    'result' => $payload,
                ];
                $resultParts[] = AiMessagePart::toolResult((string) $call->name, $payload, $call->id);
            }

            $messages[] = AiMessage::tool($resultParts);
        }

        return $this->fallback($toolCalls, $modelCalls, $stopReason, self::FAILURE_STEP_LIMIT, $signals, $provider, $model);
    }

    /** @param  array<string, AgentTool>  $tools */
    private function runTool(string $name, mixed $arguments, array $tools, ToolContext $context): ToolResult
    {
        $tool = $tools[$name] ?? null;
        if ($tool === null) {
            return ToolResult::rejected("Tool '{$name}' is not available.");
        }

        $allowedTiers = array_map(fn ($t) => ToolTier::from($t), (array) Config::get('agent.kernel.allowed_tool_tiers', ['read']));
        if (! in_array($tool->tier(), $allowedTiers, true)) {
            return ToolResult::rejected("Tool '{$name}' is not available.");
        }

        $errors = $this->validator->validate($arguments, $tool->parameters());
        if ($errors !== []) {
            return ToolResult::rejected('Invalid arguments: '.implode('; ', $errors).'.');
        }

        try {
            return $tool->execute($arguments, $context);
        } catch (Throwable $e) {
            Log::warning("Agent tool {$name} failed: ".SensitiveDataRedactor::redact($e->getMessage()), [
                'business_id' => $context->businessId(),
            ]);

            return ToolResult::error('The lookup failed. Do not guess the answer; tell the customer you could not check right now.');
        }
    }

    /** @return array<string, mixed> */
    private function boundedPayload(ToolResult $result): array
    {
        $payload = $result->forModel();
        $limit = (int) Config::get('agent.kernel.max_tool_result_chars', 12000);

        if (strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE)) > $limit) {
            return ToolResult::rejected('The result was too large. Ask for something more specific.')->forModel();
        }

        return $payload;
    }

    private function fallback(array $toolCalls, int $modelCalls, ?string $stopReason, string $failure, array $signals, ?string $provider, ?string $model): AgentTurnResult
    {
        return new AgentTurnResult(
            (string) Config::get('agent.kernel.fallback_reply'),
            $toolCalls,
            $modelCalls,
            $stopReason,
            $failure,
            $signals,
            $provider,
            $model,
        );
    }
}

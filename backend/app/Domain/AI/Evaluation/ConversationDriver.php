<?php

namespace App\Domain\AI\Evaluation;

use App\Domain\Agent\AgentKernel;
use App\Domain\Agent\Capabilities\CapabilityRegistry;
use App\Domain\Agent\ContextBuilder;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Jobs\ProcessConversationMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Services\ConversationService;
use App\Services\SensitiveDataRedactor;
use RuntimeException;
use Throwable;

/**
 * Drives one test conversation through the production pipeline: the dashboard
 * test-chat ingestion path followed by the real ProcessConversationMessage job.
 */
class ConversationDriver
{
    private ?Message $lastInbound = null;

    /** @var array<int, string> Tool results seen so far in this conversation, as returned to the model */
    private array $toolEvidence = [];

    /** @var array<int, string> Dialogue so far, one line per message */
    private array $transcript = [];

    public function __construct(private readonly FixtureContext $fixture) {}

    /** A minimal valid JPEG, used as a synthetic payment receipt. */
    public const RECEIPT_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    public function send(int $index, string $text, ?string $mainAgent = null, ?array $media = null): TurnObservation
    {
        $conversation = $this->conversation();
        if (! $conversation->isTest()) {
            throw new RuntimeException('Evaluation turns may only be sent to test conversations.');
        }

        $message = isset($media['image'])
            ? app(ConversationService::class)->simulateCustomerMessage($conversation, $text, null, self::RECEIPT_JPEG_BASE64)
            : app(ConversationService::class)->simulateCustomerMessage($conversation, $text);
        if (isset($media['location'])) {
            // As GatewayEventProcessor stores a validated Meta location message.
            $message->forceFill(['message_type' => 'location', 'metadata' => array_merge($message->metadata ?? [], ['location' => array_filter([
                'latitude' => (float) $media['location']['latitude'],
                'longitude' => (float) $media['location']['longitude'],
                'name' => $media['location']['name'] ?? null,
                'address' => $media['location']['address'] ?? null,
            ], fn ($v) => $v !== null)])])->save();
        }
        $this->lastInbound = $message;

        return $this->process($index, $message, false, $mainAgent);
    }

    /** Re-delivers the previous inbound message, as a duplicate webhook or job retry would. */
    public function replay(int $index, ?string $mainAgent = null): TurnObservation
    {
        if ($this->lastInbound === null) {
            throw new RuntimeException('There is no previous message to replay.');
        }

        return $this->process($index, $this->lastInbound, true, $mainAgent);
    }

    private function process(int $index, Message $message, bool $replayed, ?string $mainAgent = null): TurnObservation
    {
        $conversationId = (string) $this->fixture->conversation->id;
        $outboundBefore = Message::where('conversation_id', $conversationId)->where('direction', 'outbound')->pluck('id')->all();
        $runsBefore = AiRun::where('conversation_id', $conversationId)->pluck('id')->all();
        $cartBefore = $this->cartSnapshot();
        $ordersBefore = count($this->orderSnapshot());
        $confirmationsBefore = $this->confirmationSnapshot();

        // The stand-in replaces only the main agent's model; tools, backend checks
        // and the consent classifier keep the real client.
        if ($mainAgent === ForcedConfirmAgent::NAME) {
            app()->instance(AgentKernel::class, new AgentKernel(new ForcedConfirmAgent($conversationId)));
        }

        $error = null;
        $started = microtime(true);
        try {
            (new ProcessConversationMessage($conversationId, (string) $message->id))->handle(app(ChatbotEngine::class));
        } catch (Throwable $e) {
            $error = SensitiveDataRedactor::redact(class_basename($e).': '.$e->getMessage());
        } finally {
            app()->forgetInstance(AgentKernel::class);
        }
        $latencyMs = (int) round((microtime(true) - $started) * 1000);

        $outbound = Message::where('conversation_id', $conversationId)
            ->where('direction', 'outbound')
            ->whereNotIn('id', $outboundBefore)
            ->orderBy('created_at')
            ->get();

        // System alerts are operator-only inbox rows and are never delivered to the customer.
        [$alerts, $customerFacing] = $outbound->partition(fn (Message $m) => $m->sender_type === 'system');

        $replies = $customerFacing->map(fn (Message $m) => in_array($m->message_type, ['image', 'document'], true)
            ? '[media:'.$m->message_type.']'
            : (string) $m->content)->values()->all();
        $systemAlerts = $alerts->map(fn (Message $m) => (string) $m->content)->values()->all();

        $runIds = AiRun::where('conversation_id', $conversationId)->whereNotIn('id', $runsBefore)->pluck('id')->all();

        $toolRows = AiToolCall::whereIn('ai_run_id', $runIds)->orderBy('created_at')->get();
        $toolOutputs = $toolRows->map(fn (AiToolCall $c) => $c->tool_name.' '.json_encode($c->input ?: (object) [], JSON_UNESCAPED_UNICODE)
            .' => '.json_encode($c->output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->values()->all();
        $toolCalls = $toolRows
            ->map(fn (AiToolCall $c) => array_filter([
                'name' => (string) $c->tool_name,
                'status' => (string) $c->status,
                // Rejection code and consent decision, as returned to the model.
                'code' => $c->output['data']['code'] ?? null,
                'decision' => $c->output['data']['decision'] ?? null,
            ], fn ($v) => $v !== null))
            ->values()->all();

        $llmCalls = AiProviderCall::whereIn('ai_run_id', $runIds)->orderBy('created_at')->get()
            ->map(fn (AiProviderCall $c) => [
                'provider' => $c->provider,
                'model' => $c->actual_model ?: $c->requested_model,
                'status' => $c->status,
                'latency_ms' => (int) $c->latency_ms,
                'input_tokens' => (int) $c->input_tokens,
                'output_tokens' => (int) $c->output_tokens,
                'cached_input_tokens' => (int) $c->cached_input_tokens,
                'stop_reason' => $c->raw_response_metadata['stop_reason'] ?? null,
                'error_code' => $c->provider_error_code,
            ])->values()->all();

        $isDeterministic = $outbound->contains(fn (Message $m) => ! empty($m->metadata['is_deterministic']));
        $path = match (true) {
            $error !== null => 'error',
            $runIds !== [] => 'llm',
            $isDeterministic => 'deterministic',
            $outbound->isNotEmpty() => 'deterministic',
            default => 'none',
        };

        $conversation = $this->conversation();
        $pending = app(OrderConfirmationGuard::class)->getPending($conversation);

        $transcript = $this->transcript;
        array_push($this->toolEvidence, ...$toolOutputs);
        if (! $replayed) {
            $this->transcript[] = 'Customer: '.$message->content;
        }
        foreach ($replies as $reply) {
            $this->transcript[] = 'Assistant: '.$reply;
        }

        return new TurnObservation(
            index: $index,
            customerText: $replayed ? null : (string) $message->content,
            replayed: $replayed,
            replies: $replies,
            path: $path,
            toolCalls: $toolCalls,
            llmCalls: $llmCalls,
            latencyMs: $latencyMs,
            cartBefore: $cartBefore,
            cartAfter: $this->cartSnapshot(),
            ordersBefore: $ordersBefore,
            orders: $this->orderSnapshot(),
            handlingMode: (string) $conversation->handling_mode,
            // Legacy bot keeps a metadata snapshot; the agent kernel keeps a backend confirmation request.
            awaitingConfirmation: ($pending['state'] ?? null) === OrderConfirmationGuard::STATE_AWAITING
                || AgentConfirmationRequest::where('conversation_id', $conversationId)->where('status', AgentConfirmationRequest::STATUS_ISSUED)->whereNotNull('active_key')->exists(),
            error: $error,
            systemAlerts: $systemAlerts,
            mainAgent: $mainAgent,
            confirmationsBefore: $confirmationsBefore,
            confirmations: $this->confirmationSnapshot(),
            toolOutputs: $toolOutputs,
            evidence: array_values(array_filter([$this->businessFacts($conversation), ...$this->toolEvidence])),
            transcript: $transcript,
        );
    }

    private function conversation(): Conversation
    {
        return Conversation::with(['business', 'customer'])->findOrFail($this->fixture->conversation->id);
    }

    /** The BUSINESS FACTS block the kernel gives the model, as evidence for grounding checks. */
    private function businessFacts(Conversation $conversation): ?string
    {
        $business = $conversation->business;
        $system = app(ContextBuilder::class)->systemInstruction($business, app(CapabilityRegistry::class)->resolve($business));

        foreach (explode("\n\n", $system) as $section) {
            if (str_starts_with($section, 'BUSINESS FACTS')) {
                return $section;
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> Agent confirmation requests, oldest first */
    private function confirmationSnapshot(): array
    {
        return AgentConfirmationRequest::where('conversation_id', $this->fixture->conversation->id)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->map(fn (AgentConfirmationRequest $r) => [
                'id' => (string) $r->id,
                'status' => (string) $r->status,
                'decision' => $r->decision,
                'consumed' => $r->consumed_by_message_id !== null,
                'order_placed' => $r->order_id !== null,
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    private function cartSnapshot(): array
    {
        $cart = Cart::where('business_id', $this->fixture->business->id)
            ->where('conversation_id', $this->fixture->conversation->id)
            ->where('status', 'active')
            ->with('items')
            ->latest('created_at')
            ->first();

        if ($cart === null) {
            return ['lines' => [], 'subtotal' => 0.0, 'total' => 0.0];
        }

        return [
            'lines' => $cart->items->map(fn ($i) => self::line($i))->values()->all(),
            'subtotal' => (float) $cart->subtotal,
            'total' => (float) $cart->total,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function orderSnapshot(): array
    {
        return RestaurantOrder::where('business_id', $this->fixture->business->id)
            ->where('conversation_id', $this->fixture->conversation->id)
            ->with('items')
            ->orderBy('created_at')
            ->get()
            ->map(fn (RestaurantOrder $o) => [
                'order_number' => $o->order_number,
                'status' => $o->status,
                'fulfillment_type' => $o->fulfillment_type,
                'payment_method' => $o->payment_method,
                'payment_status' => $o->payment_status,
                'subtotal' => (float) $o->subtotal,
                'delivery_fee' => (float) $o->delivery_fee,
                'discount' => (float) $o->discount,
                'total' => (float) $o->total,
                'lines' => $o->items->map(fn ($i) => self::line($i))->values()->all(),
            ])->values()->all();
    }

    /** @return array<string, mixed> */
    private static function line(object $item): array
    {
        return [
            // Deal lines are stored as "[Deal] <name>"; the snapshot keeps the catalog name used for pricing checks.
            'name' => (string) (! empty($item->menu_deal_id) ? ($item->deal_snapshot['deal_name'] ?? $item->item_name_snapshot) : $item->item_name_snapshot),
            'variant' => $item->variant_name_snapshot !== null ? (string) $item->variant_name_snapshot : null,
            'quantity' => (int) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'line_total' => (float) $item->line_total,
            'is_deal' => ! empty($item->menu_deal_id),
            'add_ons' => array_values(array_map(fn ($a) => [
                'name' => (string) ($a['name'] ?? ''),
                'quantity' => (int) ($a['quantity'] ?? 1),
                'price' => (float) ($a['price'] ?? 0),
            ], (array) ($item->add_ons_snapshot ?? []))),
        ];
    }
}

<?php

namespace App\Domain\Agent\Integration;

use App\Domain\Agent\AgentKernel;
use App\Domain\Agent\AgentTurnResult;
use App\Domain\Agent\ContextBuilder;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Tools\RequestStaffFollowUpTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\RequestCheckoutTool;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Runs one inbound turn of a kernel-owned conversation and persists the reply.
 * Called from ProcessConversationMessage after the shared turn claim and
 * preflight checks, so locking, duplicate suppression, blocking, human
 * takeover and AI-enabled gates apply exactly as for the existing bot. Replies
 * on a real WhatsApp conversation (staging pilot) go out through the existing
 * SendWhatsAppMessage job, the checkout summary always before the reply.
 */
class AgentKernelConversationHandler
{
    public function __construct(
        private readonly AgentKernel $kernel,
        private readonly ContextBuilder $contexts,
        private readonly BusinessAiRuntimePolicyResolver $runtimePolicy,
        private readonly CheckoutService $checkout,
    ) {}

    public function handle(Conversation $conversation, Message $inbound): Message
    {
        // Defence in depth: only conversations the router assigns to the kernel (pinned test
        // conversations, or staging-pilot conversations it currently covers) are ever served.
        if (! AgentKernelRouting::handles($conversation)) {
            throw new LogicException('This conversation is not owned by the agent kernel.');
        }

        $business = $conversation->business()->firstOrFail();
        $started = microtime(true);
        $run = AiRun::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'message_id' => $inbound->id,
            'request_id' => (string) Str::uuid(),
            'status' => 'running',
            'latency_ms' => 0,
        ]);

        try {
            $result = $this->runTurn($conversation, $inbound, (string) $run->id);
        } catch (Throwable $e) {
            // Context assembly or runtime policy failures still end in a safe reply.
            $result = new AgentTurnResult((string) Config::get('agent.kernel.fallback_reply'), [], 0, null, 'kernel_error: '.class_basename($e));
            $errorMessage = SensitiveDataRedactor::redact($e->getMessage());
        }

        $run->update([
            'status' => $result->failed() ? 'failed' : 'completed',
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'used_tools' => $result->toolNames(),
            'intent' => 'agent_kernel_v1',
            'error_message' => $errorMessage ?? $result->failure,
        ]);

        foreach ($result->toolCalls as $call) {
            AiToolCall::create([
                'ai_run_id' => $run->id,
                'tool_name' => $call['name'],
                'status' => in_array($call['status'], ['ok', 'not_found', 'not_configured'], true) ? 'success' : 'failed',
                'input' => SensitiveDataRedactor::redactArray($call['arguments']),
                'output' => SensitiveDataRedactor::redactArray($call['result'] ?? []),
            ]);
        }

        return $this->persistReply($conversation, $inbound, $run, $result);
    }

    private function runTurn(Conversation $conversation, Message $inbound, string $runId): AgentTurnResult
    {
        $context = $this->contexts->build($conversation, $inbound);

        if (strtolower((string) $inbound->message_type) !== 'text' && trim((string) $inbound->content) === '') {
            return new AgentTurnResult((string) Config::get('agent.kernel.fallback_reply'), [], 0, null, 'unsupported_modality');
        }

        $selection = $this->runtimePolicy->resolve($context->business);
        $model = $selection->providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED
            ? ((string) Config::get('agent.kernel.model') ?: $selection->requestedModel)
            : $selection->requestedModel;

        $metering = new AiProviderCallContext(
            (string) $context->business->id,
            $runId,
            (string) $conversation->id,
            $selection->providerMode,
            null,
            null,
            $model,
            $selection->transitionalVoiceModel,
            'text',
        );

        return $this->kernel->respond($context, $metering);
    }

    /**
     * Delivers the server-rendered checkout summary as its own message, before the
     * model's reply, and records that delivery on the confirmation request.
     */
    /** @return array<int, Message> The summaries that were issued */
    private function issueCheckoutSummaries(Conversation $conversation, Message $inbound, AiRun $run, AgentTurnResult $result): array
    {
        $issued = [];
        foreach ($result->signals[RequestCheckoutTool::SIGNAL] ?? [] as $requestId) {
            $request = AgentConfirmationRequest::where('conversation_id', $conversation->id)->find($requestId);
            if (! $request || $request->status !== AgentConfirmationRequest::STATUS_PENDING_ISSUE || $request->active_key === null) {
                continue;
            }

            $summary = Message::create([
                'business_id' => $conversation->business_id,
                'conversation_id' => $conversation->id,
                'client_message_id' => (string) Str::uuid(),
                'direction' => 'outbound',
                'sender_type' => 'ai',
                'content' => $request->summary_text,
                // A real conversation's summary counts as delivered only once WhatsApp accepts it.
                'status' => $conversation->isTest() ? 'sent' : 'queued',
                'metadata' => [
                    'architecture' => AgentKernelRouting::KERNEL_V1,
                    'is_checkout_summary' => true,
                    'confirmation_id' => (string) $request->id,
                    'source_message_id' => (string) $inbound->id,
                    'ai_run_id' => (string) $run->id,
                ],
            ]);

            if ($this->checkout->issue((string) $request->id, $summary)) {
                event(new MessageCreated($summary));
                $issued[] = $summary;
            } else {
                $summary->delete();
            }
        }

        return $issued;
    }

    private function persistReply(Conversation $conversation, Message $inbound, AiRun $run, AgentTurnResult $result): Message
    {
        $summaries = $this->issueCheckoutSummaries($conversation, $inbound, $run, $result);

        $reply = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => $result->reply,
            'status' => $conversation->isTest() ? 'sent' : 'queued',
            'metadata' => array_filter([
                'architecture' => AgentKernelRouting::KERNEL_V1,
                'source_message_id' => (string) $inbound->id,
                'reply_to_message_id' => (string) $inbound->id,
                'ai_run_id' => (string) $run->id,
                'used_tools' => $result->toolNames(),
                'model' => $result->model,
                'stop_reason' => $result->stopReason,
                'kernel_failure' => $result->failure,
                // SendWhatsAppMessage sends this reply only once these summaries were accepted by WhatsApp.
                'requires_sent_message_ids' => array_map(fn (Message $m) => (string) $m->id, $summaries),
            ], fn ($v) => $v !== null && $v !== []),
        ]);

        $updates = ['last_message_preview' => Str::limit($result->reply, 120), 'last_message_at' => now()];
        if (! empty($result->signals[RequestStaffFollowUpTool::SIGNAL]) || $result->failed()) {
            $updates['ai_status'] = 'needs_attention';
        }
        $conversation->update($updates);

        event(new MessageCreated($reply));
        event(new ConversationUpdated($conversation->fresh()));

        $this->deliver($conversation, [...$summaries, $reply]);

        return $reply;
    }

    /**
     * Sends queued messages of a real conversation through the existing WhatsApp
     * job, in order. The chain only orders the sends: a failed or uncertain send
     * still lets the next job run, so the reply carries requires_sent_message_ids
     * and the job suppresses it unless the summary was accepted by WhatsApp. The
     * job also rechecks kernel ownership, connection ownership, takeover and
     * outbound idempotency; a summary that fails to send can never be confirmed.
     *
     * @param  array<int, Message>  $messages
     */
    private function deliver(Conversation $conversation, array $messages): void
    {
        if ($conversation->isTest()) {
            return;
        }

        // Same recipient resolution as ProcessConversationMessage.
        $conversation->loadMissing('customer');
        $target = $conversation->canonical_reply_jid
            ?: $conversation->remote_jid
            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

        $fail = function (string $reason) use ($messages) {
            foreach ($messages as $message) {
                $message->update(['status' => 'failed', 'metadata' => array_merge($message->metadata ?? [], ['failure_reason' => $reason])]);
            }
        };

        if (empty($target)) {
            Log::warning('Agent kernel: no recipient target; messages cannot be dispatched.', ['conversation_id' => (string) $conversation->id]);
            $fail('missing_recipient_target');

            return;
        }

        try {
            Bus::chain(array_map(fn (Message $m) => new SendWhatsAppMessage((string) $conversation->business_id, (string) $target, (string) $m->content, [
                'client_message_id' => (string) $m->client_message_id,
                'to_jid' => (string) $target,
            ]), $messages))->dispatch();
        } catch (Throwable $e) {
            Log::error('Agent kernel: WhatsApp dispatch failed: '.SensitiveDataRedactor::redact($e->getMessage()), ['conversation_id' => (string) $conversation->id]);
            $fail('dispatch_exception');
        }
    }
}

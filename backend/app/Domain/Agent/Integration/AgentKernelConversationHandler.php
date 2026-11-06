<?php

namespace App\Domain\Agent\Integration;

use App\Domain\Agent\BusinessIncidentService;
use App\Domain\Agent\AgentKernel;
use App\Domain\Agent\AgentTurnResult;
use App\Domain\Agent\Capabilities\RestaurantOrderingCapability;
use App\Domain\Agent\ContextBuilder;
use App\Domain\Agent\IdleSessionGuard;
use App\Domain\Agent\ConversationLanguage;
use App\Domain\Agent\CustomerNotices;
use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Restaurant\MenuDeliveryService;
use App\Domain\Agent\Restaurant\OrderDraftService;
use App\Domain\Agent\Restaurant\PaymentReceiptIntake;
use App\Domain\Agent\Tools\RequestStaffFollowUpTool;
use App\Domain\Agent\Tools\Restaurant\Ordering\RequestCheckoutTool;
use App\Domain\Agent\Tools\Restaurant\SendMenuTool;
use App\Domain\Agent\Tools\ToolTier;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\BusinessAiRuntimePolicyResolver;
use App\Domain\AI\Services\ConversationSessionManager;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AgentConfirmationRequest;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Business;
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
 *
 * Two turn outcomes are decided here rather than by the model: an exact reset
 * command clears the current draft without a model call, and a send_menu
 * request delivers exactly one menu (flyer or text) and, when that was all
 * the customer asked for, no AI text reply. Payment receipts and voice notes are
 * also handled here without a model call. The reply language is decided once per
 * customer message (ConversationLanguage) and used by the model and by every reply
 * written here (CustomerNotices).
 */
class AgentKernelConversationHandler
{
    public function __construct(
        private readonly AgentKernel $kernel,
        private readonly ContextBuilder $contexts,
        private readonly BusinessAiRuntimePolicyResolver $runtimePolicy,
        private readonly CheckoutService $checkout,
        private readonly OrderDraftService $drafts,
        private readonly MenuDeliveryService $menus,
        private readonly MenuFlyerService $flyers,
        private readonly PaymentReceiptIntake $receipts,
        private readonly RestaurantOrderingCapability $ordering,
        private readonly ConversationLanguage $languages,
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

        $language = CustomerLanguageResolver::LANG_ENGLISH;
        try {
            $language = $this->languages->forTurn($conversation, $inbound);
            $result = $this->runTurn($conversation, $inbound, (string) $run->id, $language);
        } catch (Throwable $e) {
            // Context assembly or runtime policy failures still end in a safe reply.
            $result = new AgentTurnResult((string) Config::get('agent.kernel.fallback_reply'), [], 0, null, 'kernel_error: '.class_basename($e));
            $errorMessage = SensitiveDataRedactor::redact($e->getMessage());
        }

        // The runtime's generic failure reply goes out in the customer's language.
        if ($result->failed() && $result->reply === (string) Config::get('agent.kernel.fallback_reply')) {
            $result = new AgentTurnResult(
                CustomerNotices::text($result->failure === 'unsupported_modality' ? 'unsupported_message' : 'error', $language),
                $result->toolCalls, $result->modelCalls, $result->stopReason, $result->failure, $result->signals, $result->provider, $result->model,
            );
        }

        $run->update([
            'status' => $result->failed() ? 'failed' : 'completed',
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'used_tools' => $result->toolNames(),
            'intent' => 'agent_kernel_v1',
            'error_message' => $errorMessage ?? $result->failure,
        ]);

        // A failed turn is reported to the platform owner (SuperAdmin > Business Issues + email); a good one closes it.
        $incidents = app(BusinessIncidentService::class);
        if ($result->failed()) {
            if ($result->failure !== 'unsupported_modality') {
                $incidents->record((string) $business->id, BusinessIncidentService::KIND_AI_ERROR, $errorMessage ?? (string) $result->failure, (string) $conversation->id);
            }
        } else {
            $incidents->resolve((string) $business->id, BusinessIncidentService::BOT_KINDS);
        }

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

    private function runTurn(Conversation $conversation, Message $inbound, string $runId, string $language): AgentTurnResult
    {
        // After a long silence the conversation starts fresh: older messages are not shown to the model and an
        // unfinished cart cannot be confirmed any more. Placed orders are untouched.
        app(IdleSessionGuard::class)->apply($conversation, $inbound);

        // Exact reset commands, detected exactly as for the existing bot; no model call.
        if (ConversationSessionManager::isResetCommand($inbound->content)) {
            $this->drafts->resetSession($conversation);
            $this->receipts->clearPending($conversation->fresh());

            return new AgentTurnResult(CustomerNotices::text('reset', $language), [], 0, null);
        }

        // Voice notes are not transcribed; the kernel never guesses their content.
        if ($this->isVoice($inbound)) {
            // The owner can write this reply in Settings; otherwise the built-in text in the customer's language.
            $custom = trim((string) (($conversation->business?->metadata ?? [])['voice_note_message'] ?? ''));

            return new AgentTurnResult($custom !== '' ? $custom : CustomerNotices::text('voice_unsupported', $language), [], 0, null);
        }

        $business = $conversation->business()->firstOrFail();
        if ($this->ordering->appliesTo($business)) {
            // Payment receipts: identified by transport metadata, attached without a model call.
            if ($this->receipts->isReceiptCandidate($inbound)) {
                return new AgentTurnResult($this->receipts->receive($conversation, $inbound, $language)['reply'], [], 0, null);
            }
            if ($selected = $this->receipts->resolveSelection($conversation, $inbound, $language)) {
                return new AgentTurnResult($selected['reply'], [], 0, null);
            }
        }

        $context = $this->contexts->build($conversation, $inbound);

        if (strtolower((string) $inbound->message_type) !== 'text' && trim((string) $inbound->content) === '') {
            // Contacts and other types the bot cannot read: a polite note, not a failure, so the chat is not flagged.
            return new AgentTurnResult(CustomerNotices::text('unsupported_message', $language), [], 0, null);
        }

        $selection = $this->runtimePolicy->resolve($context->business);
        $model = $selection->providerMode === BusinessAiSetting::PROVIDER_MODE_MANAGED
            ? $this->managedModelFor($context->business, $selection->requestedModel)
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
     * The managed model for this business: the kernel default, or the efficient model for a business a
     * superadmin opted in with the 'ai_efficient_model' override (only when that model is configured).
     */
    private function managedModelFor(Business $business, string $policyModel): string
    {
        $efficient = trim((string) Config::get('agent.kernel.efficient_model'));
        if ($efficient !== '' && $business->getFeatureOverride('ai_efficient_model') === true) {
            return $efficient;
        }

        return (string) Config::get('agent.kernel.model') ?: $policyModel;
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
        $menus = $this->menuMessages($conversation, $inbound, $run, $result);

        // A complete-menu request answered by the menu alone sends nothing else: no
        // greeting, no follow-up. Any change to the order, a checkout summary or a
        // failure keeps the reply, so instructions given alongside are never lost.
        if ($menus !== [] && $summaries === [] && ! $result->failed() && ! $this->changedState($result)) {
            $conversation->update(['last_message_preview' => Str::limit((string) $menus[0]->content, 120), 'last_message_at' => now()]);
            event(new ConversationUpdated($conversation->fresh()));
            $this->deliver($conversation, $menus);

            return $menus[count($menus) - 1];
        }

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

        $this->deliver($conversation, array_values(array_filter([...$summaries, ...$menus, $reply])));

        return $reply;
    }

    /** Whether a draft or commit tool (an order change) succeeded in this turn. */
    private function changedState(AgentTurnResult $result): bool
    {
        foreach ($result->toolCalls as $call) {
            if (in_array($call['tier'] ?? null, [ToolTier::Draft->value, ToolTier::Commit->value], true) && ($call['status'] ?? null) === 'ok') {
                return true;
            }
        }

        return false;
    }

    /**
     * The menu the customer asked for: the verified flyer (one message) when usable (re-checked now,
     * tenant-scoped), otherwise the text menu, in as many messages as WhatsApp needs for it, in order.
     *
     * @return array<int, Message>
     */
    private function menuMessages(Conversation $conversation, Message $inbound, AiRun $run, AgentTurnResult $result): array
    {
        $request = $result->signals[SendMenuTool::SIGNAL][0] ?? null;
        if ($request === null) {
            return [];
        }

        $business = $conversation->business()->firstOrFail();
        $flyer = str_starts_with($request, 'flyer:') ? $this->menus->usableFlyer($business, substr($request, 6)) : null;
        $base = [
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'client_message_id' => (string) Str::uuid(),
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'status' => $conversation->isTest() ? 'sent' : 'queued',
        ];
        $metadata = [
            'architecture' => AgentKernelRouting::KERNEL_V1,
            'source_message_id' => (string) $inbound->id,
            'reply_to_message_id' => (string) $inbound->id,
            'ai_run_id' => (string) $run->id,
            'is_menu_delivery' => true,
        ];

        if ($flyer !== null) {
            $mediaType = $this->flyers->normalizeMediaType($flyer->extension, $flyer->mime_type);
            $message = Message::create($base + [
                'message_type' => $mediaType,
                'content' => $mediaType === 'document' ? '[Menu flyer document]' : '[Menu flyer image]',
                'metadata' => $metadata + [
                    'flyer_id' => (string) $flyer->id,
                    'storage_disk' => $flyer->storage_disk ?: $this->flyers->getDefaultDisk(),
                    'file_path' => $flyer->file_path,
                    'mime_type' => $flyer->mime_type ?: 'image/jpeg',
                    'media_type' => $mediaType,
                    'original_name' => $flyer->original_name,
                ],
            ]);
        } else {
            $texts = $this->menus->textMenuMessages($business, (string) (ConversationLanguage::storedFor($conversation) ?? 'english'));
            if ($texts === null) {
                return [];
            }
            $created = [];
            foreach ($texts as $i => $text) {
                $created[] = Message::create(array_merge($base, ['client_message_id' => (string) Str::uuid()]) + [
                    'content' => $text,
                    'metadata' => $metadata + ['menu_format' => 'text', 'menu_part' => $i + 1, 'menu_parts' => count($texts)],
                ]);
            }
            foreach ($created as $message) {
                event(new MessageCreated($message));
            }

            return $created;
        }

        event(new MessageCreated($message));

        return [$message];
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
            Bus::chain(array_map(fn (Message $m) => new SendWhatsAppMessage(
                (string) $conversation->business_id,
                (string) $target,
                $this->isMedia($m) ? '' : (string) $m->content,
                ['client_message_id' => (string) $m->client_message_id, 'to_jid' => (string) $target] + $this->mediaOptions($m),
            ), $messages))->dispatch();
        } catch (Throwable $e) {
            Log::error('Agent kernel: WhatsApp dispatch failed: '.SensitiveDataRedactor::redact($e->getMessage()), ['conversation_id' => (string) $conversation->id]);
            $fail('dispatch_exception');
        }
    }

    private function isVoice(Message $message): bool
    {
        $metadata = $message->metadata ?? [];

        return in_array($message->message_type, ['audio', 'voice'], true)
            || ($metadata['media_type'] ?? null) === 'audio'
            || ! empty($metadata['audio_base64'])
            || ! empty($metadata['voice_file_path']);
    }

    private function isMedia(Message $message): bool
    {
        return in_array($message->message_type, ['image', 'document'], true);
    }

    /** The flyer goes out as the file itself (a fresh URL for the gateway), never as a link in text. */
    private function mediaOptions(Message $message): array
    {
        if (! $this->isMedia($message)) {
            return [];
        }
        $meta = $message->metadata ?? [];

        return [
            'media_url' => $this->flyers->generateUrl((string) $meta['storage_disk'], (string) $meta['file_path']),
            'media_type' => $message->message_type,
            'mime_type' => $meta['mime_type'] ?? 'image/jpeg',
            'original_name' => $meta['original_name'] ?? null,
        ];
    }
}

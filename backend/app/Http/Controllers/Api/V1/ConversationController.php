<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\WhatsApp\Services\BaileysWhatsAppGateway;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Services\ConversationService;
use App\Support\ApiResponse;
use App\Support\MediaSniffer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationService $conversationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(1, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));
        $search = $request->input('search');
        $filter = $request->input('filter', 'all');
        $customerId = $request->input('customer_id');
        $phone = $request->input('phone');

        // Without pagination parameters: the legacy full list (with messages), bounded by the same 50 maximum as a page, newest
        // first by the filter's ordering. It used to return every conversation (2 MB, 1 s on a busy restaurant).
        if (! $request->has('page') && ! $request->has('per_page') && ! $request->has('search') && ! $request->has('customer_id') && ! $request->has('phone')) {
            $conversations = $this->conversationService->getConversations($filter, 50);
            $formatted = $conversations->map(fn (Conversation $c) => $this->conversationService->formatForFrontend($c));

            return ApiResponse::success($formatted);
        }

        $paginator = $this->conversationService->getConversationSummaries($perPage, $page, $search, $filter, $customerId, $phone);
        $items = collect($paginator->items())->map(fn (Conversation $c) => $this->conversationService->formatSummaryForFrontend($c))->all();

        return ApiResponse::success($items, [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if ($request->boolean('summary')) {
            $conversation = $this->conversationService->getConversationSummary($id);

            return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation));
        }

        $conversation = $this->conversationService->getConversation($id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation));
    }

    public function messages(Request $request, string $id): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 50)));
        $page = max(1, (int) $request->input('page', 1));

        if (! $request->has('page') && ! $request->has('per_page')) {
            $conversation = $this->conversationService->getConversation($id);
            $formatted = $this->conversationService->formatForFrontend($conversation);

            return ApiResponse::success($formatted['messages']);
        }

        $paginator = $this->conversationService->getConversationMessages($id, $perPage, $page);
        $items = collect($paginator->items())->map(fn (Message $m) => $this->conversationService->formatMessage($m))->all();

        return ApiResponse::success($items, [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function createTestConversation(): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = $this->conversationService->createTestConversation($business->id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation), [], 201);
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = $this->conversationService->getConversation($id);

        // Server-side enforcement: Conversation must not be blocked
        if ($conversation->isBlocked()) {
            return ApiResponse::error(
                'CONVERSATION_BLOCKED',
                'This customer communication is blocked. Unblock the customer to resume communication.',
                422
            );
        }

        // Security rule (OP-RST-006): Customer simulation is strictly restricted to test/sandbox conversations.
        if (! $conversation->isTest()) {
            $senderInput = strtolower(trim((string) $request->input('sender')));
            $isSimulationAttempt = $request->boolean('as_customer') || $senderInput === 'customer';

            if ($isSimulationAttempt) {
                return ApiResponse::error(
                    'CUSTOMER_IMPERSONATION_PROHIBITED',
                    'Customer simulation is strictly restricted to test conversations.',
                    403
                );
            }

            // Transport-specific feature revocation check
            $connection = WhatsAppConnection::where('business_id', $business->id)->first();
            $isMeta = ($connection && $connection->isMetaCloud()) || ($conversation->metadata['transport'] ?? '') === 'meta_cloud';
            $requiredFeature = $isMeta ? 'meta_cloud_api' : 'baileys_gateway';

            if (! $business->hasFeature($requiredFeature)) {
                return ApiResponse::error(
                    'FEATURE_DISABLED',
                    $isMeta
                        ? 'WhatsApp Cloud API (Meta) is not enabled for this workspace.'
                        : 'WhatsApp Web Gateway (Baileys) is not enabled for this workspace.',
                    403
                );
            }

            // Server-side enforcement: Conversation must be in human takeover mode for staff sends
            if ($conversation->handling_mode !== 'human') {
                return ApiResponse::error(
                    'HUMAN_TAKEOVER_REQUIRED',
                    'Staff cannot send messages while conversation is in AI mode. Please take over first.',
                    422
                );
            }

            $validated = $request->validate([
                'content' => 'required|string',
                'sender' => 'nullable|string',
                'client_message_id' => 'nullable|string|max:128',
            ]);

            $clientMessageId = $validated['client_message_id'] ?? null;

            try {
                // Staff sender is strictly forced to 'operator' server-side (cannot impersonate AI)
                $message = $this->conversationService->sendMessage(
                    $conversation,
                    $validated['content'],
                    'operator',
                    $clientMessageId
                );
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error(
                    'IDEMPOTENCY_CONFLICT',
                    $e->getMessage(),
                    409
                );
            }

            return ApiResponse::success([
                'id' => $message->id,
                'conversationId' => $message->conversation_id,
                'sender' => $message->sender_type,
                'senderName' => $message->metadata['sender_name'] ?? 'Staff Operator',
                'content' => $message->content,
                'timestamp' => $message->created_at->format('h:i A'),
                'status' => $message->status, // Return real persisted status (queued)
            ], [], $message->wasRecentlyCreated ? 201 : 200);
        }

        // Test / sandbox conversation handling: operator reply vs simulated customer message
        if (strtolower(trim((string) $request->input('sender'))) === 'operator') {
            $validated = $request->validate([
                'content' => 'required|string',
                'sender' => 'required|string|in:operator',
                'client_message_id' => 'nullable|string|max:128',
            ]);

            $clientMessageId = $validated['client_message_id'] ?? null;

            try {
                $message = $this->conversationService->sendMessage(
                    $conversation,
                    $validated['content'],
                    'operator',
                    $clientMessageId
                );
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error(
                    'IDEMPOTENCY_CONFLICT',
                    $e->getMessage(),
                    409
                );
            }

            return ApiResponse::success([
                'id' => $message->id,
                'conversationId' => $message->conversation_id,
                'sender' => $message->sender_type,
                'senderName' => $message->metadata['sender_name'] ?? 'Staff Operator',
                'content' => $message->content,
                'timestamp' => $message->created_at->format('h:i A'),
                'status' => $message->status,
            ], [], $message->wasRecentlyCreated ? 201 : 200);
        }

        $validated = $request->validate([
            'content' => 'nullable|string',
            'image' => 'nullable|file|image|max:10240',
            'image_base64' => 'nullable|string',
        ]);

        $message = $this->conversationService->simulateCustomerMessage(
            $conversation,
            $validated['content'] ?? '',
            $request->file('image'),
            $validated['image_base64'] ?? null
        );

        $hasMedia = ! empty($message->media_path) || ! empty($message->metadata['media_path']) || ! empty($message->metadata['voice_file_path']);

        return ApiResponse::success([
            'id' => $message->id,
            'conversationId' => $message->conversation_id,
            'sender' => 'customer',
            'senderName' => 'Test Customer',
            'content' => $message->content,
            'messageType' => $message->message_type,
            'mediaUrl' => $hasMedia ? "/api/v1/conversations/{$conversation->id}/messages/{$message->id}/media" : null,
            'timestamp' => $message->created_at->format('h:i A'),
            'status' => $message->status,
        ], [], 201);
    }

    public function showMedia(Request $request, string $id, string $messageId): BinaryFileResponse|JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = Conversation::where('business_id', $business->id)->findOrFail($id);
        $message = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $business->id)
            ->findOrFail($messageId);

        $mediaPath = $message->media_path ?? $message->metadata['media_path'] ?? $message->metadata['voice_file_path'] ?? null;
        if (! $mediaPath) {
            return ApiResponse::error('MEDIA_NOT_FOUND', 'Media not found for this message.', 404);
        }

        // Support both private storage and legacy public paths safely
        $filePath = null;
        $candidatePaths = [
            storage_path("app/private/{$mediaPath}"),
            storage_path("app/{$mediaPath}"),
            storage_path("app/public/{$mediaPath}"),
        ];

        foreach ($candidatePaths as $candidate) {
            if (file_exists($candidate) && is_file($candidate)) {
                $filePath = $candidate;
                break;
            }
        }

        if (! $filePath) {
            return ApiResponse::error('FILE_NOT_FOUND', 'Media file not found on disk.', 404);
        }

        // The type comes from the file's own bytes and an allowlist only: a sender controls the name, the extension
        // and the claimed type of what they send, so none of those may decide what the browser is told.
        $type = MediaSniffer::detectFile($filePath);
        $mimeType = $type['mime'] ?? 'application/octet-stream';
        $inline = MediaSniffer::isInlineSafe($type);

        $headers = [
            'Content-Type' => $mimeType,
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'private, no-store',
        ];

        $response = response()->file($filePath, $headers);
        $name = 'media-'.$message->id.'.'.($type['ext'] ?? 'bin');
        $response->setContentDisposition($inline ? 'inline' : 'attachment', $name);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function takeover(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->takeover($conversation);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function returnToAi(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->returnToAi($conversation);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function pauseAi(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->pauseAi($conversation);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function resumeAi(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->resumeAi($conversation);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function markAsRead(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->markAsRead($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function markAsUnread(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->markAsUnread($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function pin(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->pin($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function unpin(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->unpin($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function archive(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->archive($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function unarchive(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->unarchive($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function block(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->block($conversation, $request->user()?->id);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function unblock(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->unblock($conversation);

        return ApiResponse::success($this->conversationService->formatSummaryForFrontend($conversation->fresh()));
    }

    public function clearChat(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->clearChat($conversation, $request->user()?->id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function searchMessages(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $query = (string) $request->input('q', $request->input('search', ''));

        $messages = $this->conversationService->searchMessages($conversation, $query);
        $formatted = $messages->map(fn (Message $m) => $this->conversationService->formatMessage($m))->values()->all();

        return ApiResponse::success($formatted);
    }

    public function messageContext(Request $request, string $id, string $messageId): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $before = max(5, min(50, (int) $request->query('before', 25)));
        $after = max(5, min(50, (int) $request->query('after', 25)));

        $context = $this->conversationService->getMessageContext($conversation, $messageId, $before, $after);

        return ApiResponse::success($context);
    }

    public function bulkDeleteMessages(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);

        $validated = $request->validate([
            'message_ids' => 'required|array|min:1',
            'message_ids.*' => 'required|string',
        ]);

        $deletedCount = $this->conversationService->bulkDeleteMessages($conversation, $validated['message_ids'], $request->user()?->id);

        return ApiResponse::success([
            'success' => true,
            'deleted_count' => $deletedCount,
        ]);
    }

    public function activeOrder(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $activeOrder = $this->conversationService->getActiveOrder($conversation);

        return ApiResponse::success($activeOrder);
    }

    public function presence(string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = $this->conversationService->getConversation($id);

        if ($conversation->isTest()) {
            return ApiResponse::success([
                'presence' => 'available',
                'last_seen' => null,
                'status_text' => 'Online',
                'supported' => true,
            ]);
        }

        $connection = WhatsAppConnection::where('business_id', $business->id)->first();

        // Meta Cloud does not expose direct consumer presence
        if (! $connection || $connection->isMetaCloud() || ($conversation->metadata['transport'] ?? '') === 'meta_cloud') {
            return ApiResponse::success([
                'presence' => 'unsupported',
                'last_seen' => null,
                'status_text' => null,
                'supported' => false,
            ]);
        }

        $target = $conversation->canonical_reply_jid
            ?: $conversation->remote_jid
            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

        if (! $target) {
            return ApiResponse::success([
                'presence' => 'unavailable',
                'last_seen' => null,
                'status_text' => null,
                'supported' => true,
            ]);
        }

        $gateway = app(BaileysWhatsAppGateway::class);
        $result = $gateway->getPresence($connection, (string) $target);
        $presenceState = $result['presence'] ?? 'unavailable';
        $lastSeen = $result['lastSeen'] ?? null;

        $statusText = match ($presenceState) {
            'available' => 'Online',
            'composing' => 'Typing...',
            'recording' => 'Recording audio...',
            default => $lastSeen ? ('Last seen '.Carbon::createFromTimestampMs($lastSeen)->diffForHumans()) : null,
        };

        return ApiResponse::success([
            'presence' => $presenceState,
            'last_seen' => $lastSeen,
            'status_text' => $statusText,
            'supported' => true,
        ]);
    }

    public function profilePicture(string $id): JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = $this->conversationService->getConversation($id);

        if ($conversation->isTest()) {
            return ApiResponse::success([
                'url' => null,
                'fallback' => 'TC',
            ]);
        }

        $connection = WhatsAppConnection::where('business_id', $business->id)->first();

        if (! $connection || $connection->isMetaCloud() || ($conversation->metadata['transport'] ?? '') === 'meta_cloud') {
            return ApiResponse::success([
                'url' => null,
                'fallback' => strtoupper(substr($conversation->customer?->name ?? 'C', 0, 2)),
            ]);
        }

        $target = $conversation->canonical_reply_jid
            ?: $conversation->remote_jid
            ?: ($conversation->customer?->whatsapp_jid && str_contains($conversation->customer->whatsapp_jid, '@') ? $conversation->customer->whatsapp_jid : null)
            ?: ($conversation->customer?->phone ? (preg_replace('/\D/', '', $conversation->customer->phone).'@s.whatsapp.net') : null);

        if (! $target) {
            return ApiResponse::success([
                'url' => null,
                'fallback' => strtoupper(substr($conversation->customer?->name ?? 'C', 0, 2)),
            ]);
        }

        $cacheKey = "whatsapp_avatar:{$business->id}:".md5((string) $target);
        $url = Cache::remember($cacheKey, 3600, function () use ($connection, $target) {
            $gateway = app(BaileysWhatsAppGateway::class);

            return $gateway->getProfilePicture($connection, (string) $target);
        });

        return ApiResponse::success([
            'url' => $url,
            'fallback' => strtoupper(substr($conversation->customer?->name ?? 'C', 0, 2)),
        ]);
    }
}

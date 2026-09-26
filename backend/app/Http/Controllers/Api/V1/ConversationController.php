<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Services\ConversationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        // If explicitly requested without pagination parameters, return collection of summaries
        if (!$request->has('page') && !$request->has('per_page') && !$request->has('search')) {
            $conversations = $this->conversationService->getConversations();
            $formatted = $conversations->map(fn (Conversation $c) => $this->conversationService->formatForFrontend($c));
            return ApiResponse::success($formatted);
        }

        $paginator = $this->conversationService->getConversationSummaries($perPage, $page, $search);
        $items = collect($paginator->items())->map(fn (Conversation $c) => $this->conversationService->formatSummaryForFrontend($c))->all();

        return ApiResponse::success($items, [
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation));
    }

    public function messages(Request $request, string $id): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->input('per_page', 50)));
        $page = max(1, (int) $request->input('page', 1));

        if (!$request->has('page') && !$request->has('per_page')) {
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

            if (!$business->hasFeature($requiredFeature)) {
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
            ]);

            // Staff sender is strictly forced to 'operator' server-side (cannot impersonate AI)
            $message = $this->conversationService->sendMessage(
                $conversation,
                $validated['content'],
                'operator'
            );

            return ApiResponse::success([
                'id' => $message->id,
                'conversationId' => $message->conversation_id,
                'sender' => $message->sender_type,
                'senderName' => $message->metadata['sender_name'] ?? 'Staff Operator',
                'content' => $message->content,
                'timestamp' => $message->created_at->format('h:i A'),
                'status' => $message->status, // Return real persisted status (queued)
            ], [], 201);
        }

        // Test / sandbox conversation handling: operator reply vs simulated customer message
        if (strtolower(trim((string) $request->input('sender'))) === 'operator') {
            $validated = $request->validate([
                'content' => 'required|string',
                'sender' => 'required|string|in:operator',
            ]);

            $message = $this->conversationService->sendMessage(
                $conversation,
                $validated['content'],
                'operator'
            );

            return ApiResponse::success([
                'id' => $message->id,
                'conversationId' => $message->conversation_id,
                'sender' => $message->sender_type,
                'senderName' => $message->metadata['sender_name'] ?? 'Staff Operator',
                'content' => $message->content,
                'timestamp' => $message->created_at->format('h:i A'),
                'status' => $message->status,
            ], [], 201);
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

        $hasMedia = !empty($message->media_path) || !empty($message->metadata['media_path']);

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

    public function showMedia(string $id, string $messageId): BinaryFileResponse|JsonResponse
    {
        $business = CurrentBusinessResolver::get();
        $conversation = Conversation::where('business_id', $business->id)->findOrFail($id);
        $message = Message::where('conversation_id', $conversation->id)
            ->where('business_id', $business->id)
            ->findOrFail($messageId);

        $mediaPath = $message->metadata['media_path'] ?? null;
        if (!$mediaPath) {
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

        if (!$filePath) {
            return ApiResponse::error('FILE_NOT_FOUND', 'Media file not found on disk.', 404);
        }

        $mimeType = mime_content_type($filePath) ?: 'application/octet-stream';
        if ($message->message_type === 'audio') {
            $mimeType = 'audio/ogg';
        }

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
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

        return ApiResponse::success(['success' => true]);
    }
}

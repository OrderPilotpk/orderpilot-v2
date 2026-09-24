<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\ConversationService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function __construct(
        private readonly ConversationService $conversationService
    ) {}

    public function index(): JsonResponse
    {
        $conversations = $this->conversationService->getConversations();

        $formatted = $conversations->map(fn (Conversation $c) => $this->conversationService->formatForFrontend($c));

        return ApiResponse::success($formatted);
    }

    public function show(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation));
    }

    public function messages(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);

        $formatted = $this->conversationService->formatForFrontend($conversation);

        return ApiResponse::success($formatted['messages']);
    }

    public function createTestConversation(): JsonResponse
    {
        $business = \App\Domain\MultiTenancy\CurrentBusinessResolver::get();
        $conversation = $this->conversationService->createTestConversation($business->id);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation), [], 201);
    }

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);

        // Security rule (OP-RST-006): Customer simulation is strictly restricted to test/sandbox conversations.
        // It must NEVER be permitted on real customer conversations.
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

            $validated = $request->validate([
                'content' => 'required|string',
                'sender' => 'nullable|string|in:operator,ai',
            ]);

            $message = $this->conversationService->sendMessage(
                $conversation,
                $validated['content'],
                $validated['sender'] ?? 'operator'
            );

            return ApiResponse::success([
                'id' => $message->id,
                'conversationId' => $message->conversation_id,
                'sender' => $message->sender_type,
                'senderName' => $message->metadata['sender_name'] ?? 'Staff Operator',
                'content' => $message->content,
                'timestamp' => $message->created_at->format('h:i A'),
                'status' => 'sent',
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
                'status' => 'sent',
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

        return ApiResponse::success([
            'id' => $message->id,
            'conversationId' => $message->conversation_id,
            'sender' => 'customer',
            'senderName' => 'Test Customer',
            'content' => $message->content,
            'messageType' => $message->message_type,
            'mediaUrl' => $message->metadata['media_url'] ?? null,
            'timestamp' => $message->created_at->format('h:i A'),
            'status' => 'delivered',
        ], [], 201);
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

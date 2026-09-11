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

    public function sendMessage(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'content' => 'required|string',
            'sender' => 'nullable|string|in:operator,ai',
        ]);

        $conversation = $this->conversationService->getConversation($id);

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

    public function takeover(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->toggleTakeover($conversation, true);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function returnToAi(Request $request, string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->toggleTakeover($conversation, false);

        return ApiResponse::success($this->conversationService->formatForFrontend($conversation->fresh()));
    }

    public function markAsRead(string $id): JsonResponse
    {
        $conversation = $this->conversationService->getConversation($id);
        $this->conversationService->markAsRead($conversation);

        return ApiResponse::success(['success' => true]);
    }
}

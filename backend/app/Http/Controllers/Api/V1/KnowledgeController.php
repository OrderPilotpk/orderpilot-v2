<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KnowledgeFaq;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeController extends Controller
{

    public function faqs(): JsonResponse
    {
        $faqs = KnowledgeFaq::latest()->get();

        return ApiResponse::success($faqs);
    }

    public function storeFaq(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_id' => 'nullable|uuid|exists:knowledge_sources,id',
            'question' => 'required|string',
            'answer' => 'required|string',
            'category' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['category'] = $validated['category'] ?? 'General';

        $faq = KnowledgeFaq::create($validated);

        return ApiResponse::success($faq, [], 201);
    }

    public function destroyFaq(string $id): JsonResponse
    {
        $faq = KnowledgeFaq::findOrFail($id);
        $faq->delete();

        return ApiResponse::success(['message' => 'FAQ deleted successfully.']);
    }
}

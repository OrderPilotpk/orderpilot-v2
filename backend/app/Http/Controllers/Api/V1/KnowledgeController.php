<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeController extends Controller
{
    public function sources(): JsonResponse
    {
        $sources = KnowledgeSource::withCount(['faqs', 'chunks'])->get();

        return ApiResponse::success($sources);
    }

    public function storeSource(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|string|in:faq,document,business_info,instructions,website',
            'config' => 'nullable|array',
        ]);

        $source = KnowledgeSource::create($validated);

        return ApiResponse::success($source, [], 201);
    }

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
            'is_active' => 'nullable|boolean',
        ]);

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

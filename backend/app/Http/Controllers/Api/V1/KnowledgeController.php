<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\KnowledgeFaq;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KnowledgeController extends Controller
{
    private function getBusinessId(): ?string
    {
        return CurrentBusinessResolver::id()
            ?? auth()->user()?->businesses()->first()?->id
            ?? auth()->user()?->business_id;
    }

    public function faqs(): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $query = KnowledgeFaq::query();
        if ($businessId) {
            $query->where('business_id', $businessId);
        }
        $faqs = $query->latest()->get();

        return ApiResponse::success($faqs);
    }

    public function storeFaq(Request $request): JsonResponse
    {
        $businessId = $this->getBusinessId();

        $validated = $request->validate([
            'source_id' => 'nullable|uuid|exists:knowledge_sources,id',
            'question' => 'required|string',
            'answer' => 'required|string',
            'category' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $validated['category'] = $validated['category'] ?? 'General';
        if ($businessId && !isset($validated['business_id'])) {
            $validated['business_id'] = $businessId;
        }

        $faq = KnowledgeFaq::create($validated);

        return ApiResponse::success($faq, [], 201);
    }

    public function updateFaq(Request $request, string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();

        // Enforce business tenancy
        $faq = KnowledgeFaq::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && $faq->business_id !== $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this FAQ.', 403);
        }

        $validated = $request->validate([
            'question' => 'sometimes|required|string',
            'answer' => 'sometimes|required|string',
            'category' => 'nullable|string|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $faq->update($validated);

        return ApiResponse::success($faq->fresh(), ['message' => 'FAQ updated successfully.']);
    }

    public function destroyFaq(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $faq = KnowledgeFaq::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && $faq->business_id !== $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this FAQ.', 403);
        }

        $faq->delete();

        return ApiResponse::success(['message' => 'FAQ deleted successfully.']);
    }
}

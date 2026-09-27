<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Jobs\IndexKnowledgeSource;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
            'source_id' => [
                'nullable',
                'uuid',
                Rule::exists('knowledge_sources', 'id')->where(function ($query) use ($businessId) {
                    if ($businessId) {
                        $query->where('business_id', $businessId);
                    }
                }),
            ],
            'question' => 'required|string|max:500',
            'answer' => 'required|string|max:2000',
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

        if ($businessId && (string) $faq->business_id !== (string) $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this FAQ.', 403);
        }

        $validated = $request->validate([
            'source_id' => [
                'nullable',
                'uuid',
                Rule::exists('knowledge_sources', 'id')->where(function ($query) use ($businessId) {
                    if ($businessId) {
                        $query->where('business_id', $businessId);
                    }
                }),
            ],
            'question' => 'sometimes|required|string|max:500',
            'answer' => 'sometimes|required|string|max:2000',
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

        if ($businessId && (string) $faq->business_id !== (string) $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this FAQ.', 403);
        }

        $faq->delete();

        return ApiResponse::success(['message' => 'FAQ deleted successfully.']);
    }

    /**
     * List all knowledge sources for current business.
     */
    public function sources(): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $query = KnowledgeSource::query()->where('type', '!=', 'document');
        if ($businessId) {
            $query->where('business_id', $businessId);
        }
        $sources = $query->latest()->get();

        return ApiResponse::success($sources);
    }

    /**
     * Create or update website KnowledgeSource and trigger ingestion.
     */
    public function syncWebsite(Request $request): JsonResponse
    {
        $businessId = $this->getBusinessId();
        if (!$businessId) {
            return ApiResponse::error('FORBIDDEN', 'Business context required.', 403);
        }

        $validated = $request->validate([
            'url' => 'required|url|max:2048',
            'name' => 'nullable|string|max:255',
            'content' => 'nullable|string|max:100000',
        ]);

        $url = rtrim($validated['url'], '/');
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $name = $validated['name'] ?? ($host . ' Website');

        $source = KnowledgeSource::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('type', 'website')
            ->first();

        $configData = [
            'url' => $url,
            'last_synced_at' => now()->toIso8601String(),
        ];
        if (!empty($validated['content'])) {
            $configData['content'] = $validated['content'];
        }

        if ($source) {
            $source->update([
                'name' => $name,
                'status' => $source->current_generation_id ? 'ready' : 'pending',
                'config' => array_merge($source->config ?? [], $configData),
            ]);
        } else {
            $source = KnowledgeSource::create([
                'business_id' => $businessId,
                'name' => $name,
                'type' => 'website',
                'status' => 'pending',
                'config' => $configData,
            ]);
        }

        IndexKnowledgeSource::dispatch($source->id);

        return ApiResponse::success($source->fresh(), ['message' => 'Website ingestion started.']);
    }

    /**
     * Re-sync / Re-index an existing KnowledgeSource.
     */
    public function resyncSource(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();

        $source = KnowledgeSource::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && (string) $source->business_id !== (string) $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this knowledge source.', 403);
        }

        $source->update([
            'status' => $source->current_generation_id ? 'ready' : 'pending',
            'config' => array_merge($source->config ?? [], [
                'last_synced_at' => now()->toIso8601String(),
            ]),
        ]);

        IndexKnowledgeSource::dispatch($source->id);

        return ApiResponse::success($source->fresh(), ['message' => 'Re-indexing dispatched.']);
    }

    /**
     * Delete a KnowledgeSource and its indexed chunks.
     */
    public function destroySource(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();

        $source = KnowledgeSource::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && (string) $source->business_id !== (string) $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this knowledge source.', 403);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($source) {
            $source->chunks()->delete();
            $source->faqs()->delete();
            $source->delete();
        });

        return ApiResponse::success(['message' => 'Knowledge source deleted successfully.']);
    }
}

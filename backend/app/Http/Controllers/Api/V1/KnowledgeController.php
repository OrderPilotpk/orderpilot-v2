<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Knowledge\Services\VectorSearchService;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Jobs\IndexKnowledgeSource;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Services\SensitiveDataRedactor;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class KnowledgeController extends Controller
{
    private function sourceMetadata(KnowledgeSource $source): array
    {
        $config = $source->config ?? [];
        $activeChunkCount = $source->current_generation_id
            ? KnowledgeChunk::query()
                ->where('source_id', $source->id)
                ->where('business_id', $source->business_id)
                ->where('generation_id', $source->current_generation_id)
                ->count()
            : 0;

        $spec = \App\Domain\AI\Runtime\BusinessEmbeddingSpecResolver::resolveSpec((string) $source->business_id);
        $targetProvider = $spec['provider'];
        $targetModel = $spec['model'];
        $targetDimension = $spec['dimension'];

        $compatibleSearchableChunkCount = 0;
        if (in_array($source->type, ['website', 'manual'], true) && $source->current_generation_id) {
            $compatibleSearchableChunkCount = KnowledgeChunk::query()
                ->where('source_id', $source->id)
                ->where('business_id', $source->business_id)
                ->where('generation_id', $source->current_generation_id)
                ->where('embedding_provider', $targetProvider)
                ->where('embedding_model', $targetModel)
                ->where('embedding_dimension', $targetDimension)
                ->count();
        }

        $indexingStatus = match (true) {
            in_array($source->status, ['processing', 'indexing'], true) => 'processing',
            $source->pending_generation_id !== null => 'pending',
            $source->status === 'pending' => 'idle',
            $source->status === 'failed' => 'failed',
            default => 'idle',
        };

        $servingStatus = match (true) {
            $source->status === 'reindex_required' => 'unavailable',
            $compatibleSearchableChunkCount > 0 => 'ready',
            default => 'unavailable',
        };

        return [
            'id' => $source->id,
            'type' => in_array($source->type, ['website', 'manual'], true) ? $source->type : 'unsupported',
            'name' => $source->name,
            'title' => $source->name,
            'url' => $source->type === 'website' ? ($config['url'] ?? null) : null,
            'serving_status' => $servingStatus,
            'indexing_status' => $indexingStatus,
            'active_chunk_count' => $activeChunkCount,
            'compatible_searchable_chunk_count' => $compatibleSearchableChunkCount,
            'last_successful_index_at' => $config['last_indexed_at'] ?? null,
            'last_attempt_at' => $config['last_attempt_at'] ?? null,
            'last_error' => ! empty($config['last_error'])
                ? preg_replace(
                    '/\b(api[_-]?key|token|secret|password)\s*[:=]\s*[^\s,;]+/i',
                    '$1=[REDACTED]',
                    SensitiveDataRedactor::redact((string) $config['last_error'])
                )
                : null,
            'created_at' => $source->created_at?->toIso8601String(),
            'updated_at' => $source->updated_at?->toIso8601String(),
        ];
    }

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
        if ($businessId && ! isset($validated['business_id'])) {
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
        $sources = $query->latest()->get()->map(fn (KnowledgeSource $source) => $this->sourceMetadata($source))->values();

        return ApiResponse::success($sources);
    }

    /**
     * Create or update website KnowledgeSource and trigger ingestion.
     */
    public function syncWebsite(Request $request): JsonResponse
    {
        $businessId = $this->getBusinessId();
        if (! $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Business context required.', 403);
        }

        $validated = $request->validate([
            'url' => 'required|url|max:2048',
            'name' => 'nullable|string|max:255',
            'content' => 'nullable|string|max:100000',
        ]);

        $url = rtrim($validated['url'], '/');
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $name = $validated['name'] ?? ($host.' Website');

        $source = KnowledgeSource::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('type', 'website')
            ->first();

        $configData = [
            'url' => $url,
            'last_synced_at' => now()->toIso8601String(),
        ];
        if (! empty($validated['content'])) {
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

        return ApiResponse::success($this->sourceMetadata($source->fresh()), ['message' => 'Web Page indexing started.']);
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

        return ApiResponse::success($this->sourceMetadata($source->fresh()), ['message' => 'Web Page indexing dispatched.']);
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

        DB::transaction(function () use ($source) {
            $source->chunks()->delete();
            $source->faqs()->delete();
            $source->delete();
        });

        return ApiResponse::success(['message' => 'Knowledge source deleted successfully.']);
    }
}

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

    /**
     * List all knowledge sources for current business.
     */
    public function sources(): JsonResponse
    {
        $businessId = $this->getBusinessId();
        $query = KnowledgeSource::query()->withCount('chunks');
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
            'url' => 'required|url',
            'name' => 'nullable|string|max:255',
            'content' => 'nullable|string',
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

        return ApiResponse::success($source->fresh()->loadCount('chunks'), ['message' => 'Website ingestion started.']);
    }

    /**
     * Upload or create document KnowledgeSource and trigger ingestion.
     */
    public function storeDocument(Request $request): JsonResponse
    {
        $businessId = $this->getBusinessId();
        if (!$businessId) {
            return ApiResponse::error('FORBIDDEN', 'Business context required.', 403);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'nullable|string',
            'file' => 'nullable|file|max:10240|mimes:pdf,txt,md,json,csv',
        ]);

        $content = $validated['content'] ?? '';
        $fileName = null;
        $fileSize = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $fileSize = $file->getSize();

            $extractor = new \App\Domain\Knowledge\Services\DocumentTextExtractor();
            $extraction = $extractor->extractText($file->getRealPath(), $file->getClientOriginalExtension());

            if ($extraction['error']) {
                $errorCode = $extraction['error'] === 'EMPTY_OR_SCANNED_PDF' ? 'SCANNED_PDF_UNSUPPORTED' : $extraction['error'];
                $errorMessage = $extraction['error'] === 'EMPTY_OR_SCANNED_PDF'
                    ? 'No extractable text was found. Scanned/image-only PDFs are not currently supported.'
                    : 'Failed to extract text from the uploaded document.';

                return ApiResponse::error(
                    $errorCode,
                    $errorMessage,
                    422
                );
            }

            $content = $extraction['text'];
        }

        if (empty(trim((string) $content))) {
            return ApiResponse::error('EMPTY_CONTENT', 'Document content cannot be empty.', 422);
        }

        $source = KnowledgeSource::create([
            'business_id' => $businessId,
            'name' => $validated['title'],
            'type' => 'document',
            'status' => 'pending',
            'config' => [
                'content' => $content,
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'uploaded_at' => now()->toIso8601String(),
            ],
        ]);

        IndexKnowledgeSource::dispatch($source->id);

        return ApiResponse::success($source->fresh()->loadCount('chunks'), ['message' => 'Document submitted for indexing.'], 201);
    }

    /**
     * Re-sync / Re-index an existing KnowledgeSource.
     */
    public function resyncSource(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();

        $source = KnowledgeSource::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && $source->business_id !== $businessId) {
            return ApiResponse::error('FORBIDDEN', 'Unauthorized access to this knowledge source.', 403);
        }

        $source->update([
            'status' => $source->current_generation_id ? 'ready' : 'pending',
            'config' => array_merge($source->config ?? [], [
                'last_synced_at' => now()->toIso8601String(),
            ]),
        ]);

        IndexKnowledgeSource::dispatch($source->id);

        return ApiResponse::success($source->fresh()->loadCount('chunks'), ['message' => 'Re-indexing dispatched.']);
    }

    /**
     * Delete a KnowledgeSource and its indexed chunks.
     */
    public function destroySource(string $id): JsonResponse
    {
        $businessId = $this->getBusinessId();

        $source = KnowledgeSource::withoutGlobalScopes()->findOrFail($id);

        if ($businessId && $source->business_id !== $businessId) {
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


<?php

namespace App\Domain\AI\Tools;

use App\Domain\Knowledge\Services\VectorSearchService;
use App\Models\KnowledgeFaq;

class SearchKnowledgeTool implements AiToolInterface
{
    public function __construct(
        private readonly VectorSearchService $vectorService
    ) {}

    public function getName(): string
    {
        return 'Search_Knowledge';
    }

    public function getDescription(): string
    {
        return 'Search business knowledge base, FAQs, policies, delivery coverage areas, and general restaurant information.';
    }

    public function getParameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'query' => [
                    'type' => 'STRING',
                    'description' => 'Customer question or topic to search (e.g., delivery areas, halal, timings, refund, catering).',
                ],
            ],
            'required' => ['query'],
        ];
    }

    public function execute(array $args, array $context): array
    {
        $businessId = $context['business_id'] ?? null;
        if (!$businessId) {
            return ['error' => 'Missing business_id in tool context', 'results' => []];
        }

        $query = trim((string) ($args['query'] ?? ''));
        if (empty($query)) {
            return ['count' => 0, 'results' => []];
        }

        $results = [];

        // 1. Vector Search
        $vectorResults = $this->vectorService->search($businessId, $query, 4);
        foreach ($vectorResults as $vr) {
            $results[] = [
                'title' => $vr['title'] ?? 'Knowledge Document',
                'content' => $vr['content'] ?? '',
                'score' => $vr['score'] ?? 0.0,
                'source' => 'vector_rag',
            ];
        }

        // 2. FAQs matching
        $faqs = KnowledgeFaq::where('business_id', $businessId)
            ->where('is_active', true)
            ->where(function ($q) use ($query) {
                $q->where('question', 'like', "%{$query}%")
                  ->orWhere('answer', 'like', "%{$query}%");
            })
            ->limit(3)
            ->get();

        foreach ($faqs as $faq) {
            $results[] = [
                'title' => $faq->question,
                'content' => "Q: {$faq->question}\nA: {$faq->answer}",
                'score' => 1.0,
                'source' => 'faq',
            ];
        }

        return [
            'query' => $query,
            'count' => count($results),
            'results' => array_slice($results, 0, 5),
        ];
    }
}

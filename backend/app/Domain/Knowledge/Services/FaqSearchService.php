<?php

namespace App\Domain\Knowledge\Services;

use App\Models\KnowledgeFaq;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FaqSearchService
{
    public const MAX_QUERY_CHARS = 4000;

    public function search(string $businessId, string $query, ?int $limit = null): array
    {
        $normalizedQuery = $this->normalize($query);
        if ($normalizedQuery === '') {
            return [];
        }
        // A monthly plan without knowledge_faqs (or a platform switch-off) stops the assistant reading it; the data is kept.
        if (! app(\App\Domain\CommercialBilling\Entitlements\EnforcementGate::class)->allowsId($businessId, 'knowledge_faqs')) {
            return [];
        }

        $candidateLimit = $limit ?? (int) config('knowledge.retrieval.faq_candidate_limit');
        $finalLimit = (int) config('knowledge.retrieval.faq_final_limit');

        if (DB::connection()->getDriverName() === 'pgsql') {
            return $this->searchPostgres($businessId, $normalizedQuery, $candidateLimit, $finalLimit);
        }

        return $this->searchSqlite($businessId, $normalizedQuery, $candidateLimit, $finalLimit);
    }

    private function searchPostgres(string $businessId, string $query, int $candidateLimit, int $finalLimit): array
    {
        $tokens = $this->tokens($query);
        if ($tokens === []) {
            return [];
        }

        // Prefix OR matching keeps lexical retrieval useful for inflected words
        // and Roman Urdu while remaining intentionally non-semantic.
        $tsQuery = implode(' | ', array_map(static fn (string $token): string => $token.':*', $tokens));
        $document = "to_tsvector('simple', coalesce(knowledge_faqs.question, '') || ' ' || coalesce(knowledge_faqs.answer, ''))";
        $queryExpression = "to_tsquery('simple', ?)";

        $rows = KnowledgeFaq::query()
            ->leftJoin('knowledge_sources as faq_sources', 'knowledge_faqs.source_id', '=', 'faq_sources.id')
            ->where('knowledge_faqs.business_id', $businessId)
            ->where('knowledge_faqs.is_active', true)
            ->where(function ($builder) use ($businessId) {
                $builder->whereNull('knowledge_faqs.source_id')
                    ->orWhere(function ($linked) use ($businessId) {
                        $linked->where('faq_sources.business_id', $businessId)
                            ->whereNotIn('faq_sources.type', ['document'])
                            ->where(function ($st) {
                                $st->whereIn('faq_sources.status', ['ready', 'pending', 'indexing', 'processing'])
                                    ->orWhere(function ($f) {
                                        $f->where('faq_sources.status', 'failed')
                                            ->where('faq_sources.type', '!=', 'faq');
                                    });
                            });
                    });
            })
            ->whereRaw("{$document} @@ {$queryExpression}", [$tsQuery])
            ->select([
                'knowledge_faqs.id',
                'knowledge_faqs.business_id',
                'knowledge_faqs.source_id',
                'knowledge_faqs.question',
                'knowledge_faqs.answer',
            ])
            ->selectRaw("ts_rank_cd({$document}, {$queryExpression}) AS faq_rank", [$tsQuery])
            ->orderByDesc('faq_rank')
            ->orderBy('knowledge_faqs.id')
            ->limit($candidateLimit)
            ->get();

        return $this->mapRows($rows, $finalLimit);
    }

    private function searchSqlite(string $businessId, string $query, int $candidateLimit, int $finalLimit): array
    {
        $tokens = $this->tokens($query);
        if ($tokens === []) {
            return [];
        }

        $rows = KnowledgeFaq::query()
            ->with('source')
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->get()
            ->filter(function (KnowledgeFaq $faq) use ($businessId): bool {
                if (! $faq->source_id) {
                    return true;
                }

                return $faq->source
                    && (string) $faq->source->business_id === (string) $businessId
                    && $faq->source->type !== 'document'
                    && (in_array($faq->source->status, ['ready', 'pending', 'indexing', 'processing'], true)
                        || ($faq->source->status === 'failed' && $faq->source->type !== 'faq'));
            })
            ->map(function (KnowledgeFaq $faq) use ($query, $tokens): array {
                $text = $this->normalize($faq->question.' '.$faq->answer);
                $matched = 0;
                foreach ($tokens as $token) {
                    if (str_contains($text, $token)) {
                        $matched++;
                    }
                }

                $score = $matched / max(1, count($tokens));
                if (str_contains($this->normalize($faq->question), $query)) {
                    $score += 1.0;
                }

                return [
                    'faq' => $faq,
                    'score' => round($score, 6),
                ];
            })
            ->filter(static fn (array $row): bool => $row['score'] >= 0.20)
            ->sort(function (array $left, array $right): int {
                $scoreOrder = $right['score'] <=> $left['score'];

                return $scoreOrder !== 0
                    ? $scoreOrder
                    : ((string) $left['faq']->id <=> (string) $right['faq']->id);
            })
            ->take($candidateLimit)
            ->values();

        return $this->mapRows($rows->map(static fn (array $row): KnowledgeFaq => $row['faq']), $finalLimit, $rows);
    }

    private function mapRows(Collection $rows, int $finalLimit, ?Collection $scoredRows = null): array
    {
        $results = [];
        foreach ($rows as $index => $faq) {
            $score = $scoredRows?->get($index)['score'] ?? (float) ($faq->faq_rank ?? 0.0);
            $results[] = [
                'id' => (string) $faq->id,
                'source_id' => $faq->source_id,
                'origin' => 'faq',
                'source_type' => 'faq',
                'title' => $faq->question,
                'content' => "Q: {$faq->question}\nA: {$faq->answer}",
                'score' => round((float) $score, 6),
                'lane_score' => round((float) $score, 6),
            ];
        }

        return array_slice($results, 0, $finalLimit);
    }

    private function normalize(string $value): string
    {
        $value = mb_substr(trim($value), 0, self::MAX_QUERY_CHARS, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    /** @return array<int, string> */
    private function tokens(string $value): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}_]+/u', $this->normalize($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($tokens, static fn (string $token): bool => mb_strlen($token, 'UTF-8') > 2)));
    }
}

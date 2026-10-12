<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\DTOs\AiEmbeddingResult;

interface AiEmbeddingClient
{
    public function embedResult(string $text, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): AiEmbeddingResult;

    /**
     * @param  array<int, string>  $texts
     * @return array<int, AiEmbeddingResult>
     */
    public function batchEmbedResults(array $texts, ?string $businessId = null, string $taskType = 'RETRIEVAL_DOCUMENT'): array;
}

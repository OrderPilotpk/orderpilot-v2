<?php

namespace App\Domain\Knowledge\Contracts;

use App\Models\KnowledgeSource;

interface KnowledgeIndexer
{
    /**
     * Index a knowledge source into chunks & vector embeddings.
     */
    public function index(KnowledgeSource $source): array;

    /**
     * Delete indexed chunks and embeddings for a knowledge source.
     */
    public function delete(KnowledgeSource $source): bool;
}

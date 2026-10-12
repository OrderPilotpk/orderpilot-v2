<?php

return [
    'retrieval' => [
        'vector_candidate_limit' => 12,
        'vector_final_limit' => 4,
        'faq_candidate_limit' => 8,
        'faq_final_limit' => 3,
        'final_context_limit' => 5,
        'vector_min_similarity' => 0.10,
        'rrf_k' => 60,
    ],
    'vector' => [
        'provider' => 'gemini',
        'model' => 'gemini-embedding-001',
        'dimension' => 768,
    ],
];

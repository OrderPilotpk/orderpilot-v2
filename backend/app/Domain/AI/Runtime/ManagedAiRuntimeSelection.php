<?php

namespace App\Domain\AI\Runtime;

class ManagedAiRuntimeSelection
{
    public function __construct(
        public readonly string $providerMode,
        public readonly string $requestedModel,
    ) {}
}

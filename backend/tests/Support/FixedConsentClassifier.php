<?php

namespace Tests\Support;

use App\Domain\Agent\Restaurant\ConsentClassifier;
use App\Domain\AI\Metering\AiProviderCallContext;

/** Test stand-in that returns a fixed decision and records what it was shown. */
class FixedConsentClassifier implements ConsentClassifier
{
    /** @var array<int, array{summary: string, question: ?string, reply: string}> */
    public array $calls = [];

    public function __construct(public string $decision = self::AFFIRM) {}

    public function classify(string $summary, ?string $assistantQuestion, string $customerReply, ?AiProviderCallContext $metering): array
    {
        $this->calls[] = ['summary' => $summary, 'question' => $assistantQuestion, 'reply' => $customerReply];

        return ['decision' => $this->decision, 'reason' => 'fixed for test'];
    }
}

<?php

namespace App\Domain\Agent\Capabilities;

use App\Domain\Agent\Tools\SearchKnowledgeTool;
use App\Domain\CommercialBilling\Entitlements\EnforcementGate;
use App\Models\Business;

class KnowledgeCapability implements Capability
{
    public function __construct(private readonly SearchKnowledgeTool $tool) {}

    public function key(): string
    {
        return 'knowledge';
    }

    public function appliesTo(Business $business): bool
    {
        return $business->hasCapability('knowledge')
            && app(EnforcementGate::class)->allows($business, 'knowledge_faqs');
    }

    public function tools(Business $business): array
    {
        return [$this->tool];
    }

    public function guidance(Business $business): string
    {
        return 'Use search_knowledge for policies, FAQs, services and any business question the other tools do not cover. State only what the returned passages say; if they do not answer the question, say the information is not available.';
    }
}

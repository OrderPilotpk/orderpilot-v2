<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\AI\Metering\AiProviderCallContext;

/**
 * Independent reading of whether a customer's reply consents to one exact,
 * already-delivered order summary. It sees only the summary, the assistant's
 * question and the customer's reply, so the conversation cannot steer it.
 */
interface ConsentClassifier
{
    public const AFFIRM = 'affirm';

    public const DECLINE = 'decline';

    public const MODIFY = 'modify';

    public const AMBIGUOUS = 'ambiguous';

    /** @return array{decision: string, reason: string} */
    public function classify(string $summary, ?string $assistantQuestion, string $customerReply, ?AiProviderCallContext $metering): array;
}

<?php

namespace App\Domain\AI\Evaluation\Fixtures;

use App\Domain\AI\Evaluation\FixtureContext;

/**
 * The default restaurant with takeaway switched off, stored the way signup and
 * workspace settings store it (takeaway_enabled; no legacy pickup_enabled key).
 */
class RestaurantNoTakeawayFixture extends RestaurantDefaultFixture
{
    public function key(): string
    {
        return 'restaurant_no_takeaway';
    }

    public function build(): FixtureContext
    {
        $context = parent::build();

        $metadata = $context->business->metadata ?? [];
        unset($metadata['pickup_enabled']);
        $metadata['takeaway_enabled'] = false;
        $context->business->forceFill(['metadata' => $metadata])->save();

        return new FixtureContext($context->business->fresh(), $context->conversation, $context->catalog, $context->deliveryFees);
    }
}

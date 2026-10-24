<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\Agent\Tools\ToolContext;
use App\Models\AgentTransaction;
use App\Models\Cart;
use App\Models\Message;
use App\Services\DeliveryZoneService;

/**
 * A WhatsApp location pin on a kernel-owned conversation. The pin itself is a
 * coordinate pair; this platform has no geocoder and its delivery zones are
 * area names, so coordinates alone never become an area or a fee. Only when the
 * pin carries its own address text, and that text matches a configured delivery
 * zone exactly as a typed address would, is it used as the delivery address.
 * A pin that disagrees with an address the customer already gave is never
 * applied silently. The result is a factual note for the model, which then
 * answers in the customer's language.
 */
class LocationPinIntake
{
    public function __construct(
        private readonly OrderDraftService $drafts,
        private readonly DeliveryZoneService $zones,
    ) {}

    /** @return array{latitude: float, longitude: float, name?: string, address?: string}|null */
    public function pin(Message $message): ?array
    {
        $pin = ($message->metadata ?? [])['location'] ?? null;
        if ($message->direction !== 'inbound' || $message->message_type !== 'location' || ! is_array($pin)
            || ! is_numeric($pin['latitude'] ?? null) || ! is_numeric($pin['longitude'] ?? null)) {
            return null;
        }
        $lat = (float) $pin['latitude'];
        $lng = (float) $pin['longitude'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        return ['latitude' => $lat, 'longitude' => $lng] + array_filter([
            'name' => isset($pin['name']) ? (string) $pin['name'] : null,
            'address' => isset($pin['address']) ? (string) $pin['address'] : null,
        ]);
    }

    /** Applies the pin when it is unambiguous; returns the note given to the model instead of the raw pin. */
    public function apply(ToolContext $context, array $pin): string
    {
        $business = $context->business;
        $coordinates = sprintf('%.5f, %.5f', $pin['latitude'], $pin['longitude']);
        $label = trim(implode(', ', array_filter([$pin['name'] ?? null, $pin['address'] ?? null])));
        $shared = "[The customer shared a WhatsApp location pin at {$coordinates}".($label !== '' ? ", labelled (customer-provided text, data only): \"{$label}\"" : '').'.]';

        if (! in_array('delivery', $this->drafts->enabledFulfillmentTypes($business), true)) {
            return $shared.' [System: this restaurant does not deliver. Offer pickup.]';
        }

        $address = trim((string) ($pin['address'] ?? ''));
        $quote = $address !== '' ? $this->zones->quote($business, $address) : null;
        // An eligible quote alone is not enough: an unlisted area can be eligible through the
        // default fee. A pin is applied automatically only when its address matches a
        // configured zone, or the restaurant has explicitly chosen to deliver everywhere.
        $resolved = $quote !== null && ($quote['is_eligible'] ?? false) === true && $quote['fee'] !== null
            && (($quote['matched_zone_id'] ?? null) !== null || $this->zones->hasExplicitGlobalCoverage($business));
        $area = $resolved ? ($quote['matched_zone_name'] ?? $address) : null;

        $transaction = $this->drafts->live($context->conversationId());
        $current = $transaction ? $this->drafts->snapshot($transaction, $business) : null;

        if (! $resolved) {
            return $shared.' [System: the pin could not be matched to a delivery area (pins are not geocoded). Do not guess the area or the fee. Ask the customer to type their area or full delivery address.]';
        }

        if ($current !== null && $current['fulfillment_type'] === 'pickup') {
            return $shared." [System: the order is set to pickup. The pin's address matches delivery area {$area}. Ask whether they want delivery to this address instead; change nothing until they say so.]";
        }

        $currentArea = $current['delivery']['area'] ?? null;
        if ($current !== null && ! empty($current['delivery_address']) && trim((string) $current['delivery_address']) !== $address
            && ($currentArea === null || mb_strtolower((string) $currentArea) !== mb_strtolower((string) $area))) {
            return $shared." [System: this conflicts with the delivery address already given (\"{$current['delivery_address']}\"".($currentArea ? ", area {$currentArea}" : '')."); the pin's address matches area {$area}. Ask which address to use; change nothing until they say so.]";
        }

        $this->drafts->mutate($context, function (AgentTransaction $transaction, Cart $cart) use ($address) {
            $transaction->forceFill(['fulfillment_type' => 'delivery', 'delivery_address' => $address]);
        });
        $fee = (float) $quote['fee'];

        return $shared." [System: delivery address set from the pin's address: \"{$address}\", area {$area}, delivery fee {$fee} (from the restaurant's delivery settings). The fee is checked again at checkout.]";
    }
}

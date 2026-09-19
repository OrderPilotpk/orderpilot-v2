<?php

namespace App\Services;

use App\Models\Business;

class DeliveryZoneService
{
    /**
     * Canonical delivery quote contract:
     * {
     *   status: configured | free | zone_match | no_zone_match | not_configured,
     *   fee: ?float,
     *   matched_zone_id: ?string,
     *   matched_zone_name: ?string,
     *   min_order: ?float
     * }
     */
    public function quote(Business $business, ?string $areaString = null): array
    {
        $metadata = $business->metadata ?? [];
        $zones = isset($metadata['delivery_zones']) && is_array($metadata['delivery_zones'])
            ? $metadata['delivery_zones']
            : [];

        $hasDefaultFee = isset($metadata['delivery_fee']) && $metadata['delivery_fee'] !== '' && $metadata['delivery_fee'] !== null;
        $defaultFee = $hasDefaultFee ? (float) $metadata['delivery_fee'] : null;

        $globalMinOrder = isset($metadata['min_order_amount']) && $metadata['min_order_amount'] !== '' && $metadata['min_order_amount'] !== null
            ? (float) $metadata['min_order_amount']
            : (isset($metadata['min_order']) && $metadata['min_order'] !== '' && $metadata['min_order'] !== null ? (float) $metadata['min_order'] : null);

        $trimmedArea = trim((string) $areaString);

        if (!empty($trimmedArea) && !empty($zones)) {
            $lowerArea = mb_strtolower($trimmedArea);

            foreach ($zones as $index => $zone) {
                $zoneName = mb_strtolower($zone['name'] ?? '');
                $cleanZoneName = trim(preg_replace('/\([^\)]*\)/', '', $zoneName));
                $keywords = array_map('mb_strtolower', $zone['keywords'] ?? []);

                $isMatch = false;
                if (!empty($cleanZoneName) && (str_contains($lowerArea, $cleanZoneName) || str_contains($cleanZoneName, $lowerArea))) {
                    $isMatch = true;
                }

                if (!$isMatch) {
                    foreach ($keywords as $kw) {
                        if (!empty($kw) && (str_contains($lowerArea, $kw) || str_contains($kw, $lowerArea))) {
                            $isMatch = true;
                            break;
                        }
                    }
                }

                if ($isMatch) {
                    $hasZoneFee = isset($zone['fee']) && $zone['fee'] !== '' && $zone['fee'] !== null;
                    $zoneFee = $hasZoneFee ? (float) $zone['fee'] : $defaultFee;

                    $hasZoneMin = isset($zone['min_order']) && $zone['min_order'] !== '' && $zone['min_order'] !== null;
                    $zoneMin = $hasZoneMin ? (float) $zone['min_order'] : $globalMinOrder;

                    $status = 'zone_match';
                    if ($zoneFee === 0.0) {
                        $status = 'free';
                    } elseif ($zoneFee === null) {
                        $status = 'not_configured';
                    }

                    return [
                        'status' => $status,
                        'fee' => $zoneFee,
                        'matched_zone_id' => $zone['id'] ?? ('zone_' . ($index + 1)),
                        'matched_zone_name' => $zone['name'] ?? ('Zone ' . ($index + 1)),
                        'min_order' => $zoneMin,
                    ];
                }
            }

            // Area provided, but did not match any configured zone
            if ($hasDefaultFee) {
                return [
                    'status' => $defaultFee === 0.0 ? 'free' : 'no_zone_match',
                    'fee' => $defaultFee,
                    'matched_zone_id' => null,
                    'matched_zone_name' => null,
                    'min_order' => $globalMinOrder,
                ];
            }

            return [
                'status' => 'no_zone_match',
                'fee' => null,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
            ];
        }

        // No area provided or no zones configured
        if ($hasDefaultFee) {
            return [
                'status' => $defaultFee === 0.0 ? 'free' : 'configured',
                'fee' => $defaultFee,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
            ];
        }

        return [
            'status' => 'not_configured',
            'fee' => null,
            'matched_zone_id' => null,
            'matched_zone_name' => null,
            'min_order' => $globalMinOrder,
        ];
    }
}

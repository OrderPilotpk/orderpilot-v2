<?php

namespace App\Services;

use App\Models\Business;

class DeliveryZoneService
{
    /**
     * Canonical delivery quote contract:
     * {
     *   status: configured | free | zone_match | no_zone_match | not_configured | ambiguous | unsupported,
     *   is_eligible: bool,
     *   fee: ?float,
     *   matched_zone_id: ?string,
     *   matched_zone_name: ?string,
     *   min_order: ?float,
     *   requires_clarification: bool,
     *   is_coordinates: bool,
     *   candidate_zones: array<string>,
     *   reason: ?string
     * }
     */
    /**
     * @param  ?string  $chosenArea  The delivery area the customer picked in a list (storefront). When it exactly equals (case-insensitively) one
     *                               configured zone's name or keyword AND the address text mentions that zone, that zone is used instead of scanning
     *                               every zone, so a street that mentions another zone's name cannot make the quote ambiguous. Without it (or when it
     *                               does not fit the address) the address text decides, as before.
     */
    public function quote(Business $business, ?string $areaString = null, ?string $chosenArea = null): array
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

        // Coverage policy: global vs restricted
        $coverageMode = strtolower((string) ($metadata['delivery_coverage_mode'] ?? $metadata['coverage_policy'] ?? ''));
        $allowUnlisted = isset($metadata['allow_unlisted_areas']) ? (bool) $metadata['allow_unlisted_areas'] : null;

        $isExplicitlyGlobal = $coverageMode === 'global' || $allowUnlisted === true;
        $isExplicitlyRestricted = $coverageMode === 'restricted' || $allowUnlisted === false;

        $trimmedArea = trim((string) $areaString);

        // Restricted coverage with zero configured zones must NEVER be eligible merely because default fee exists
        if ($isExplicitlyRestricted && empty($zones)) {
            return [
                'status' => 'unsupported',
                'is_eligible' => false,
                'fee' => null,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
                'requires_clarification' => false,
                'is_coordinates' => false,
                'candidate_zones' => [],
                'reason' => 'RESTRICTED_COVERAGE: Delivery is restricted to configured zones, but no zones are configured.',
            ];
        }

        // 1. Check for coordinates / location pin payloads
        if (! empty($trimmedArea) && $this->isCoordinatesOrPin($trimmedArea)) {
            return [
                'status' => 'unsupported',
                'is_eligible' => false,
                'fee' => null,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
                'requires_clarification' => true,
                'is_coordinates' => true,
                'candidate_zones' => [],
                'reason' => 'COORDINATES_MAPPING_UNSUPPORTED: GPS coordinates or location pins cannot determine delivery zones without recognized neighborhood/area name.',
            ];
        }

        // 2. Zone matching when area and zones are present
        if (! empty($trimmedArea) && ! empty($zones)) {
            $lowerArea = mb_strtolower($trimmedArea);
            $matchedEntries = [];

            // The chosen area only decides between zones the address text really mentions: a made-up area cannot pull a cheaper zone
            // onto an address that is not in it.
            $chosenIndex = $this->exactZoneIndex($zones, (string) $chosenArea);
            if ($chosenIndex !== null && $this->calculateZoneMatchScore($lowerArea, $zones[$chosenIndex]) <= 0) {
                $chosenIndex = null;
            }
            if ($chosenIndex !== null) {
                $matchedEntries[] = ['index' => $chosenIndex, 'zone' => $zones[$chosenIndex], 'score' => 2000];
            } else {
                foreach ($zones as $index => $zone) {
                    $matchScore = $this->calculateZoneMatchScore($lowerArea, $zone);
                    if ($matchScore > 0) {
                        $matchedEntries[] = [
                            'index' => $index,
                            'zone' => $zone,
                            'score' => $matchScore,
                        ];
                    }
                }
            }

            if (! empty($matchedEntries)) {
                // Sort by match score (specificity) descending
                usort($matchedEntries, fn ($a, $b) => $b['score'] <=> $a['score']);
                $topScore = $matchedEntries[0]['score'];

                // Get all candidates with the top score
                $topCandidates = array_values(array_filter($matchedEntries, fn ($m) => $m['score'] === $topScore));

                // If multiple top candidates exist, check for ambiguity
                if (count($topCandidates) > 1) {
                    // Check if they have identical fee and min_order
                    $firstFee = $topCandidates[0]['zone']['fee'] ?? null;
                    $firstMin = $topCandidates[0]['zone']['min_order'] ?? null;
                    $isAmbiguous = false;

                    foreach ($topCandidates as $cand) {
                        if (($cand['zone']['fee'] ?? null) !== $firstFee || ($cand['zone']['min_order'] ?? null) !== $firstMin) {
                            $isAmbiguous = true;
                            break;
                        }
                    }

                    // If multiple distinct zones share top score, flag ambiguous
                    $candidateNames = array_map(fn ($c) => $c['zone']['name'] ?? 'Zone', $topCandidates);
                    if ($isAmbiguous || count(array_unique($candidateNames)) > 1) {
                        return [
                            'status' => 'ambiguous',
                            'is_eligible' => false,
                            'fee' => null,
                            'matched_zone_id' => null,
                            'matched_zone_name' => null,
                            'min_order' => $globalMinOrder,
                            'requires_clarification' => true,
                            'is_coordinates' => false,
                            'candidate_zones' => $candidateNames,
                            'reason' => 'AMBIGUOUS_AREA: Multiple matching zones found ('.implode(', ', $candidateNames).'). Please specify your exact area or unit.',
                        ];
                    }
                }

                // Unambiguous top match
                $winner = $topCandidates[0];
                $zone = $winner['zone'];
                $index = $winner['index'];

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
                    'is_eligible' => $zoneFee !== null,
                    'fee' => $zoneFee,
                    'matched_zone_id' => $zone['id'] ?? ('zone_'.($index + 1)),
                    'matched_zone_name' => $zone['name'] ?? ('Zone '.($index + 1)),
                    'min_order' => $zoneMin,
                    'requires_clarification' => false,
                    'is_coordinates' => false,
                    'candidate_zones' => [$zone['name'] ?? ('Zone '.($index + 1))],
                    'reason' => null,
                ];
            }

            // Area provided, but did not match any configured zone
            if ($isExplicitlyRestricted) {
                return [
                    'status' => 'no_zone_match',
                    'is_eligible' => false,
                    'fee' => null,
                    'matched_zone_id' => null,
                    'matched_zone_name' => null,
                    'min_order' => $globalMinOrder,
                    'requires_clarification' => false,
                    'is_coordinates' => false,
                    'candidate_zones' => [],
                    'reason' => 'UNSUPPORTED_AREA: Delivery is restricted to configured zones and this area is not covered.',
                ];
            }

            if ($hasDefaultFee) {
                return [
                    'status' => $defaultFee === 0.0 ? 'free' : 'no_zone_match',
                    'is_eligible' => true,
                    'fee' => $defaultFee,
                    'matched_zone_id' => null,
                    'matched_zone_name' => null,
                    'min_order' => $globalMinOrder,
                    'requires_clarification' => false,
                    'is_coordinates' => false,
                    'candidate_zones' => [],
                    'reason' => null,
                ];
            }

            return [
                'status' => 'no_zone_match',
                'is_eligible' => false,
                'fee' => null,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
                'requires_clarification' => false,
                'is_coordinates' => false,
                'candidate_zones' => [],
                'reason' => 'UNVERIFIED_AREA: Area did not match configured delivery zones and no default fee is configured.',
            ];
        }

        // 3. No area provided or no zones configured
        if ($isExplicitlyRestricted) {
            return [
                'status' => 'no_zone_match',
                'is_eligible' => false,
                'fee' => null,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
                'requires_clarification' => true,
                'is_coordinates' => false,
                'candidate_zones' => array_map(fn ($z) => $z['name'] ?? 'Zone', $zones),
                'reason' => 'RESTRICTED_COVERAGE: Delivery area is required to verify eligible coverage.',
            ];
        }

        if ($hasDefaultFee) {
            return [
                'status' => $defaultFee === 0.0 ? 'free' : 'configured',
                'is_eligible' => true,
                'fee' => $defaultFee,
                'matched_zone_id' => null,
                'matched_zone_name' => null,
                'min_order' => $globalMinOrder,
                'requires_clarification' => false,
                'is_coordinates' => false,
                'candidate_zones' => [],
                'reason' => null,
            ];
        }

        return [
            'status' => 'not_configured',
            'is_eligible' => false,
            'fee' => null,
            'matched_zone_id' => null,
            'matched_zone_name' => null,
            'min_order' => $globalMinOrder,
            'requires_clarification' => false,
            'is_coordinates' => false,
            'candidate_zones' => [],
            'reason' => 'Delivery pricing is not configured.',
        ];
    }

    /** The one zone whose name (with or without a bracketed note) or keyword equals the chosen area, ignoring case; null when none or several do. */
    private function exactZoneIndex(array $zones, string $chosenArea): ?int
    {
        $wanted = mb_strtolower(trim($chosenArea));
        if ($wanted === '') {
            return null;
        }
        $hits = [];
        foreach ($zones as $index => $zone) {
            if (! is_array($zone)) {
                continue;
            }
            $name = mb_strtolower(trim((string) ($zone['name'] ?? '')));
            $names = [$name, trim((string) preg_replace('/\([^\)]*\)/u', '', $name))];
            foreach ((array) ($zone['keywords'] ?? []) as $keyword) {
                $names[] = mb_strtolower(trim((string) $keyword));
            }
            if (in_array($wanted, array_filter($names, fn ($n) => $n !== ''), true)) {
                $hits[] = $index;
            }
        }

        return count($hits) === 1 ? (int) $hits[0] : null;
    }

    private function isCoordinatesOrPin(string $area): bool
    {
        if (str_contains($area, '📍') || str_contains($area, '📌')) {
            return true;
        }

        // Lat, Long patterns: e.g. 25.3960, 68.3578 or 25.3960,68.3578
        if (preg_match('/-?\d{1,3}\.\d{3,}[\s,]+-?\d{1,3}\.\d{3,}/u', $area)) {
            return true;
        }

        if (preg_match('/\b(?:lat|latitude|long|longitude|coords?)\b/iu', $area) && preg_match('/-?\d{1,3}\.\d+/u', $area)) {
            return true;
        }

        return false;
    }

    private function calculateZoneMatchScore(string $lowerArea, array $zone): int
    {
        $zoneName = mb_strtolower(trim((string) ($zone['name'] ?? '')));
        $cleanZoneName = trim(preg_replace('/\([^\)]*\)/u', '', $zoneName));
        $keywords = array_map('mb_strtolower', $zone['keywords'] ?? []);

        $candidates = array_values(array_filter(array_merge([$cleanZoneName], $keywords)));
        $bestScore = 0;

        foreach ($candidates as $cand) {
            $cand = trim($cand);
            if ($cand === '') {
                continue;
            }

            // Exact match
            if ($cand === $lowerArea) {
                $score = 1000 + mb_strlen($cand);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }

                continue;
            }

            // Word-boundary match: candidate appears as a full phrase/word in customer area
            $escCand = preg_quote($cand, '/');
            if (preg_match('/(?:\b|^)'.$escCand.'(?:\b|$)/iu', $lowerArea)) {
                $score = 500 + mb_strlen($cand);
                if ($score > $bestScore) {
                    $bestScore = $score;
                }

                continue;
            }

            // If customer area appears as a full phrase/word in candidate
            // Must have at least 3 characters and match on whole word boundaries (reject partial word substrings like "bad" in "Latifabad")
            if (mb_strlen($lowerArea) >= 3) {
                $escArea = preg_quote($lowerArea, '/');
                if (preg_match('/(?:\b|^)'.$escArea.'(?:\b|$)/iu', $cand)) {
                    $score = 100 + mb_strlen($lowerArea);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                    }
                }
            }
        }

        return $bestScore;
    }
}

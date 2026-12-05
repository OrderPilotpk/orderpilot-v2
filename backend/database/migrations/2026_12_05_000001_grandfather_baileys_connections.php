<?php

use App\Models\Business;
use App\Models\WhatsAppConnection;
use Illuminate\Database\Migrations\Migration;

/**
 * The WhatsApp Web (QR / Baileys) connection becomes opt-in: from now on only a restaurant a SuperAdmin switched it on for may use it
 * (Meta Cloud API is the default). So that no restaurant that already runs on Baileys loses its connection, every restaurant that
 * has used the Baileys transport (connected before, or connecting right now) gets an explicit "on" record in its feature overrides.
 * A restaurant that already has a Baileys override (on or off) is left exactly as it is, and a restaurant that never connected gets nothing.
 *
 * Idempotent. Rollback removes only the records this migration wrote (reason marker below).
 */
return new class extends Migration
{
    private const REASON = 'Grandfathered: already used WhatsApp Web before it became opt-in (5 Dec 2026)';

    public function up(): void
    {
        WhatsAppConnection::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereNull('transport')->orWhere('transport', 'baileys'))
            ->where(fn ($q) => $q->whereNotNull('connected_at')->orWhereNotNull('last_connected_at')
                ->orWhereIn('status', ['connected', 'connecting', 'reconnecting', 'qr_ready']))
            ->orderBy('id')
            ->chunkById(200, function ($connections): void {
                foreach ($connections as $connection) {
                    $business = Business::withoutGlobalScopes()->withTrashed()->find($connection->business_id);
                    if ($business === null || $business->getFeatureOverride('baileys_gateway') !== null) {
                        continue;
                    }
                    $business->setFeatureOverride('baileys_gateway', true, self::REASON);
                    $business->save();
                }
            });
    }

    public function down(): void
    {
        Business::withoutGlobalScopes()->withTrashed()->orderBy('id')->chunkById(200, function ($businesses): void {
            foreach ($businesses as $business) {
                $override = $business->metadata['feature_overrides']['baileys_gateway'] ?? null;
                if (is_array($override) && ($override['reason'] ?? null) === self::REASON) {
                    $business->setFeatureOverride('baileys_gateway', null);
                    $business->save();
                }
            }
        });
    }
};

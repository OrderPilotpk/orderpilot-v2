<?php

namespace App\Http\Middleware;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Models\KitchenStation;
use App\Services\KitchenStationCredentialService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateKitchenStation
{
    public function handle(Request $request, Closure $next): Response
    {
        $credential = $request->cookie('orderpilot_kds_token') ?? $request->cookies->get('orderpilot_kds_token');
        if (! is_string($credential) || $credential === '') {
            return ApiResponse::error('UNAUTHENTICATED', 'Kitchen station authentication required.', 401);
        }

        $digest = app(KitchenStationCredentialService::class)->digest($credential);
        $station = KitchenStation::query()
            ->where('credential_hash', $digest)
            ->whereNull('revoked_at')
            ->where('credential_expires_at', '>', now())
            ->with('business')
            ->first();

        if (! $station || ! $station->business || ! $station->business->is_active
            || ! in_array($station->business->approval_status ?? 'approved', ['approved', null], true)) {
            return ApiResponse::error('UNAUTHENTICATED', 'Kitchen station authentication required.', 401);
        }

        if (! $station->last_seen_at || $station->last_seen_at->lte(now()->subMinute())) {
            $station->update(['last_seen_at' => now()]);
        }

        $request->attributes->set('kitchen_station', $station);
        $request->attributes->set('business', $station->business);
        CurrentBusinessResolver::set($station->business);

        try {
            return $next($request);
        } finally {
            CurrentBusinessResolver::clear();
        }
    }
}

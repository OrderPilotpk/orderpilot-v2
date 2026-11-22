<?php

namespace App\Http\Middleware;

use App\Models\RestaurantOrder;
use App\Support\OrderTrackingToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ThrottlePublicOrderTracking
{
    private const VALID_LIMIT = 60;

    private const INVALID_IP_LIMIT = 30;

    private const DECAY_SECONDS = 60;

    public static function validKey(string $ip, string $tokenHash): string
    {
        return 'public-tracking:valid:'.hash('sha256', $ip.'|'.$tokenHash);
    }

    public static function invalidIpKey(string $ip): string
    {
        return 'public-tracking:invalid-ip:'.hash('sha256', $ip);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        $trackingToken = (string) ($request->header('X-Order-Tracking-Token') ?: $request->query('tracking_token', ''));
        $tokenHash = $trackingToken !== '' ? OrderTrackingToken::hash($trackingToken) : null;
        $orderId = (string) $request->route('orderId');

        // A malformed id can never be a valid credential and must not reach PostgreSQL (uuid syntax error = 500): it simply counts
        // against the invalid-attempt limit like any other bad request.
        $validCredential = $tokenHash !== null
            && \Illuminate\Support\Str::isUuid($orderId)
            && RestaurantOrder::query()
                ->whereKey($orderId)
                ->where('source', 'qr_menu')
                ->where('tracking_token_hash', $tokenHash)
                ->exists();

        $key = $validCredential
            ? self::validKey($ip, $tokenHash)
            : self::invalidIpKey($ip);
        $maxAttempts = $validCredential ? self::VALID_LIMIT : self::INVALID_IP_LIMIT;

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return response()->json([
                'error' => [
                    'code' => 'TOO_MANY_REQUESTS',
                    'message' => 'Too many tracking requests. Please try again shortly.',
                ],
            ], 429, [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        return $next($request);
    }
}

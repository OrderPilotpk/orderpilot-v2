<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

class SetTokenFromCookie
{
    /**
     * Handle an incoming request.
     * If the Authorization header is absent, extract the Sanctum token from the HttpOnly cookie.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->bearerToken()) {
            $rawToken = $request->cookie('orderpilot_token') ?? $request->cookies->get('orderpilot_token');
            if (is_string($rawToken) && $rawToken !== '') {
                $token = null;
                if (str_contains($rawToken, '|')) {
                    $token = $rawToken;
                } else {
                    try {
                        $decrypted = Crypt::decrypt($rawToken, false);
                        if (is_string($decrypted) && str_contains($decrypted, '|')) {
                            $token = $decrypted;
                        }
                    } catch (\Throwable $e) {
                        // Invalid cookie payload - fail gracefully
                    }
                }

                if ($token) {
                    $request->headers->set('Authorization', 'Bearer '.$token);
                    $request->server->set('HTTP_AUTHORIZATION', 'Bearer '.$token);

                    // Let Sanctum validate the token (expiry, global expiration, provider) and attach it to
                    // the user, so a cookie is never more powerful than the same bearer token and logout
                    // can revoke it. An invalid or expired token leaves the request unauthenticated.
                    $user = auth()->guard('sanctum')->user();
                    if ($user) {
                        $request->setUserResolver(fn () => $user);
                        auth()->setUser($user);
                    }
                }
            }
        }

        return $next($request);
    }
}

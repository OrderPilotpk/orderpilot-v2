<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\PersonalAccessToken;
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

                    $accessToken = PersonalAccessToken::findToken($token);
                    if ($accessToken && $accessToken->tokenable) {
                        $user = $accessToken->tokenable;
                        $request->setUserResolver(fn () => $user);
                        auth()->setUser($user);
                        auth()->guard('sanctum')->setUser($user);
                    }
                }
            }
        }

        return $next($request);
    }
}

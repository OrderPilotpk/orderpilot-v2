<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectOversizedPublicOrderRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $contentLength = $request->headers->get('Content-Length');
        $maxBytes = (int) config('storefront.limits.max_public_order_request_bytes', 65536);

        $actualBytes = strlen($request->getContent());
        if (($contentLength !== null && (int) $contentLength > $maxBytes) || $actualBytes > $maxBytes) {
            return ApiResponse::error(
                'REQUEST_TOO_LARGE',
                'This order request is too large. Please reduce the cart details and try again.',
                413
            );
        }

        return $next($request);
    }
}

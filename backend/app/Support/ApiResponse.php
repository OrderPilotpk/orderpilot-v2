<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class ApiResponse
{
    /**
     * Standard success envelope:
     * {
     *   "data": ...,
     *   "meta": ...
     * }
     */
    public static function success(mixed $data = [], array $meta = [], int $status = 200): JsonResponse
    {
        $payload = ['data' => $data];

        if (!empty($meta)) {
            $payload['meta'] = $meta;
        }

        return response()->json($payload, $status);
    }

    /**
     * Standard error envelope:
     * {
     *   "error": {
     *     "code": "VALIDATION_ERROR",
     *     "message": "...",
     *     "request_id": "..."
     *   }
     * }
     */
    public static function error(string $code, string $message, int $status = 400, ?array $details = null): JsonResponse
    {
        $payload = [
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => (string) Str::uuid(),
            ],
        ];

        if ($details !== null) {
            $payload['error']['details'] = $details;
        }

        return response()->json($payload, $status);
    }
}

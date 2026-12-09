<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/superadmin/subscription-billing/status: the rollout controls the SuperAdmin screens depend on, readable WITHOUT attempting
 * (and failing) a mutation. A read: never gated, never changes anything. The values are the config the middleware enforces.
 */
class SuperAdminSubscriptionBillingStatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $monthly = (array) config('commercial_billing.monthly');

        return ApiResponse::success([
            'servicing_enabled' => (bool) ($monthly['servicing_enabled'] ?? false),
            'notices_mode' => (string) ($monthly['notices_mode'] ?? 'off'),
            'onboarding_enabled' => (bool) ($monthly['onboarding_enabled'] ?? false),
            'plan_publication_enabled' => (bool) ($monthly['plan_publication_enabled'] ?? false),
        ]);
    }
}

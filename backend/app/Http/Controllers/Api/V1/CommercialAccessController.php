<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The restaurant's own commercial access (Phase 7): healthy / grace / paused, when grace ends and which public channels take
 * new orders. Read-only and tenant-scoped (owner and manager); no wallet amounts. Reachable in every commercial state: a
 * paused restaurant keeps its dashboard, billing and top-ups (contract §11).
 */
class CommercialAccessController extends Controller
{
    public function __construct(private readonly CommercialAccessLifecycle $lifecycle) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->lifecycle->decide(CurrentBusinessResolver::get())->toOwnerArray());
    }
}

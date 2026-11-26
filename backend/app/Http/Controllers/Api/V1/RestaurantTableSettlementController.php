<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Restaurant\Exceptions\TableSettlementBlockedException;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Domain\Restaurant\Services\RestaurantTableSettlementService;
use App\Http\Controllers\Controller;
use App\Models\RestaurantTableSession;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RestaurantTableSettlementController extends Controller
{
    /** The business's open table sessions with their bill state (GET table-sessions). */
    public function index(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();

        return ApiResponse::success(['sessions' => app(RestaurantTableSettlementService::class)->openSessions($business)]);
    }

    public function bill(Request $request, string $session): JsonResponse
    {
        return ApiResponse::success(app(RestaurantTableSettlementService::class)->billSummary($this->findSession($request, $session)));
    }

    public function settleAndClose(Request $request, string $session): JsonResponse
    {
        try {
            return ApiResponse::success(app(RestaurantTableSettlementService::class)->settleAndClose($this->findSession($request, $session), $request->user()));
        } catch (TableSettlementBlockedException $exception) {
            return ApiResponse::error('TABLE_SETTLEMENT_BLOCKED', $exception->getMessage(), 422, ['blockers' => $exception->blockers]);
        } catch (InvalidArgumentException $exception) {
            [$code, $message] = array_pad(explode(': ', $exception->getMessage(), 2), 2, null);
            return ApiResponse::error($code ?: 'TABLE_SETTLEMENT_BLOCKED', $message ?: 'Table settlement is blocked.', 422);
        }
    }

    private function findSession(Request $request, string $id): RestaurantTableSession
    {
        $business = $request->attributes->get('business') ?? CurrentBusinessResolver::get();
        return RestaurantTableSession::withoutGlobalScopes()->where('business_id', $business->id)->findOrFail($id);
    }
}

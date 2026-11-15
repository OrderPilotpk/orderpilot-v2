<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Notifications\NotificationMode;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Http\Controllers\Controller;
use App\Models\CommercialNotificationEvent;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant's in-app billing notices (owner and manager, read-only, tenant-scoped). Only events recorded while the mode was
 * `on` are ever shown: events recorded in `observe` are a SuperAdmin shadow record and never reach a restaurant. The recipient
 * snapshot is never returned.
 */
class PaygNotificationController extends Controller
{
    public function __construct(private readonly PaygNotificationDeliveryService $delivery) {}

    public function index(Request $request): JsonResponse
    {
        $business = $request->attributes->get('business');
        // The API follows the CURRENT mode: while notifications are off or only observed, owners see nothing at all (an event
        // recorded earlier in `on` reappears only when the mode is `on` again). Observe-generated events are never shown.
        if (! NotificationMode::isOn()) {
            return ApiResponse::success([]);
        }
        $now = CarbonImmutable::now();
        $events = CommercialNotificationEvent::query()->where('business_id', $business->id)
            ->where('generation_mode', CommercialNotificationEvent::MODE_ON)->orderByDesc('occurred_at')->limit(50)->get();

        return ApiResponse::success($events->map(fn (CommercialNotificationEvent $e) => [
            'id' => $e->id, 'kind' => $e->kind, 'occurred_at' => $e->occurred_at?->toIso8601String(), 'facts' => $e->publicFacts(),
            // Whether the notice still describes the present (a trial notice stops applying once its window has passed).
            'applies' => $this->delivery->staleReason($e, $now) === null,
        ])->values());
    }
}

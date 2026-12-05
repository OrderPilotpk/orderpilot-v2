<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Notifications\ConnectionNoticeDetector;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\NoticeKinds;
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
            ->where('generation_mode', CommercialNotificationEvent::MODE_ON)
            // Hidden notices are filtered IN THE QUERY, before the 50-item limit, so they can never crowd out an eligible one: a wallet
            // notice is listed only while its own switch is on (provisional T34 wording), and a 50 % event folded into a combined 90 %
            // notice (D12) is never listed on its own.
            ->when(NoticeKinds::disabled() !== [], fn ($q) => $q->whereNotIn('kind', NoticeKinds::disabled()))
            ->whereNull('facts->combined_into')
            // The WhatsApp connection notice is email only: it is not a billing notice and is never listed in the billing panel.
            ->whereNotIn('kind', ConnectionNoticeDetector::KINDS)
            // Onboarding mails are optional e-mails, not billing notices.
            ->whereNotIn('kind', \App\Domain\CommercialBilling\Notifications\OnboardingNoticeDetector::KINDS)
            ->orderByDesc('occurred_at')->limit(50)->get();

        return ApiResponse::success($events->map(fn (CommercialNotificationEvent $e) => [
            'id' => $e->id, 'kind' => $e->kind, 'occurred_at' => $e->occurred_at?->toIso8601String(), 'facts' => $e->publicFacts(),
            // The approved wording (D2), rendered server-side from the language file: the UI only displays it.
            'title' => NoticeCopy::subject($e->kind, $e->publicFacts()), 'message' => NoticeCopy::body($e->kind, $e->publicFacts(), (string) $business->name),
            'timezone' => $e->publicFacts()['timezone'] ?? null, 'trial_ends_at' => $e->publicFacts()['trial_ends_at'] ?? null, 'wallet_state' => NoticeCopy::walletState($e->publicFacts()),
            // Whether the notice still describes the present (a trial notice stops applying once its window has passed).
            'applies' => $this->delivery->staleReason($e, $now) === null,
        ])->values());
    }
}

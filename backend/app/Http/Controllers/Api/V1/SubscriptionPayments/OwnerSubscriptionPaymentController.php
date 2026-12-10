<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentPresenter;
use App\Domain\MultiTenancy\CurrentBusinessResolver;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPayment;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The restaurant's side of subscription payments. Reads: owner and manager. Submission: owner only (route middleware). Every query is
 * scoped to the current business; another restaurant's id is a 404.
 */
class OwnerSubscriptionPaymentController extends Controller
{
    use HandlesPaymentRefusals;

    public function __construct(private readonly PaymentPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $page = SubscriptionPayment::query()->where('business_id', $this->businessId())
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', (string) $status))
            ->orderByDesc('submitted_at')->paginate(max(1, min(100, (int) $request->query('per_page', 20))));

        return ApiResponse::success(collect($page->items())->map(fn ($p) => $this->presenter->payment($p))->all(),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(string $payment): JsonResponse
    {
        return ApiResponse::success($this->presenter->payment($this->mine($payment)));
    }

    public function proof(string $payment): StreamedResponse|JsonResponse
    {
        return $this->proofResponse($this->mine($payment));
    }

    public function submit(Request $request, string $invoice): JsonResponse
    {
        return $this->submitFor($request, $this->businessId(), $invoice, (string) $request->user()->id);
    }

    private function mine(string $paymentId): SubscriptionPayment
    {
        return SubscriptionPayment::query()->where('business_id', $this->businessId())->whereKey($paymentId)->firstOrFail();
    }

    private function businessId(): string
    {
        $business = CurrentBusinessResolver::get();
        abort_unless($business, 400, 'Tenant context required.');

        return (string) $business->id;
    }
}

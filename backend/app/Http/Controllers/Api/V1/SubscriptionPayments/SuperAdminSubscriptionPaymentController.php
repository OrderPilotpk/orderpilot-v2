<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentPresenter;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** SuperAdmin (+ 2FA) side: the verification queue, the proof view, verify / reject / reverse, and entering a payment on a restaurant's behalf. */
class SuperAdminSubscriptionPaymentController extends Controller
{
    use HandlesPaymentRefusals;

    private bool $adminView = true;

    public function __construct(private readonly PaymentPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:pending_verification,verified,rejected,reversed'], 'business_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:120'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = SubscriptionPayment::query()
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['business_id'] ?? null, fn ($q, $v) => $q->where('business_id', $v))
            ->when($filters['search'] ?? null, fn ($q, $v) => $q->where('external_reference', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $v).'%'))
            ->orderByRaw("case when status = 'pending_verification' then 0 else 1 end")->orderBy('submitted_at')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::success(collect($page->items())->map(fn ($p) => $this->presenter->payment($p, true))->all(),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(string $payment): JsonResponse
    {
        return ApiResponse::success($this->presenter->payment(SubscriptionPayment::query()->findOrFail($payment), true));
    }

    public function proof(string $payment): StreamedResponse|JsonResponse
    {
        return $this->proofResponse(SubscriptionPayment::query()->findOrFail($payment));
    }

    public function verify(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['received_amount_minor' => ['required', 'integer', 'min:0']]);

        return $this->guard(fn () => $this->done(app(SubscriptionPaymentService::class)->verify($payment, (string) $request->user()->id, (int) $data['received_amount_minor'])));
    }

    public function reject(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->guard(fn () => $this->done(app(SubscriptionPaymentService::class)->reject($payment, $data['reason'], (string) $request->user()->id)));
    }

    public function reverse(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->guard(fn () => $this->done(app(SubscriptionPaymentService::class)->reverse($payment, $data['reason'], (string) $request->user()->id)));
    }

    /** A SuperAdmin enters a payment for a restaurant. A different SuperAdmin must still verify it (no override). */
    public function submitOnBehalf(Request $request, string $invoice): JsonResponse
    {
        $row = SubscriptionInvoice::query()->findOrFail($invoice);

        return $this->submitFor($request, (string) $row->business_id, (string) $row->id, (string) $request->user()->id);
    }

    private function done(SubscriptionPayment $payment): JsonResponse
    {
        return ApiResponse::success($this->presenter->payment($payment, true));
    }
}

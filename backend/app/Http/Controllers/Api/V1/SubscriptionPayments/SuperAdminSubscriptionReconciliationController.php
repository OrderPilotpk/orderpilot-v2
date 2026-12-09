<?php

namespace App\Http\Controllers\Api\V1\SubscriptionPayments;

use App\Domain\CommercialBilling\Subscriptions\Payments\PaymentPresenter;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionReconciliationService;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPaymentException;
use App\Models\SubscriptionRefund;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** SuperAdmin (+ 2FA): payment exceptions (open, resolve, confirm a refund) and the read-only refund records. */
class SuperAdminSubscriptionReconciliationController extends Controller
{
    use HandlesPaymentRefusals;

    public function __construct(private readonly PaymentPresenter $presenter, private readonly SubscriptionReconciliationService $service) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', 'in:open,resolved'], 'business_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = SubscriptionPaymentException::query()
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))->when($f['business_id'] ?? null, fn ($q, $v) => $q->where('business_id', $v))
            ->orderByDesc('created_at')->paginate((int) ($f['per_page'] ?? 20));

        return ApiResponse::success(collect($page->items())->map(fn ($e) => $this->presenter->exception($e))->all(),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(string $exception): JsonResponse
    {
        return ApiResponse::success($this->presenter->exception(SubscriptionPaymentException::query()->findOrFail($exception)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['required', 'uuid'], 'kind' => ['required', 'in:'.implode(',', SubscriptionReconciliationService::KINDS)], 'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'], 'payment_method' => ['nullable', 'string', 'max:24'], 'reference' => ['nullable', 'string', 'max:100'],
            'related_invoice_id' => ['nullable', 'uuid'], 'related_payment_id' => ['nullable', 'uuid'],
        ]);

        return $this->guard(fn () => ApiResponse::success($this->presenter->exception($this->service->open($data, (string) $request->user()->id)), [], 201));
    }

    public function resolve(Request $request, string $exception): JsonResponse
    {
        $data = $request->validate([
            'resolution' => ['required', 'in:link,refund,dismiss'], 'reason' => ['nullable', 'string', 'max:500'], 'invoice_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', 'string', 'max:24'], 'reference' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->guard(fn () => ApiResponse::success($this->presenter->exception($this->service->resolve($exception, $data['resolution'], $data, (string) $request->user()->id))));
    }

    public function confirmRefund(Request $request, string $exception): JsonResponse
    {
        return $this->guard(function () use ($request, $exception): JsonResponse {
            $refund = $this->service->confirmRefund($exception, (string) $request->user()->id);

            return ApiResponse::success($this->presenter->refund($refund), [], 201);
        });
    }

    public function refunds(Request $request): JsonResponse
    {
        $page = SubscriptionRefund::query()->when($request->query('business_id'), fn ($q, $v) => $q->where('business_id', (string) $v))
            ->orderByDesc('created_at')->paginate(max(1, min(100, (int) $request->query('per_page', 20))));

        return ApiResponse::success(collect($page->items())->map(fn ($r) => $this->presenter->refund($r))->all(),
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function refund(string $refund): JsonResponse
    {
        return ApiResponse::success($this->presenter->refund(SubscriptionRefund::query()->findOrFail($refund)));
    }
}

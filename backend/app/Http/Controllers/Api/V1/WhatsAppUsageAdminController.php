<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\WhatsApp\Billing\WhatsAppBillingOwnershipService;
use App\Domain\WhatsApp\Billing\WhatsAppRateCardService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * SuperAdmin-only (routes are inside the SuperAdmin group): WhatsApp usage and estimated Meta cost per restaurant and
 * business number, who Meta bills for each number, and Meta rate cards. Nothing here charges a restaurant (contract M-3).
 */
class WhatsAppUsageAdminController extends Controller
{
    public function __construct(
        private readonly WhatsAppUsageLedger $usage,
        private readonly WhatsAppBillingOwnershipService $owners,
        private readonly WhatsAppRateCardService $rates,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$start, $end] = $this->period($request);
        $rows = $this->usage->summarize($start, $end);
        $names = Business::withTrashed()->whereIn('id', array_keys($rows))->pluck('name', 'id')->all();

        return ApiResponse::success([
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'basis' => 'estimated', 'invoice_verified' => false, 'allowance_per_number_month' => $this->usage->allowancePerNumberMonth(),
            'evidence_coverage' => $this->usage->coverage($start, $end),
            'restaurants' => collect($rows)->map(fn (array $row, string $id) => ['business' => ['id' => $id, 'name' => $names[$id] ?? null]] + $row)->values()->all(),
        ]);
    }

    public function show(Request $request, string $business): JsonResponse
    {
        $model = Business::withTrashed()->findOrFail($business);
        [$start, $end] = $this->period($request);

        return ApiResponse::success([
            'period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'semantics' => '[start,end)'],
            'business' => ['id' => (string) $model->id, 'name' => $model->name],
            'basis' => 'estimated', 'invoice_verified' => false,
            'usage' => $this->usage->summarize($start, $end, (string) $model->id)[(string) $model->id] ?? $this->usage->emptySummary($this->usage->coverage($start, $end)),
        ]);
    }

    public function setOwner(Request $request, string $business, string $phoneNumberId): JsonResponse
    {
        $data = $request->validate([
            'owner' => ['required', 'string'],
            'effective_from' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        try {
            $record = $this->owners->set($business, $phoneNumberId, $data['owner'], ! empty($data['effective_from']) ? Carbon::parse($data['effective_from']) : null, $data['reason'], (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e);
        }

        return ApiResponse::success($record->only(['id', 'phone_number_id', 'business_id', 'owner', 'reason', 'set_by_id']) + ['effective_from' => $record->effective_from->toIso8601String()], [], 201);
    }

    public function owners(string $business, string $phoneNumberId): JsonResponse
    {
        Business::withTrashed()->findOrFail($business);

        return ApiResponse::success($this->owners->history($phoneNumberId)->where('business_id', $business)->values()
            ->map(fn ($r) => $r->only(['id', 'owner', 'reason', 'set_by_id']) + ['effective_from' => $r->effective_from->toIso8601String()])->all());
    }

    public function rates(): JsonResponse
    {
        return ApiResponse::success($this->rates->all()->map(fn ($r) => $r->only(['id', 'market', 'category', 'currency', 'source_reference', 'notes', 'recorded_by_id'])
            + ['rate' => (string) $r->rate, 'effective_from' => $r->effective_from->toIso8601String()])->all());
    }

    public function recordRate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'market' => ['required', 'string', 'max:4'], 'category' => ['required', 'string', 'max:32'], 'currency' => ['required', 'string', 'size:3'],
            'rate' => ['required', 'string', 'max:30'], 'effective_from' => ['required', 'date'], 'source_reference' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        try {
            $rate = $this->rates->record($data['market'], $data['category'], $data['currency'], $data['rate'], Carbon::parse($data['effective_from']), $data['source_reference'], $data['notes'] ?? null, (string) $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e);
        }

        return ApiResponse::success($rate->only(['id', 'market', 'category', 'currency', 'source_reference']) + ['rate' => (string) $rate->rate, 'effective_from' => $rate->effective_from->toIso8601String()], [], 201);
    }

    private function failure(InvalidArgumentException $e): JsonResponse
    {
        [$code, $message] = array_pad(explode(': ', $e->getMessage(), 2), 2, $e->getMessage());
        $status = match (true) {
            str_ends_with($code, '_NOT_FOUND') => 404,
            str_ends_with($code, '_FORBIDDEN') => 403,
            str_ends_with($code, '_DUPLICATE'), str_ends_with($code, '_NOT_LATER') => 409,
            default => 422,
        };

        return ApiResponse::error($code, $message, $status);
    }

    /** UTC [start,end); default the current month; at most 366 days. @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request): array
    {
        $request->validate(['period_start' => ['nullable', 'date'], 'period_end' => ['nullable', 'date']]);
        $start = $request->filled('period_start') ? Carbon::parse((string) $request->query('period_start'))->utc() : Carbon::now('UTC')->startOfMonth();
        $end = $request->filled('period_end') ? Carbon::parse((string) $request->query('period_end'))->utc() : $start->copy()->addMonth();
        abort_if(! $end->greaterThan($start) || $start->diffInDays($end) > 366, 422, 'The period must end after it starts and be at most 366 days.');

        return [$start, $end];
    }
}

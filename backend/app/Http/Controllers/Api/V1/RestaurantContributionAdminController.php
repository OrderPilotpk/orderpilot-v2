<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Contribution\AiProviderInvoiceService;
use App\Domain\CommercialBilling\Contribution\RestaurantContributionService;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * SuperAdmin-only (routes are inside the SuperAdmin group): restaurant contribution after estimated AI provider cost, and
 * provider invoice records. A restaurant never sees OrderPilot's margin or provider costs (contract §2.1).
 */
class RestaurantContributionAdminController extends Controller
{
    public function __construct(
        private readonly RestaurantContributionService $contribution,
        private readonly AiProviderInvoiceService $invoices,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$start, $end] = $this->period($request);
        $report = $this->contribution->forPeriod($start, $end);
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));
        $page = max(1, (int) $request->query('page', 1));
        $rows = $report['rows'];

        return ApiResponse::success([
            'period' => $report['period'],
            'totals' => $report['totals'],
            'notes' => $report['notes'],
            'rows' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => count($rows)],
            'provider_invoices' => $this->invoices->comparisons($start, $end),
        ]);
    }

    public function show(Request $request, string $business): JsonResponse
    {
        $model = Business::withTrashed()->findOrFail($business);
        [$start, $end] = $this->period($request);
        $report = $this->contribution->forPeriod($start, $end, (string) $model->id);

        return ApiResponse::success([
            'period' => $report['period'],
            'notes' => $report['notes'],
            'restaurant' => $report['rows'][0] ?? null,
            'business' => ['id' => (string) $model->id, 'name' => $model->name],
        ]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $start = $request->filled('period_start') ? Carbon::parse((string) $request->query('period_start'))->utc() : null;
        $end = $request->filled('period_end') ? Carbon::parse((string) $request->query('period_end'))->utc() : null;

        return ApiResponse::success($this->invoices->comparisons($start, $end));
    }

    public function recordInvoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:40'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'invoiced_amount_usd' => ['required', 'string', 'max:30'],
            'invoice_reference' => ['required', 'string', 'min:3', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'supersedes_id' => ['nullable', 'uuid'],
        ]);

        try {
            $record = $this->invoices->record(
                $data['provider'], Carbon::parse($data['period_start'])->utc(), Carbon::parse($data['period_end'])->utc(),
                $data['invoiced_amount_usd'], $data['invoice_reference'], $data['notes'] ?? null, (string) $request->user()->id, $data['supersedes_id'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            [$code, $message] = array_pad(explode(': ', $e->getMessage(), 2), 2, $e->getMessage());

            // A conflict with what is already recorded is 409; an invalid request (incl. a cross-period correction) is 422.
            $conflict = in_array($code, ['AI_PROVIDER_INVOICE_DUPLICATE', 'AI_PROVIDER_INVOICE_PERIOD_EXISTS', 'AI_PROVIDER_INVOICE_PERIOD_OVERLAP', 'AI_PROVIDER_INVOICE_STALE_CORRECTION'], true);

            return ApiResponse::error($code, $message, $conflict ? 409 : 422);
        }

        return ApiResponse::success($this->invoices->compare($record), [], 201);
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

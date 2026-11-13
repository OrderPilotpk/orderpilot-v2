<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Access\CommercialFinanceIncidentService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessCommercialAccessTransition;
use App\Models\BusinessWallet;
use App\Models\CommercialFinanceIncident;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SuperAdmin-only (routes are inside the SuperAdmin group): a restaurant's commercial access state with its transition history,
 * and the finance incident queue (Phase 7). Resolving an incident needs a reason and moves no money. Nothing here changes the
 * grace policy, a suspension or a wallet.
 */
class CommercialAccessAdminController extends Controller
{
    public function __construct(
        private readonly CommercialAccessLifecycle $lifecycle,
        private readonly CommercialFinanceIncidentService $incidents,
    ) {}

    public function show(string $business): JsonResponse
    {
        $model = Business::withTrashed()->findOrFail($business);

        return ApiResponse::success([
            'business' => ['id' => (string) $model->id, 'name' => $model->name, 'is_active' => (bool) $model->is_active],
            'policy' => $this->lifecycle->settings()->toArray(),
            'commercial_access' => $this->lifecycle->decide($model)->toAdminArray(),
            'transitions' => BusinessCommercialAccessTransition::query()->where('business_id', $model->id)->orderByDesc('sequence')->limit(200)->get()
                ->map(fn (BusinessCommercialAccessTransition $t) => [
                    'sequence' => $t->sequence, 'from_state' => $t->from_state, 'to_state' => $t->to_state, 'reason_code' => $t->reason_code,
                    'trigger' => $t->trigger, 'grace_started_at' => $t->grace_started_at?->toIso8601String(), 'grace_ends_at' => $t->grace_ends_at?->toIso8601String(),
                    'grace_hours' => $t->grace_hours, 'policy_mode' => $t->policy_mode, 'available_minor' => $t->available_minor,
                    'admission_floor_minor' => $t->admission_floor_minor, 'wallet_transaction_id' => $t->wallet_transaction_id,
                    'occurred_at' => $t->occurred_at->toIso8601String(),
                ])->all(),
            'finance_incidents' => CommercialFinanceIncident::query()->where('business_id', $model->id)->orderByDesc('opened_at')->limit(100)->get()
                ->map(fn (CommercialFinanceIncident $i) => $i->toAdminArray())->all(),
        ]);
    }

    public function incidents(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:open,acknowledged,outstanding,cleared,resolved,unresolved'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $query = CommercialFinanceIncident::query()->with('business:id,name')->orderByDesc('opened_at');
        // Default: everything not resolved. Resolution needs clearance, so every outstanding (still negative) incident is in it.
        match ($data['status'] ?? 'unresolved') {
            'open' => $query->whereNull('cleared_at')->whereNull('acknowledged_at'),
            'acknowledged' => $query->whereNull('cleared_at')->whereNotNull('acknowledged_at'),
            'outstanding' => $query->whereNull('cleared_at'),
            'cleared' => $query->whereNotNull('cleared_at')->whereNull('resolved_at'),
            'resolved' => $query->whereNotNull('resolved_at'),
            default => $query->whereNull('resolved_at'),
        };
        $page = $query->paginate((int) ($data['per_page'] ?? 25));
        $balances = BusinessWallet::withoutGlobalScopes()->whereIn('business_id', collect($page->items())->pluck('business_id')->unique()->all())
            ->pluck('balance_minor', 'business_id');

        return ApiResponse::success([
            'incidents' => collect($page->items())->map(fn (CommercialFinanceIncident $i) => $i->toAdminArray() + [
                'business_name' => $i->business?->name, 'current_balance_minor' => isset($balances[$i->business_id]) ? (int) $balances[$i->business_id] : null,
            ])->all(),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'outstanding_total' => CommercialFinanceIncident::query()->whereNull('cleared_at')->count(),
        ]);
    }

    public function acknowledge(Request $request, string $incident): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->act(fn () => $this->incidents->acknowledge($incident, $data['note'], (string) $request->user()->id));
    }

    public function resolve(Request $request, string $incident): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return $this->act(fn () => $this->incidents->resolve($incident, $data['reason'], (string) $request->user()->id));
    }

    /** @param  callable(): array{incident: CommercialFinanceIncident, replayed: bool}  $action */
    private function act(callable $action): JsonResponse
    {
        try {
            $result = $action();
        } catch (CommercialAccountingException $exception) {
            $code = strtok($exception->getMessage(), ':');
            $status = match ($code) {
                'FINANCE_INCIDENT_NOT_FOUND' => 404,
                'FINANCE_INCIDENT_FORBIDDEN' => 403,
                'FINANCE_INCIDENT_ALREADY_RESOLVED', 'FINANCE_INCIDENT_NOT_CLEARED', 'FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED', 'FINANCE_INCIDENT_ALREADY_CLEARED' => 409,
                default => 422,
            };

            return ApiResponse::error((string) $code, trim(substr($exception->getMessage(), strlen((string) $code) + 1)), $status);
        }

        return ApiResponse::success(['incident' => $result['incident']->toAdminArray(), 'replayed' => $result['replayed']]);
    }
}

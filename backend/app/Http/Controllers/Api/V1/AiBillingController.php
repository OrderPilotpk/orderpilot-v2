<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\AI\Api\AiBillingApiException;
use App\Domain\AI\Api\AiBillingApiService;
use App\Domain\AI\Statements\BillingStatementException;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiStatementCollection;
use App\Models\FxRateSnapshot;
use App\Services\PlatformSettingsService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AiBillingController
{
    public function __construct(
        private readonly AiBillingApiService $api,
        private readonly BusinessAiBillingStatementService $statements,
        private readonly BusinessAiStatementCollectionService $collections,
    ) {}

    public function ownerOverview(Request $request): JsonResponse
    {
        return ApiResponse::success($this->api->ownerOverview($request->attributes->get('business')));
    }

    public function ownerProvider(Request $request): JsonResponse
    {
        return ApiResponse::success($this->api->providerConfig($request->attributes->get('business')));
    }

    public function ownerUpdateProvider(Request $request): JsonResponse
    {
        return $this->phaseOneDisabled('Restaurant provider and model configuration is no longer available.');

        $validated = $request->validate(['provider_mode' => ['required', Rule::in(['managed', 'business_api'])], 'selected_model_id' => 'nullable|uuid']);
        try {
            return ApiResponse::success($this->api->provider($this->api->updateProvider($request->attributes->get('business'), $validated, 'owner', $request->user()->id), $request->attributes->get('business')->aiCredential()->first()));
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function ownerModels(): JsonResponse
    {
        return ApiResponse::success($this->api->ownerModels()->map(fn (AiModel $model) => $this->api->model($model))->values());
    }

    public function ownerCredential(Request $request): JsonResponse
    {
        return $this->phaseOneDisabled('Restaurant Gemini API credentials are no longer configurable.');

        $validated = $request->validate(['api_key' => 'required|string|min:8|max:4096']);
        try {
            $credential = $this->api->saveCredential($request->attributes->get('business'), $validated['api_key'], 'owner', $request->user()->id);
            return ApiResponse::success(['configured' => true, 'last_four' => $credential->key_last_four, 'status' => $credential->status, 'verified_at' => null, 'configured_by' => 'owner'], [], 201);
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function ownerRemoveCredential(Request $request): JsonResponse
    {
        return $this->phaseOneDisabled('Restaurant Gemini API credentials are no longer configurable.');

        $this->api->removeCredential($request->attributes->get('business'));
        return ApiResponse::success(['configured' => false]);
    }

    public function ownerCalls(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = AiProviderCall::query()->where('business_id', $request->attributes->get('business')->id)->latest('started_at')->latest('created_at')->paginate($perPage);
        return ApiResponse::success(collect($paginator->items())->map(fn (AiProviderCall $call) => $this->api->call($call))->values(), ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function ownerStatements(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $this->statements->history($request->attributes->get('business')->id)->paginate($perPage);
        return ApiResponse::success(collect($paginator->items())->map(fn (BusinessAiBillingStatement $statement) => $this->api->statement($statement))->values(), ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function ownerStatement(Request $request, string $statement): JsonResponse
    {
        $record = BusinessAiBillingStatement::query()->where('business_id', $request->attributes->get('business')->id)->whereKey($statement)->firstOrFail();
        return ApiResponse::success($this->api->statement($record));
    }

    public function adminOverview(): JsonResponse
    {
        $businesses = Business::query()->with(['aiSetting.selectedModel', 'aiBillingSetting', 'aiCredential'])->get();
        $calls = AiProviderCall::query()->where('provider_mode', 'managed')->where('financial_status', 'calculated')->get(['business_id', 'provider_cost_pkr', 'managed_service_fee_pkr', 'billable_ai_total_pkr']);
        $totals = ['provider_cost_pkr' => '0.000000000000', 'managed_service_fee_pkr' => '0.000000000000', 'billable_ai_total_pkr' => '0.000000000000'];
        foreach ($calls as $call) {
            foreach (array_keys($totals) as $field) {
                $totals[$field] = \App\Domain\AI\Pricing\DecimalMath::add($totals[$field], (string) ($call->{$field} ?: '0'));
            }
        }
        return ApiResponse::success(['businesses' => ['ai_enabled' => $businesses->filter(fn (Business $business) => $business->isAiEnabled())->count(), 'managed' => $businesses->filter(fn (Business $business) => $business->aiSetting?->provider_mode === 'managed')->count(), 'business_api_configured' => $businesses->filter(fn (Business $business) => $business->aiSetting?->provider_mode === 'business_api' && $business->aiCredential !== null)->count()], 'financial' => ['provider_cost_pkr' => $this->api->money($totals['provider_cost_pkr'], 'PKR'), 'managed_service_fee_pkr' => $this->api->money($totals['managed_service_fee_pkr'], 'PKR'), 'billable_ai_total_pkr' => $this->api->money($totals['billable_ai_total_pkr'], 'PKR')], 'financial_unresolved_calls' => AiProviderCall::query()->where('provider_mode', 'managed')->whereIn('financial_status', ['pending', 'unresolved_fx', 'unresolved_fee'])->count(), 'provider_health' => ['gemini' => ['calls' => $calls->count(), 'status' => $calls->isEmpty() ? 'no_data' : 'active']]]);
    }

    public function adminBusinesses(Request $request): JsonResponse
    {
        $query = Business::query()->with(['aiSetting.selectedModel', 'aiBillingSetting']);
        if ($request->filled('search')) {
            $search = '%'.strtolower((string) $request->query('search')).'%';
            $query->where(function ($q) use ($search) { $q->whereRaw('LOWER(name) LIKE ?', [$search])->orWhereRaw('LOWER(phone) LIKE ?', [$search]); });
        }
        if ($request->filled('provider_mode')) $query->whereHas('aiSetting', fn ($q) => $q->where('provider_mode', $request->query('provider_mode')));
        if ($request->filled('billing_type')) $query->whereHas('aiBillingSetting', fn ($q) => $q->where('billing_type', $request->query('billing_type')));
        if ($request->filled('ai_enabled')) $query->where('ai_enabled', filter_var($request->query('ai_enabled'), FILTER_VALIDATE_BOOLEAN));
        $paginator = $query->latest()->paginate(min(100, max(1, (int) $request->query('per_page', 20))));
        $pageBusinesses = collect($paginator->items());
        $unresolvedBusinessIds = AiProviderCall::query()
            ->whereIn('business_id', $pageBusinesses->pluck('id'))
            ->where('provider_mode', 'managed')
            ->whereIn('financial_status', ['pending', 'unresolved_fx', 'unresolved_fee'])
            ->distinct()
            ->pluck('business_id')
            ->flip();
        $items = $pageBusinesses->map(fn (Business $business) => ['id' => $business->id, 'name' => $business->name, 'type' => $business->type?->value ?? (string) $business->type, 'ai_enabled' => $business->isAiEnabled(), 'provider_mode' => $business->aiSetting?->provider_mode, 'selected_model' => $business->aiSetting?->selectedModel ? $this->api->model($business->aiSetting->selectedModel) : null, 'billing_type' => $business->aiBillingSetting?->billing_type, 'billing_configuration_status' => $business->aiBillingSetting?->isValidManagedConfiguration() ? 'configured' : 'required', 'connection_status' => $business->aiSetting?->connection_status, 'financial_health' => $unresolvedBusinessIds->has($business->id) ? 'unresolved' : 'healthy']);
        return ApiResponse::success($items->values(), ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function adminBusinessUsage(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $data = $this->api->ownerOverview($record);
        $data['configuration_audit'] = ['provider_configured_by' => $record->aiSetting?->configured_by_type, 'provider_configured_at' => $record->aiSetting?->updated_at?->toIso8601String(), 'billing_updated_at' => $record->aiBillingSetting?->updated_at?->toIso8601String()];
        $data['global_managed_fee_percent'] = $this->platformFee();
        return ApiResponse::success($data);
    }

    public function adminUpdateProvider(Request $request, string $business): JsonResponse
    {
        return $this->phaseOneDisabled('Per-business provider and model configuration is disabled in the normal SuperAdmin workflow.');

        $record = Business::query()->findOrFail($business);
        $validated = $request->validate(['provider_mode' => ['required', Rule::in(['managed', 'business_api'])], 'selected_model_id' => 'nullable|uuid']);
        try { return ApiResponse::success($this->api->provider($this->api->updateProvider($record, $validated, 'super_admin', $request->user()->id), $record->aiCredential()->first())); } catch (AiBillingApiException $exception) { return $this->domainError($exception); }
    }

    public function adminUpdateBilling(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $validated = $request->validate(['billing_type' => ['required', Rule::in(['prepaid', 'postpaid'])], 'postpaid_spend_limit' => 'nullable', 'hard_stop_enabled' => 'required|boolean', 'alert_thresholds' => 'nullable|array', 'alert_thresholds.*' => 'integer|min:0|max:100', 'managed_fee_mode' => ['required', Rule::in(['global', 'custom'])], 'managed_fee_percent' => 'nullable', 'billing_cycle_anchor' => 'nullable|integer|min:1|max:31']);
        try { return ApiResponse::success($this->api->billing($this->api->updateBilling($record, $validated, 'super_admin', $request->user()->id), app(\App\Domain\AI\Accounting\BusinessAiBillingAccountService::class)->snapshot($record->id))); } catch (AiBillingApiException $exception) { return $this->domainError($exception); }
    }

    public function adminCredential(Request $request, string $business): JsonResponse
    {
        return $this->phaseOneDisabled('Per-business Gemini API credentials are disabled in the normal SuperAdmin workflow.');

        $record = Business::query()->findOrFail($business);
        $validated = $request->validate(['api_key' => 'required|string|min:8|max:4096']);
        try { $credential = $this->api->saveCredential($record, $validated['api_key'], 'super_admin', $request->user()->id); return ApiResponse::success(['configured' => true, 'last_four' => $credential->key_last_four, 'status' => $credential->status, 'verified_at' => null, 'configured_by' => 'super_admin'], [], 201); } catch (AiBillingApiException $exception) { return $this->domainError($exception); }
    }

    public function adminRemoveCredential(string $business): JsonResponse
    {
        return $this->phaseOneDisabled('Per-business Gemini API credentials are disabled in the normal SuperAdmin workflow.');

        $record = Business::query()->findOrFail($business);
        $this->api->removeCredential($record);

        return ApiResponse::success(['configured' => false]);
    }

    public function adminBudget(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $validated = $request->validate([
            'amount' => 'required',
            'entry_type' => ['required', Rule::in(['top_up', 'adjustment'])],
            'reference' => 'required|string|min:3|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);
        try {
            $entry = $this->api->addBudget($record, $validated['amount'], $validated['entry_type'], $validated['notes'] ?? null, $validated['reference'], 'super_admin', $request->user()->id);
            return ApiResponse::success([
                'id' => $entry->id,
                'amount_minor' => $entry->amount_minor,
                'currency' => $entry->currency,
                'entry_type' => $entry->entry_type,
                'reference' => $entry->reference,
                'created_at' => $entry->created_at?->toIso8601String(),
            ], [], 201);
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function adminRecordCollection(Request $request, string $business, string $statement): JsonResponse
    {
        $this->statementForBusiness($business, $statement);
        $validated = $request->validate([
            'amount_minor' => 'required|integer|min:1',
            'reference' => 'required|string|min:3|max:255',
            'payment_method' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);
        try {
            return ApiResponse::success($this->api->statement(
                $this->collections->recordCollection(
                    $statement,
                    $validated['amount_minor'],
                    $validated['payment_method'] ?? null,
                    $validated['reference'],
                    $validated['notes'] ?? null,
                    'super_admin',
                    $request->user()->id
                )
            ));
        } catch (BillingStatementException $exception) {
            return ApiResponse::error('STATEMENT_NOT_COLLECTIBLE', $exception->getMessage(), 422);
        }
    }

    public function adminReverseCollection(Request $request, string $business, string $statement, string $collection): JsonResponse
    {
        $this->statementForBusiness($business, $statement);
        BusinessAiStatementCollection::query()
            ->whereKey($collection)
            ->where('billing_statement_id', $statement)
            ->firstOrFail();
        $validated = $request->validate(['reason' => 'required|string|max:2000']);
        try { return ApiResponse::success($this->api->statement($this->collections->reverseCollection($collection, $validated['reason']))); } catch (BillingStatementException $exception) { return ApiResponse::error('COLLECTION_REVERSAL_REJECTED', $exception->getMessage(), 422); }
    }

    public function adminWaive(Request $request, string $business, string $statement): JsonResponse
    {
        $this->statementForBusiness($business, $statement); $validated = $request->validate(['reason' => 'required|string|max:2000']);
        try { return ApiResponse::success($this->api->statement($this->collections->waiveOutstanding($statement, $validated['reason'], 'super_admin', $request->user()->id))); } catch (BillingStatementException $exception) { return ApiResponse::error('STATEMENT_WAIVER_REJECTED', $exception->getMessage(), 422); }
    }

    public function adminVoid(Request $request, string $business, string $statement): JsonResponse
    {
        $this->statementForBusiness($business, $statement); $validated = $request->validate(['reason' => 'required|string|max:2000']);
        try { return ApiResponse::success($this->api->statement($this->collections->voidStatement($statement, $validated['reason'], 'super_admin', $request->user()->id))); } catch (BillingStatementException $exception) { return ApiResponse::error('STATEMENT_VOID_REJECTED', $exception->getMessage(), 422); }
    }

    public function adminModels(): JsonResponse
    {
        return ApiResponse::success(AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->with('pricingVersions')->orderBy('display_name')->get()->map(fn (AiModel $model) => $this->api->model($model, true))->values());
    }

    public function adminFee(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) return ApiResponse::success(['percent' => app(PlatformSettingsService::class)->getManagedAiServiceFeePercent()]);
        return $this->phaseOneDisabled('Managed AI service fee is historical/internal only; commercial pricing uses versioned commercial billing policies.');
    }

    public function adminFx(): JsonResponse
    {
        $paginator = FxRateSnapshot::query()->orderByDesc('effective_from')->paginate(50);
        $items = collect($paginator->items())->map(fn (FxRateSnapshot $snapshot) => [
            'id' => $snapshot->id,
            'base_currency' => $snapshot->base_currency,
            'quote_currency' => $snapshot->quote_currency,
            'rate' => $snapshot->rate,
            'effective_from' => $snapshot->effective_from?->toIso8601String(),
            'effective_until' => $snapshot->effective_until?->toIso8601String(),
            'source' => $snapshot->source,
            'created_at' => $snapshot->created_at?->toIso8601String(),
        ])->values();

        return ApiResponse::success($items, [
            'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(), 'total' => $paginator->total(),
        ]);
    }

    public function adminStatements(Request $request): JsonResponse
    {
        $query = BusinessAiBillingStatement::query()->with('business')->latest('period_end')->latest('created_at');
        foreach (['business_id', 'billing_type', 'statement_status', 'collection_status'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }
        $paginator = $query->paginate(min(100, max(1, (int) $request->query('per_page', 20))));
        $items = collect($paginator->items())->map(function (BusinessAiBillingStatement $statement) {
            $mapped = $this->api->statement($statement);
            $mapped['business'] = $statement->business ? ['id' => $statement->business->id, 'name' => $statement->business->name, 'type' => $statement->business->type?->value ?? (string) $statement->business->type] : null;
            return $mapped;
        })->values();

        return ApiResponse::success($items, ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function adminStatement(string $statement): JsonResponse
    {
        $record = BusinessAiBillingStatement::query()->with(['business', 'collections'])->findOrFail($statement);
        $mapped = $this->api->statement($record);
        $mapped['business'] = $record->business ? ['id' => $record->business->id, 'name' => $record->business->name, 'type' => $record->business->type?->value ?? (string) $record->business->type] : null;
        $mapped['collections'] = $record->collections->map(fn (BusinessAiStatementCollection $collection) => [
            'id' => $collection->id, 'amount_minor' => $collection->amount_minor, 'currency' => $collection->currency,
            'payment_method' => $collection->payment_method, 'reference' => $collection->reference, 'notes' => $collection->notes,
            'collected_at' => $collection->collected_at?->toIso8601String(), 'status' => $collection->status,
        ])->values();

        return ApiResponse::success($mapped);
    }

    private function statementForBusiness(string $business, string $statement): BusinessAiBillingStatement
    {
        return BusinessAiBillingStatement::query()->where('business_id', $business)->whereKey($statement)->firstOrFail();
    }

    private function platformFee(): ?string
    {
        return app(PlatformSettingsService::class)->getManagedAiServiceFeePercent();
    }

    private function domainError(AiBillingApiException $exception): JsonResponse
    {
        return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status);
    }

    private function phaseOneDisabled(string $message): JsonResponse
    {
        return ApiResponse::error('FEATURE_DISABLED', $message, 410);
    }
}

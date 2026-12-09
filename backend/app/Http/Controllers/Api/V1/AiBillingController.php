<?php

namespace App\Http\Controllers\Api\V1;
use App\Support\BooleanQuery;
use App\Support\LikeSearch;

use App\Domain\AI\Api\AiBillingApiException;
use App\Domain\AI\Api\AiBillingApiService;
use App\Domain\AI\Pricing\GeminiModelDiscoveryService;
use App\Domain\AI\Runtime\BusinessAiCredentialVerificationService;
use App\Domain\AI\Runtime\GlobalAiModelService;
use App\Domain\AI\Runtime\ManagedGeminiCredentialService;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiStatementCollection;
use App\Models\FxRateSnapshot;
use App\Services\PlatformSettingsService;
use App\Support\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class AiBillingController
{
    public function __construct(
        private readonly AiBillingApiService $api,
        private readonly BusinessAiBillingStatementService $statements,
        private readonly BusinessAiStatementCollectionService $collections,
        private readonly BusinessAiCredentialVerificationService $credentialVerification,
        private readonly GlobalAiModelService $globalModels,
        private readonly ManagedGeminiCredentialService $managedCredential,
        private readonly GeminiModelDiscoveryService $modelDiscovery,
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
    }

    public function ownerModels(): JsonResponse
    {
        return ApiResponse::success($this->api->ownerModels()->map(fn (AiModel $model) => $this->api->model($model))->values());
    }

    public function ownerCredential(Request $request): JsonResponse
    {
        return $this->phaseOneDisabled('Restaurant Gemini API credentials are no longer configurable.');
    }

    public function ownerRemoveCredential(Request $request): JsonResponse
    {
        return $this->phaseOneDisabled('Restaurant Gemini API credentials are no longer configurable.');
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

    public function adminOverview(Request $request): JsonResponse
    {
        $data = $request->validate(['date_from' => 'nullable|date', 'date_to' => 'nullable|date|after:date_from']);
        $from = isset($data['date_from']) ? Carbon::parse($data['date_from']) : now()->subDays(30);
        // created_at is stored, and query bindings are formatted, at whole-second precision. The window end is exclusive, so a
        // default end of now() would drop every call recorded in the current second; use the end of the current second instead.
        $to = isset($data['date_to']) ? Carbon::parse($data['date_to']) : now()->startOfSecond()->addSecond();
        $calls = AiProviderCall::withoutGlobalScopes()->where('created_at', '>=', $from)->where('created_at', '<', $to);
        $totals = (clone $calls)->selectRaw('COUNT(*) as calls, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as successful, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed, COALESCE(SUM(input_tokens),0) as input_tokens, COALESCE(SUM(output_tokens),0) as output_tokens, COALESCE(SUM(thinking_tokens),0) as thinking_tokens, COALESCE(SUM(cached_input_tokens),0) as cached_tokens, COALESCE(SUM(audio_input_tokens),0) as audio_tokens, SUM(CASE WHEN attempt_index > 1 THEN 1 ELSE 0 END) as fallbacks', [AiProviderCall::STATUS_SUCCESS, AiProviderCall::STATUS_FAILED])->first();
        $costSelect = (clone $calls)
            ->where(fn ($q) => $q->where('metering_state', AiProviderCall::METERING_STATE_FINALIZED)->orWhereNull('metering_state'))
            ->where('cost_status', 'calculated')
            ->whereNotNull('provider_cost_usd')
            ->selectRaw("
                COUNT(*) as calculated_count,
                COALESCE(SUM(provider_cost_usd), 0) as total_usd,
                COALESCE(SUM(CASE WHEN provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END), 0) as total_pkr,
                COUNT(CASE WHEN provider_cost_pkr IS NULL THEN 1 END) as total_unconverted_pkr,

                COALESCE(SUM(CASE WHEN provider_mode = 'managed' THEN provider_cost_usd ELSE 0 END), 0) as managed_usd,
                COALESCE(SUM(CASE WHEN provider_mode = 'managed' AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END), 0) as managed_pkr,
                COUNT(CASE WHEN provider_mode = 'managed' AND provider_cost_pkr IS NULL THEN 1 END) as managed_unconverted_pkr,

                COALESCE(SUM(CASE WHEN provider_mode = 'business_api' THEN provider_cost_usd ELSE 0 END), 0) as byok_usd,
                COALESCE(SUM(CASE WHEN provider_mode = 'business_api' AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END), 0) as byok_pkr,
                COUNT(CASE WHEN provider_mode = 'business_api' AND provider_cost_pkr IS NULL THEN 1 END) as byok_unconverted_pkr,

                COALESCE(SUM(CASE WHEN (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) THEN provider_cost_usd ELSE 0 END), 0) as unclassified_usd,
                COALESCE(SUM(CASE WHEN (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END), 0) as unclassified_pkr,
                COUNT(CASE WHEN (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) AND provider_cost_pkr IS NULL THEN 1 END) as unclassified_unconverted_pkr
            ")
            ->first();
        $meteredLatency = (clone $calls)->whereNotNull('latency_ms');
        $latencyCount = (clone $meteredLatency)->count();
        $percentile = function (float $ratio) use ($meteredLatency, $latencyCount): ?int {
            if ($latencyCount === 0) {
                return null;
            }

            return (int) (clone $meteredLatency)->orderBy('latency_ms')->skip((int) floor(($latencyCount - 1) * $ratio))->value('latency_ms');
        };
        $unresolved = (clone $calls)->where(function ($q) {
            $q->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
                ->orWhereIn('cost_status', ['pending', 'unresolved', 'error'])
                ->orWhere(function ($sub) {
                    $sub->where(function ($s2) {
                        $s2->whereNull('cost_status')->orWhere('cost_status', '!=', 'no_usage');
                    })->where(function ($s3) {
                        $s3->where('cost_status', '!=', 'calculated')->orWhereNull('provider_cost_usd');
                    });
                });
        })->count();

        $makeSegment = function ($usd, $pkr, int $unconverted) {
            return [
                'usd' => $this->api->money($usd ?? 0, 'USD'),
                'pkr' => $unconverted > 0 ? null : $this->api->money($pkr ?? 0, 'PKR'),
                'pkr_unconverted_call_count' => $unconverted,
            ];
        };

        $totalUnconverted = (int) ($costSelect?->total_unconverted_pkr ?? 0);

        $providerCosts = [
            'total' => $makeSegment($costSelect?->total_usd, $costSelect?->total_pkr, $totalUnconverted),
            'managed' => $makeSegment($costSelect?->managed_usd, $costSelect?->managed_pkr, (int) ($costSelect?->managed_unconverted_pkr ?? 0)),
            'byok' => $makeSegment($costSelect?->byok_usd, $costSelect?->byok_pkr, (int) ($costSelect?->byok_unconverted_pkr ?? 0)),
            'unclassified' => $makeSegment($costSelect?->unclassified_usd, $costSelect?->unclassified_pkr, (int) ($costSelect?->unclassified_unconverted_pkr ?? 0)),
            'calculated_call_count' => (int) ($costSelect?->calculated_count ?? 0),
            'unresolved_call_count' => $unresolved,
            'pkr_unconverted_call_count' => $totalUnconverted,
        ];

        return ApiResponse::success([
            'period' => ['start' => $from->toIso8601String(), 'end' => $to->toIso8601String(), 'semantics' => '[start,end)'],
            'calls' => ['total' => (int) $totals->calls, 'successful' => (int) $totals->successful, 'failed' => (int) $totals->failed, 'fallbacks' => (int) $totals->fallbacks, 'incomplete_metering' => (clone $calls)->where('metering_state', AiProviderCall::METERING_STATE_INCOMPLETE)->count()],
            'tokens' => ['input' => (int) $totals->input_tokens, 'output' => (int) $totals->output_tokens, 'thinking' => (int) $totals->thinking_tokens, 'cached' => (int) $totals->cached_tokens, 'audio' => (int) $totals->audio_tokens],
            'internal_provider_cost' => ['usd' => $this->api->money($costSelect?->total_usd ?? 0, 'USD'), 'pkr' => $totalUnconverted > 0 ? null : $this->api->money($costSelect?->total_pkr ?? 0, 'PKR')],
            'provider_costs' => $providerCosts,
            'unresolved_cost_calls' => $unresolved,
            'pkr_unconverted_call_count' => $totalUnconverted,
            'latency_ms' => ['p50' => $percentile(.50), 'p95' => $percentile(.95)],
        ]);
    }

    public function adminBusinesses(Request $request): JsonResponse
    {
        BooleanQuery::normalise($request, ['ai_enabled', 'errors_only', 'byok_only']);
        $data = $request->validate([
            'search' => 'nullable|string|max:120',
            'provider_mode' => ['nullable', Rule::in(['managed', 'business_api'])],
            'ai_enabled' => 'nullable|boolean',
            'model' => 'nullable|string|max:120',
            'health' => ['nullable', Rule::in(['healthy', 'errors', 'no_data'])],
            'errors_only' => 'nullable|boolean',
            'byok_only' => 'nullable|boolean',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after:date_from',
            'per_page' => 'nullable|integer|min:1|max:100',
            'sort' => ['nullable', Rule::in(['name', 'managed_cost', 'total_cost', 'byok_cost', 'unresolved_cost', 'calls'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $query = Business::query()->with(['aiSetting.selectedModel', 'aiCredential']);
        if ($request->filled('search')) {
            $search = LikeSearch::contains(strtolower((string) $request->query('search')));
            $query->where(function ($q) use ($search) {
                $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$search])->orWhereRaw("LOWER(phone) LIKE ? ESCAPE '!'", [$search]);
            });
        }
        if ($request->filled('provider_mode')) {
            $query->whereHas('aiSetting', fn ($q) => $q->where('provider_mode', $request->query('provider_mode')));
        }
        if ($request->filled('ai_enabled')) {
            $query->where('ai_enabled', filter_var($request->query('ai_enabled'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->boolean('byok_only')) {
            $query->whereHas('aiSetting', fn ($q) => $q->where('provider_mode', 'business_api'));
        }
        if ($request->filled('model')) {
            $query->whereHas('aiSetting.selectedModel', fn ($q) => $q->where('provider_model_id', $request->query('model')));
        }
        $callScope = function ($q) use ($data) {
            if (! empty($data['date_from'])) {
                $q->where('created_at', '>=', $data['date_from']);
            }
            if (! empty($data['date_to'])) {
                $q->where('created_at', '<', $data['date_to']);
            }
        };
        if ($request->boolean('errors_only') || ($data['health'] ?? null) === 'errors') {
            $query->whereHas('aiProviderCalls', function ($q) use ($callScope) {
                $callScope($q);
                $q->where('status', AiProviderCall::STATUS_FAILED);
            });
        }
        if (($data['health'] ?? null) === 'no_data') {
            $query->whereDoesntHave('aiProviderCalls', $callScope);
        }
        if (($data['health'] ?? null) === 'healthy') {
            $query->whereHas('aiProviderCalls', $callScope)->whereDoesntHave('aiProviderCalls', function ($q) use ($callScope) {
                $callScope($q);
                $q->where('status', AiProviderCall::STATUS_FAILED);
            });
        }

        $sort = $data['sort'] ?? null;
        $direction = strtolower((string) ($data['direction'] ?? ($sort === 'name' ? 'asc' : 'desc')));
        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'desc';
        }

        if ($sort === 'name') {
            $query->orderBy('name', $direction);
        } elseif ($sort === 'calls') {
            $callsSub = AiProviderCall::withoutGlobalScopes()
                ->selectRaw('COUNT(*)')
                ->whereColumn('ai_provider_calls.business_id', 'businesses.id');
            $callScope($callsSub);
            $query->orderBy($callsSub, $direction);
        } elseif ($sort === 'managed_cost') {
            $costSub = AiProviderCall::withoutGlobalScopes()
                ->selectRaw("COALESCE(SUM(CASE WHEN (metering_state = 'finalized' OR metering_state IS NULL) AND cost_status = 'calculated' AND provider_cost_usd IS NOT NULL AND provider_mode = 'managed' THEN provider_cost_usd ELSE 0 END), 0)")
                ->whereColumn('ai_provider_calls.business_id', 'businesses.id');
            $callScope($costSub);
            $query->orderBy($costSub, $direction);
        } elseif ($sort === 'byok_cost') {
            $costSub = AiProviderCall::withoutGlobalScopes()
                ->selectRaw("COALESCE(SUM(CASE WHEN (metering_state = 'finalized' OR metering_state IS NULL) AND cost_status = 'calculated' AND provider_cost_usd IS NOT NULL AND provider_mode = 'business_api' THEN provider_cost_usd ELSE 0 END), 0)")
                ->whereColumn('ai_provider_calls.business_id', 'businesses.id');
            $callScope($costSub);
            $query->orderBy($costSub, $direction);
        } elseif ($sort === 'total_cost') {
            $costSub = AiProviderCall::withoutGlobalScopes()
                ->selectRaw("COALESCE(SUM(CASE WHEN (metering_state = 'finalized' OR metering_state IS NULL) AND cost_status = 'calculated' AND provider_cost_usd IS NOT NULL THEN provider_cost_usd ELSE 0 END), 0)")
                ->whereColumn('ai_provider_calls.business_id', 'businesses.id');
            $callScope($costSub);
            $query->orderBy($costSub, $direction);
        } elseif ($sort === 'unresolved_cost') {
            $unresolvedSub = AiProviderCall::withoutGlobalScopes()
                ->selectRaw("COALESCE(SUM(CASE WHEN metering_state IN ('prepared', 'incomplete') OR cost_status IN ('pending', 'unresolved', 'error') OR ((cost_status IS NULL OR cost_status != 'no_usage') AND (cost_status != 'calculated' OR provider_cost_usd IS NULL)) THEN 1 ELSE 0 END), 0)")
                ->whereColumn('ai_provider_calls.business_id', 'businesses.id');
            $callScope($unresolvedSub);
            $query->orderBy($unresolvedSub, $direction);
        } else {
            $query->latest();
        }

        $paginator = $query->paginate(min(100, max(1, (int) $request->query('per_page', 20))));
        $pageBusinesses = collect($paginator->items());
        $callQuery = AiProviderCall::withoutGlobalScopes()->whereIn('business_id', $pageBusinesses->pluck('id'));
        if (! empty($data['date_from'])) {
            $callQuery->where('created_at', '>=', $data['date_from']);
        }
        if (! empty($data['date_to'])) {
            $callQuery->where('created_at', '<', $data['date_to']);
        }
        $metrics = $callQuery->selectRaw("
            business_id,
            COUNT(*) calls,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) successes,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) failures,
            COALESCE(SUM(total_tokens),0) tokens,

            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL THEN provider_cost_usd ELSE 0 END),0) total_cost_usd,
            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END),0) total_cost_pkr,
            SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_cost_pkr IS NULL THEN 1 ELSE 0 END) total_unconverted_calls,

            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'managed' THEN provider_cost_usd ELSE 0 END),0) managed_cost_usd,
            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'managed' AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END),0) managed_cost_pkr,
            SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'managed' AND provider_cost_pkr IS NULL THEN 1 ELSE 0 END) managed_unconverted_calls,

            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'business_api' THEN provider_cost_usd ELSE 0 END),0) byok_cost_usd,
            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'business_api' AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END),0) byok_cost_pkr,
            SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND provider_mode = 'business_api' AND provider_cost_pkr IS NULL THEN 1 ELSE 0 END) byok_unconverted_calls,

            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) THEN provider_cost_usd ELSE 0 END),0) unclassified_cost_usd,
            COALESCE(SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) AND provider_cost_pkr IS NOT NULL THEN provider_cost_pkr ELSE 0 END),0) unclassified_cost_pkr,
            SUM(CASE WHEN (metering_state = ? OR metering_state IS NULL) AND cost_status = ? AND provider_cost_usd IS NOT NULL AND (provider_mode NOT IN ('managed', 'business_api') OR provider_mode IS NULL) AND provider_cost_pkr IS NULL THEN 1 ELSE 0 END) unclassified_unconverted_calls,

            SUM(CASE WHEN metering_state IN ('prepared', 'incomplete') OR cost_status IN ('pending', 'unresolved', 'error') OR ((cost_status IS NULL OR cost_status != 'no_usage') AND (cost_status != 'calculated' OR provider_cost_usd IS NULL)) THEN 1 ELSE 0 END) unresolved_calls,
            MAX(created_at) last_activity
        ", [
            AiProviderCall::STATUS_SUCCESS,
            AiProviderCall::STATUS_FAILED,
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
            AiProviderCall::METERING_STATE_FINALIZED,
            'calculated',
        ])->groupBy('business_id')->get()->keyBy('business_id');
        $global = $this->globalModels->current();
        $items = $pageBusinesses->map(function (Business $business) use ($metrics, $global) {
            $metric = $metrics->get($business->id);
            $calls = (int) ($metric?->calls ?? 0);
            $failures = (int) ($metric?->failures ?? 0);
            $totalUnconverted = (int) ($metric?->total_unconverted_calls ?? 0);
            $managedUnconverted = (int) ($metric?->managed_unconverted_calls ?? 0);
            $byokUnconverted = (int) ($metric?->byok_unconverted_calls ?? 0);
            $unclassifiedUnconverted = (int) ($metric?->unclassified_unconverted_calls ?? 0);

            $bizSegment = function ($usd, $pkr, int $unconverted) {
                return [
                    'usd' => $this->api->money($usd ?? 0, 'USD'),
                    'pkr' => $unconverted > 0 ? null : $this->api->money($pkr ?? 0, 'PKR'),
                    'pkr_unconverted_call_count' => $unconverted,
                ];
            };

            return [
                'id' => $business->id,
                'name' => $business->name,
                'type' => $business->type?->value ?? (string) $business->type,
                'ai_enabled' => $business->isAiEnabled(),
                'provider_mode' => $business->aiSetting?->provider_mode ?? 'managed',
                'effective_model' => $business->aiSetting?->selectedModel?->provider_model_id ?? $global?->provider_model_id,
                'model_inheritance' => $business->aiSetting?->selected_model_id ? 'override' : 'global',
                'calls' => $calls,
                'success_rate' => $calls ? round(((int) $metric->successes / $calls) * 100, 2) : null,
                'tokens' => (int) ($metric?->tokens ?? 0),
                'provider_cost' => $totalUnconverted > 0 ? null : $this->api->money($metric?->total_cost_pkr ?? 0, 'PKR'),
                'provider_costs' => [
                    'total' => $bizSegment($metric?->total_cost_usd, $metric?->total_cost_pkr, $totalUnconverted),
                    'managed' => $bizSegment($metric?->managed_cost_usd, $metric?->managed_cost_pkr, $managedUnconverted),
                    'byok' => $bizSegment($metric?->byok_cost_usd, $metric?->byok_cost_pkr, $byokUnconverted),
                    'unclassified' => $bizSegment($metric?->unclassified_cost_usd, $metric?->unclassified_cost_pkr, $unclassifiedUnconverted),
                ],
                'pkr_unconverted_call_count' => $totalUnconverted,
                'unresolved_cost_calls' => (int) ($metric?->unresolved_calls ?? 0),
                'last_activity' => $metric?->last_activity,
                'health' => $calls === 0 ? 'no_data' : ($failures > 0 ? 'errors' : 'healthy'),
                'credential_configured' => $business->aiCredential !== null,
            ];
        });

        return ApiResponse::success($items->values(), ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]);
    }

    public function adminDiagnostics(Request $request): JsonResponse
    {
        $data = $request->validate(['business_id' => 'nullable|uuid', 'provider_mode' => ['nullable', Rule::in(['managed', 'business_api'])], 'requested_model' => 'nullable|string|max:120', 'actual_model' => 'nullable|string|max:120', 'status' => ['nullable', Rule::in(['prepared', 'success', 'failed'])], 'http_status' => 'nullable|integer|min:100|max:599', 'fallback' => 'nullable|boolean', 'unresolved_cost' => 'nullable|boolean', 'incomplete_metering' => 'nullable|boolean', 'date_from' => 'nullable|date', 'date_to' => 'nullable|date|after:date_from', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = AiProviderCall::withoutGlobalScopes();
        foreach (['business_id', 'provider_mode', 'requested_model', 'actual_model', 'status', 'http_status'] as $field) {
            if (isset($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        if (! empty($data['fallback'])) {
            $query->where('attempt_index', '>', 1);
        }
        if (! empty($data['unresolved_cost'])) {
            $query->where(function ($q) {
                $q->whereIn('metering_state', [AiProviderCall::METERING_STATE_PREPARED, AiProviderCall::METERING_STATE_INCOMPLETE])
                    ->orWhereIn('cost_status', ['pending', 'unresolved', 'error'])
                    ->orWhere(function ($sub) {
                        $sub->where(function ($s2) {
                            $s2->whereNull('cost_status')->orWhere('cost_status', '!=', 'no_usage');
                        })->where(function ($s3) {
                            $s3->where('cost_status', '!=', 'calculated')->orWhereNull('provider_cost_usd');
                        });
                    });
            });
        }
        if (! empty($data['incomplete_metering'])) {
            $query->where('metering_state', AiProviderCall::METERING_STATE_INCOMPLETE);
        }
        if (! empty($data['date_from'])) {
            $query->where('created_at', '>=', $data['date_from']);
        }
        if (! empty($data['date_to'])) {
            $query->where('created_at', '<', $data['date_to']);
        }
        $page = $query->latest('created_at')->paginate(min(100, max(1, (int) ($data['per_page'] ?? 20))));

        return ApiResponse::success(collect($page->items())->map(fn (AiProviderCall $call) => $this->api->call($call))->values(), ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function adminBusinessUsage(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $data = $this->api->ownerOverview($record);
        $data['configuration_audit'] = ['provider_configured_by' => $record->aiSetting?->configured_by_type, 'provider_configured_at' => $record->aiSetting?->updated_at?->toIso8601String(), 'billing_updated_at' => $record->aiBillingSetting?->updated_at?->toIso8601String()];

        return ApiResponse::success($data);
    }

    public function adminUpdateProvider(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $validated = $request->validate(['provider_mode' => ['required', Rule::in(['managed', 'business_api'])], 'selected_model_id' => 'nullable|uuid', 'reason' => 'required|string|max:500']);
        try {
            return ApiResponse::success($this->api->provider($this->api->updateProvider($record, $validated, 'super_admin', $request->user()->id), $record->aiCredential()->first()));
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function adminUpdateBilling(Request $request, string $business): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI customer billing configuration is historical only. Use Commercial Billing for customer charges.', 410);
    }

    public function adminCredential(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        $validated = $request->validate(['api_key' => 'required|string|min:8|max:4096']);
        try {
            $credential = $this->api->saveCredential($record, $validated['api_key'], 'super_admin', $request->user()->id);

            return ApiResponse::success(['configured' => true, 'last_four' => $credential->key_last_four, 'status' => $credential->status, 'verified_at' => null, 'configured_by' => 'super_admin'], [], 201);
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function adminRemoveCredential(string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        try {
            $this->api->removeCredential($record, (string) request()->user()->id);

            return ApiResponse::success(['configured' => false]);
        } catch (AiBillingApiException $exception) {
            return $this->domainError($exception);
        }
    }

    public function adminVerifyCredential(Request $request, string $business): JsonResponse
    {
        $record = Business::query()->findOrFail($business);
        try {
            $credential = $this->credentialVerification->verify($record, (string) $request->user()->id);

            return ApiResponse::success(['configured' => true, 'last_four' => $credential->key_last_four, 'status' => $credential->status, 'verified_at' => $credential->verified_at?->toIso8601String()]);
        } catch (\Throwable) {
            return ApiResponse::error('CREDENTIAL_VERIFICATION_FAILED', 'The configured Gemini credential could not be verified.', 422);
        }
    }

    public function adminBudget(Request $request, string $business): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI prepaid balances are historical only. Customer charges are recorded in Commercial Billing.', 410);
    }

    public function adminRecordCollection(Request $request, string $business, string $statement): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI statements are read-only. Record customer collections in Commercial Billing.', 410);
    }

    public function adminReverseCollection(Request $request, string $business, string $statement, string $collection): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI statements are read-only. Reverse customer collections in Commercial Billing.', 410);
    }

    public function adminWaive(Request $request, string $business, string $statement): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI statements are read-only. Use Commercial Billing adjustments.', 410);
    }

    public function adminVoid(Request $request, string $business, string $statement): JsonResponse
    {
        return ApiResponse::error('FEATURE_RETIRED', 'Legacy AI statements are read-only. Use Commercial Billing statements.', 410);
    }

    public function adminModels(): JsonResponse
    {
        return ApiResponse::success(AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->with('pricingVersions')->orderBy('display_name')->get()->map(fn (AiModel $model) => $this->api->model($model, true))->values());
    }

    public function adminDiscoverModels(): JsonResponse
    {
        try {
            return ApiResponse::success($this->modelDiscovery->sync());
        } catch (\Throwable) {
            return ApiResponse::error('GEMINI_MODEL_DISCOVERY_FAILED', 'Gemini model discovery failed; the existing catalog was preserved.', 422);
        }
    }

    public function adminSetDefaultModel(Request $request, string $model): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        try {
            return ApiResponse::success($this->api->model($this->globalModels->setDefault($model, (string) $request->user()->id, $data['reason'])));
        } catch (InvalidArgumentException $exception) {
            return ApiResponse::error('INVALID_RUNTIME_MODEL', $exception->getMessage(), 422);
        }
    }

    public function managedCredentialStatus(): JsonResponse
    {
        return ApiResponse::success($this->managedCredential->status());
    }

    public function testManagedCredential(): JsonResponse
    {
        try {
            return ApiResponse::success($this->managedCredential->test());
        } catch (\Throwable) {
            return ApiResponse::error('MANAGED_CREDENTIAL_TEST_FAILED', 'The managed Gemini connection test failed.', 422);
        }
    }

    public function adminFee(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return ApiResponse::success(['percent' => app(PlatformSettingsService::class)->getManagedAiServiceFeePercent()]);
        }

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

    private function domainError(AiBillingApiException $exception): JsonResponse
    {
        return ApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->status);
    }

    private function phaseOneDisabled(string $message): JsonResponse
    {
        return ApiResponse::error('FEATURE_DISABLED', $message, 410);
    }
}

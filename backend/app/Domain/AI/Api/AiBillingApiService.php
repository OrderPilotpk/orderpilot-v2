<?php

namespace App\Domain\AI\Api;

use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Financial\ManagedFeePolicyResolver;
use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\AI\Runtime\AiConfigurationAuditService;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiCredential;
use App\Domain\AI\Runtime\BusinessEmbeddingSpecResolver;
use App\Models\BusinessAiSetting;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Services\PlatformSettingsService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AiBillingApiService
{
    public function __construct(
        private readonly BusinessAiBillingAccountService $accounts,
        private readonly BusinessAiBillingStatementService $statements,
        private readonly ManagedFeePolicyResolver $fees,
        private readonly PlatformSettingsService $platformSettings,
        private readonly AiConfigurationAuditService $configurationAudit,
        private readonly BusinessAiCredentialResolver $credentialResolver,
    ) {}

    /** @return array<string, mixed> */
    public function ownerOverview(Business $business): array
    {
        $setting = $business->aiSetting()->with('selectedModel')->first();
        $billing = $business->aiBillingSetting()->first();
        $credential = $business->aiCredential()->first();
        $account = $this->accounts->snapshot($business->id);
        $calls = AiProviderCall::query()->where('business_id', $business->id)->latest('started_at')->latest('created_at')->paginate(10, ['*'], 'calls_page');
        $statements = $this->statements->history($business->id)->paginate(10, ['*'], 'statements_page');

        return [
            'business' => $this->business($business),
            'ai' => ['enabled' => $business->isAiEnabled(), 'provider' => $this->provider($setting, $credential)],
            'billing' => $this->billing($billing, $account),
            'ai_daily_limit' => app(\App\Domain\Agent\Integration\AiDailyRunQuota::class)->snapshot($business),
            'recent_provider_calls' => $this->calls($calls),
            'recent_statements' => $this->statements($statements),
        ];
    }

    /** @return array<string, mixed> */
    public function providerConfig(Business $business): array
    {
        return $this->provider($business->aiSetting()->with('selectedModel')->first(), $business->aiCredential()->first());
    }

    /** @return Collection<int, AiModel> */
    public function ownerModels(): Collection
    {
        return AiModel::query()->where('provider', AiModel::PROVIDER_GEMINI)->where('status', AiModel::STATUS_ACTIVE)->where('enabled_for_businesses', true)->orderByDesc('is_default')->orderBy('display_name')->get();
    }

    public function saveCredential(Business $business, string $secret, string $configuredByType, ?string $configuredById): BusinessAiCredential
    {
        $secret = trim($secret);
        if ($secret === '') {
            throw new AiBillingApiException('credential_required', 'A non-empty Gemini API key is required.', 422);
        }
        $credential = $business->aiCredential()->firstOrNew(['business_id' => $business->id]);
        $replacing = $credential->exists;
        $credential->forceFill([
            'provider' => BusinessAiCredential::PROVIDER_GEMINI, 'credential_type' => BusinessAiCredential::TYPE_API_KEY,
            'encrypted_secret' => $secret, 'key_last_four' => substr($secret, -4),
            'status' => BusinessAiCredential::STATUS_UNVERIFIED, 'verified_at' => null,
            'configured_by_type' => $configuredByType, 'configured_by_id' => $configuredById,
            'rotated_at' => now(),
        ])->save();
        $this->configurationAudit->record($replacing ? 'byok_credential_replaced' : 'byok_credential_added', $business->id, $configuredById, null, null, [
            'provider' => BusinessAiCredential::PROVIDER_GEMINI, 'last_four' => $credential->key_last_four, 'status' => $credential->status,
        ]);

        $setting = $business->aiSetting()->firstOrNew(['business_id' => $business->id]);
        if (! $setting->exists) {
            $setting->forceFill([
                'provider' => BusinessAiSetting::PROVIDER_GEMINI,
                'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
                'connection_status' => BusinessAiSetting::CONNECTION_UNVERIFIED,
                'configured_by_type' => $configuredByType,
                'configured_by_id' => $configuredById,
            ])->save();
        }

        return $credential->refresh();
    }

    public function removeCredential(Business $business, ?string $actorId = null): void
    {
        $setting = $business->aiSetting()->first();
        if ($setting && $setting->provider_mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            throw new AiBillingApiException('BYOK_CREDENTIAL_IN_USE', 'Switch this business to Managed mode before removing its BYOK credential.', 409);
        }

        $credential = $business->aiCredential()->first();
        $business->aiCredential()->delete();
        if ($credential) {
            $this->configurationAudit->record('byok_credential_removed', $business->id, $actorId, null, ['provider' => $credential->provider, 'last_four' => $credential->key_last_four], null);
        }
    }

    /** @param array<string, mixed> $data */
    public function updateProvider(Business $business, array $data, string $configuredByType, ?string $configuredById): BusinessAiSetting
    {
        $mode = $data['provider_mode'] ?? BusinessAiSetting::PROVIDER_MODE_MANAGED;
        if (! in_array($mode, [BusinessAiSetting::PROVIDER_MODE_MANAGED, BusinessAiSetting::PROVIDER_MODE_BUSINESS_API], true)) {
            throw new AiBillingApiException('invalid_provider_mode', 'The provider mode is not supported.', 422);
        }

        if ($mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API) {
            if (! $this->credentialResolver->hasValidCredential($business)) {
                throw new AiBillingApiException('credential_required', 'A valid or unverified Gemini credential is required before activating BYOK mode.', 422);
            }
        }
        $model = $this->approvedModel($data['selected_model_id'] ?? null);

        return DB::transaction(function () use ($business, $data, $mode, $model, $configuredByType, $configuredById) {
            $setting = $business->aiSetting()->firstOrNew(['business_id' => $business->id]);
            $old = $setting->exists ? ['provider_mode' => $setting->provider_mode, 'selected_model_id' => $setting->selected_model_id] : null;

            $setting->forceFill([
                'provider' => BusinessAiSetting::PROVIDER_GEMINI,
                'provider_mode' => $mode,
                'selected_model_id' => $model?->id,
                'configured_by_type' => $configuredByType,
                'configured_by_id' => $configuredById,
                'connection_status' => $setting->connection_status ?: BusinessAiSetting::CONNECTION_UNVERIFIED,
            ])->save();

            $reindexCount = $this->auditAndFlagIncompatibleKnowledgeSources($business, $mode);

            $this->configurationAudit->record('business_ai_configuration_changed', $business->id, $configuredById, $data['reason'] ?? null, $old, [
                'provider_mode' => $mode,
                'selected_model_id' => $model?->id,
                'reindex_required_sources_count' => $reindexCount,
            ]);

            return $setting->refresh()->load('selectedModel');
        });
    }

    private function auditAndFlagIncompatibleKnowledgeSources(Business $business, string $targetMode): int
    {
        $spec = BusinessEmbeddingSpecResolver::resolveSpec($business);
        $targetProvider = $spec['provider'];
        $targetModel = $spec['model'];
        $targetDimension = $spec['dimension'];

        $sources = KnowledgeSource::where('business_id', $business->id)->get();
        $reindexRequiredCount = 0;

        foreach ($sources as $source) {
            if (empty($source->current_generation_id)) {
                continue;
            }

            $compatibleChunkCount = KnowledgeChunk::query()
                ->where('source_id', $source->id)
                ->where('business_id', $business->id)
                ->where('generation_id', $source->current_generation_id)
                ->where('embedding_provider', $targetProvider)
                ->where('embedding_model', $targetModel)
                ->where('embedding_dimension', $targetDimension)
                ->count();

            if ($compatibleChunkCount === 0) {
                $reindexRequiredCount++;
                $config = array_merge($source->config ?? [], [
                    'reindex_required' => true,
                    'reindex_reason' => 'provider_mode_changed',
                    'incompatible_target' => [
                        'provider' => $targetProvider,
                        'model' => $targetModel,
                        'dimension' => $targetDimension,
                    ],
                    'flagged_at' => now()->toIso8601String(),
                ]);

                $source->update([
                    'status' => 'reindex_required',
                    'config' => $config,
                ]);
            } elseif ($source->status === 'reindex_required') {
                $config = $source->config ?? [];
                unset($config['reindex_required'], $config['reindex_reason'], $config['incompatible_target'], $config['flagged_at']);
                $source->update([
                    'status' => 'ready',
                    'config' => $config,
                ]);
            }
        }

        return $reindexRequiredCount;
    }

    /** @param array<string, mixed> $data */
    public function updateBilling(Business $business, array $data, string $configuredByType, ?string $configuredById): BusinessAiBillingSetting
    {
        $type = $data['billing_type'] ?? BusinessAiBillingSetting::BILLING_TYPE_PREPAID;
        if (! in_array($type, [BusinessAiBillingSetting::BILLING_TYPE_PREPAID, BusinessAiBillingSetting::BILLING_TYPE_POSTPAID], true)) {
            throw new AiBillingApiException('invalid_billing_type', 'The billing type is not supported.', 422);
        }
        $limit = array_key_exists('postpaid_spend_limit', $data) ? $this->minorAmount($data['postpaid_spend_limit']) : null;
        if ($type === BusinessAiBillingSetting::BILLING_TYPE_POSTPAID && array_key_exists('postpaid_spend_limit', $data) && $limit === null) {
            throw new AiBillingApiException('invalid_spend_limit', 'The postpaid spend limit is invalid.', 422);
        }
        $feeMode = $data['managed_fee_mode'] ?? BusinessAiBillingSetting::FEE_MODE_GLOBAL;
        if (! in_array($feeMode, [BusinessAiBillingSetting::FEE_MODE_GLOBAL, BusinessAiBillingSetting::FEE_MODE_CUSTOM], true)) {
            throw new AiBillingApiException('invalid_fee_mode', 'The managed fee mode is invalid.', 422);
        }
        $fee = $data['managed_fee_percent'] ?? null;
        if ($feeMode === BusinessAiBillingSetting::FEE_MODE_CUSTOM && ! $this->fees->validPercent($fee)) {
            throw new AiBillingApiException('invalid_fee', 'The managed fee percentage is invalid.', 422);
        }
        $anchor = array_key_exists('billing_cycle_anchor', $data) ? (int) $data['billing_cycle_anchor'] : null;
        if ($anchor !== null && ($anchor < 1 || $anchor > 31)) {
            throw new AiBillingApiException('invalid_billing_cycle_anchor', 'The billing cycle anchor must be between 1 and 31.', 422);
        }
        $setting = $business->aiBillingSetting()->firstOrNew(['business_id' => $business->id]);
        $setting->forceFill([
            'billing_type' => $type, 'currency' => 'PKR', 'postpaid_spend_limit_minor' => $limit,
            'hard_stop_enabled' => (bool) ($data['hard_stop_enabled'] ?? true),
            'alert_thresholds' => $data['alert_thresholds'] ?? null, 'managed_fee_mode' => $feeMode,
            'managed_fee_percent' => $feeMode === BusinessAiBillingSetting::FEE_MODE_CUSTOM ? $fee : null,
            'billing_cycle_anchor' => $anchor, 'updated_at' => now(),
        ])->save();

        return $setting->refresh();
    }

    public function addBudget(Business $business, string|int|float $amount, string $entryType, ?string $notes, ?string $reference, string $createdByType, ?string $createdById): BusinessAiBudgetEntry
    {
        $minor = $this->minorAmount($amount);
        if ($minor <= 0) {
            throw new AiBillingApiException('invalid_budget_amount', 'Budget amount must be positive.', 422);
        }
        if (! in_array($entryType, [BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP, BusinessAiBudgetEntry::ENTRY_TYPE_ADJUSTMENT], true)) {
            throw new AiBillingApiException('invalid_budget_entry_type', 'The budget entry type is invalid.', 422);
        }

        $ref = $reference !== null ? trim($reference) : null;
        if ($ref === null || $ref === '') {
            throw new AiBillingApiException('reference_required', 'An idempotency reference is required for budget allocation.', 422);
        }

        try {
            return DB::transaction(function () use ($business, $entryType, $minor, $notes, $ref, $createdByType, $createdById) {
                $existing = BusinessAiBudgetEntry::query()
                    ->where('business_id', $business->id)
                    ->where('idempotency_key', $ref)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $existing;
                }

                return BusinessAiBudgetEntry::query()->create([
                    'business_id' => $business->id,
                    'entry_type' => $entryType,
                    'amount_minor' => $minor,
                    'currency' => 'PKR',
                    'notes' => $notes,
                    'reference' => $ref,
                    'idempotency_key' => $ref,
                    'created_by_type' => $createdByType,
                    'created_by_id' => $createdById,
                ]);
            });
        } catch (\Throwable $e) {
            if ($this->isUniqueViolation($e)) {
                return BusinessAiBudgetEntry::query()
                    ->where('business_id', $business->id)
                    ->where('idempotency_key', $ref)
                    ->firstOrFail();
            }
            throw $e;
        }
    }

    private function isUniqueViolation(\Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return true;
        }
        if ($e instanceof QueryException) {
            $code = (string) $e->getCode();
            $msg = $e->getMessage();

            return $code === '23505'
                || $code === '23000'
                || str_contains($msg, '23505')
                || str_contains($msg, 'UNIQUE constraint failed')
                || str_contains($msg, 'duplicate key value');
        }

        return false;
    }

    public function updateGlobalFee(string|int|float $percent): string
    {
        if (! $this->fees->validPercent($percent)) {
            throw new AiBillingApiException('invalid_fee', 'The managed fee percentage is invalid.', 422);
        }
        $value = bcadd((string) $percent, '0', 3);
        DB::table('system_settings')->updateOrInsert(['key' => PlatformSettingsService::MANAGED_AI_SERVICE_FEE_KEY], ['value' => json_encode(['percent' => $value]), 'updated_at' => now(), 'created_at' => now()]);

        return $value;
    }

    /** @return array<string, mixed> */
    public function billing(?BusinessAiBillingSetting $setting, array $account): array
    {
        $usedPercent = null;
        $basis = $setting?->billing_type === BusinessAiBillingSetting::BILLING_TYPE_PREPAID ? $account['allocated_budget'] : $account['spend_limit'];
        $used = $setting?->billing_type === BusinessAiBillingSetting::BILLING_TYPE_PREPAID ? $account['consumed'] : $account['current_accrued_charges'];
        if ($basis !== null && bccomp((string) $basis, '0', DecimalMath::SCALE) > 0) {
            $usedPercent = bcdiv(bcmul((string) $used, '100', 24), (string) $basis, 3);
        }

        $configured = $setting?->isValidManagedConfiguration() ?? false;

        return ['billing_configuration_status' => $configured ? 'configured' : 'required', 'billing_configured' => $configured, 'billing_type' => $configured ? $account['billing_type'] : null, 'currency' => $configured ? $account['currency'] : null, 'accounting' => $account, 'used_percent' => $usedPercent, 'allocated_budget' => $this->money($account['allocated_budget'], $account['currency']), 'consumed' => $this->money($account['consumed'], $account['currency']), 'remaining_balance' => $this->money($account['remaining_balance'], $account['currency']), 'current_accrued_charges' => $this->money($account['current_accrued_charges'], $account['currency']), 'spend_limit' => $this->money($account['spend_limit'], $account['currency']), 'remaining_spend_limit' => $this->money($account['remaining_spend_limit'], $account['currency']), 'hard_stop_enabled' => $account['hard_stop_enabled'], 'alert_thresholds' => $account['alert_thresholds']];
    }

    /** @return array<string, mixed> */
    public function call(AiProviderCall $call): array
    {
        return ['id' => $call->id, 'business_id' => $call->business_id, 'timestamp' => ($call->started_at ?: $call->created_at)?->toIso8601String(), 'status' => $call->status, 'metering_state' => $call->metering_state, 'provider_mode' => $call->provider_mode, 'requested_model' => $call->requested_model, 'actual_model' => $call->actual_model, 'attempt_index' => $call->attempt_index, 'fallback' => (int) $call->attempt_index > 1, 'call_type' => $call->call_type, 'http_status' => $call->http_status, 'latency_ms' => $call->latency_ms, 'failure_stage' => $call->failure_stage, 'safe_error' => $call->provider_error_message, 'token_summary' => ['input' => $call->input_tokens, 'output' => $call->output_tokens, 'thinking' => $call->thinking_tokens, 'cached_input' => $call->cached_input_tokens, 'audio_input' => $call->audio_input_tokens], 'provider_cost_usd' => $this->money($call->provider_cost_usd, 'USD'), 'provider_cost_pkr' => $this->money($call->provider_cost_pkr, 'PKR'), 'cost_status' => $call->cost_status, 'pricing_version_id' => $call->pricing_version_id, 'financial_status' => $call->financial_status];
    }

    /** @return array<string, mixed> */
    public function statement(BusinessAiBillingStatement $statement): array
    {
        return ['id' => $statement->id, 'statement_number' => $statement->statement_number, 'period' => ['start' => $statement->period_start?->toIso8601String(), 'end' => $statement->period_end?->toIso8601String(), 'semantics' => '[start,end)'], 'billing_type' => $statement->billing_type, 'statement_type' => $statement->statement_type, 'statement_status' => $statement->statement_status, 'collection_status' => $statement->collection_status, 'provider_cost_pkr' => $this->money($statement->provider_cost_pkr, $statement->currency), 'managed_service_fee_pkr' => $this->money($statement->managed_service_fee_pkr, $statement->currency), 'billable_ai_total_pkr' => $this->money($statement->billable_ai_total_pkr, $statement->currency), 'final_payable' => ['amount' => bcdiv((string) $statement->final_payable_amount_minor, '100', 2), 'currency' => $statement->currency, 'display_minor' => (int) $statement->final_payable_amount_minor], 'settled_amount' => ['amount' => bcdiv((string) $statement->settled_amount_minor, '100', 2), 'currency' => $statement->currency, 'display_minor' => (int) $statement->settled_amount_minor], 'outstanding_amount' => ['amount' => bcdiv((string) $statement->outstanding_amount_minor, '100', 2), 'currency' => $statement->currency, 'display_minor' => (int) $statement->outstanding_amount_minor], 'usage_summary' => $statement->usage_summary, 'diagnostics' => $statement->diagnostics, 'finalized_at' => $statement->finalized_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    public function model(AiModel $model, bool $includePricing = false): array
    {
        return ['id' => $model->id, 'provider' => $model->provider, 'provider_model_id' => $model->provider_model_id, 'display_name' => $model->display_name, 'tier' => $model->tier, 'status' => $model->status, 'approval_status' => $model->approval_status, 'is_preview' => (bool) $model->is_preview, 'is_internal' => (bool) $model->is_internal, 'fallback_only' => (bool) $model->fallback_only, 'runtime_compatible' => $model->isRuntimeCompatible(), 'business_selectable' => $model->isBusinessSelectable(), 'enabled_for_businesses' => (bool) $model->enabled_for_businesses, 'is_default' => (bool) $model->is_default, 'discovered_at' => $model->discovered_at?->toIso8601String(), 'pricing_versions' => $includePricing ? $model->pricingVersions()->orderByDesc('effective_from')->get()->map(fn ($version) => ['id' => $version->id, 'version' => $version->version, 'currency' => $version->currency, 'effective_from' => $version->effective_from?->toIso8601String(), 'effective_until' => $version->effective_until?->toIso8601String(), 'status' => $version->status, 'pricing_data' => $version->pricing_data, 'source_url' => $version->source_url, 'notes' => $version->notes])->values() : null];
    }

    private function approvedModel(?string $id): ?AiModel
    {
        if ($id === null) {
            return null;
        }
        $model = AiModel::query()->whereKey($id)->first();
        if (! $model || ! $model->isRuntimeEligibleForBusiness()) {
            throw new AiBillingApiException('invalid_model', 'The selected model is not approved for runtime business use.', 422);
        }

        return $model;
    }

    private function minorAmount(string|int|float|null $amount): ?int
    {
        if ($amount === null || ! preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $amount))) {
            return null;
        }

        return DecimalMath::toMinorUnitsHalfUp((string) $amount, 2);
    }

    /** @return array<string, mixed>|null */
    public function money(mixed $amount, string $currency): ?array
    {
        if ($amount === null) {
            return null;
        }
        $value = DecimalMath::normalize((string) $amount);

        return ['amount' => $value, 'currency' => $currency, 'display_minor' => DecimalMath::toMinorUnitsHalfUp($value)];
    }

    /** @return array<string, mixed> */
    private function business(Business $business): array
    {
        return ['id' => $business->id, 'name' => $business->name, 'type' => $business->type?->value ?? (string) $business->type, 'currency' => $business->currency, 'timezone' => $business->timezone];
    }

    /** @return array<string, mixed> */
    public function provider(?BusinessAiSetting $setting, ?BusinessAiCredential $credential): array
    {
        $mode = $setting?->provider_mode ?: BusinessAiSetting::PROVIDER_MODE_MANAGED;
        $hasCredential = $credential !== null && ! in_array($credential->status, [BusinessAiCredential::STATUS_REVOKED, BusinessAiCredential::STATUS_INVALID], true);

        return [
            'provider' => $setting?->provider ?: BusinessAiSetting::PROVIDER_GEMINI,
            'provider_mode' => $mode,
            'runtime_state' => $mode === BusinessAiSetting::PROVIDER_MODE_BUSINESS_API
                ? ($hasCredential ? 'operational' : 'credential_required')
                : 'operational',
            'selected_model' => $setting?->selectedModel ? $this->model($setting->selectedModel) : null,
            'model_inheritance' => $setting?->selected_model_id ? 'override' : 'global',
            'connection_status' => $setting?->connection_status ?: BusinessAiSetting::CONNECTION_UNVERIFIED,
            'credential' => $credential ? [
                'configured' => true,
                'last_four' => $credential->key_last_four,
                'status' => $credential->status,
                'verified_at' => $credential->verified_at?->toIso8601String(),
                'rotated_at' => $credential->rotated_at?->toIso8601String(),
                'configured_by' => $credential->configured_by_type,
            ] : [
                'configured' => false,
                'last_four' => null,
                'status' => null,
                'verified_at' => null,
                'configured_by' => null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function calls($paginator): array
    {
        return ['data' => collect($paginator->items())->map(fn (AiProviderCall $call) => $this->call($call))->values(), 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]];
    }

    /** @return array<string, mixed> */
    private function statements($paginator): array
    {
        return ['data' => collect($paginator->items())->map(fn (BusinessAiBillingStatement $statement) => $this->statement($statement))->values(), 'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()]];
    }
}

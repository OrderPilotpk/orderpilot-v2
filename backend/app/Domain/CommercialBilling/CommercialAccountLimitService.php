<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\CommercialBillingAccountControl;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialAccountLimitService
{
    public function __construct(
        private readonly CommercialAuditService $audit,
        private readonly CommercialAccountExposureService $exposureService,
    ) {}

    /**
     * Atomically update or clear a restaurant's commercial account limit.
     *
     * @param  array{account_limit_minor?: int|null, reason: string}  $data
     * @return array<string, mixed>
     */
    public function update(string $businessId, array $data, string $actorId): array
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_LIMIT_REASON_REQUIRED: Reason is required.');
        }

        if (! array_key_exists('account_limit_minor', $data)) {
            throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_LIMIT_PRESENT_REQUIRED: account_limit_minor must be present.');
        }

        $limitMinor = $data['account_limit_minor'];
        if ($limitMinor !== null) {
            if (! is_int($limitMinor) || $limitMinor < 1) {
                throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_LIMIT_INVALID: Account limit must be an integer >= 1 minor units.');
            }
        }

        return DB::transaction(function () use ($businessId, $limitMinor, $reason, $actorId): array {
            // 1. Lock target Business row first (canonical lock order)
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            // 2. Lock existing control row if present
            $control = CommercialBillingAccountControl::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            $currentLimit = $control?->account_limit_minor;
            if ($currentLimit === $limitMinor) {
                throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_LIMIT_NO_CHANGE: The requested account limit produces no change.');
            }

            $oldValues = $control ? [
                'account_limit_minor' => $control->account_limit_minor,
                'currency' => $control->currency,
            ] : null;

            $wasConfigured = $control !== null && $control->account_limit_minor !== null;

            if ($limitMinor === null) {
                // CLEAR LIMIT
                if ($control) {
                    $control->account_limit_minor = null;
                    $control->save();
                } else {
                    $control = CommercialBillingAccountControl::withoutGlobalScopes()->create([
                        'business_id' => $businessId,
                        'account_limit_minor' => null,
                        'currency' => strtoupper(trim((string) ($business->currency ?: 'PKR'))),
                    ]);
                }

                $newValues = [
                    'account_limit_minor' => null,
                    'currency' => $control->currency,
                ];
                $action = 'account_limit_cleared';
            } else {
                // CONFIGURE LIMIT
                if ($wasConfigured) {
                    // Existing configured control: preserve snapshot currency
                    $currency = $control->currency;
                    $control->account_limit_minor = $limitMinor;
                    $control->save();
                } else {
                    // First configuration or reconfiguration after clearing: snapshot current business currency
                    $currency = strtoupper(trim((string) ($business->currency ?: 'PKR')));
                    if (! $control) {
                        $control = new CommercialBillingAccountControl;
                        $control->business_id = $businessId;
                    }
                    $control->account_limit_minor = $limitMinor;
                    $control->currency = $currency;
                    $control->save();
                }

                $newValues = [
                    'account_limit_minor' => $limitMinor,
                    'currency' => $currency,
                ];
                $action = 'account_limit_updated';
            }

            // Write audit within the exact same transaction
            $this->audit->record(
                $businessId,
                $action,
                $control,
                'user',
                $actorId,
                $reason,
                null,
                $oldValues,
                $newValues
            );

            return $this->exposureService->getAccountLimitPayload($business);
        });
    }
}

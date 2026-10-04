<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\CommercialBillingAccountControl;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialAccountRestrictionService
{
    public function __construct(
        private readonly CommercialAuditService $audit,
        private readonly CommercialAccountExposureService $exposureService,
    ) {}

    /**
     * Atomically restrict or unrestrict a restaurant's commercial account.
     *
     * @param  array{restricted: bool, reason: string}  $data
     * @return array<string, mixed>
     */
    public function update(string $businessId, array $data, string $actorId): array
    {
        if (! array_key_exists('restricted', $data) || ! is_bool($data['restricted'])) {
            throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_RESTRICTION_INVALID: restricted field must be a boolean.');
        }

        $restricted = $data['restricted'];
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_RESTRICTION_REASON_REQUIRED: Reason is required and must not exceed 500 characters.');
        }

        return DB::transaction(function () use ($businessId, $restricted, $reason, $actorId): array {
            // 1. Lock target Business row first (canonical lock order)
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            // 2. Lock existing control row
            $control = CommercialBillingAccountControl::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            $limitPayload = $this->exposureService->getAccountLimitPayload($business);

            if ($restricted) {
                // RESTRICT
                if ($control === null || $control->account_limit_minor === null) {
                    throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_LIMIT_NOT_CONFIGURED: Cannot restrict an account without a configured account limit.');
                }

                if ($limitPayload['state'] !== 'limit_exceeded') {
                    throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_RESTRICTION_REQUIRES_LIMIT_EXCEEDED: Restriction requires limit_exceeded financial state.');
                }

                if ((bool) $control->is_restricted) {
                    throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE: The account is already restricted.');
                }

                $now = Carbon::now();

                $oldValues = [
                    'is_restricted' => false,
                    'restricted_at' => null,
                    'restricted_by_id' => null,
                    'restriction_reason' => null,
                    'account_limit_minor' => $control->account_limit_minor,
                    'exposure_minor' => $limitPayload['exposure']['amount_minor'],
                    'currency' => $control->currency,
                    'over_limit_minor' => $limitPayload['over_limit_minor'],
                ];

                $control->is_restricted = true;
                $control->restricted_at = $now;
                $control->restricted_by_id = $actorId;
                $control->restriction_reason = $reason;
                $control->save();

                $newValues = [
                    'is_restricted' => true,
                    'restricted_at' => $now->toIso8601String(),
                    'restricted_by_id' => $actorId,
                    'restriction_reason' => $reason,
                    'account_limit_minor' => $control->account_limit_minor,
                    'exposure_minor' => $limitPayload['exposure']['amount_minor'],
                    'currency' => $control->currency,
                    'over_limit_minor' => $limitPayload['over_limit_minor'],
                ];

                $action = 'account_restricted';
            } else {
                // UNRESTRICT
                if ($control === null || ! (bool) $control->is_restricted) {
                    throw new InvalidArgumentException('COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE: The account is not restricted.');
                }

                $oldValues = [
                    'is_restricted' => true,
                    'restricted_at' => $control->restricted_at?->toIso8601String(),
                    'restricted_by_id' => $control->restricted_by_id,
                    'restriction_reason' => $control->restriction_reason,
                    'account_limit_minor' => $control->account_limit_minor,
                    'exposure_minor' => $limitPayload['exposure']['amount_minor'],
                    'currency' => $control->currency,
                    'over_limit_minor' => $limitPayload['over_limit_minor'],
                ];

                $control->is_restricted = false;
                $control->restricted_at = null;
                $control->restricted_by_id = null;
                $control->restriction_reason = null;
                $control->save();

                $newValues = [
                    'is_restricted' => false,
                    'restricted_at' => null,
                    'restricted_by_id' => null,
                    'restriction_reason' => null,
                    'account_limit_minor' => $control->account_limit_minor,
                    'exposure_minor' => $limitPayload['exposure']['amount_minor'],
                    'currency' => $control->currency,
                    'over_limit_minor' => $limitPayload['over_limit_minor'],
                ];

                $action = 'account_unrestricted';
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

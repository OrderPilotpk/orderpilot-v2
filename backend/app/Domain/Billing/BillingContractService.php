<?php

namespace App\Domain\Billing;

use App\Models\Business;
use App\Models\BusinessBillingContract;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class BillingContractService
{
    public function create(
        string $businessId,
        string $billingModel,
        CarbonInterface $effectiveFrom,
        string $reason,
        ?CarbonInterface $effectiveUntil = null,
        ?string $createdBy = null,
    ): BusinessBillingContract {
        if (! in_array($billingModel, BusinessBillingContract::BILLING_MODELS, true)) {
            throw new InvalidArgumentException('BILLING_CONTRACT_MODEL_INVALID: Billing model must be pay_per_order or monthly_subscription.');
        }
        if ($effectiveUntil !== null && $effectiveUntil->lessThanOrEqualTo($effectiveFrom)) {
            throw new InvalidArgumentException('BILLING_CONTRACT_PERIOD_INVALID: effective_until must be after effective_from.');
        }

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('BILLING_CONTRACT_REASON_INVALID: Reason is required and must not exceed 500 characters.');
        }

        return DB::transaction(function () use ($businessId, $billingModel, $effectiveFrom, $effectiveUntil, $reason, $createdBy): BusinessBillingContract {
            Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();

            $overlapQuery = BusinessBillingContract::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where(function ($query) use ($effectiveFrom): void {
                    $query->whereNull('effective_until')
                        ->orWhere('effective_until', '>', $effectiveFrom);
                });
            if ($effectiveUntil !== null) {
                $overlapQuery->where('effective_from', '<', $effectiveUntil);
            }

            if ($overlapQuery->exists()) {
                throw new LogicException('BILLING_CONTRACT_OVERLAP: Effective billing contract periods cannot overlap for a business.');
            }

            return BusinessBillingContract::withoutGlobalScopes()->create([
                'business_id' => $businessId,
                'billing_model' => $billingModel,
                'effective_from' => $effectiveFrom,
                'effective_until' => $effectiveUntil,
                'created_by' => $createdBy,
                'reason' => $reason,
            ]);
        });
    }
}

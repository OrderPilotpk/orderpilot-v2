<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\SubscriptionAuditRecord;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Manages only the business operational hold; payment and security restrictions remain independent. */
final class BusinessOperationalHoldService
{
    public function __construct(
        private readonly BusinessServiceAccessPolicy $access,
        private readonly BillingContractResolver $contracts,
        private readonly SubscriptionAuditService $audit,
    ) {}

    /** @return array<string, mixed> */
    public function preview(Business $business, bool $hold): array
    {
        $metadata = $business->metadata ?? [];
        $managedHold = ($metadata['operational_hold'] ?? null) === 'financial';
        $candidate = clone $business;
        $nextMetadata = $metadata;
        if ($hold) {
            $nextMetadata['operational_hold'] = 'financial';
        } else {
            unset($nextMetadata['operational_hold']);
        }
        $candidate->metadata = $nextMetadata;

        $current = $this->access->decide($business, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $proposed = $this->access->decide($candidate, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
        $currentAi = $this->access->decide($business, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $proposedAi = $this->access->decide($candidate, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
        $contract = $this->contracts->resolveForBusinessAt($business->id, now());
        $blockingReason = $hold && $managedHold ? 'An operational hold is already active.'
            : (! $hold && ! $managedHold ? 'There is no managed operational hold to release.' : null);

        return [
            'business_id' => $business->id,
            'billing_model' => $contract?->billing_model ?? 'unclassified',
            'currently_held' => $managedHold,
            'proposed_held' => $hold,
            'previewed_at' => now()->toIso8601String(),
            'effective_rule' => 'Immediately on confirmation',
            'current_access' => $current,
            'proposed_access' => $proposed,
            'current_ai_access' => $currentAi,
            'proposed_ai_access' => $proposedAi,
            'security_suspended' => ! $business->is_active,
            'can_confirm' => $blockingReason === null,
            'blocking_reason' => $blockingReason,
            'state_version' => hash('sha256', json_encode([
                $business->id, $business->updated_at?->toIso8601String(), $business->is_active,
                $metadata, $contract?->id, $current, $proposed, $currentAi, $proposedAi, $hold,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(Business $business, bool $hold, string $reason, string $idempotencyKey, string $stateVersion, string $actorId): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new LogicException('A reason is required.');
        }

        return DB::transaction(function () use ($business, $hold, $reason, $idempotencyKey, $stateVersion, $actorId): array {
            // Lock order: business, prior audit, then policy reads. No financial row is changed.
            $locked = Business::query()->lockForUpdate()->findOrFail($business->id);
            $prior = SubscriptionAuditRecord::query()->where('business_id', $locked->id)
                ->where('metadata->idempotency_key', $idempotencyKey)->first();
            $event = $hold ? 'operational_hold_applied' : 'operational_hold_released';
            if ($prior !== null) {
                if ($prior->event_type !== $event || ($prior->metadata['reason'] ?? null) !== $reason) {
                    throw new LogicException('IDEMPOTENCY_CONFLICT: This request key was used for a different action.');
                }

                return ['idempotent_replay' => true, 'held' => $prior->new_values['held'], 'access' => $prior->new_values['access'], 'ai_access' => $prior->new_values['ai_access']];
            }

            $preview = $this->preview($locked, $hold);
            if ($preview['state_version'] !== $stateVersion) {
                throw new LogicException('STALE_PREVIEW: Refresh the operational hold preview and confirm again.');
            }
            if (! $preview['can_confirm']) {
                throw new LogicException($preview['blocking_reason']);
            }

            $metadata = $locked->metadata ?? [];
            if ($hold) {
                $metadata['operational_hold'] = 'financial';
            } else {
                unset($metadata['operational_hold']);
            }
            $locked->metadata = $metadata;
            $locked->save();
            $after = $this->access->decide($locked, BusinessServiceAccessPolicy::CAPABILITY_NEW_MANAGED_ORDER);
            $afterAi = $this->access->decide($locked, BusinessServiceAccessPolicy::CAPABILITY_AI_AUTOMATION);
            $this->audit->record($locked->id, null, $event, $actorId,
                ['held' => $preview['currently_held'], 'access' => $preview['current_access'], 'ai_access' => $preview['current_ai_access']],
                ['held' => $hold, 'access' => $after, 'ai_access' => $afterAi],
                ['reason' => $reason, 'idempotency_key' => $idempotencyKey]);

            return ['idempotent_replay' => false, 'held' => $hold, 'access' => $after, 'ai_access' => $afterAi];
        }, 3);
    }
}

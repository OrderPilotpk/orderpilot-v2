<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Domain\CommercialBilling\CommercialAuditService;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSignupPricingConsent;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fresh consent before approval. The customer's accepted selection (business.metadata.signup_selection) is what approval honours. If
 * the commercial model, the package (plan version) or the pay-as-you-go terms version (or, only when flagged material, the pricing consent text) differs from what the
 * customer accepted, the business CANNOT be approved until the customer explicitly accepts the new terms.
 *
 * A SuperAdmin change at approval time is stored as a `proposal` on the selection and approval is refused with 409 FRESH_CONSENT_REQUIRED.
 * Terms that moved on their own (PAYG fingerprint, consent text) are derived, never stored. Accepting replaces the selection with the
 * proposed terms; every proposal, withdrawal and acceptance is appended to `signup_selection.history` (never rewritten) and to the
 * commercial audit trail. The consent IP stays server-side: no view built here includes it.
 */
final class SignupTermsReconsentService
{
    public const REQUIRED = 'FRESH_CONSENT_REQUIRED';

    public function __construct(
        private readonly SignupPlanConsentService $consents,
        private readonly PublicPaygOffer $payg,
        private readonly CommercialAuditService $audit,
    ) {}

    /** @return array<string, mixed>|null */
    public function selection(Business $business): ?array
    {
        $s = $business->metadata['signup_selection'] ?? null;

        return is_array($s) && isset($s['model']) ? $s : null;
    }

    /**
     * The current terms for a model (PAYG: the offer in force; monthly: a published version, public or private).
     *
     * @return array<string, mixed>|null null only for PAYG when it is not offered
     *
     * @throws OnboardingException PLAN_NOT_AVAILABLE
     */
    public function termsFor(string $model, ?string $versionId): ?array
    {
        $base = ['model' => $model, 'pricing_terms_version' => $this->consents->termsVersion()];
        if ($model === BusinessCommercialModel::MODEL_PAYG) {
            $offer = $this->payg->terms();

            return $offer === null ? null : $base + ['payg_terms' => $offer];
        }
        $version = $versionId ? SubscriptionPlanVersion::query()->find($versionId) : null;
        $plan = $version ? SubscriptionPlan::query()->find($version->plan_id) : null;
        if (! $version || ! $plan || $version->status !== SubscriptionPlanVersion::STATUS_PUBLISHED || $plan->status !== SubscriptionPlan::STATUS_PUBLISHED) {
            throw new OnboardingException('PLAN_NOT_AVAILABLE', 'That plan version is not available. Choose a published plan; nothing was changed.', 409);
        }

        return $base + ['plan_slug' => $plan->slug, 'plan_version_id' => $version->id, 'plan_version' => (int) $version->version,
            'plan_name' => $version->name, 'price_minor' => (int) $version->price_minor, 'currency' => (string) $version->currency];
    }

    /** What identifies a set of terms (works on a stored selection and on a built target alike). */
    public function fingerprint(array $terms): string
    {
        $key = ($terms['model'] ?? null) === BusinessCommercialModel::MODEL_PAYG ? ($terms['payg_terms']['terms_version'] ?? '') : ($terms['plan_version_id'] ?? '');

        // Material terms only: the model, the plan version (immutable, so its price) or the PAYG terms fingerprint. The pricing-text version is
        // copy/format and joins the fingerprint only when `commercial_billing.pricing_text_change_is_material` says the wording changed materially.
        $text = (bool) config('commercial_billing.pricing_text_change_is_material', false) ? (string) ($terms['pricing_terms_version'] ?? '') : '';

        return substr(hash('sha256', json_encode([$terms['model'] ?? '', (string) $key, $text])), 0, 24);
    }

    /** Why `$target` is not what the customer accepted (`model_changed`, `package_changed`, `terms_updated`), or null when it is the same. */
    public function difference(array $selection, array $target): ?string
    {
        if (($selection['model'] ?? null) !== $target['model']) {
            return 'model_changed';
        }
        if ($this->fingerprint($selection) === $this->fingerprint($target)) {
            return null;
        }

        // Same model and the same plan version / PAYG terms, so only the pricing-text version moved (and the flag says that is material).
        if ($this->termsKey($selection) === $this->termsKey($target)) {
            return 'pricing_text_changed';
        }

        return $target['model'] === BusinessCommercialModel::MODEL_PAYG || (string) ($selection['plan_version_id'] ?? '') === (string) $target['plan_version_id'] ? 'terms_updated' : 'package_changed';
    }

    private function termsKey(array $terms): string
    {
        return (string) (($terms['model'] ?? null) === BusinessCommercialModel::MODEL_PAYG ? ($terms['payg_terms']['terms_version'] ?? '') : ($terms['plan_version_id'] ?? ''));
    }

    /**
     * A pending customer whose accepted pricing text differs from the one in force, with the material flag on, is audited once per business and
     * text version (idempotent key). Call outside a transaction (a refused approval rolls its own writes back). Never throws.
     */
    public function auditTextChange(Business $business): void
    {
        try {
            $pending = $this->consents->enabled() && $business->approval_status === 'pending' ? $this->pending($business) : null;
            if ($pending === null || $pending['reason'] !== 'pricing_text_changed') {
                return;
            }
            $proposed = (string) ($pending['proposal']['pricing_terms_version'] ?? '');
            $key = 'signup-text-changed:'.$business->id.':'.sha1($proposed);
            if (\App\Models\CommercialAuditRecord::withoutGlobalScopes()->where('idempotency_key', $key)->exists()) {
                return;
            }
            $this->audit->record((string) $business->id, 'signup.pricing_text_changed', $business, 'system', null, null, null,
                ['pricing_terms_version' => (string) ($this->selection($business)['pricing_terms_version'] ?? '')], ['pricing_terms_version' => $proposed, 'material' => true], $key);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The terms the customer still has to accept, or null. A stored SuperAdmin proposal wins (refreshed to the terms in force);
     * otherwise the accepted model's current terms are compared with what was accepted.
     *
     * @return array{reason: string, proposal: array<string, mixed>, fingerprint: string, stored: bool, unavailable: bool}|null
     */
    public function pending(Business $business): ?array
    {
        $selection = $this->selection($business);
        if ($selection === null) {
            return null;
        }
        $stored = is_array($selection['proposal'] ?? null) ? $selection['proposal'] : null;
        try {
            if ($stored !== null) {
                $target = $this->termsFor((string) $stored['model'], $stored['plan_version_id'] ?? null);
                $unavailable = false;
            } else {
                $target = $this->termsFor((string) $selection['model'], $selection['plan_version_id'] ?? null);
                $unavailable = false;
            }
        } catch (OnboardingException) {
            if ($stored === null) {
                return null; // the accepted version is gone: approval itself refuses it (PLAN_NOT_AVAILABLE); there is nothing new to accept
            }
            $target = $stored;
            $unavailable = true;
        }
        if ($target === null) {
            return null;
        }
        $reason = $this->difference($selection, $target);
        if ($reason === null) {
            return null;
        }

        return ['reason' => $reason, 'proposal' => $target, 'fingerprint' => $this->fingerprint($target), 'stored' => $stored !== null, 'unavailable' => $unavailable];
    }

    public function required(Business $business): bool
    {
        return $this->consents->enabled() && $this->pending($business) !== null;
    }

    /** Safe description of a set of terms for the customer and the SuperAdmin. Never includes the consent IP or any audit field. */
    public function describe(array $terms): array
    {
        if (($terms['model'] ?? null) === BusinessCommercialModel::MODEL_PAYG) {
            $p = (array) ($terms['payg_terms'] ?? []);

            return ['model' => 'payg', 'commission_percent' => $p['commission_percent'] ?? null, 'commission_basis_points' => $p['commission_basis_points'] ?? null,
                'max_fee_minor' => $p['max_fee_minor'] ?? null, 'minimum_topup_minor' => $p['minimum_topup_minor'] ?? null, 'currency' => $p['currency'] ?? 'PKR',
                'trial_days' => $p['trial_days'] ?? MonthlyBusinessApprovalService::TRIAL_DAYS, 'terms_version' => $p['terms_version'] ?? null,
                'pricing_text_version' => $terms['pricing_terms_version'] ?? null];
        }
        $name = $terms['plan_name'] ?? null;
        if ($name === null && isset($terms['plan_version_id'])) {
            $name = SubscriptionPlanVersion::query()->whereKey($terms['plan_version_id'])->value('name');
        }

        return ['model' => 'monthly_subscription', 'plan_name' => $name, 'plan_version' => $terms['plan_version'] ?? null,
            'price_minor' => isset($terms['price_minor']) ? (int) $terms['price_minor'] : null, 'currency' => $terms['currency'] ?? 'PKR', 'trial_days' => MonthlyBusinessApprovalService::TRIAL_DAYS,
            'pricing_text_version' => $terms['pricing_terms_version'] ?? null];
    }

    /** @return array<string, mixed> */
    public function view(Business $business): array
    {
        $selection = $this->selection($business);
        $pending = $selection === null ? null : $this->pending($business);

        return [
            'business' => ['id' => $business->id, 'name' => $business->name],
            'required' => $pending !== null,
            'reason' => $pending['reason'] ?? null,
            'previous' => $selection === null ? null : $this->describe($selection),
            'proposed' => $pending === null ? null : $this->describe($pending['proposal']),
            'fingerprint' => $pending['fingerprint'] ?? null,
            'available' => $pending === null ? null : ! $pending['unavailable'],
        ];
    }

    /**
     * SuperAdmin asks for different terms at approval time. Stored (replacing any earlier proposal) and audited; approval stays blocked.
     *
     * @param  array<string, mixed>  $target
     */
    public function propose(string $businessId, array $target, string $reason, bool $reconsentFlag, string $actorId): void
    {
        DB::transaction(function () use ($businessId, $target, $reason, $reconsentFlag, $actorId): void {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $selection = $this->selection($business);
            if ($selection === null || $business->approval_status !== 'pending') {
                return;
            }
            $now = CarbonImmutable::now()->toIso8601String();
            $selection['proposal'] = $target + ['proposed_by' => $actorId, 'proposed_at' => $now, 'reason' => $reason];
            $selection['history'] = array_merge($selection['history'] ?? [], [['type' => 'proposed', 'at' => $now, 'by' => $actorId, 'reason' => $reason,
                'reconsent_flag' => $reconsentFlag, 'from' => $this->describe($selection), 'to' => $this->describe($target)]]);
            $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['signup_selection' => $selection])])->save();
            $this->audit->record((string) $business->id, 'signup.terms_proposed', $business, 'user', $actorId, $reason, null, $this->describe($selection), $this->describe($target));
        });
    }

    /** SuperAdmin drops the proposal and keeps what the customer accepted. */
    public function withdraw(string $businessId, string $reason, string $actorId): void
    {
        DB::transaction(function () use ($businessId, $reason, $actorId): void {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $selection = $this->selection($business);
            if ($selection === null || ! isset($selection['proposal'])) {
                return;
            }
            $from = $this->describe($selection['proposal']);
            unset($selection['proposal']);
            $selection['history'] = array_merge($selection['history'] ?? [], [['type' => 'withdrawn', 'at' => CarbonImmutable::now()->toIso8601String(), 'by' => $actorId, 'reason' => $reason, 'from' => $from, 'to' => $this->describe($selection)]]);
            $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['signup_selection' => $selection])])->save();
            $this->audit->record((string) $business->id, 'signup.terms_proposal_withdrawn', $business, 'user', $actorId, $reason, null, $from, $this->describe($selection));
        });
    }

    /**
     * The owner accepts exactly the terms they were shown (their fingerprint is compared with the terms in force now).
     * Idempotent: accepting what is already accepted changes nothing.
     *
     * @return array{accepted: bool, already_accepted: bool}
     *
     * @throws OnboardingException 409 NOT_PENDING, FRESH_CONSENT_STALE (terms moved again), PLAN_NOT_AVAILABLE
     */
    public function accept(string $businessId, string $fingerprint, string $userId, ?string $ip): array
    {
        return DB::transaction(function () use ($businessId, $fingerprint, $userId, $ip): array {
            $business = Business::query()->whereKey($businessId)->lockForUpdate()->firstOrFail();
            $selection = $this->selection($business);
            if ($business->approval_status !== 'pending' || $selection === null) {
                throw new OnboardingException('NOT_PENDING', 'This registration is not waiting for approval.', 409);
            }
            $pending = $this->pending($business);
            if ($pending === null) {
                if (hash_equals($this->fingerprint($selection), $fingerprint)) {
                    return ['accepted' => true, 'already_accepted' => true];
                }
                throw new OnboardingException('FRESH_CONSENT_STALE', 'There is nothing to accept for those terms. Reload to see the current terms.', 409);
            }
            if (! hash_equals($pending['fingerprint'], $fingerprint)) {
                throw new OnboardingException('FRESH_CONSENT_STALE', 'The terms changed since you opened this page. Review the current terms and accept again.', 409, ['terms' => $this->describe($pending['proposal']), 'fingerprint' => $pending['fingerprint']]);
            }
            if ($pending['unavailable']) {
                throw new OnboardingException('PLAN_NOT_AVAILABLE', 'The proposed plan is no longer available. The OrderPilot team will propose new terms.', 409);
            }

            $target = $pending['proposal'];
            $now = CarbonImmutable::now();
            if ($target['model'] === BusinessCommercialModel::MODEL_PAYG) {
                $snapshot = $this->consents->selectionSnapshot(['model' => 'payg', 'payg' => $target['payg_terms'], 'terms_version' => $target['pricing_terms_version']], $ip, $now);
            } else {
                $version = SubscriptionPlanVersion::query()->findOrFail($target['plan_version_id']);
                $plan = SubscriptionPlan::query()->findOrFail($version->plan_id);
                $snapshot = $this->consents->selectionSnapshot(['plan' => $plan, 'version' => $version, 'terms_version' => $target['pricing_terms_version']], $ip, $now);
                // One consent row per business: it now holds the latest acceptance; what it held before is kept in the history below.
                BusinessSignupPricingConsent::query()->updateOrCreate(['business_id' => $business->id], [
                    'subscription_plan_id' => $plan->id, 'plan_version_id' => $version->id, 'price_minor' => (int) $version->price_minor, 'currency' => (string) $version->currency,
                    'terms_version' => $target['pricing_terms_version'], 'consented_at' => $now, 'consent_ip' => $ip,
                    'confirmed_plan_version_id' => null, 'reconsent_required' => false, 'confirmed_at' => null,
                ]);
            }
            $history = array_merge($selection['history'] ?? [], [[
                'type' => 'accepted', 'at' => $now->toIso8601String(), 'by' => $userId, 'ip' => $ip, 'reason_code' => $pending['reason'],
                'from' => $this->describe($selection), 'to' => $this->describe($target), 'fingerprint' => $pending['fingerprint'],
                'proposed_by' => $selection['proposal']['proposed_by'] ?? null, 'proposal_reason' => $selection['proposal']['reason'] ?? null,
            ]]);
            $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['signup_selection' => $snapshot + ['history' => $history]])])->save();
            $this->audit->record((string) $business->id, 'signup.terms_accepted', $business, 'user', $userId, $pending['reason'], $pending['fingerprint'], $this->describe($selection), $this->describe($target));

            return ['accepted' => true, 'already_accepted' => false];
        });
    }
}

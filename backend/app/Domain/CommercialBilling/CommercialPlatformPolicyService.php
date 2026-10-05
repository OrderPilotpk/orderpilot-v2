<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialBillingPlatformSetting;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialPlatformPolicyService
{
    public const SUPPORTED_BILLABLE_SOURCES = ['whatsapp_ai', 'table_qr', 'web'];

    public const SUPPORTED_ELIGIBLE_COMPONENTS = ['items', 'delivery', 'total'];

    public const SUPPORTED_DISCOUNT_TREATMENTS = ['before_discount', 'after_discount'];

    public function __construct(
        private readonly CommercialPlatformPolicyAuditService $audit,
    ) {}

    public function getSettings(): ?CommercialBillingPlatformSetting
    {
        return CommercialBillingPlatformSetting::query()->find(CommercialBillingPlatformSetting::SINGLETON_ID);
    }

    /**
     * Resolves the authoritative payment terms in days.
     * Layered: DB singleton setting -> config fallback -> hard 7 default.
     */
    public function getPaymentTermsDays(): int
    {
        $settings = $this->getSettings();
        if ($settings !== null && $settings->payment_terms_days !== null) {
            return (int) $settings->payment_terms_days;
        }

        return max(1, min(30, (int) config('commercial_billing.payment_terms_days', 7)));
    }

    public function isPdfGenerationEnabled(): bool
    {
        $settings = $this->getSettings();

        return $settings !== null ? (bool) $settings->pdf_generation_enabled : false;
    }

    public function isRemindersEnabled(): bool
    {
        $settings = $this->getSettings();

        return $settings !== null && $settings->reminders_enabled !== null
            ? (bool) $settings->reminders_enabled
            : true;
    }

    /**
     * Returns structured public/admin view of the platform policy.
     *
     * @return array<string, mixed>
     */
    public function getPolicyView(): array
    {
        $settings = $this->getSettings();
        $rateBasisPoints = $settings?->default_rate_basis_points;
        $billableSources = $settings?->default_billable_sources ?? [];
        $eligibleComponents = $settings?->default_eligible_components ?? [];
        $discountTreatment = $settings?->default_discount_treatment;

        $isConfigured = $rateBasisPoints !== null
            && ! empty($billableSources)
            && ! empty($eligibleComponents)
            && $discountTreatment !== null
            && in_array($discountTreatment, self::SUPPORTED_DISCOUNT_TREATMENTS, true);

        return [
            'pricing_template' => [
                'configured' => $isConfigured,
                'rate_percent' => $rateBasisPoints !== null ? $this->formatPercent((int) $rateBasisPoints) : null,
                'rate_basis_points' => $rateBasisPoints !== null ? (int) $rateBasisPoints : null,
                'billable_sources' => $billableSources,
                'eligible_components' => $eligibleComponents,
                'discount_treatment' => $discountTreatment,
            ],
            'billing_schedule' => [
                'frequency' => 'weekly',
                'week_start' => 'monday',
                'semantics' => 'business_local_closed_week',
                'editable' => false,
            ],
            'payment_terms_days' => $this->getPaymentTermsDays(),
            'pdf_generation_enabled' => $this->isPdfGenerationEnabled(),
            'automatic_reminders' => [
                'enabled' => $this->isRemindersEnabled(),
                'schedule' => [
                    'bill_ready' => 'immediate',
                    'pre_due_days' => 2,
                    'due_date' => true,
                    'overdue_days' => [3, 7],
                ],
                'editable_schedule' => false,
            ],
        ];
    }

    /**
     * Update the singleton platform policy transactionally and record an audit log.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updatePolicy(array $attributes, string $reason, ?string $actorId = null): CommercialBillingPlatformSetting
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('COMMERCIAL_POLICY_REASON_REQUIRED: A non-empty reason is required to update platform billing policy.');
        }

        $validated = $this->validateAndNormalize($attributes);
        if ($validated === []) {
            throw new InvalidArgumentException('COMMERCIAL_POLICY_EMPTY_MUTATION: At least one mutable policy attribute must be provided.');
        }

        return DB::transaction(function () use ($validated, $reason, $actorId): CommercialBillingPlatformSetting {
            $setting = CommercialBillingPlatformSetting::query()
                ->lockForUpdate()
                ->find(CommercialBillingPlatformSetting::SINGLETON_ID);

            if ($setting === null) {
                CommercialBillingPlatformSetting::create([
                    'id' => CommercialBillingPlatformSetting::SINGLETON_ID,
                    'default_rate_basis_points' => null,
                    'default_billable_sources' => null,
                    'default_eligible_components' => null,
                    'default_discount_treatment' => null,
                    'payment_terms_days' => null,
                    'pdf_generation_enabled' => false,
                    'reminders_enabled' => true,
                ]);

                $setting = CommercialBillingPlatformSetting::query()
                    ->lockForUpdate()
                    ->findOrFail(CommercialBillingPlatformSetting::SINGLETON_ID);
            }

            $oldValues = [
                'default_rate_basis_points' => $setting->default_rate_basis_points,
                'default_billable_sources' => $setting->default_billable_sources,
                'default_eligible_components' => $setting->default_eligible_components,
                'default_discount_treatment' => $setting->default_discount_treatment,
                'payment_terms_days' => $setting->payment_terms_days,
                'pdf_generation_enabled' => $setting->pdf_generation_enabled,
                'reminders_enabled' => $setting->reminders_enabled !== null ? (bool) $setting->reminders_enabled : true,
            ];

            $setting->fill($validated);
            $setting->save();

            $newValues = [
                'default_rate_basis_points' => $setting->default_rate_basis_points,
                'default_billable_sources' => $setting->default_billable_sources,
                'default_eligible_components' => $setting->default_eligible_components,
                'default_discount_treatment' => $setting->default_discount_treatment,
                'payment_terms_days' => $setting->payment_terms_days,
                'pdf_generation_enabled' => $setting->pdf_generation_enabled,
                'reminders_enabled' => $setting->reminders_enabled !== null ? (bool) $setting->reminders_enabled : true,
            ];

            $this->audit->record(
                action: 'policy_updated',
                reason: $reason,
                actorId: $actorId,
                oldValues: $oldValues,
                newValues: $newValues
            );

            return $setting->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function validateAndNormalize(array $attributes): array
    {
        $normalized = [];

        if (array_key_exists('default_rate_basis_points', $attributes)) {
            $rate = $attributes['default_rate_basis_points'];
            if ($rate !== null) {
                $rate = (int) $rate;
                if ($rate < 0 || $rate > 10000) {
                    throw new InvalidArgumentException('COMMERCIAL_RATE_INVALID: Rate must be between 0 and 10000 basis points.');
                }
            }
            $normalized['default_rate_basis_points'] = $rate;
        }

        if (array_key_exists('default_billable_sources', $attributes)) {
            $val = $attributes['default_billable_sources'];
            if ($val === null) {
                $normalized['default_billable_sources'] = null;
            } else {
                $sources = array_values(array_unique(array_map('strval', (array) $val)));
                if ($sources === [] || array_diff($sources, self::SUPPORTED_BILLABLE_SOURCES) !== []) {
                    throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Unsupported billable sources provided.');
                }
                $normalized['default_billable_sources'] = $sources;
            }
        }

        if (array_key_exists('default_eligible_components', $attributes)) {
            $val = $attributes['default_eligible_components'];
            if ($val === null) {
                $normalized['default_eligible_components'] = null;
            } else {
                $components = array_values(array_unique(array_map('strval', (array) $val)));
                if ($components === [] || array_diff($components, self::SUPPORTED_ELIGIBLE_COMPONENTS) !== []) {
                    throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Unsupported eligible components provided.');
                }
                if (in_array('total', $components, true) && count($components) > 1) {
                    throw new InvalidArgumentException('COMMERCIAL_PRICING_POLICY_INVALID: Total cannot be combined with items or delivery.');
                }
                $normalized['default_eligible_components'] = $components;
            }
        }

        if (array_key_exists('default_discount_treatment', $attributes)) {
            $discount = $attributes['default_discount_treatment'];
            if ($discount === null) {
                $normalized['default_discount_treatment'] = null;
            } else {
                $discount = (string) $discount;
                if (! in_array($discount, self::SUPPORTED_DISCOUNT_TREATMENTS, true)) {
                    throw new InvalidArgumentException('COMMERCIAL_DISCOUNT_POLICY_INVALID: Discount treatment is unsupported.');
                }
                $normalized['default_discount_treatment'] = $discount;
            }
        }

        if (array_key_exists('payment_terms_days', $attributes)) {
            $days = $attributes['payment_terms_days'];
            if ($days === null) {
                $normalized['payment_terms_days'] = null;
            } else {
                $days = (int) $days;
                if ($days < 1 || $days > 30) {
                    throw new InvalidArgumentException('COMMERCIAL_PAYMENT_TERMS_INVALID: Payment terms must be between 1 and 30 calendar days.');
                }
                $normalized['payment_terms_days'] = $days;
            }
        }

        if (array_key_exists('pdf_generation_enabled', $attributes)) {
            if ($attributes['pdf_generation_enabled'] === null) {
                throw new InvalidArgumentException('COMMERCIAL_PDF_POLICY_INVALID: pdf_generation_enabled cannot be null.');
            }
            $normalized['pdf_generation_enabled'] = (bool) $attributes['pdf_generation_enabled'];
        }

        if (array_key_exists('reminders_enabled', $attributes)) {
            if ($attributes['reminders_enabled'] === null) {
                throw new InvalidArgumentException('COMMERCIAL_REMINDER_POLICY_INVALID: reminders_enabled cannot be null.');
            }
            $normalized['reminders_enabled'] = (bool) $attributes['reminders_enabled'];
        }

        $forbiddenCadence = ['pre_due_days', 'overdue_days', 'due_date', 'bill_ready', 'reminder_schedule', 'schedule', 'editable_schedule', 'automatic_reminders'];
        foreach ($forbiddenCadence as $field) {
            if (array_key_exists($field, $attributes)) {
                throw new InvalidArgumentException("COMMERCIAL_POLICY_IMMUTABLE: Field '{$field}' is a read-only V1 policy invariant and cannot be modified.");
            }
        }

        return $normalized;
    }

    private function formatPercent(int $basisPoints): string
    {
        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT).'%';
    }
}

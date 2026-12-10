<?php

namespace App\Domain\CommercialBilling\Admin;

use App\Domain\CommercialBilling\Access\CommercialAccessPolicySettings;
use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Models\AddonCatalogVersion;

/**
 * Phase 9: READ-ONLY visibility of the billing feature flags and policy configuration, for SuperAdmin. It reports what the
 * running configuration says; it can change nothing and it approves nothing. Only an explicit list of keys is ever reported
 * (never a generic config dump): `services.meta` also holds secrets, none of which can appear here.
 *
 * `state` is `on` / `off` for switches, `value` for a configured setting and `not_configured` when nothing is set (so a missing
 * grace length is never shown as a default). Notes quote the billing contract's sign-off status; they are not approvals.
 */
final class BillingConfigReport
{
    public function __construct(
        private readonly CommercialAccessPolicySettings $access,
        private readonly AddonCatalogService $catalog,
    ) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $a = $this->access;
        $switch = fn (string $key, string $label, bool $on, string $note): array => ['key' => $key, 'label' => $label, 'kind' => 'switch', 'value' => $on, 'state' => $on ? 'on' : 'off', 'note' => $note];
        $setting = fn (string $key, string $label, mixed $value, string $note): array => ['key' => $key, 'label' => $label, 'kind' => 'setting', 'value' => $value, 'state' => $value === null ? 'not_configured' : 'value', 'note' => $note];
        $channel = fn (string $state, string $channel): string => $a->channelOpen($state, $channel) ? 'open' : 'closed';

        $versions = AddonCatalogVersion::query()->count();
        $approved = AddonCatalogVersion::query()->where('status', 'approved')->count();
        $sellable = $this->catalog->current()->filter(fn (AddonCatalogVersion $v) => $this->catalog->sellable($v->sku) !== null)->count();

        return [
            'items' => [
                $switch('COMMERCIAL_PREPAID_BILLING_ENABLED', 'New restaurants become pay-as-you-go', (bool) config('commercial_billing.prepaid_enabled'), 'Only decides whether NEW restaurants are PAYG. It never moves an existing PAYG restaurant back to weekly billing (contract W-6).'),
                $switch('COMMERCIAL_PAYG_COMMISSION_V2', 'Commission terms V2 (5%, items only, no per-order cap)', (bool) config('commercial_billing.payg_commission_v2'), 'Production activation is pending sign-off (contract C-4). While off, the original launch terms are the built-in terms.'),
                $switch('COMMERCIAL_ADDON_PURCHASES_ENABLED', 'Add-on purchases', (bool) config('commercial_billing.addon_purchases_enabled'), 'Add-on SKUs, prices and terms are pending product approval (contract §15.4).'),
                ['key' => 'COMMERCIAL_ACCESS_LIFECYCLE_MODE', 'label' => 'Commercial access lifecycle', 'kind' => 'setting', 'value' => $a->mode(), 'state' => $a->mode() === 'off' ? 'off' : 'value', 'note' => 'off = nothing recorded or restricted; observe = recorded only; enforce = applied, and only with a configured grace length.'],
                $setting('COMMERCIAL_ACCESS_GRACE_HOURS', 'Grace length (hours)', $a->graceHours(), 'No default exists. 72 hours is the plan\'s proposal only and is not an approved policy (contract §15.3).'),
                $setting('COMMERCIAL_ACCESS_GRACE_TABLE_QR', 'Table QR ordering during grace', $channel('grace', 'table_qr'), 'Applied only while the lifecycle is enforced. Proposed default: open.'),
                $setting('COMMERCIAL_ACCESS_GRACE_WEB', 'Web ordering during grace', $channel('grace', 'web'), 'Applied only while the lifecycle is enforced. Proposed default: open.'),
                $setting('COMMERCIAL_ACCESS_PAUSED_TABLE_QR', 'Table QR ordering when paused', $channel('paused', 'table_qr'), 'Applied only while the lifecycle is enforced. Proposed default: closed.'),
                $setting('COMMERCIAL_ACCESS_PAUSED_WEB', 'Web ordering when paused', $channel('paused', 'web'), 'Applied only while the lifecycle is enforced. Proposed default: closed.'),
                $switch('COMMERCIAL_MONTHLY_ONBOARDING_ENABLED', 'Monthly plans: onboarding of new monthly restaurants', (bool) config('commercial_billing.monthly.onboarding_enabled'), 'Monthly billing rollout control (default off). No monthly signup or approval exists in this build; nothing reads it yet.'),
                $switch('COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED', 'Monthly plans: publishing plans and the public plans API', (bool) config('commercial_billing.monthly.plan_publication_enabled'), 'While off, SuperAdmin can prepare plan drafts but cannot publish, and the public plans API lists nothing.'),
                $switch('COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED', 'Monthly plans: switching a restaurant between billing models', (bool) config('commercial_billing.monthly.transitions_enabled'), 'Monthly billing rollout control (default off). Gates the SuperAdmin immediate switch, scheduling, reschedule and retry, and the scheduled-transition job (which also needs servicing). Cancelling a pending transition and every read always work.'),
                $switch('COMMERCIAL_MONTHLY_SERVICING_ENABLED', 'Monthly plans: servicing existing monthly restaurants (renewals, payments)', (bool) config('commercial_billing.monthly.servicing_enabled'), 'Monthly billing rollout control (default off). No renewal or payment exists in this build; nothing reads it yet.'),
                ['key' => 'COMMERCIAL_MONTHLY_NOTICES_MODE', 'label' => 'Monthly plans: customer notices', 'kind' => 'setting', 'value' => (string) config('commercial_billing.monthly.notices_mode'), 'state' => config('commercial_billing.monthly.notices_mode') === 'off' ? 'off' : 'value', 'note' => 'off = nothing sent; observe = recorded only; on = sent. No monthly notice exists in this build.'],
                $switch('META_BILLING_CAPTURE_ENABLED', 'Capture Meta billing facts from status webhooks', (bool) config('services.meta.billing_capture_enabled'), 'Capture only: nothing is priced or charged from it.'),
                $setting('META_BILLING_CAPTURE_RETENTION_DAYS', 'Retention of captured Meta billing facts (days)', (int) config('services.meta.billing_capture_retention_days'), 'PROPOSED value; privacy sign-off pending (contract §15.6).'),
                $setting('META_FREE_SERVICE_MESSAGES_PER_NUMBER_MONTH', 'Free service messages per WhatsApp number per month', (int) config('services.meta.free_service_messages_per_number_month'), 'Used for visibility and cross-checks; Meta\'s own billable flag is the evidence.'),
            ],
            'facts' => [
                'addon_catalog_versions' => $versions,
                'addon_catalog_versions_approved' => $approved,
                'addon_skus_sellable_now' => $sellable,
                'subscription_plans_total' => \App\Models\SubscriptionPlan::query()->count(),
                'subscription_plans_published' => \App\Models\SubscriptionPlan::query()->where('status', 'published')->count(),
                'plan_selectable_features' => \App\Domain\CommercialBilling\Entitlements\FeatureCatalog::selectableKeys(),
                'plan_selectable_limits' => \App\Domain\CommercialBilling\Plans\LimitCatalog::selectableKeys(),
                'restaurants_ever_monthly' => (int) \Illuminate\Support\Facades\DB::table('business_commercial_models')->where('model', 'monthly_subscription')->distinct()->count('business_id'),
                'meta_pass_through' => 'not_implemented',
                'automatic_addon_renewal' => 'not_implemented',
            ],
            'notes' => [
                'Nothing on this page can be changed here. Flags are set in the server environment by an authorized operator, with product sign-off.',
                'Meta pass-through to the wallet and automatic add-on renewal have no code path: nothing can be charged for them.',
            ],
        ];
    }
}

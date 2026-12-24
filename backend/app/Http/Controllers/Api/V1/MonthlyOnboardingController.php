<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\CommercialBilling\Onboarding\SignupPlanConsentService;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessSignupPricingConsent;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/** Monthly onboarding reads: the public switch the sign-up page follows, and the SuperAdmin approval context. Both are read-only. */
class MonthlyOnboardingController extends Controller
{
    public function __construct(private readonly SignupPlanConsentService $consents) {}

    /** Public: whether sign-up offers monthly plans, and the version of the consent text. Nothing else is revealed. */
    public function config(): JsonResponse
    {
        $enabled = $this->consents->enabled();

        return response()->json(['data' => [
            'monthly_onboarding_enabled' => $enabled,
            'pricing_terms_version' => $enabled ? $this->consents->termsVersion() : null,
        ]], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * SuperAdmin: what the approval dialog needs for one pending restaurant: the control state, what the applicant accepted (with whether
     * that is still the current published version) and the plan versions that can be assigned (published plans, public or private).
     */
    public function approvalContext(string $id): JsonResponse
    {
        $business = Business::query()->find($id);
        if (! $business) {
            return ApiResponse::error('NOT_FOUND', 'The requested resource was not found.', 404);
        }
        $consent = BusinessSignupPricingConsent::query()->where('business_id', $business->id)->first();
        $plans = SubscriptionPlan::query()->where('status', SubscriptionPlan::STATUS_PUBLISHED)->orderBy('display_order')->orderBy('slug')->get();
        $versions = SubscriptionPlanVersion::query()->whereIn('id', $plans->pluck('current_version_id')->filter())->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->get()->keyBy('id');

        $options = $plans->filter(fn (SubscriptionPlan $p) => $versions->has($p->current_version_id))->map(function (SubscriptionPlan $p) use ($versions) {
            $v = $versions->get($p->current_version_id);

            return ['plan_id' => $p->id, 'slug' => $p->slug, 'visibility' => $p->visibility, 'plan_version_id' => $v->id, 'version' => (int) $v->version, 'name' => $v->name, 'price_minor' => (int) $v->price_minor, 'currency' => $v->currency];
        })->values()->all();

        $requested = null;
        if ($consent) {
            $version = SubscriptionPlanVersion::query()->find($consent->plan_version_id);
            $plan = SubscriptionPlan::query()->find($consent->subscription_plan_id);
            $requested = [
                'plan_version_id' => $consent->plan_version_id, 'plan_slug' => $plan?->slug, 'name' => $version?->name, 'version' => $version ? (int) $version->version : null,
                'price_minor' => (int) $consent->price_minor, 'currency' => $consent->currency, 'terms_version' => $consent->terms_version,
                'consented_at' => $consent->consented_at?->toIso8601String(),
                'still_available' => (bool) ($version && $version->status === SubscriptionPlanVersion::STATUS_PUBLISHED && $plan && $plan->status === SubscriptionPlan::STATUS_PUBLISHED),
            ];
        }

        return ApiResponse::success([
            'business_id' => $business->id,
            'approval_status' => $business->approval_status,
            'monthly_onboarding_enabled' => $this->consents->enabled(),
            'requested' => $requested,
            // The model the customer chose and accepted at sign-up (null when they did not choose).
            'selected_model' => app(\App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService::class)->selection($business)['model'] ?? null,
            'plan_options' => $options,
            'models' => $this->consents->enabled() ? ['monthly_subscription', 'payg'] : ['payg'],
            'trial_days' => 14,
            // Approval is blocked while this is `required` (the customer has not accepted the updated terms).
            'fresh_consent' => $this->consents->enabled() ? app(\App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService::class)->view($business) : null,
        ]);
    }
}

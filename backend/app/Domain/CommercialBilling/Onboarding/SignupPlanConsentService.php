<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Models\BusinessSignupPricingConsent;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/**
 * Monthly sign-up: an applicant picks a PUBLIC published plan and accepts its price (spec 9.6 / 11).
 *
 * The server quotes the plan itself; the client's figures are only compared with that quote and are never stored as the price.
 * DECISION (price or version changed since the applicant saw it): the sign-up is REFUSED with the stable 409 `PLAN_TERMS_CHANGED`
 * (the response carries the current quote so the page can show it and ask again). Nothing is created, so no account ever holds a
 * consent to terms the applicant did not see. The same applies to a changed consent text (`PRICING_TERMS_CHANGED`).
 */
final class SignupPlanConsentService
{
    /** The rollout control for new monthly onboarding. A plan can only be offered while plans are publishable. */
    public function enabled(): bool
    {
        return (bool) config('commercial_billing.monthly.onboarding_enabled') && (bool) config('commercial_billing.monthly.plan_publication_enabled');
    }

    public function termsVersion(): string
    {
        return (string) config('commercial_billing.monthly_pricing_terms_version');
    }

    /** Whether this sign-up request carries a plan choice at all (when onboarding is on). */
    public function requested(array $input): bool
    {
        return (isset($input['plan_slug']) && trim((string) $input['plan_slug']) !== '') || $this->wantsPayg($input);
    }

    /** The applicant chose pay-as-you-go instead of a monthly plan. */
    public function wantsPayg(array $input): bool
    {
        return isset($input['commercial_model']) && strtolower(trim((string) $input['commercial_model'])) === 'payg';
    }

    /**
     * PAYG sign-up choice: the applicant accepts the PAYG terms they were shown (their fingerprint is compared with the terms in force now).
     * Throws OnboardingException; writes nothing.
     *
     * @return array{model: string, payg: array<string, mixed>, terms_version: string}
     */
    public function validatePayg(array $input): array
    {
        if (isset($input['plan_slug']) && trim((string) $input['plan_slug']) !== '') {
            throw new OnboardingException('VALIDATION_ERROR', 'Choose either a monthly plan or pay-as-you-go, not both.', 422, ['commercial_model' => ['Choose either a monthly plan or pay-as-you-go.']]);
        }
        $offer = app(PublicPaygOffer::class)->terms();
        if ($offer === null) {
            throw new OnboardingException('PAYG_NOT_AVAILABLE', 'Pay-as-you-go is not available right now. Choose one of the plans shown.', 422);
        }
        if (! isset($input['payg_terms_version']) || trim((string) $input['payg_terms_version']) === '' || ! isset($input['pricing_terms_version']) || trim((string) $input['pricing_terms_version']) === '') {
            throw new OnboardingException('VALIDATION_ERROR', 'The pay-as-you-go choice is incomplete.', 422, ['payg_terms_version' => ['The payg_terms_version and pricing_terms_version fields are required with pay-as-you-go.']]);
        }
        if (! filter_var($input['pricing_consent'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new OnboardingException('PRICING_CONSENT_REQUIRED', 'Accept the pay-as-you-go terms to continue.', 422, ['pricing_consent' => ['You must accept the pay-as-you-go terms.']]);
        }
        if ((string) $input['pricing_terms_version'] !== $this->termsVersion()) {
            throw new OnboardingException('PRICING_TERMS_CHANGED', 'The pricing terms changed while you were signing up. Review them and accept again.', 409, ['pricing_terms_version' => $this->termsVersion()]);
        }
        if ((string) $input['payg_terms_version'] !== (string) $offer['terms_version']) {
            throw new OnboardingException('PAYG_TERMS_CHANGED', 'The pay-as-you-go terms changed since you saw them. Review the current terms and accept again.', 409, ['payg' => $offer]);
        }

        return ['model' => 'payg', 'payg' => $offer, 'terms_version' => $this->termsVersion()];
    }

    /**
     * What the customer selected and accepted, kept on the business (business.metadata.signup_selection) so approval can honour it.
     * A monthly choice also has its consent row (record()); PAYG has only this snapshot of the terms they accepted.
     *
     * @return array<string, mixed>
     */
    public function selectionSnapshot(array $validated, ?string $ip, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $base = ['consented_at' => $now->toIso8601String(), 'consent_ip' => $ip, 'pricing_terms_version' => $validated['terms_version']];
        if (($validated['model'] ?? null) === 'payg') {
            return $base + ['model' => 'payg', 'payg_terms' => $validated['payg']];
        }

        return $base + ['model' => 'monthly_subscription', 'plan_slug' => $validated['plan']->slug, 'plan_version_id' => $validated['version']->id, 'price_minor' => (int) $validated['version']->price_minor, 'currency' => (string) $validated['version']->currency];
    }

    /**
     * Validates the choice and returns the server-side snapshot to record. Throws OnboardingException; writes nothing.
     *
     * @param  array<string, mixed>  $input  plan_slug, plan_version, price_minor, currency, pricing_consent, pricing_terms_version
     * @return array{plan: SubscriptionPlan, version: SubscriptionPlanVersion, terms_version: string}
     */
    public function validate(array $input): array
    {
        $errors = [];
        foreach (['plan_version', 'price_minor', 'currency', 'pricing_terms_version'] as $field) {
            if (! isset($input[$field]) || $input[$field] === '') {
                $errors[$field] = ["The {$field} field is required with a plan."];
            }
        }
        if (isset($input['plan_version']) && filter_var($input['plan_version'], FILTER_VALIDATE_INT) === false) {
            $errors['plan_version'] = ['The plan version must be a whole number.'];
        }
        if (isset($input['price_minor']) && filter_var($input['price_minor'], FILTER_VALIDATE_INT) === false) {
            $errors['price_minor'] = ['The price must be a whole number of minor units.'];
        }
        if ($errors !== []) {
            throw new OnboardingException('VALIDATION_ERROR', 'The plan choice is incomplete.', 422, $errors);
        }
        if (! filter_var($input['pricing_consent'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new OnboardingException('PRICING_CONSENT_REQUIRED', 'Accept the plan and its price to continue.', 422, ['pricing_consent' => ['You must accept the plan and its price.']]);
        }

        $plan = SubscriptionPlan::query()->where('slug', (string) $input['plan_slug'])
            ->where('status', SubscriptionPlan::STATUS_PUBLISHED)->where('visibility', SubscriptionPlan::VISIBILITY_PUBLIC)->first();
        $version = $plan && $plan->current_version_id ? SubscriptionPlanVersion::query()->whereKey($plan->current_version_id)->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->first() : null;
        if (! $plan || ! $version) {
            throw new OnboardingException('PLAN_NOT_AVAILABLE', 'That plan is not available. Choose one of the plans shown.', 422);
        }
        if ((string) $input['pricing_terms_version'] !== $this->termsVersion()) {
            throw new OnboardingException('PRICING_TERMS_CHANGED', 'The pricing terms changed while you were signing up. Review them and accept again.', 409, ['pricing_terms_version' => $this->termsVersion()]);
        }
        $same = (int) $input['plan_version'] === (int) $version->version
            && (int) $input['price_minor'] === (int) $version->price_minor
            && strtoupper((string) $input['currency']) === strtoupper((string) $version->currency);
        if (! $same) {
            throw new OnboardingException('PLAN_TERMS_CHANGED', 'The price or version of this plan changed since you chose it. Review the current price and accept it again.', 409, [
                'plan_slug' => $plan->slug, 'version' => (int) $version->version, 'price_minor' => (int) $version->price_minor, 'currency' => $version->currency,
            ]);
        }

        return ['plan' => $plan, 'version' => $version, 'terms_version' => $this->termsVersion()];
    }

    /** Records the acceptance for a business created in the caller's transaction. */
    public function record(string $businessId, array $validated, ?string $ip, ?CarbonImmutable $now = null): BusinessSignupPricingConsent
    {
        return BusinessSignupPricingConsent::query()->create([
            'business_id' => $businessId,
            'subscription_plan_id' => $validated['plan']->id,
            'plan_version_id' => $validated['version']->id,
            'price_minor' => (int) $validated['version']->price_minor,
            'currency' => (string) $validated['version']->currency,
            'terms_version' => $validated['terms_version'],
            'consented_at' => $now ?? CarbonImmutable::now(),
            'consent_ip' => $ip,
        ]);
    }
}

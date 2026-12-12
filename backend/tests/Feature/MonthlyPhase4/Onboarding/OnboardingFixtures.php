<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment;
use App\Models\Business;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Support\Str;
use Tests\Support\TestMonthlyEnrollment;

/** Builders for the monthly onboarding tests: rollout controls, public plans, a signup payload and the P4a enrollment test double. */
trait OnboardingFixtures
{
    private int $obSeq = 0;

    protected function onboardingOn(bool $on = true): void
    {
        config(['commercial_billing.monthly.onboarding_enabled' => $on, 'commercial_billing.monthly.plan_publication_enabled' => $on]);
    }

    protected function useEnrollmentDouble(): void
    {
        TestMonthlyEnrollment::reset();
        $this->app->bind(MonthlyEnrollment::class, TestMonthlyEnrollment::class);
    }

    protected function publicPlan(int $price = 500000, string $visibility = 'public', string $name = 'Growth', string $status = 'published'): SubscriptionPlanVersion
    {
        $n = ++$this->obSeq;
        $plan = SubscriptionPlan::create(['slug' => 'plan-'.$n.'-'.Str::lower(Str::random(4)), 'internal_name' => $name.' '.$n, 'status' => $status, 'visibility' => $visibility, 'ever_published' => true]);
        $version = SubscriptionPlanVersion::create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => $name, 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['ai_bot', 'order_placement'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
        ]);
        $plan->update(['current_version_id' => $version->id]);

        return $version->fresh();
    }

    /** @return array<string, mixed> */
    protected function signupPayload(string $name, ?SubscriptionPlanVersion $version = null, array $override = []): array
    {
        $base = [
            'name' => 'Owner '.$name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.com', 'password' => 'Password123!',
            'business_name' => $name, 'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad', 'phone' => '+9230011'.random_int(10000, 99999),
        ];
        if ($version) {
            $base += [
                'plan_slug' => SubscriptionPlan::findOrFail($version->plan_id)->slug, 'plan_version' => $version->version, 'price_minor' => $version->price_minor,
                'currency' => $version->currency, 'pricing_consent' => true, 'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version'),
            ];
        }

        return $override + $base;
    }

    protected function pendingBusiness(string $name, ?SubscriptionPlanVersion $version = null): Business
    {
        $this->postJson('/api/v1/auth/signup', $this->signupPayload($name, $version))->assertStatus(201);

        return Business::where('name', $name)->firstOrFail();
    }

    /** The owner of a pending business reviews and accepts the terms shown to them (what the customer does on the sign-in page). */
    protected function ownerAcceptsUpdatedTerms(Business $business): void
    {
        $email = \App\Models\User::whereIn('id', \App\Models\BusinessMember::where('business_id', $business->id)->where('role', 'owner')->select('user_id'))->value('email');
        \App\Models\User::where('email', $email)->update(['email_verified_at' => now()]);   // consent is only offered to a verified email
        $creds = ['email' => $email, 'password' => 'Password123!'];
        $view = $this->postJson('/api/v1/auth/pending-terms', $creds)->assertOk()->json('data');
        $this->assertTrue($view['required']);
        $this->postJson('/api/v1/auth/pending-terms/accept', $creds + ['fingerprint' => $view['fingerprint'], 'accept' => true])->assertOk();
    }
}

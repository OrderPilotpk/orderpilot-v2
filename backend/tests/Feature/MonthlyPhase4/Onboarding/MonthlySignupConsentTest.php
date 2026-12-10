<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Models\Business;
use App\Models\BusinessSignupPricingConsent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlySignupConsentTest extends TestCase
{
    use OnboardingFixtures;
    use RefreshDatabase;

    public function test_default_controls_are_off_and_the_public_config_says_so(): void
    {
        $this->assertFalse(config('commercial_billing.monthly.onboarding_enabled'));
        $this->getJson('/api/v1/public/onboarding-config')->assertOk()->assertJsonPath('data.monthly_onboarding_enabled', false)->assertJsonPath('data.pricing_terms_version', null);
    }

    public function test_the_public_config_needs_plan_publication_as_well(): void
    {
        config(['commercial_billing.monthly.onboarding_enabled' => true]);
        $this->getJson('/api/v1/public/onboarding-config')->assertJsonPath('data.monthly_onboarding_enabled', false);
        $this->onboardingOn();
        $this->getJson('/api/v1/public/onboarding-config')->assertJsonPath('data.monthly_onboarding_enabled', true)
            ->assertJsonPath('data.pricing_terms_version', config('commercial_billing.monthly_pricing_terms_version'));
    }

    public function test_with_the_control_off_plan_fields_are_ignored_and_signup_is_unchanged(): void
    {
        $version = $this->publicPlan();
        $payload = $this->signupPayload('Plain Grill', $version, ['price_minor' => 1]);   // a price that would be refused if it were read

        $response = $this->postJson('/api/v1/auth/signup', $payload)->assertStatus(201);

        $business = Business::where('name', 'Plain Grill')->firstOrFail();
        $this->assertSame('pending', $business->approval_status);
        $this->assertSame('trial', $business->requested_plan);
        $this->assertSame(0, BusinessSignupPricingConsent::count());
        $this->assertSame(['user', 'business', 'approval_pending', 'email_verification_required', 'message'], array_keys($response->json('data')));
    }

    public function test_a_valid_choice_records_the_servers_quote_the_time_ip_and_terms(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(750000, 'public', 'Pro');

        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Consent Grill', $version), ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(201);

        $business = Business::where('name', 'Consent Grill')->firstOrFail();
        $this->assertSame('trial', $business->requested_plan, 'the free-text requested_plan stays untouched');
        $consent = BusinessSignupPricingConsent::where('business_id', $business->id)->firstOrFail();
        $this->assertSame([$version->plan_id, $version->id, 750000, 'PKR'], [$consent->subscription_plan_id, $consent->plan_version_id, $consent->price_minor, $consent->currency]);
        $this->assertSame(config('commercial_billing.monthly_pricing_terms_version'), $consent->terms_version);
        $this->assertSame('203.0.113.9', $consent->consent_ip);
        $this->assertNotNull($consent->consented_at);
    }

    public function test_signup_without_a_plan_still_works_while_onboarding_is_on(): void
    {
        $this->onboardingOn();
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('No Plan Grill'))->assertStatus(201);
        $this->assertSame(0, BusinessSignupPricingConsent::count());
    }

    public function test_a_changed_price_is_refused_with_the_current_quote_and_creates_nothing(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(500000);
        $payload = $this->signupPayload('Stale Grill', $version, ['price_minor' => 400000]);

        $this->postJson('/api/v1/auth/signup', $payload)->assertStatus(409)->assertJsonPath('error.code', 'PLAN_TERMS_CHANGED')
            ->assertJsonPath('error.details.price_minor', 500000)->assertJsonPath('error.details.version', 1);

        $this->assertSame(0, Business::where('name', 'Stale Grill')->count());
        $this->assertSame(0, User::where('email', $payload['email'])->count());
        $this->assertSame(0, BusinessSignupPricingConsent::count());
    }

    public function test_a_new_current_version_since_the_choice_is_refused(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(500000);
        $payload = $this->signupPayload('Versioned Grill', $version);
        $version->update(['status' => 'superseded']);
        $v2 = $version->replicate(['id'])->forceFill(['version' => 2, 'price_minor' => 600000, 'status' => 'published']);
        $v2->save();
        SubscriptionPlan::find($version->plan_id)->update(['current_version_id' => $v2->id]);

        $this->postJson('/api/v1/auth/signup', $payload)->assertStatus(409)->assertJsonPath('error.code', 'PLAN_TERMS_CHANGED')->assertJsonPath('error.details.version', 2);
        $this->assertSame(0, Business::where('name', 'Versioned Grill')->count());
    }

    public function test_private_draft_archived_and_unknown_plans_are_not_available(): void
    {
        $this->onboardingOn();
        foreach ([$this->publicPlan(500000, 'private'), $this->publicPlan(500000, 'public', 'Old', 'archived'), $this->publicPlan(500000, 'public', 'Draft', 'draft')] as $i => $version) {
            $this->postJson('/api/v1/auth/signup', $this->signupPayload('Hidden Grill '.$i, $version))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_NOT_AVAILABLE');
        }
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Ghost Grill', null, ['plan_slug' => 'nope', 'plan_version' => 1, 'price_minor' => 1, 'currency' => 'PKR', 'pricing_consent' => true, 'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version')]))
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_NOT_AVAILABLE');
        $this->assertSame(0, Business::count());
    }

    public function test_consent_is_required_and_the_terms_text_version_must_match(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan();

        $this->postJson('/api/v1/auth/signup', $this->signupPayload('No Consent Grill', $version, ['pricing_consent' => false]))->assertStatus(422)->assertJsonPath('error.code', 'PRICING_CONSENT_REQUIRED');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Old Terms Grill', $version, ['pricing_terms_version' => 'old']))->assertStatus(409)->assertJsonPath('error.code', 'PRICING_TERMS_CHANGED');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Partial Grill', $version, ['price_minor' => null]))->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame(0, Business::count());
        $this->assertSame(0, DB::table('business_members')->count());
    }
}

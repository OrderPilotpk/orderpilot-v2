<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Domain\CommercialBilling\Onboarding\PublicPaygOffer;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessSignupPricingConsent;
use App\Models\BusinessSubscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TestMonthlyEnrollment;
use Tests\TestCase;

/** The customer chooses the commercial model and package at sign-up; the public API offers PAYG next to monthly; approval honours the choice. */
class CustomerSelectedModelTest extends TestCase
{
    use OnboardingFixtures;
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->useEnrollmentDouble();
    }

    protected function tearDown(): void
    {
        TestMonthlyEnrollment::reset();
        parent::tearDown();
    }

    private function paygTerms(): array
    {
        return $this->getJson('/api/v1/public/subscription-plans')->assertOk()->json('data.payg');
    }

    /** @return array<string, mixed> */
    private function paygPayload(string $name, array $override = []): array
    {
        $payload = $this->signupPayload($name) + [
            'commercial_model' => 'payg', 'payg_terms_version' => $this->paygTerms()['terms_version'], 'pricing_consent' => true,
            'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version'),
        ];

        return $override + $payload;
    }

    private function approve(Business $business, array $body = [])
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $body);
    }

    public function test_the_public_api_lists_payg_from_the_terms_in_force_and_keeps_its_existing_fields(): void
    {
        $this->onboardingOn();
        $this->publicPlan(500000);
        $data = $this->getJson('/api/v1/public/subscription-plans')->assertOk()->json('data');

        $this->assertSame(['currency', 'revision', 'plans', 'payg'], array_keys($data));
        $this->assertCount(1, $data['plans']);
        $in = app(PaygPricingSettingsService::class)->effectiveAt();
        $this->assertSame([$in->commissionBasisPoints, $in->maxFeeMinor, $in->minimumTopupMinor, 'payg', 14], [
            $data['payg']['commission_basis_points'], $data['payg']['max_fee_minor'], $data['payg']['minimum_topup_minor'], $data['payg']['model'], $data['payg']['trial_days'],
        ]);
    }

    public function test_payg_is_listed_even_while_monthly_publication_is_off_and_can_be_switched_off(): void
    {
        $this->assertNotNull($this->paygTerms());
        config(['registration.payg_public_enabled' => false]);
        $this->getJson('/api/v1/public/subscription-plans')->assertOk()->assertJsonPath('data.payg', null)->assertJsonPath('data.plans', []);
    }

    public function test_a_changed_payg_term_moves_the_etag_and_the_terms_fingerprint(): void
    {
        $before = $this->getJson('/api/v1/public/subscription-plans');
        $etag = $before->headers->get('ETag');
        $this->getJson('/api/v1/public/subscription-plans', ['If-None-Match' => $etag])->assertStatus(304);

        config(['commercial_billing.payg_launch_defaults.minimum_topup_minor' => 90000, 'commercial_billing.payg_defaults.minimum_topup_minor' => 90000]);
        $after = $this->getJson('/api/v1/public/subscription-plans', ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $after->headers->get('ETag'));
        $this->assertSame(90000, $after->json('data.payg.minimum_topup_minor'));
        $this->assertNotSame($before->json('data.payg.terms_version'), $after->json('data.payg.terms_version'));
    }

    public function test_a_payg_signup_records_the_selected_model_and_the_accepted_terms_without_a_plan_consent(): void
    {
        $this->onboardingOn();
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Payg Grill'), ['REMOTE_ADDR' => '203.0.113.7'])->assertStatus(201);

        $business = Business::where('name', 'Payg Grill')->firstOrFail();
        $sel = $business->metadata['signup_selection'];
        $this->assertSame(['payg', '203.0.113.7', $this->paygTerms()['terms_version']], [$sel['model'], $sel['consent_ip'], $sel['payg_terms']['terms_version']]);
        $this->assertSame(0, BusinessSignupPricingConsent::count());
        $this->assertSame('pending', $business->approval_status);
        $this->assertNull($business->trial_ends_at, 'the 14-day trial still starts only at approval');
    }

    public function test_a_payg_signup_is_refused_without_consent_with_changed_terms_or_when_unavailable_and_creates_nothing(): void
    {
        $this->onboardingOn();
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('No Consent', ['pricing_consent' => false]))->assertStatus(422)->assertJsonPath('error.code', 'PRICING_CONSENT_REQUIRED');
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Tampered', ['payg_terms_version' => 'deadbeef']))->assertStatus(409)->assertJsonPath('error.code', 'PAYG_TERMS_CHANGED');
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Both', ['plan_slug' => 'x']))->assertStatus(422);
        $payload = $this->paygPayload('Gone');
        config(['registration.payg_public_enabled' => false]);
        $this->postJson('/api/v1/auth/signup', $payload)->assertStatus(422)->assertJsonPath('error.code', 'PAYG_NOT_AVAILABLE');

        $this->assertSame(0, Business::whereIn('name', ['No Consent', 'Tampered', 'Both', 'Gone'])->count());
        $this->assertSame(0, User::where('email', 'like', 'owner%')->count());
    }

    public function test_with_the_control_off_a_payg_choice_is_ignored_and_signup_is_unchanged(): void
    {
        $payload = $this->paygPayload('Off Payg', ['payg_terms_version' => 'bogus']);
        $this->postJson('/api/v1/auth/signup', $payload)->assertStatus(201);
        $this->assertArrayNotHasKey('signup_selection', Business::where('name', 'Off Payg')->firstOrFail()->metadata);
    }

    public function test_a_monthly_signup_also_records_the_selected_model_and_a_tampered_slug_or_price_is_refused(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Monthly Pick', $version))->assertStatus(201);
        $sel = Business::where('name', 'Monthly Pick')->firstOrFail()->metadata['signup_selection'];
        $this->assertSame(['monthly_subscription', $version->id, 750000], [$sel['model'], $sel['plan_version_id'], $sel['price_minor']]);

        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Bad Slug', $version, ['plan_slug' => 'no-such-plan']))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_NOT_AVAILABLE');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Bad Price', $version, ['price_minor' => 1]))->assertStatus(409)->assertJsonPath('error.code', 'PLAN_TERMS_CHANGED');
        $this->assertSame(0, Business::whereIn('name', ['Bad Slug', 'Bad Price'])->count());
    }

    public function test_approval_defaults_to_the_customers_payg_selection_and_starts_the_14_day_trial(): void
    {
        $this->onboardingOn();
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Payg Default'))->assertStatus(201);
        $business = Business::where('name', 'Payg Default')->firstOrFail();

        $this->approve($business)->assertOk()->assertJsonPath('data.approval_status', 'approved');

        $fresh = $business->fresh();
        $this->assertSame(14, (int) $fresh->trial_started_at->diffInDays($fresh->trial_ends_at));
        $this->assertSame(0, BusinessSubscription::where('business_id', $business->id)->count());
        $confirmed = $fresh->metadata['signup_selection']['confirmed'];
        $this->assertSame(['payg', false, false], [$confirmed['model'], $confirmed['changed_from_selection'], $confirmed['reconsent_required']]);
        $this->assertSame(0, BusinessCommercialModel::where('business_id', $business->id)->where('model', BusinessCommercialModel::MODEL_MONTHLY)->count());
    }

    public function test_a_payg_selection_whose_terms_moved_before_approval_is_flagged_for_fresh_consent(): void
    {
        $this->onboardingOn();
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Payg Moved'))->assertStatus(201);
        config(['commercial_billing.payg_launch_defaults.minimum_topup_minor' => 90000, 'commercial_billing.payg_defaults.minimum_topup_minor' => 90000]);

        $business = Business::where('name', 'Payg Moved')->firstOrFail();
        // Policy change (fresh consent): approval is blocked until the customer accepts the moved PAYG terms.
        $this->approve($business)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->ownerAcceptsUpdatedTerms($business);
        $this->approve($business)->assertOk();

        $confirmed = Business::where('name', 'Payg Moved')->firstOrFail()->metadata['signup_selection']['confirmed'];
        $this->assertSame([false, true], [$confirmed['terms_changed_since_consent'], $confirmed['reconsent_required']]);
        $this->assertSame(['accepted'], array_column($business->fresh()->metadata['signup_selection']['history'], 'type'));
    }

    public function test_approval_never_silently_moves_a_monthly_customer_to_payg_or_a_payg_customer_to_monthly(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Wants Monthly', $version))->assertStatus(201);
        $this->postJson('/api/v1/auth/signup', $this->paygPayload('Wants Payg'))->assertStatus(201);
        $monthly = Business::where('name', 'Wants Monthly')->firstOrFail();
        $payg = Business::where('name', 'Wants Payg')->firstOrFail();

        $this->approve($monthly, ['commercial_model' => 'payg'])->assertStatus(422);
        $this->approve($payg, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $version->id])->assertStatus(422);
        $this->assertSame(['pending', 'pending'], [$monthly->fresh()->approval_status, $payg->fresh()->approval_status]);

        $this->approve($monthly, ['commercial_model' => 'payg', 'reason' => 'Customer asked by phone', 'reconsent_required' => true])->assertStatus(409);
        // Policy change (fresh consent): the customer must accept PAYG before approval.
        $this->ownerAcceptsUpdatedTerms($monthly);
        $this->approve($monthly, ['commercial_model' => 'payg', 'reason' => 'Customer asked by phone', 'reconsent_required' => true])->assertOk();
        $confirmed = $monthly->fresh()->metadata['signup_selection']['confirmed'];
        $this->assertSame([true, true, 'Customer asked by phone'], [$confirmed['changed_from_selection'], $confirmed['reconsent_required'], $confirmed['reason']]);
    }

    public function test_approval_defaults_to_the_customers_monthly_plan_when_no_model_is_sent(): void
    {
        $this->onboardingOn();
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload('Monthly Default', $version))->assertStatus(201);
        $business = Business::where('name', 'Monthly Default')->firstOrFail();

        $this->approve($business)->assertOk()->assertJsonPath('data.commercial_model', 'monthly_subscription')->assertJsonPath('data.subscription.plan_version_id', $version->id);
    }
}

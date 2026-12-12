<?php

namespace Tests\Feature\MonthlyPhase4\Onboarding;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSignupPricingConsent;
use App\Models\CommercialAuditRecord;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TestMonthlyEnrollment;
use Tests\TestCase;

/** Fresh consent: changed model, package or PAYG terms block approval until the customer accepts; the audit-only consent IP never leaves the server. */
class FreshConsentTest extends TestCase
{
    use OnboardingFixtures;
    use RefreshDatabase;

    private User $superAdmin;

    private const PW = 'Password123!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->useEnrollmentDouble();
        $this->onboardingOn();
    }

    protected function tearDown(): void
    {
        TestMonthlyEnrollment::reset();
        parent::tearDown();
    }

    private function approve(Business $b, array $body = [])
    {
        return $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$b->id}/approve", $body);
    }

    private function creds(string $name): array
    {
        return ['email' => strtolower(str_replace(' ', '', $name)).'@example.com', 'password' => self::PW];
    }

    private function paygSignup(string $name): Business
    {
        $terms = $this->getJson('/api/v1/public/subscription-plans')->json('data.payg');
        $this->postJson('/api/v1/auth/signup', $this->signupPayload($name) + ['commercial_model' => 'payg', 'payg_terms_version' => $terms['terms_version'], 'pricing_consent' => true,
            'pricing_terms_version' => config('commercial_billing.monthly_pricing_terms_version')], ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(201);

        return Business::where('name', $name)->firstOrFail();
    }

    private function movePaygTerms(int $topup = 90000): void
    {
        config(['commercial_billing.payg_launch_defaults.minimum_topup_minor' => $topup, 'commercial_billing.payg_defaults.minimum_topup_minor' => $topup]);
    }

    private function termsView(string $name)
    {
        return $this->postJson('/api/v1/auth/pending-terms', $this->creds($name));
    }

    private function accept(string $name, string $fingerprint, array $extra = [])
    {
        return $this->postJson('/api/v1/auth/pending-terms/accept', $this->creds($name) + ['fingerprint' => $fingerprint, 'accept' => true] + $extra);
    }

    public function test_moved_payg_terms_block_approval_until_the_owner_accepts_then_approval_succeeds(): void
    {
        $b = $this->paygSignup('Moved Payg');
        $this->approve($b)->assertOk()->assertJsonPath('data.approval_status', 'approved'); // nothing moved yet: unchanged behaviour

        $b2 = $this->paygSignup('Moved Payg Two');
        $this->movePaygTerms();
        $this->approve($b2)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED')->assertJsonPath('error.details.reason', 'terms_updated')
            ->assertJsonPath('error.details.proposed.minimum_topup_minor', 90000);
        $this->assertSame('pending', $b2->fresh()->approval_status);

        $view = $this->termsView('Moved Payg Two')->assertOk()->assertJsonPath('data.required', true)->assertJsonPath('data.previous.model', 'payg')->assertJsonPath('data.proposed.minimum_topup_minor', 90000)->json('data');
        $this->accept('Moved Payg Two', $view['fingerprint'])->assertOk()->assertJsonPath('data.already_accepted', false);

        $this->approve($b2)->assertOk()->assertJsonPath('data.approval_status', 'approved');
        $this->assertSame(90000, $b2->fresh()->metadata['signup_selection']['payg_terms']['minimum_topup_minor']);
    }

    public function test_a_superadmin_model_change_is_stored_as_a_proposal_blocks_approval_and_keeps_history(): void
    {
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $b = $this->pendingBusiness('Wants Monthly', $version);

        $this->approve($b, ['commercial_model' => 'payg', 'reason' => 'Customer asked by phone', 'reconsent_required' => true])
            ->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED')->assertJsonPath('error.details.reason', 'model_changed')
            ->assertJsonPath('error.details.previous.price_minor', 750000)->assertJsonPath('error.details.proposed.model', 'payg');
        // Re-trying (or approving the accepted plan) never slips past the pending proposal.
        $this->approve($b, ['commercial_model' => 'payg'])->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->approve($b)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->assertSame('pending', $b->fresh()->approval_status);
        $this->assertSame(1, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.terms_proposed')->count());

        $fp = $this->termsView('Wants Monthly')->assertOk()->assertJsonPath('data.reason', 'model_changed')->assertJsonPath('data.previous.plan_name', 'Pro')->json('data.fingerprint');
        $this->accept('Wants Monthly', $fp)->assertOk();
        $this->approve($b, ['commercial_model' => 'payg', 'reason' => 'Customer asked by phone', 'reconsent_required' => true])->assertOk();

        $history = $b->fresh()->metadata['signup_selection']['history'];
        $this->assertSame(['proposed', 'accepted'], array_column($history, 'type'));
        $this->assertSame('monthly_subscription', $history[1]['from']['model']);
        $this->assertSame('payg', $history[1]['to']['model']);
        $this->assertNotNull(BusinessSignupPricingConsent::where('business_id', $b->id)->first(), 'the earlier monthly consent evidence is never deleted');
        $this->assertSame(1, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.terms_accepted')->count());
    }

    public function test_after_the_owner_accepts_payg_approval_cannot_fall_back_to_the_earlier_monthly_plan(): void
    {
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $b = $this->pendingBusiness('Fallback Cafe', $version);
        $this->approve($b, ['commercial_model' => 'payg', 'reason' => 'Customer asked', 'reconsent_required' => true])->assertStatus(409);
        $this->accept('Fallback Cafe', $this->termsView('Fallback Cafe')->json('data.fingerprint'))->assertOk();

        // The owner's latest acceptance is PAYG: asking for monthly with no plan must not silently use the stale monthly consent row.
        $this->approve($b, ['commercial_model' => 'monthly_subscription'])->assertStatus(422);
        $this->assertSame('pending', $b->fresh()->approval_status);
        // Proposing a specific monthly plan again is a new proposal and is blocked until the owner accepts it.
        $this->approve($b, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $version->id, 'reason' => 'Back to monthly', 'reconsent_required' => true])->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->assertSame('pending', $b->fresh()->approval_status);
    }

    public function test_a_package_change_blocks_approval_and_acceptance_updates_the_consent_row(): void
    {
        $asked = $this->publicPlan(500000, 'public', 'Starter');
        $other = $this->publicPlan(900000, 'private', 'Bespoke');
        $b = $this->pendingBusiness('Package Grill', $asked);

        $body = ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id, 'reason' => 'Custom deal', 'reconsent_required' => true];
        $this->approve($b, $body)->assertStatus(409)->assertJsonPath('error.details.reason', 'package_changed')->assertJsonPath('error.details.proposed.price_minor', 900000);
        $this->approve($b, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $other->id])->assertStatus(409);

        $fp = $this->termsView('Package Grill')->assertOk()->json('data.fingerprint');
        $this->accept('Package Grill', $fp)->assertOk();
        $this->approve($b, $body)->assertOk()->assertJsonPath('data.subscription.plan_version_id', $other->id);
    }

    public function test_the_superadmin_can_withdraw_a_proposal_and_approve_what_the_customer_accepted(): void
    {
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $b = $this->pendingBusiness('Withdraw Grill', $version);
        $this->approve($b, ['commercial_model' => 'payg', 'reason' => 'Try PAYG', 'reconsent_required' => true])->assertStatus(409);

        $this->approve($b, ['withdraw_proposal' => true])->assertStatus(422);
        $this->approve($b, ['withdraw_proposal' => true, 'reason' => 'Customer prefers monthly'])->assertOk()->assertJsonPath('data.commercial_model', 'monthly_subscription');
        $this->assertSame(['proposed', 'withdrawn'], array_column($b->fresh()->metadata['signup_selection']['history'], 'type'));
    }

    public function test_the_consent_text_version_changing_also_needs_a_fresh_consent(): void
    {
        $b = $this->pendingBusiness('Text Grill', $this->publicPlan());
        config(['commercial_billing.monthly_pricing_terms_version' => 'v-next']);

        $this->approve($b)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->accept('Text Grill', $this->termsView('Text Grill')->json('data.fingerprint'))->assertOk();
        $this->approve($b)->assertOk();
    }

    public function test_replayed_stale_and_unmatched_acceptances_are_refused(): void
    {
        $b = $this->paygSignup('Stale Payg');
        $this->movePaygTerms(90000);
        $old = $this->termsView('Stale Payg')->json('data.fingerprint');

        $this->accept('Stale Payg', 'deadbeefdeadbeef')->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_STALE');
        $this->movePaygTerms(95000); // the terms moved again after the customer opened the page
        $this->accept('Stale Payg', $old)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_STALE')->assertJsonPath('error.details.terms.minimum_topup_minor', 95000);
        $this->approve($b)->assertStatus(409);
        $this->assertSame([], array_column($b->fresh()->metadata['signup_selection']['history'] ?? [], 'type'));

        $new = $this->termsView('Stale Payg')->json('data.fingerprint');
        $this->accept('Stale Payg', $new)->assertOk();
        $this->approve($b)->assertOk();
    }

    public function test_a_double_accept_is_idempotent_and_does_not_add_history(): void
    {
        $b = $this->paygSignup('Double Payg');
        $this->movePaygTerms();
        $fp = $this->termsView('Double Payg')->json('data.fingerprint');

        $this->accept('Double Payg', $fp)->assertOk()->assertJsonPath('data.already_accepted', false);
        $this->accept('Double Payg', $fp)->assertOk()->assertJsonPath('data.already_accepted', true);
        $this->assertCount(1, $b->fresh()->metadata['signup_selection']['history']);
        $this->assertSame(1, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.terms_accepted')->count());
        $this->termsView('Double Payg')->assertOk()->assertJsonPath('data.required', false);
    }

    public function test_only_the_owner_with_the_right_password_can_see_or_accept_and_other_businesses_are_not_reachable(): void
    {
        $this->paygSignup('Owner Grill');
        $other = $this->paygSignup('Other Grill');
        $this->movePaygTerms();
        $fp = $this->termsView('Owner Grill')->json('data.fingerprint');

        $this->postJson('/api/v1/auth/pending-terms', ['email' => 'ownergrill@example.com', 'password' => 'wrong-password'])->assertStatus(401);
        $this->postJson('/api/v1/auth/pending-terms/accept', ['email' => 'ownergrill@example.com', 'password' => 'wrong-password', 'fingerprint' => $fp, 'accept' => true])->assertStatus(401);
        // Another business's id: not found, and the other business is untouched.
        $this->termsView('Owner Grill')->assertOk();
        $this->postJson('/api/v1/auth/pending-terms', $this->creds('Owner Grill') + ['business_id' => $other->id])->assertStatus(404);
        $this->accept('Owner Grill', $fp, ['business_id' => $other->id])->assertStatus(404);
        $this->assertArrayNotHasKey('history', $other->fresh()->metadata['signup_selection']);
        // Accept needs the explicit flag.
        $this->postJson('/api/v1/auth/pending-terms/accept', $this->creds('Owner Grill') + ['fingerprint' => $fp])->assertStatus(422);
        $this->assertArrayNotHasKey('history', Business::where('name', 'Owner Grill')->first()->metadata['signup_selection']);
    }

    public function test_a_manager_cannot_accept_for_the_restaurant(): void
    {
        $b = $this->paygSignup('Managed Grill');
        $manager = User::factory()->create(['email' => 'manager@example.com', 'password' => self::PW]);
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $this->movePaygTerms();
        $fp = $this->termsView('Managed Grill')->json('data.fingerprint');
        $creds = ['email' => 'manager@example.com', 'password' => self::PW];

        $this->postJson('/api/v1/auth/pending-terms', $creds)->assertStatus(403)->assertJsonPath('error.code', 'OWNER_ONLY');
        $this->postJson('/api/v1/auth/pending-terms/accept', $creds + ['fingerprint' => $fp, 'accept' => true])->assertStatus(403);
        $this->assertArrayNotHasKey('history', $b->fresh()->metadata['signup_selection']);
        $this->approve($b)->assertStatus(409);
    }

    public function test_an_approved_business_has_nothing_to_accept(): void
    {
        $b = $this->paygSignup('Approved Grill');
        $fp = $this->termsView('Approved Grill')->json('data.fingerprint') ?? 'x';
        $this->approve($b)->assertOk();

        $this->termsView('Approved Grill')->assertStatus(404);
        $this->accept('Approved Grill', $fp)->assertStatus(404);
    }

    public function test_a_customer_with_no_recorded_selection_is_not_blocked(): void
    {
        $b = $this->pendingBusiness('No Choice Grill');
        $version = $this->publicPlan();
        $this->approve($b, ['commercial_model' => 'monthly_subscription', 'plan_version_id' => $version->id, 'reason' => 'Chosen on the call', 'reconsent_required' => false])->assertOk();
    }

    public function test_the_approval_context_tells_the_superadmin_when_the_customer_is_still_to_accept(): void
    {
        $b = $this->paygSignup('Context Grill');
        $this->movePaygTerms();
        $ctx = $this->actingAs($this->superAdmin)->getJson("/api/v1/superadmin/businesses/{$b->id}/approval-context")->assertOk();
        $ctx->assertJsonPath('data.selected_model', 'payg')->assertJsonPath('data.fresh_consent.required', true)->assertJsonPath('data.fresh_consent.reason', 'terms_updated');
        $this->assertStringNotContainsString('203.0.113.9', $ctx->getContent());
    }

    public function test_the_consent_ip_stays_server_side_and_is_in_no_auth_or_consent_payload(): void
    {
        $b = $this->paygSignup('Ip Grill');
        $this->assertSame('203.0.113.9', $b->fresh()->metadata['signup_selection']['consent_ip'], 'the audit record keeps it');

        $signup = $this->postJson('/api/v1/auth/signup', $this->signupPayload('Ip Grill Two'), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(201);
        $this->assertStringNotContainsString('consent_ip', $signup->getContent());
        $this->assertStringNotContainsString('signup_selection', $signup->getContent());

        $this->movePaygTerms();
        $view = $this->termsView('Ip Grill')->assertOk();
        $accepted = $this->accept('Ip Grill', $view->json('data.fingerprint'), [])->assertOk();
        foreach ([$view, $accepted] as $r) {
            $this->assertStringNotContainsString('consent_ip', $r->getContent());
            $this->assertStringNotContainsString('203.0.113.9', $r->getContent());
        }

        // An approved owner: login and /auth/me.
        $this->approve($b)->assertOk();
        User::where('email', 'ipgrill@example.com')->update(['email_verified_at' => now(), 'email_verification_required' => false]);
        $login = $this->postJson('/api/v1/auth/login', $this->creds('Ip Grill'))->assertOk();
        $me = $this->withHeader('Authorization', 'Bearer '.$login->json('data.token'))->getJson('/api/v1/auth/me')->assertOk();
        foreach ([$login, $me] as $r) {
            $this->assertStringNotContainsString('consent_ip', $r->getContent());
            $this->assertStringNotContainsString('signup_selection', $r->getContent());
            $this->assertStringNotContainsString('203.0.113', $r->getContent());
        }
    }

    public function test_with_the_control_off_nothing_changes(): void
    {
        $this->onboardingOn(false);
        $b = $this->pendingBusiness('Off Grill');
        $this->approve($b)->assertOk();
    }
}

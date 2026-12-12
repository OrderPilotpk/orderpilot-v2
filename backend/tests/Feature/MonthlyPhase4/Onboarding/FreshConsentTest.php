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

    /** The owner has verified their email (the pending-terms endpoints refuse an unverified one, as sign-in does). */
    private function verified(string $name): void
    {
        User::where('email', $this->creds($name)['email'])->update(['email_verified_at' => now()]);
    }

    private function termsView(string $name)
    {
        $this->verified($name);

        return $this->postJson('/api/v1/auth/pending-terms', $this->creds($name));
    }

    private function accept(string $name, string $fingerprint, array $extra = [])
    {
        $this->verified($name);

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

    public function test_a_copy_only_change_of_the_pricing_text_version_does_not_block_approval(): void
    {
        $b = $this->pendingBusiness('Text Grill', $this->publicPlan());
        config(['commercial_billing.monthly_pricing_terms_version' => 'v-next']);

        $this->approve($b)->assertOk();
        $this->assertArrayNotHasKey('history', $b->fresh()->metadata['signup_selection']);
    }

    public function test_the_pricing_text_version_blocks_approval_only_when_the_wording_is_flagged_material(): void
    {
        $b = $this->pendingBusiness('Material Grill', $this->publicPlan());
        config(['commercial_billing.monthly_pricing_terms_version' => 'v-next', 'commercial_billing.pricing_text_change_is_material' => true]);

        $this->approve($b)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED');
        $this->accept('Material Grill', $this->termsView('Material Grill')->json('data.fingerprint'))->assertOk();
        $this->approve($b)->assertOk();
    }

    public function test_a_material_plan_or_payg_term_change_still_blocks_with_the_text_version_unchanged(): void
    {
        $this->assertFalse(config('commercial_billing.pricing_text_change_is_material'));
        $b = $this->paygSignup('Material Payg');
        $this->movePaygTerms();
        $this->approve($b)->assertStatus(409)->assertJsonPath('error.details.reason', 'terms_updated');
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

    private function secondPendingBusiness(string $ownerName, string $businessName, string $role = 'owner'): Business
    {
        $owner = User::where('email', $this->creds($ownerName)['email'])->firstOrFail();
        $first = Business::where('name', $ownerName)->firstOrFail();
        $b = Business::create(['name' => $businessName, 'slug' => 'second-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234500', 'currency' => 'PKR', 'is_active' => false,
            'approval_status' => 'pending', 'requested_plan' => 'trial', 'metadata' => ['signup_selection' => $first->metadata['signup_selection']]]);
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $owner->id, 'role' => $role, 'is_active' => true]);

        return $b;
    }

    public function test_the_login_notice_names_the_restaurant_only_when_one_is_waiting(): void
    {
        $first = $this->paygSignup('Notice Grill');
        $this->verified('Notice Grill');
        $one = $this->postJson('/api/v1/auth/login', $this->creds('Notice Grill'));
        $this->assertStringContainsString("'Notice Grill'", (string) $one->json('error.message'));

        $this->secondPendingBusiness('Notice Grill', 'Notice Grill Two');
        $two = $this->postJson('/api/v1/auth/login', $this->creds('Notice Grill'));
        $this->assertSame('REGISTRATION_PENDING', $two->json('error.code'));
        $this->assertStringContainsString('pending SuperAdmin approval', (string) $two->json('error.message'));
        $this->assertStringNotContainsString('Notice Grill', (string) $two->json('error.message'), 'with several waiting no single restaurant is named');
    }

    public function test_two_pending_businesses_need_an_explicit_choice_listed_only_after_the_credentials_check_out(): void
    {
        $first = $this->paygSignup('Chain Grill');
        $second = $this->secondPendingBusiness('Chain Grill', 'Chain Grill Two');
        $this->movePaygTerms();
        $this->verified('Chain Grill');

        $r = $this->termsView('Chain Grill')->assertStatus(422)->assertJsonPath('error.code', 'BUSINESS_SELECTION_REQUIRED');
        $this->assertEqualsCanonicalizing([['id' => $first->id, 'name' => 'Chain Grill'], ['id' => $second->id, 'name' => 'Chain Grill Two']], $r->json('error.details.businesses'));
        // Accepting without the choice changes nothing for either business.
        $this->accept('Chain Grill', 'whatever')->assertStatus(422)->assertJsonPath('error.code', 'BUSINESS_SELECTION_REQUIRED');
        $this->assertArrayNotHasKey('history', $first->fresh()->metadata['signup_selection']);
        $this->assertArrayNotHasKey('history', $second->fresh()->metadata['signup_selection']);
        // A wrong password never sees the list.
        $bad = $this->postJson('/api/v1/auth/pending-terms', ['email' => 'chaingrill@example.com', 'password' => 'nope'])->assertStatus(401);
        $this->assertStringNotContainsString('Chain Grill Two', $bad->getContent());

        $view = $this->postJson('/api/v1/auth/pending-terms', $this->creds('Chain Grill') + ['business_id' => $second->id])->assertOk()->assertJsonPath('data.business.id', $second->id)->json('data');
        $this->accept('Chain Grill', $view['fingerprint'], ['business_id' => $second->id])->assertOk();
        $this->assertCount(1, $second->fresh()->metadata['signup_selection']['history']);
        $this->assertArrayNotHasKey('history', $first->fresh()->metadata['signup_selection']);
    }

    public function test_a_business_the_user_does_not_own_is_never_chosen_for_them(): void
    {
        $this->paygSignup('Mixed Grill');
        $managed = $this->secondPendingBusiness('Mixed Grill', 'Mixed Managed', 'manager');
        $this->movePaygTerms();
        $this->verified('Mixed Grill');

        // One owned pending business plus one they only manage: the owned one is used, as with a single business.
        $this->termsView('Mixed Grill')->assertOk()->assertJsonPath('data.business.name', 'Mixed Grill');
        // Naming the managed one is refused.
        $this->postJson('/api/v1/auth/pending-terms', $this->creds('Mixed Grill') + ['business_id' => $managed->id])->assertStatus(403)->assertJsonPath('error.code', 'OWNER_ONLY');
        $this->accept('Mixed Grill', 'x', ['business_id' => $managed->id])->assertStatus(403);
        $this->assertArrayNotHasKey('history', $managed->fresh()->metadata['signup_selection']);
    }

    public function test_an_unknown_email_and_a_wrong_password_get_the_same_answer(): void
    {
        $this->paygSignup('Known Grill');
        $strip = function ($r): array {
            $j = $r->json();
            unset($j['error']['request_id']);

            return ['status' => $r->getStatusCode(), 'body' => $j];
        };
        foreach (['/api/v1/auth/pending-terms' => [], '/api/v1/auth/pending-terms/accept' => ['fingerprint' => 'x', 'accept' => true], '/api/v1/auth/login' => []] as $url => $extra) {
            $wrong = $strip($this->postJson($url, ['email' => 'knowngrill@example.com', 'password' => 'bad-password'] + $extra));
            $unknown = $strip($this->postJson($url, ['email' => 'nobody-here@example.com', 'password' => 'bad-password'] + $extra));
            $this->assertSame(401, $wrong['status'], $url);
            $this->assertSame($wrong, $unknown, $url);
        }
    }

    public function test_an_unknown_email_still_pays_for_a_password_hash_check(): void
    {
        $this->paygSignup('Timing Grill');
        // One hash check per unknown-email request on each endpoint (a throwaway hash of the configured cost), never zero.
        \Illuminate\Support\Facades\Hash::partialMock()->shouldReceive('check')->twice()->andReturn(false);
        foreach (['/api/v1/auth/pending-terms', '/api/v1/auth/login'] as $url) {
            $this->postJson($url, ['email' => 'ghost-'.uniqid().'@example.com', 'password' => 'whatever'])->assertStatus(401);
        }
    }

    public function test_unknown_and_known_emails_hit_the_same_attempt_limit(): void
    {
        $this->paygSignup('Limit Grill');
        $max = (int) config('security.login.max_attempts');
        foreach (['limitgrill@example.com' => '198.51.100.1', 'ghost-limit@example.com' => '198.51.100.2'] as $email => $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip]);   // a fresh address per email keeps the route-level throttle out of the way
            for ($i = 0; $i < $max; $i++) {
                $this->postJson('/api/v1/auth/pending-terms', ['email' => $email, 'password' => 'bad-password'])->assertStatus(401);
            }
            $this->postJson('/api/v1/auth/pending-terms', ['email' => $email, 'password' => 'bad-password'])->assertStatus(429)->assertJsonPath('error.code', 'TOO_MANY_LOGIN_ATTEMPTS');
        }
    }

    public function test_an_unverified_owner_can_neither_view_nor_accept_and_gets_the_sign_in_answer(): void
    {
        $b = $this->paygSignup('Unverified Grill');
        $this->movePaygTerms();
        $creds = $this->creds('Unverified Grill');
        $this->assertNull(User::where('email', $creds['email'])->value('email_verified_at'));

        $login = $this->postJson('/api/v1/auth/login', $creds)->assertStatus(403)->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
        $view = $this->postJson('/api/v1/auth/pending-terms', $creds)->assertStatus(403)->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
        $this->postJson('/api/v1/auth/pending-terms/accept', $creds + ['fingerprint' => 'x', 'accept' => true])->assertStatus(403)->assertJsonPath('error.code', 'EMAIL_VERIFICATION_REQUIRED');
        $this->assertSame($login->json('error.message'), $view->json('error.message'));
        $this->assertArrayNotHasKey('history', $b->fresh()->metadata['signup_selection']);
        // A wrong password still looks like any other wrong password.
        $this->postJson('/api/v1/auth/pending-terms', ['email' => $creds['email'], 'password' => 'bad-password'])->assertStatus(401)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    public function test_the_approval_service_itself_refuses_terms_the_customer_has_not_accepted(): void
    {
        $asked = $this->publicPlan(500000, 'public', 'Starter');
        $other = $this->publicPlan(900000, 'private', 'Bespoke');
        $b = $this->pendingBusiness('Service Grill', $asked);
        $svc = app(\App\Domain\CommercialBilling\Onboarding\MonthlyBusinessApprovalService::class);
        $admin = (string) $this->superAdmin->id;
        $body = ['plan_version_id' => $other->id, 'reason' => 'Custom deal', 'reconsent_required' => true];

        // A different, unaccepted plan straight into the transaction (as a race with a propose/accept would leave it).
        try {
            $svc->approve($b->id, $body, $admin);
            $this->fail('expected FRESH_CONSENT_REQUIRED');
        } catch (\App\Domain\CommercialBilling\Onboarding\OnboardingException $e) {
            $this->assertSame('FRESH_CONSENT_REQUIRED', $e->errorCode);
            $this->assertSame(409, $e->status);
        }
        // A stored proposal blocks even the accepted plan.
        app(\App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService::class)->propose($b->id, app(\App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService::class)->termsFor('monthly_subscription', $other->id), 'Custom deal', true, $admin);
        try {
            $svc->approve($b->id, ['plan_version_id' => $asked->id], $admin);
            $this->fail('expected FRESH_CONSENT_REQUIRED');
        } catch (\App\Domain\CommercialBilling\Onboarding\OnboardingException $e) {
            $this->assertSame('FRESH_CONSENT_REQUIRED', $e->errorCode);
        }
        $this->assertSame('pending', $b->fresh()->approval_status);
    }

    // ---- every approval entry point enforces fresh consent inside the service, under the business lock --------------------------------

    private function paygService(): \App\Domain\Business\Services\BusinessApprovalService
    {
        return app(\App\Domain\Business\Services\BusinessApprovalService::class);
    }

    public function test_the_payg_approval_service_refuses_moved_terms_a_stored_proposal_and_a_different_accepted_model(): void
    {
        $admin = (string) $this->superAdmin->id;

        // A different accepted model: the customer accepted monthly, so the PAYG service never approves them (this is also the auto-approve call shape).
        $monthly = $this->pendingBusiness('Svc Monthly', $this->publicPlan(750000, 'public', 'Pro'));
        try {
            $this->paygService()->approve($monthly->id, [], $admin);
            $this->fail('expected FRESH_CONSENT_REQUIRED');
        } catch (\App\Domain\Business\Services\BusinessApprovalException $e) {
            $this->assertSame('FRESH_CONSENT_REQUIRED', $e->errorCode);
        }
        $this->assertSame('pending', $monthly->fresh()->approval_status);

        // Moved PAYG terms are refused until accepted; then the same call succeeds (positive path).
        $b = $this->paygSignup('Svc Payg');
        $this->movePaygTerms();
        try {
            $this->paygService()->approve($b->id, [], null);
            $this->fail('expected FRESH_CONSENT_REQUIRED');
        } catch (\App\Domain\Business\Services\BusinessApprovalException $e) {
            $this->assertSame('FRESH_CONSENT_REQUIRED', $e->errorCode);
        }
        $this->assertSame('pending', $b->fresh()->approval_status);
        $this->ownerAcceptsUpdatedTerms($b);
        $this->assertSame('approved', $this->paygService()->approve($b->id, [], null)->business->approval_status);

        // A stored proposal blocks even the accepted PAYG terms.
        $c = $this->paygSignup('Svc Proposal');
        $svc = app(\App\Domain\CommercialBilling\Onboarding\SignupTermsReconsentService::class);
        $svc->propose($c->id, $svc->termsFor('monthly_subscription', $this->publicPlan()->id), 'Try monthly', true, $admin);
        $this->expectException(\App\Domain\Business\Services\BusinessApprovalException::class);
        $this->paygService()->approve($c->id, [], $admin);
    }

    public function test_auto_approve_after_email_verification_never_approves_unaccepted_terms_or_a_monthly_customer_onto_payg(): void
    {
        config(['registration.auto_approve' => true]);
        $verify = function (string $email) {
            $user = User::where('email', $email)->firstOrFail();
            $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
            parse_str(parse_url($url)['query'] ?? '', $q);

            return $this->postJson("/api/v1/auth/email/verify/{$user->id}/".sha1($user->email)."?expires={$q['expires']}&signature={$q['signature']}");
        };

        $monthly = $this->pendingBusiness('Auto Monthly', $this->publicPlan(750000, 'public', 'Pro'));
        $verify('automonthly@example.com')->assertOk()->assertJsonPath('data.auto_approved', false);
        $this->assertSame('pending', $monthly->fresh()->approval_status, 'a monthly customer is not silently put on PAYG');

        $payg = $this->paygSignup('Auto Moved');
        $this->movePaygTerms();
        $verify('automoved@example.com')->assertOk()->assertJsonPath('data.auto_approved', false);
        $this->assertSame('pending', $payg->fresh()->approval_status);

        // Positive: terms the customer accepted (after the move they accept the new ones) are approved.
        $ok = $this->paygSignup('Auto Fine');
        $this->ownerAcceptsUpdatedTerms($payg);
        $verify('autofine@example.com')->assertOk()->assertJsonPath('data.auto_approved', true);
        $this->assertSame('approved', $ok->fresh()->approval_status);
    }

    public function test_a_superadmin_created_business_without_a_recorded_selection_is_still_approved_by_the_service(): void
    {
        $b = Business::create(['name' => 'No Selection', 'slug' => 'no-selection', 'type' => 'restaurant', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => false, 'approval_status' => 'pending']);

        $this->assertSame('approved', $this->paygService()->approve($b->id, [], (string) $this->superAdmin->id)->business->approval_status);
    }

    // ---- atomicity: a refused approval rolls back the withdrawal made in the same request ----------------------------------------

    public function test_a_failed_approval_rolls_back_the_proposal_withdrawal_made_in_the_same_request(): void
    {
        $version = $this->publicPlan(750000, 'public', 'Pro');
        $b = $this->pendingBusiness('Rollback Grill', $version);
        $this->approve($b, ['commercial_model' => 'payg', 'reason' => 'Try PAYG', 'reconsent_required' => true])->assertStatus(409);
        $this->assertSame(['proposed'], array_column($b->fresh()->metadata['signup_selection']['history'], 'type'));

        // The accepted plan is retired before approval: withdrawing succeeds, then the approval itself is refused.
        \Illuminate\Support\Facades\DB::table('subscription_plan_versions')->where('id', $version->id)->update(['status' => 'superseded']);
        $this->approve($b, ['withdraw_proposal' => true, 'reason' => 'Customer prefers monthly'])->assertStatus(409)->assertJsonPath('error.code', 'PLAN_NOT_AVAILABLE');

        $fresh = $b->fresh();
        $this->assertSame('pending', $fresh->approval_status);
        $this->assertSame(['proposed'], array_column($fresh->metadata['signup_selection']['history'], 'type'), 'the withdrawal was rolled back with the failed approval');
        $this->assertArrayHasKey('proposal', $fresh->metadata['signup_selection']);
        $this->assertSame(0, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.terms_proposal_withdrawn')->count());
    }

    // ---- account enumeration: forgot / reset password ----------------------------------------------------------------------------

    public function test_forgot_password_answers_alike_and_does_the_same_hash_work_for_unknown_and_known_emails(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $this->paygSignup('Forgot Grill');
        \Illuminate\Support\Facades\Hash::partialMock()->shouldReceive('make')->twice()->andReturn('hashed');

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'forgotgrill@example.com']);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody-forgot@example.com']);

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($known->json('data'), $unknown->json('data'));
    }

    public function test_reset_password_answers_alike_and_does_the_same_hash_work_for_unknown_known_and_no_code_accounts(): void
    {
        $this->paygSignup('Reset Grill');
        \Illuminate\Support\Facades\Hash::partialMock()->shouldReceive('check')->twice()->andReturn(false);
        $strip = fn ($r): array => ['status' => $r->getStatusCode(), 'code' => $r->json('error.code'), 'message' => $r->json('error.message')];
        $body = ['token' => '123456', 'password' => 'NewPassword123!'];

        $knownNoCode = $strip($this->postJson('/api/v1/auth/reset-password', ['email' => 'resetgrill@example.com'] + $body));
        $unknown = $strip($this->postJson('/api/v1/auth/reset-password', ['email' => 'nobody-reset@example.com'] + $body));

        $this->assertSame(422, $unknown['status']);
        $this->assertSame($knownNoCode, $unknown);
    }

    // ---- pricing-text change: classification, audit, communication ---------------------------------------------------------------

    public function test_a_cosmetic_text_version_change_with_the_flag_off_neither_blocks_nor_audits_nor_shows_a_card(): void
    {
        $b = $this->pendingBusiness('Cosmetic Grill', $this->publicPlan());
        config(['commercial_billing.monthly_pricing_terms_version' => 'v-cosmetic']);

        $this->termsView('Cosmetic Grill')->assertOk()->assertJsonPath('data.required', false)->assertJsonPath('data.reason', null);
        $this->assertSame(0, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.pricing_text_changed')->count());
        $this->approve($b)->assertOk();
    }

    public function test_a_material_text_change_blocks_approval_shows_the_card_with_both_versions_audits_once_and_acceptance_clears_it(): void
    {
        $b = $this->pendingBusiness('Wording Grill', $this->publicPlan());
        $accepted = $b->metadata['signup_selection']['pricing_terms_version'];
        config(['commercial_billing.monthly_pricing_terms_version' => 'v-material', 'commercial_billing.pricing_text_change_is_material' => true]);

        $this->approve($b)->assertStatus(409)->assertJsonPath('error.code', 'FRESH_CONSENT_REQUIRED')->assertJsonPath('error.details.reason', 'pricing_text_changed');
        $this->assertSame('pending', $b->fresh()->approval_status);
        $this->assertSame(1, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.pricing_text_changed')->count(), 'audited even though the refused approval rolled back');

        $view = $this->termsView('Wording Grill')->assertOk()->assertJsonPath('data.required', true)->assertJsonPath('data.reason', 'pricing_text_changed')
            ->assertJsonPath('data.previous.pricing_text_version', $accepted)->assertJsonPath('data.proposed.pricing_text_version', 'v-material')->json('data');
        $this->termsView('Wording Grill');
        $this->approve($b)->assertStatus(409);
        $this->assertSame(1, CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.pricing_text_changed')->count(), 'one entry per business and version');
        $audit = CommercialAuditRecord::where('business_id', $b->id)->where('action', 'signup.pricing_text_changed')->firstOrFail();
        $this->assertSame('v-material', $audit->new_values['pricing_terms_version']);
        $this->assertSame($accepted, $audit->old_values['pricing_terms_version']);

        $this->accept('Wording Grill', $view['fingerprint'])->assertOk();
        $this->termsView('Wording Grill')->assertJsonPath('data.required', false);
        $this->approve($b)->assertOk();
    }
}

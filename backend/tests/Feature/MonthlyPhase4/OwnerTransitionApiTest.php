<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Models\Business;
use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** /api/v1/billing/subscription/model-transition: the owner asks to leave monthly at the end of the paid period (same service and checks as the SuperAdmin path). */
class OwnerTransitionApiTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private function terms(): string
    {
        return app(\App\Domain\CommercialBilling\Onboarding\PublicPaygOffer::class)->fingerprint();
    }

    private const URL = '/api/v1/billing/subscription/model-transition';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function as(User $user, Business $business)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    public function test_consent_is_bound_to_the_payg_terms_shown(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');
        $this->assertSame($this->terms(), $this->as($owner, $b)->getJson(self::URL)->json('data.payg_terms_version'));
        $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'idempotency_key' => 't-1'])->assertStatus(422);
        $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => 'stale', 'idempotency_key' => 't-2'])->assertStatus(409)->assertJsonPath('error.code', 'PAYG_TERMS_CHANGED');
        $this->assertSame(0, \App\Models\BusinessCommercialModelTransition::query()->where('business_id', $b->id)->count());
    }

    public function test_the_owner_schedules_and_withdraws_and_nothing_is_switched_early(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $owner = $this->member($b, 'owner');

        $show = $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.readiness.eligible', true)->assertJsonPath('data.pending', null);
        $this->assertNotNull($show->json('data.effective_at'));

        $this->as($owner, $b)->postJson(self::URL, ['idempotency_key' => 'o-1'])->assertStatus(422);           // consent is required
        $created = $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'o-1'])->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.to_model', 'payg')->assertJsonMissingPath('data.scheduled_by_id');
        $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'o-1'])->assertOk()->assertJsonPath('meta.replayed', true);
        $this->assertSame(1, Transition::query()->count());
        $this->assertSame('monthly_subscription', app(\App\Domain\CommercialBilling\BillingModeService::class)->modelOrNull((string) $b->id));
        $this->assertSame('Requested by the restaurant owner', Transition::query()->first()->reason);

        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.pending.id', $created->json('data.id'));
        $this->as($owner, $b)->deleteJson(self::URL.'/'.$created->json('data.id'))->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_only_the_owner_mutates_and_the_switch_off_and_readiness_are_respected(): void
    {
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $manager = $this->member($b, 'manager');
        $operator = $this->member($b, 'operator');
        $this->as($manager, $b)->getJson(self::URL)->assertOk();
        $this->as($manager, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'm-1'])->assertForbidden();
        $this->as($operator, $b)->getJson(self::URL)->assertForbidden();
        $this->assertSame(0, Transition::query()->count());

        $owner = $this->member($b, 'owner');
        $this->enable(false, true);
        $this->as($owner, $b)->getJson(self::URL)->assertOk()->assertJsonPath('data.enabled', false);
        $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'd-1'])->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITIONS_DISABLED');
        $this->enable();
        $this->makeOrder($b, ['status' => 'new']);                                                                 // advisory only when scheduled: checked again at the effective time
        $this->as($owner, $b)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'r-1'])->assertCreated();
        $this->assertSame(1, Transition::query()->count());
    }

    public function test_anonymous_requests_are_refused(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, ['consent' => true])->assertUnauthorized();
    }

    public function test_a_restaurant_never_touches_another_restaurants_transition_and_a_payg_restaurant_is_not_offered_it(): void
    {
        [$a] = $this->monthlyWithPeriod($this->t0->addDays(10));
        [$b] = $this->monthlyWithPeriod($this->t0->addDays(10));
        $ownerA = $this->member($a, 'owner');
        $ownerB = $this->member($b, 'owner');
        $id = $this->as($ownerA, $a)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'a-1'])->assertCreated()->json('data.id');

        $this->as($ownerB, $b)->deleteJson(self::URL.'/'.$id)->assertNotFound()->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_NOT_FOUND');
        $this->as($ownerB, $a)->postJson(self::URL, ['consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'x'])->assertForbidden();   // not a member of A
        $this->assertSame('scheduled', Transition::query()->findOrFail($id)->status);

        $payg = $this->paygBusiness();
        $paygOwner = $this->member($payg, 'owner');
        // No published plan is offered here, so a PAYG restaurant is not offered the switch to monthly; PAYG -> PAYG has no subscription to schedule.
        $this->as($paygOwner, $payg)->getJson(self::URL)->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.to_model', 'monthly_subscription')->assertJsonPath('data.plans', []);
        $this->as($paygOwner, $payg)->postJson(self::URL, ['to_model' => 'payg', 'consent' => true, 'payg_terms_version' => $this->terms(), 'idempotency_key' => 'p-1'])->assertStatus(404)->assertJsonPath('error.code', 'SUBSCRIPTION_NOT_FOUND');
    }
}

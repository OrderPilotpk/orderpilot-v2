<?php

namespace Tests\Feature\MonthlyPhase4;

use App\Models\BusinessCommercialModelTransition as Transition;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** /api/v1/superadmin/billing-model/*: authorisation, validation, envelopes, idempotency and the recovery endpoints. */
class TransitionApiTest extends TestCase
{
    use RefreshDatabase, TransitionFixtures;

    private const BASE = '/api/v1/superadmin/billing-model';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze();
        $this->enable();
        $this->admin = $this->admin();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_only_a_superadmin_with_two_factor_reaches_every_endpoint(): void
    {
        $business = $this->paygBusiness();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $id = $business->id;
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $calls = [
            ['GET', "/businesses/{$id}/readiness?to=monthly_subscription"], ['GET', "/businesses/{$id}/history"], ['GET', '/transitions'],
            ['POST', "/businesses/{$id}/switch"], ['POST', "/businesses/{$id}/transitions"],
            ['POST', "/transitions/{$uuid}/cancel"], ['POST', "/transitions/{$uuid}/reschedule"], ['POST', "/transitions/{$uuid}/retry"],
        ];
        foreach ($calls as [$method, $path]) {
            $this->json($method, self::BASE.$path)->assertUnauthorized();
        }
        foreach ($calls as [$method, $path]) {
            $this->actingAs($owner)->withHeader('X-Business-Id', $id)->json($method, self::BASE.$path, ['reason' => 'trying it myself'])->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN_SUPERADMIN');
        }
        config(['security.superadmin.two_factor_required' => true]);
        foreach ($calls as [$method, $path]) {
            $this->actingAs($this->admin)->json($method, self::BASE.$path)->assertForbidden()->assertJsonPath('error.code', 'TWO_FACTOR_SETUP_REQUIRED');
        }
        $this->assertSame(0, Transition::query()->count());
    }

    public function test_readiness_lists_every_blocker_and_reads_work_with_the_control_off(): void
    {
        $this->enable(false, false);
        $business = $this->paygBusiness();
        $this->makeOrder($business, ['status' => 'preparing']);
        $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$business->id}/readiness?to=monthly_subscription")->assertOk()
            ->assertJsonPath('data.eligible', false)->assertJsonPath('data.blockers.0.code', 'IN_PROGRESS_ORDERS')->assertJsonPath('data.transitions_enabled', false);
        $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$business->id}/readiness")->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->actingAs($this->admin)->getJson(self::BASE.'/businesses/'.\Illuminate\Support\Str::uuid().'/readiness?to=payg')->assertNotFound();
    }

    public function test_switch_validation_control_idempotency_and_blocker_envelope(): void
    {
        $business = $this->paygBusiness();
        $version = $this->publishedVersion();
        $url = self::BASE."/businesses/{$business->id}/switch";
        $body = ['to' => 'monthly_subscription', 'reason' => 'Owner asked for monthly', 'plan_version_id' => $version->id, 'idempotency_key' => 'api-1'];

        $this->actingAs($this->admin)->postJson($url, [])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->actingAs($this->admin)->postJson($url, ['to' => 'legacy_weekly', 'reason' => 'nope nope'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($url, ['to' => 'monthly_subscription', 'reason' => 'abc'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($url, ['to' => 'monthly_subscription', 'reason' => 'Plan required here'], ['Idempotency-Key' => 'h-1'])->assertStatus(422)->assertJsonPath('error.code', 'PLAN_VERSION_REQUIRED');

        $this->enable(false, true);
        $this->actingAs($this->admin)->postJson($url, $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITIONS_DISABLED');
        $this->enable();
        $this->makeOrder($business, ['status' => 'new']);
        $this->actingAs($this->admin)->postJson($url, $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_NOT_READY')->assertJsonPath('error.details.blockers.0.code', 'IN_PROGRESS_ORDERS');
        \Illuminate\Support\Facades\DB::table('restaurant_orders')->update(['status' => 'cancelled']);

        $created = $this->actingAs($this->admin)->postJson($url, $body)->assertCreated()->assertJsonPath('data.status', 'executed')->assertJsonPath('data.to_model', 'monthly_subscription')->assertJsonPath('meta.replayed', false);
        $this->actingAs($this->admin)->postJson($url, $body)->assertOk()->assertJsonPath('meta.replayed', true)->assertJsonPath('data.id', $created->json('data.id'));
        $this->actingAs($this->admin)->postJson($url, ['to' => 'payg', 'reason' => 'Different request', 'idempotency_key' => 'api-1', 'pricing_choice' => 'payg_terms'])->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, Transition::query()->count());
    }

    public function test_schedule_history_list_and_the_recovery_endpoints(): void
    {
        [$b, $sub] = $this->monthlyWithPeriod($this->t0->addDays(1));
        $schedule = $this->actingAs($this->admin)->postJson(self::BASE."/businesses/{$b->id}/transitions", ['reason' => 'Leaving at period end', 'pricing_choice' => 'payg_terms', 'idempotency_key' => 'sch-1'])
            ->assertCreated()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.kind', 'scheduled');
        $id = $schedule->json('data.id');
        $this->actingAs($this->admin)->postJson(self::BASE."/businesses/{$b->id}/transitions", ['pricing_choice' => 'payg_terms'])->assertStatus(422);

        $history = $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$b->id}/history")->assertOk()
            ->assertJsonPath('data.current_model', 'monthly_subscription')->assertJsonPath('data.pending.id', $id)->assertJsonPath('data.transitions_enabled', true);
        $this->assertCount(1, $history->json('data.history'));
        $this->assertNotEmpty($history->json('data.plan_versions'));
        $this->assertNotNull($history->json('data.paid_boundary'));
        $this->actingAs($this->admin)->getJson(self::BASE.'/transitions?status=pending')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($this->admin)->getJson(self::BASE.'/transitions?status=executed')->assertOk()->assertJsonPath('meta.total', 0);
        $this->actingAs($this->admin)->getJson(self::BASE."/transitions?business_id={$b->id}")->assertOk()->assertJsonPath('data.0.id', $id);

        // blocked by an order, then recovery through the API
        $this->advanceTo('2027-02-12 09:00:00');
        $order = $this->makeOrder($b, ['status' => 'preparing']);
        $this->artisan('commercial:execute-transitions')->assertSuccessful();
        $lock = (int) Transition::query()->findOrFail($id)->lock_version;
        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/retry", ['lock_version' => $lock])->assertStatus(409)
            ->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_STILL_BLOCKED')->assertJsonPath('error.details.blockers.0.code', 'IN_PROGRESS_ORDERS');
        $pending = $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$b->id}/history")->assertOk()->assertJsonPath('data.pending.status', 'blocked');
        $this->assertTrue($pending->json('data.pending.recovery.subscription_lapsed'));
        $this->assertSame(['retry', 'reschedule', 'cancel', 'switch_now'], array_column($pending->json('data.pending.recovery.actions'), 'action'));

        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/retry", ['lock_version' => 0])->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_VERSION_CONFLICT');
        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/reschedule", ['reason' => 'Try a later boundary', 'idempotency_key' => 'rs-1'])->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_RESCHEDULE_NOT_APPLICABLE');
        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/cancel", [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/cancel", ['reason' => 'Keep the restaurant monthly'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($this->admin)->postJson(self::BASE."/transitions/{$id}/cancel", ['reason' => 'Keep the restaurant monthly'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($this->admin)->postJson(self::BASE.'/transitions/'.\Illuminate\Support\Str::uuid().'/cancel', ['reason' => 'No such transition'])->assertNotFound();
        $this->assertNotNull($order->id);
    }

    public function test_the_api_switch_back_to_payg_and_fallback_work_end_to_end(): void
    {
        [$b] = $this->monthlyWithPeriod();
        $this->actingAs($this->admin)->postJson(self::BASE."/businesses/{$b->id}/switch", ['to' => 'payg', 'reason' => 'Restaurant wants PAYG', 'idempotency_key' => 'p-1'])->assertStatus(422)->assertJsonPath('error.code', 'PRICING_CHOICE_REQUIRED');
        $this->actingAs($this->admin)->postJson(self::BASE."/businesses/{$b->id}/switch", ['to' => 'payg', 'reason' => 'Restaurant wants PAYG', 'idempotency_key' => 'p-2', 'pricing_choice' => 'keep_current'])->assertStatus(422)->assertJsonPath('error.code', 'PRICING_NOTHING_TO_KEEP');
        $this->actingAs($this->admin)->postJson(self::BASE."/businesses/{$b->id}/switch", ['to' => 'payg', 'reason' => 'Restaurant wants PAYG', 'idempotency_key' => 'p-3', 'pricing_choice' => 'payg_terms'])
            ->assertCreated()->assertJsonPath('data.from_model', 'monthly_subscription')->assertJsonPath('data.result.money_movement', 'none');
        $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$b->id}/history")->assertOk()->assertJsonPath('data.current_model', 'payg')->assertJsonPath('data.history.0.previous_model', 'monthly_subscription');
    }
}

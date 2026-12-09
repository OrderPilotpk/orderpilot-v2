<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Domain\CommercialBilling\Subscriptions\Admin\TableBackedPendingTransitionGuard;
use App\Models\BusinessSubscription;
use App\Models\CommercialAuditRecord;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Every control: SuperAdmin only, tenant-bound, gated by servicing, refused while a billing-model transition is pending, PAYG/legacy untouched. */
class ControlGuardsTest extends TestCase
{
    use AdminControlsFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootControls();
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> every mutation as [verb, path, body] for a subscription at lock_version 0 */
    private function mutations(string $versionId): array
    {
        $when = CarbonImmutable::now()->addDays(60)->toIso8601String();

        return [
            ['postJson', '', ['plan_version_id' => $versionId, 'reason' => 'assign it']],
            ['postJson', 'cancel', ['mode' => 'period_end', 'reason' => 'cancel it', 'lock_version' => 1]],
            ['postJson', 'uncancel', ['reason' => 'withdraw it', 'lock_version' => 1]],
            ['postJson', 'complimentary', ['months' => 1, 'reason' => 'give it', 'lock_version' => 1]],
            ['postJson', 'plan-change', ['plan_version_id' => $versionId, 'effective_start' => $when, 'reason' => 'move it', 'lock_version' => 1, 'confirm_price_delta_minor' => 0]],
            ['deleteJson', 'plan-change', ['reason' => 'drop it', 'lock_version' => 1]],
        ];
    }

    public function test_only_a_superadmin_may_use_any_control_and_an_owner_of_the_restaurant_cannot(): void
    {
        $s = $this->coveredSubscription();
        $business = \App\Models\Business::findOrFail($s->business_id);
        $owner = $this->ownerOfBusiness($business);
        $manager = $this->ownerOfBusiness($business, 'manager');
        $before = [CommercialAuditRecord::withoutGlobalScopes()->count(), BusinessSubscription::count(), $s->fresh()->lock_version];

        foreach ($this->mutations($s->plan_version_id) as [$verb, $path, $body]) {
            $this->{$verb}($this->url($business, $path), $body)->assertUnauthorized();
        }
        $this->getJson($this->url($business))->assertUnauthorized();
        foreach ($this->mutations($s->plan_version_id) as [$verb, $path, $body]) {
            foreach ([$owner, $manager] as $user) {
                $this->actingAs($user)->{$verb}($this->url($business, $path), $body, $this->idem('x-'.Str::random(6)))->assertForbidden();
            }
        }
        $this->actingAs($owner)->getJson($this->url($business))->assertForbidden();
        $this->actingAs($owner)->getJson($this->url($business, 'plan-change/preview').'?plan_version_id='.$s->plan_version_id)->assertForbidden();
        $this->assertSame($before, [CommercialAuditRecord::withoutGlobalScopes()->count(), BusinessSubscription::count(), $s->fresh()->lock_version]);
    }

    public function test_every_mutation_is_refused_while_servicing_is_off_and_reads_still_work(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $before = [CommercialAuditRecord::withoutGlobalScopes()->count(), $s->fresh()->lock_version];
        config(['commercial_billing.monthly.servicing_enabled' => false]);

        foreach ($this->mutations($s->plan_version_id) as [$verb, $path, $body]) {
            $this->actingAs($admin)->{$verb}($this->url($s->business_id, $path), $body, $this->idem('k-'.Str::random(6)))
                ->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_SERVICING_DISABLED');
        }
        $this->actingAs($admin)->getJson($this->url($s->business_id))->assertOk()->assertJsonPath('data.servicing_enabled', false);
        $this->actingAs($admin)->getJson($this->url($s->business_id, 'plan-change/preview').'?plan_version_id='.$this->publishedVersion()->id)->assertOk();
        $this->assertSame($before, [CommercialAuditRecord::withoutGlobalScopes()->count(), $s->fresh()->lock_version]);
    }

    public function test_every_mutation_is_refused_while_a_billing_model_transition_is_pending(): void
    {
        $s = $this->coveredSubscription();
        $admin = $this->superAdmin();
        $spare = $this->monthlyBusiness();
        $this->pendingTransitions();
        $before = [CommercialAuditRecord::withoutGlobalScopes()->count(), $s->fresh()->lock_version, BusinessSubscription::count()];

        foreach ($this->mutations($s->plan_version_id) as [$verb, $path, $body]) {
            $target = $path === '' ? $spare : $s->business_id;
            $this->actingAs($admin)->{$verb}($this->url($target, $path), $body, $this->idem('t-'.Str::random(6)))->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_PENDING');
        }
        $this->assertSame($before, [CommercialAuditRecord::withoutGlobalScopes()->count(), $s->fresh()->lock_version, BusinessSubscription::count()]);
        $detail = $this->actingAs($admin)->getJson($this->url($s->business_id))->assertOk()->json('data');
        $this->assertTrue($detail['transition_pending']);
        $this->assertSame(array_fill_keys(array_keys($detail['actions']), false), $detail['actions']);
    }

    public function test_the_default_guard_reads_the_transitions_table_only_when_it_exists(): void
    {
        $guard = app(TableBackedPendingTransitionGuard::class);
        $business = $this->monthlyBusiness();
        $this->assertFalse(Schema::hasTable('business_commercial_model_transitions'));
        $this->assertFalse($guard->hasPending($business->id), 'no table: nothing can be pending');

        Schema::create('business_commercial_model_transitions', function ($table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('status');
        });
        try {
            $this->assertFalse($guard->hasPending($business->id));
            foreach (['executed', 'cancelled', 'superseded'] as $closed) {
                DB::table('business_commercial_model_transitions')->insert(['id' => (string) Str::uuid(), 'business_id' => $business->id, 'status' => $closed]);
            }
            DB::table('business_commercial_model_transitions')->insert(['id' => (string) Str::uuid(), 'business_id' => (string) Str::uuid(), 'status' => 'scheduled']);
            $this->assertFalse($guard->hasPending($business->id), 'closed rows and other restaurants do not count');
            foreach (['scheduled', 'blocked'] as $holding) {
                DB::table('business_commercial_model_transitions')->where('business_id', $business->id)->delete();
                DB::table('business_commercial_model_transitions')->insert(['id' => (string) Str::uuid(), 'business_id' => $business->id, 'status' => $holding]);
                $this->assertTrue($guard->hasPending($business->id), $holding);
            }
            // the real wiring: the endpoint is refused through the container's default guard
            $this->actingAs($this->superAdmin())->postJson($this->url($business), ['plan_version_id' => $this->publishedVersion()->id, 'reason' => 'while blocked'])
                ->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_MODEL_TRANSITION_PENDING');
        } finally {
            Schema::drop('business_commercial_model_transitions');
        }
    }

    public function test_payg_and_legacy_restaurants_have_no_subscription_to_control_and_nothing_changes(): void
    {
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $legacy = $this->makeBusiness();
        $admin = $this->superAdmin();
        $version = $this->publishedVersion();
        $audits = CommercialAuditRecord::withoutGlobalScopes()->count();

        foreach ([$payg, $legacy] as $business) {
            foreach (array_slice($this->mutations($version->id), 1) as [$verb, $path, $body]) {
                $this->actingAs($admin)->{$verb}($this->url($business, $path), $body, $this->idem('p-'.Str::random(6)))->assertStatus(404)->assertJsonPath('error.code', 'SUBSCRIPTION_NOT_FOUND');
            }
        }
        $this->assertSame(0, BusinessSubscription::count());
        $this->assertSame($audits, CommercialAuditRecord::withoutGlobalScopes()->count());
        $this->assertSame(0, DB::table('business_commercial_models')->whereIn('business_id', [$payg->id, $legacy->id])->count());
    }

    public function test_a_command_on_one_restaurant_never_touches_another(): void
    {
        $a = $this->coveredSubscription();
        $b = $this->coveredSubscription();
        $this->actingAs($this->superAdmin())->postJson($this->url($a->business_id, 'cancel'), ['mode' => 'immediate', 'confirm_immediate' => true, 'reason' => 'only this one', 'lock_version' => $a->fresh()->lock_version])->assertOk();
        $this->assertNotNull($a->fresh()->cancelled_at);
        $this->assertNull($b->fresh()->cancelled_at);
        $this->assertSame('current', $b->fresh()->current_guard);
        // the same Idempotency-Key on another restaurant is a different request, not a replay
        $this->actingAs($this->superAdmin())->postJson($this->url($b->business_id, 'complimentary'), ['months' => 1, 'reason' => 'ok then', 'lock_version' => $b->fresh()->lock_version], $this->idem('shared-key'))->assertCreated();
        $this->actingAs($this->superAdmin())->postJson($this->url($a->business_id, 'complimentary'), ['months' => 1, 'reason' => 'ok then', 'lock_version' => $a->fresh()->lock_version], $this->idem('shared-key'))->assertStatus(409);
        $this->assertSame(2, \App\Models\SubscriptionPeriod::where('subscription_id', $b->id)->count());
    }

    public function test_the_idempotency_key_is_validated(): void
    {
        $s = $this->coveredSubscription();
        $this->actingAs($this->superAdmin())->postJson($this->url($s->business_id, 'complimentary'), ['months' => 1, 'reason' => 'bad key', 'lock_version' => $s->lock_version], $this->idem('has spaces and $ign'))
            ->assertStatus(422)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_INVALID');
    }
}

<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Models\BusinessMember;
use App\Models\RestaurantOrder;
use App\Models\RestaurantTableSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePlanEntitlementSource;
use Tests\TestCase;

/**
 * Spec §7.3 settlement safety: orders accepted while web_ordering / table_ordering were in the plan can still be confirmed, prepared,
 * completed, cancelled and settled after the plan drops every channel feature. Nothing on those paths consults a plan.
 */
class SettlementSafetyTest extends TestCase
{
    use EnforcementFixtures, RefreshDatabase;

    public function test_accepted_web_and_table_orders_are_fully_serviceable_after_the_plan_loses_every_ordering_feature(): void
    {
        $b = $this->restaurant('monthly', ['web_ordering', 'table_ordering', 'order_placement']);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $web = $this->webOrder($b)->assertStatus(201)->json('data.id');
        $webToCancel = $this->webOrder($b)->assertStatus(201)->json('data.id');
        $table = $this->qrOrder($b)->assertStatus(201)->json('data.id');

        FakePlanEntitlementSource::bind([]);   // nothing optional is included any more
        foreach (['web_ordering', 'table_ordering', 'order_placement'] as $feature) {
            $this->assertFalse($b->fresh()->hasFeature($feature), $feature);
        }

        $api = $this->actingAs($owner)->withHeader('X-Business-Id', $b->id);

        // Kitchen flow and completion of the web order.
        foreach (['confirm', 'start-preparing', 'mark-ready'] as $step) {
            $api->postJson("/api/v1/restaurant/orders/{$web}/{$step}")->assertSuccessful();
        }
        $api->postJson("/api/v1/restaurant/orders/{$web}/complete")->assertSuccessful();
        $this->assertSame('completed', RestaurantOrder::findOrFail($web)->status);

        // Cancellation.
        $api->postJson("/api/v1/restaurant/orders/{$webToCancel}/cancel", ['reason' => 'test'])->assertSuccessful();
        $this->assertSame('cancelled', RestaurantOrder::findOrFail($webToCancel)->status);

        // Table bill and settlement of the table order.
        $session = RestaurantTableSession::firstOrFail();
        foreach (['confirm', 'start-preparing', 'mark-ready'] as $step) {
            $api->postJson("/api/v1/restaurant/orders/{$table}/{$step}")->assertSuccessful();
        }
        $api->getJson("/api/v1/restaurant/table-sessions/{$session->id}/bill")->assertOk();
        $api->postJson("/api/v1/restaurant/table-sessions/{$session->id}/settle-and-close")->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('completed', RestaurantOrder::findOrFail($table)->status);
    }
}

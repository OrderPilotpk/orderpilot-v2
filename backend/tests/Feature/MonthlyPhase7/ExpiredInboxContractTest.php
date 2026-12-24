<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase3\Entitlements\EntitlementFixtures;
use Tests\TestCase;

/**
 * Contract MA-3 (BILLING_POLICY_CONTRACT_V1): after expiry the human inbox stays available (read, reply, take over); AI automation and
 * every new order stop. A plan that never included WhatsApp has no inbox to keep. Phase 7 made the connection and inbox plan choices; this
 * proves that did not take the manual inbox away from an expired WhatsApp-enabled subscription.
 */
class ExpiredInboxContractTest extends TestCase
{
    use EntitlementFixtures, RefreshDatabase;

    private function ownerCall($business, string $method, string $uri, array $body = [])
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $u->id, 'role' => 'owner', 'is_active' => true]);

        return $this->actingAs($u)->withHeaders(['X-Business-Id' => $business->id])->json($method, '/api/v1/'.$uri, $body);
    }

    public function test_an_expired_whatsapp_subscription_keeps_the_manual_inbox_and_loses_ai_and_new_orders(): void
    {
        $b = $this->subscribed('expired', ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'public_storefront', 'web_ordering']);
        $resolver = app(\App\Domain\CommercialBilling\Entitlements\EntitlementResolver::class);

        $this->assertTrue($resolver->allows($b, 'whatsapp_gateway') && $resolver->allows($b, 'meta_cloud_api'), 'the human inbox and connection stay');
        foreach (['ai_bot', 'order_placement', 'web_ordering'] as $stopped) {
            $this->assertSame('SUBSCRIPTION_INACTIVE', $resolver->resolve($b, $stopped)->reasonCode, $stopped);
        }

        $this->ownerCall($b, 'GET', 'conversations')->assertOk();
        $missing = (string) Str::uuid();
        foreach (['takeover', 'return-to-ai', 'resume-ai', 'pause-ai'] as $action) {
            $r = $this->ownerCall($b, 'POST', "conversations/$missing/$action");
            $this->assertNotSame('FEATURE_NOT_ENTITLED', $r->json('error.code'), "$action must not be refused by the plan (it only finds no such chat)");
            $this->assertSame(404, $r->status(), $action);
        }
        $reply = $this->ownerCall($b, 'POST', "conversations/$missing/messages", ['body' => 'hello']);
        $this->assertNotSame('FEATURE_NOT_ENTITLED', $reply->json('error.code'), 'a manual reply is not refused by the plan');

        $this->webOrder($b)->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');   // new orders stay stopped
        $this->assertFalse($b->fresh()->hasFeature('ai_bot'));
    }

    public function test_a_suspended_account_and_a_whatsapp_free_plan_get_no_inbox_after_expiry(): void
    {
        $free = $this->subscribed('expired', ['public_storefront', 'web_ordering']);
        $this->assertFalse(app(\App\Domain\CommercialBilling\Entitlements\EntitlementResolver::class)->allows($free, 'whatsapp_gateway'));
        $this->ownerCall($free, 'POST', 'conversations/'.Str::uuid().'/takeover')->assertStatus(403)->assertJsonPath('error.details.cause', 'subscription_inactive');   // expiry is reported first

        $with = $this->subscribed('expired', ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot']);
        $with->forceFill(['is_active' => false])->save();
        $this->ownerCall($with->fresh(), 'POST', 'conversations/'.Str::uuid().'/takeover')->assertStatus(403);   // suspension always wins
    }
}

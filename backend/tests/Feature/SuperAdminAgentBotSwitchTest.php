<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The SuperAdmin chooses, per restaurant, whether the new WhatsApp assistant answers it. */
class SuperAdminAgentBotSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create(['name' => 'Turkish Pizza', 'slug' => 'turkish-pizza', 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => true,
            'metadata' => ['feature_overrides' => ['ai_bot' => ['enabled' => true]]]]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    private function agentBot(): array
    {
        return $this->actingAs($this->admin)->getJson("/api/v1/superadmin/businesses/{$this->business->id}")->assertOk()->json('data.agent_bot');
    }

    private function setSwitch(?bool $value): void
    {
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$this->business->id}/features", [
            'feature_key' => 'ai_kernel',
            'admin_override' => $value,
            'reason' => 'test',
        ])->assertOk();
    }

    public function test_in_opt_in_mode_only_a_restaurant_switched_on_uses_the_new_assistant(): void
    {
        config(['agent.kernel.enabled' => true, 'agent.rollout.mode' => 'opt_in']);

        $this->assertFalse($this->agentBot()['uses_new_assistant']);
        $this->assertNull($this->agentBot()['override']);

        $this->setSwitch(true);
        $this->assertTrue($this->agentBot()['uses_new_assistant']);
        $this->assertTrue($this->agentBot()['override']);

        $this->setSwitch(null);
        $this->assertFalse($this->agentBot()['uses_new_assistant']);
    }

    public function test_in_all_mode_everyone_uses_it_unless_switched_off(): void
    {
        config(['agent.kernel.enabled' => true, 'agent.rollout.mode' => 'all']);

        $this->assertTrue($this->agentBot()['uses_new_assistant']);

        $this->setSwitch(false);
        $bot = $this->agentBot();
        $this->assertFalse($bot['uses_new_assistant']);
        $this->assertFalse($bot['override']);
        $this->assertSame('all', $bot['platform_mode']);
    }

    public function test_nobody_uses_it_when_the_new_assistant_is_not_available_on_the_server(): void
    {
        config(['agent.kernel.enabled' => false, 'agent.rollout.mode' => 'all']);
        $this->setSwitch(true);

        $bot = $this->agentBot();
        $this->assertFalse($bot['kernel_available']);
        $this->assertFalse($bot['uses_new_assistant']);
    }

    public function test_a_restaurant_owner_cannot_change_the_switch(): void
    {
        $owner = User::factory()->create(['is_superadmin' => false]);

        $this->actingAs($owner)->postJson("/api/v1/superadmin/businesses/{$this->business->id}/features", [
            'feature_key' => 'ai_kernel',
            'admin_override' => true,
        ])->assertForbidden();
    }
}

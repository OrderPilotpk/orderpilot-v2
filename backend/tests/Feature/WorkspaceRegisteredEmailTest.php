<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\BusinessProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's Business Profile shows the email the restaurant registered with (read-only), even though signup never
 * stores a separate business email. The AI assistant's profile must not start sharing that login email.
 */
class WorkspaceRegisteredEmailTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'owner@turkishhub.pk']);
        // Signed up the way real restaurants are: no business email at all.
        $this->business = Business::create(['name' => 'Turkish Hub', 'slug' => 'turkish-hub', 'type' => 'restaurant', 'is_active' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function asUser(User $user)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $this->business->id);
    }

    public function test_a_restaurant_without_a_business_email_shows_the_email_it_registered_with(): void
    {
        $this->asUser($this->owner)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.email', 'owner@turkishhub.pk');
    }

    public function test_a_manager_sees_the_registered_owners_email_not_their_own(): void
    {
        $manager = User::factory()->create(['email' => 'manager@turkishhub.pk']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $this->asUser($manager)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.email', 'owner@turkishhub.pk');
    }

    public function test_an_email_set_for_the_business_wins(): void
    {
        $this->business->forceFill(['metadata' => ['email' => 'hello@turkishhub.pk']])->save();

        $this->asUser($this->owner)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.email', 'hello@turkishhub.pk');
    }

    public function test_the_first_owner_is_the_registered_one_and_inactive_owners_are_ignored(): void
    {
        // The restaurant's own owner joined first (given a clear date, so the order never depends on the clock's second).
        BusinessMember::where('business_id', $this->business->id)->where('user_id', $this->owner->id)->update(['created_at' => now()->subDays(10)]);
        $later = User::factory()->create(['email' => 'second-owner@turkishhub.pk']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $later->id, 'role' => 'owner', 'is_active' => true, 'created_at' => now()->subDay()]);
        $former = User::factory()->create(['email' => 'former@turkishhub.pk']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $former->id, 'role' => 'owner', 'is_active' => false, 'created_at' => now()->subYear()]);

        $this->asUser($later)->getJson('/api/v1/workspace')
            ->assertOk()
            ->assertJsonPath('data.email', 'owner@turkishhub.pk');
    }

    public function test_the_ai_assistants_profile_still_has_no_email_so_the_login_email_is_never_shared_with_customers(): void
    {
        $profile = app(BusinessProfileService::class)->resolve($this->business->fresh());

        $this->assertNull($profile['email']);
    }

    public function test_saving_the_profile_without_an_email_does_not_copy_the_login_email_into_the_business(): void
    {
        $this->asUser($this->owner)->patchJson('/api/v1/workspace', ['phone' => '+923001234567'])->assertOk();

        $metadata = $this->business->fresh()->metadata ?? [];
        $this->assertArrayNotHasKey('email', $metadata);
        $this->assertNull(app(BusinessProfileService::class)->resolve($this->business->fresh())['email']);
    }
}

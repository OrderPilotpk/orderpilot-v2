<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_isolation_prevents_access_to_other_business_data(): void
    {
        // Business A
        $userA = User::factory()->create();
        $businessA = Business::create([
            'name' => 'Business Alpha',
            'slug' => 'business-alpha',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $businessA->id,
            'user_id' => $userA->id,
            'role' => 'owner',
        ]);
        $customerA = Customer::create([
            'business_id' => $businessA->id,
            'name' => 'Customer Alpha',
            'phone' => '+923001111111',
        ]);

        // Business B
        $userB = User::factory()->create();
        $businessB = Business::create([
            'name' => 'Business Beta',
            'slug' => 'business-beta',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $businessB->id,
            'user_id' => $userB->id,
            'role' => 'owner',
        ]);
        $customerB = Customer::create([
            'business_id' => $businessB->id,
            'name' => 'Customer Beta',
            'phone' => '+923002222222',
        ]);

        $tokenA = $userA->createToken('test')->plainTextToken;

        // User A listing customers in Business A
        $responseA = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson('/api/v1/customers');

        $responseA->assertStatus(200);
        $this->assertCount(1, $responseA->json('data'));
        $this->assertEquals('Customer Alpha', $responseA->json('data.0.name'));

        // User A attempting to view Customer B directly from Business B
        $responseLeak = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson("/api/v1/customers/{$customerB->id}");

        $responseLeak->assertStatus(404);

        // User A attempting to access Business B by forging X-Business-Id
        $responseCross = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->withHeader('X-Business-Id', $businessB->id)
            ->getJson('/api/v1/customers');

        $responseCross->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');
    }
}

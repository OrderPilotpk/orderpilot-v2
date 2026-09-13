<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Business $business;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    public function test_can_list_and_search_customers(): void
    {
        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Hamza Ali',
            'phone' => '+923001234567',
        ]);

        Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Zainab Bibi',
            'phone' => '+923007654321',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/customers?search=Hamza');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Hamza Ali');
    }

    public function test_can_create_customer(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/customers', [
                'name' => 'Kamran Akmal',
                'phone' => '+923009988776',
                'email' => 'kamran@example.com',
                'notes' => 'VIP customer',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.name', 'Kamran Akmal')
            ->assertJsonPath('data.phone', '+923009988776');

        $this->assertDatabaseHas('customers', [
            'business_id' => $this->business->id,
            'phone' => '+923009988776',
        ]);
    }

    public function test_can_update_customer_notes(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ali Raza',
            'phone' => '+923001122334',
        ]);

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/customers/{$customer->id}", [
                'notes' => 'Loves extra mayo and mild spice.',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.notes', 'Loves extra mayo and mild spice.');

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'notes' => 'Loves extra mayo and mild spice.',
        ]);
    }
}

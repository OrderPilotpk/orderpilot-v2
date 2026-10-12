<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RestaurantOrderReceiptAccessTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private User $manager;
    private User $operator;
    private RestaurantOrder $orderWithReceipt;
    private RestaurantOrder $orderWithoutReceipt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Receipt Access Restaurant',
            'slug' => 'receipt-access',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);

        $this->owner = User::factory()->create();
        $this->manager = User::factory()->create();
        $this->operator = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->manager->id,
            'role' => 'manager',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->operator->id,
            'role' => 'operator',
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Customer With Receipt',
            'phone' => '+923001234567',
        ]);

        // Create a dummy receipt file on disk
        $storageDir = storage_path('app/private/payment_receipts');
        if (! file_exists($storageDir)) {
            mkdir($storageDir, 0755, true);
        }
        $testFile = $storageDir.'/receipt_test.jpg';
        file_put_contents($testFile, 'dummy-image-binary-content');

        $this->orderWithReceipt = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-RECEIPT-1',
            'status' => 'new',
            'fulfillment_type' => 'delivery',
            'subtotal' => 1500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1500,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'private/payment_receipts/receipt_test.jpg',
            'placed_at' => now(),
        ]);

        $this->orderWithoutReceipt = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'OP-NO-RECEIPT',
            'status' => 'new',
            'fulfillment_type' => 'delivery',
            'subtotal' => 1500,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 1500,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'payment_receipt_path' => null,
            'placed_at' => now(),
        ]);
    }

    public function test_owner_can_access_order_payment_receipt(): void
    {
        $response = $this->actingAs($this->owner)
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/restaurant/orders/{$this->orderWithReceipt->id}/receipt");

        $response->assertOk();
    }

    public function test_manager_can_access_order_payment_receipt(): void
    {
        $response = $this->actingAs($this->manager)
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/restaurant/orders/{$this->orderWithReceipt->id}/receipt");

        $response->assertOk();
    }

    public function test_operator_is_forbidden_from_viewing_payment_receipt(): void
    {
        $response = $this->actingAs($this->operator)
            ->withHeader('X-Business-Id', $this->business->id)
            ->get("/api/v1/restaurant/orders/{$this->orderWithReceipt->id}/receipt");

        $response->assertStatus(403);
    }

    public function test_cross_tenant_receipt_access_is_not_found(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Tenant',
            'slug' => 'other-tenant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);

        $otherOwner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherOwner->id,
            'role' => 'owner',
        ]);

        $response = $this->actingAs($otherOwner)
            ->withHeader('X-Business-Id', $otherBusiness->id)
            ->get("/api/v1/restaurant/orders/{$this->orderWithReceipt->id}/receipt");

        $response->assertNotFound();
    }

    public function test_order_without_receipt_returns_not_found(): void
    {
        $response = $this->actingAs($this->owner)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/orders/{$this->orderWithoutReceipt->id}/receipt");

        $response->assertNotFound()
            ->assertJson([
                'error' => [
                    'code' => 'RECEIPT_NOT_FOUND',
                ],
            ]);
    }
}

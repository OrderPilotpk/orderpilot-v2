<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\PaymentReceiptStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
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

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00s3-receipt-bytes";

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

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

    // ---- Receipts stored on the durable disk (S3 on staging), absent from the API container

    /** Stores bytes only on the faked S3 disk and points a copy of the receipt order at them. */
    private function s3Order(string $bytes, string $extension): RestaurantOrder
    {
        Config::set('filesystems.default', 's3');
        Storage::fake('s3');
        $path = "private/payment_receipts/receipt_{$this->business->id}_s3-only.{$extension}";
        Storage::disk('s3')->put($path, $bytes, ['visibility' => 'private']);
        $this->assertFileDoesNotExist(storage_path('app/'.$path), 'The receipt is not on the local filesystem.');

        $order = $this->orderWithReceipt->replicate();
        $order->order_number = 'OP-RECEIPT-S3-'.$extension;
        $order->payment_receipt_path = $path;
        $order->save();

        return $order;
    }

    private function getReceipt(User $user, RestaurantOrder $order, ?Business $business = null)
    {
        return $this->actingAs($user)
            ->withHeader('X-Business-Id', ($business ?? $this->business)->id)
            ->get("/api/v1/restaurant/orders/{$order->id}/receipt");
    }

    public function test_owner_receives_the_exact_private_s3_image_bytes_inline(): void
    {
        $order = $this->s3Order(self::JPEG, 'jpg');

        $response = $this->getReceipt($this->owner, $order);

        $response->assertOk();
        $this->assertSame(self::JPEG, $response->getContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="receipt-OP-RECEIPT-S3-jpg.jpg"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('payment_receipts', $response->getContent().json_encode($response->headers->all()), 'No storage path or URL is exposed.');
    }

    public function test_manager_can_view_an_s3_receipt_and_operator_cannot(): void
    {
        $order = $this->s3Order(self::JPEG, 'jpg');

        $this->assertSame(self::JPEG, $this->getReceipt($this->manager, $order)->assertOk()->getContent());
        $this->getReceipt($this->operator, $order)->assertStatus(403);
    }

    public function test_an_s3_pdf_receipt_is_returned_as_pdf(): void
    {
        $order = $this->s3Order(self::PDF, 'pdf');

        $response = $this->getReceipt($this->owner, $order)->assertOk();

        $this->assertSame(self::PDF, $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_another_tenant_cannot_read_an_s3_receipt(): void
    {
        $order = $this->s3Order(self::JPEG, 'jpg');
        $other = Business::create(['name' => 'Other S3 Tenant', 'slug' => 'other-s3-tenant', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $otherOwner = User::factory()->create();
        BusinessMember::create(['business_id' => $other->id, 'user_id' => $otherOwner->id, 'role' => 'owner']);

        $this->getReceipt($otherOwner, $order, $other)->assertNotFound();
    }

    public function test_a_receipt_missing_from_both_local_and_s3_is_not_found(): void
    {
        $order = $this->s3Order(self::JPEG, 'jpg');
        Storage::disk('s3')->delete($order->payment_receipt_path);

        $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/orders/{$order->id}/receipt")
            ->assertNotFound()
            ->assertJson(['error' => ['code' => 'RECEIPT_NOT_FOUND']]);
    }

    public function test_a_local_receipt_still_streams_from_the_filesystem(): void
    {
        $response = $this->getReceipt($this->owner, $this->orderWithReceipt)->assertOk();

        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        $this->assertSame(realpath(storage_path('app/private/payment_receipts/receipt_test.jpg')), $response->baseResponse->getFile()->getRealPath());
        // The fixture bytes are not a receipt type at all: they are a download of an opaque file, never rendered inline.
        $this->assertSame('attachment; filename="receipt-OP-RECEIPT-1"', $response->headers->get('Content-Disposition'));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));

        // A real JPEG on the same path is shown inline with its detected type.
        file_put_contents(storage_path('app/private/payment_receipts/receipt_test.jpg'), self::JPEG);
        $jpeg = $this->getReceipt($this->owner, $this->orderWithReceipt)->assertOk();
        $this->assertSame('image/jpeg', $jpeg->headers->get('Content-Type'));
        $this->assertSame('inline; filename="receipt-OP-RECEIPT-1.jpg"', $jpeg->headers->get('Content-Disposition'));
    }
}

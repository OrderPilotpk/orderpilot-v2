<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderStatusEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Online payment methods (JazzCash, EasyPaisa, bank transfer) on the web storefront, end to end. */
class StorefrontWebPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00web-receipt-bytes";

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    private Business $business;

    private MenuItem $item;

    private User $owner;

    /** @var list<string> */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = $this->makeBusiness('Pay Kitchen', 'pay-kitchen');
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Meals', 'sort_order' => 1]);
        $this->item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Platter', 'price' => 1000, 'is_available' => true]);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
    }

    protected function tearDown(): void
    {
        foreach (RestaurantOrder::pluck('payment_receipt_path') as $path) {
            if ($path && is_file(storage_path('app/'.$path))) {
                @unlink(storage_path('app/'.$path));
            }
        }
        parent::tearDown();
    }

    private function makeBusiness(string $name, string $slug, array $paymentSettings = []): Business
    {
        return Business::create([
            'name' => $name, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true,
            'metadata' => [
                'opening_time' => '00:00', 'closing_time' => '00:00', 'delivery_fee' => 100,
                'payment_settings' => array_merge([
                    'cod_enabled' => true,
                    'jazzcash' => ['enabled' => true, 'account_title' => 'Pay Kitchen JC', 'account_number' => '03001112223'],
                    'easypaisa' => ['enabled' => true, 'account_title' => 'Pay Kitchen EP', 'account_number' => '03451112223'],
                    'bank_transfer' => ['enabled' => true, 'bank_name' => 'HBL', 'account_title' => 'Pay Kitchen Ltd', 'account_number' => '1234567', 'iban' => 'PK36HABB0000001234567'],
                    'instructions' => 'Send the exact total and keep the screenshot.',
                    'unknown_future_key' => 'keep-me',
                ], $paymentSettings),
            ],
        ]);
    }

    private function setSettings(array $settings): void
    {
        $meta = $this->business->metadata;
        $meta['payment_settings'] = array_merge($meta['payment_settings'], $settings);
        $this->business->update(['metadata' => $meta]);
    }

    private function place(array $overrides = [], string $slug = 'pay-kitchen', ?Business $business = null)
    {
        $business ??= $this->business;
        $item = MenuItem::where('business_id', $business->id)->first() ?? $this->item;
        $payload = array_merge([
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567',
            'payment_method' => 'jazzcash', 'items' => [['menu_item_id' => $item->id, 'quantity' => 1, 'expected_unit_price' => 1000]],
        ], $overrides);

        return $this->postJson("/api/v1/storefront/{$slug}/web-orders", $payload);
    }

    private function placeOnline(string $method = 'jazzcash', array $extra = []): array
    {
        $response = $this->place(['payment_method' => $method] + $extra)->assertCreated();

        return [$response->json('data.id'), $response->json('data.trackingToken'), $response];
    }

    private function upload(string $orderId, ?string $token, ?UploadedFile $file = null)
    {
        $headers = $token === null ? [] : ['X-Order-Tracking-Token' => $token];
        $files = $file === null ? [] : ['receipt' => $file];

        return $this->post("/api/v1/storefront/orders/{$orderId}/payment-receipt", $files, $headers + ['Accept' => 'application/json']);
    }

    private function jpeg(string $name = 'receipt.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::JPEG);
    }

    private function staff(string $method, string $path, array $payload = [])
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id)->{$method}("/api/v1/restaurant/{$path}", $payload);
    }

    private function track(string $orderId, string $token)
    {
        return $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => $token]);
    }

    // ---------- Owner switch: menu payload ----------

    public function test_menu_offers_every_enabled_method_when_the_switch_is_absent(): void
    {
        $response = $this->getJson('/api/v1/storefront/pay-kitchen/menu')->assertOk();
        $this->assertSame(['cod', 'jazzcash', 'easypaisa', 'bank_transfer'], array_column($response->json('data.restaurant.paymentMethods'), 'code'));
        $response->assertJsonPath('data.restaurant.webOnlinePayments', true)
            ->assertJsonPath('data.restaurant.paymentInstructions', 'Send the exact total and keep the screenshot.')
            ->assertJsonPath('data.restaurant.bankDetails.bankName', 'HBL');
    }

    public function test_menu_offers_every_enabled_method_when_the_switch_is_true(): void
    {
        $this->setSettings(['web_online_payments_enabled' => true]);
        $response = $this->getJson('/api/v1/storefront/pay-kitchen/menu')->assertOk();
        $this->assertCount(4, $response->json('data.restaurant.paymentMethods'));
        $response->assertJsonPath('data.restaurant.webOnlinePayments', true);
    }

    public function test_menu_offers_only_cash_and_hides_account_details_when_the_switch_is_false(): void
    {
        $this->setSettings(['web_online_payments_enabled' => false]);
        $response = $this->getJson('/api/v1/storefront/pay-kitchen/menu')->assertOk();
        $this->assertSame(['cod'], array_column($response->json('data.restaurant.paymentMethods'), 'code'));
        $response->assertJsonPath('data.restaurant.webOnlinePayments', false)
            ->assertJsonPath('data.restaurant.paymentInstructions', null)
            ->assertJsonPath('data.restaurant.bankDetails', null);
        $this->assertStringNotContainsString('03001112223', $response->getContent());
        $this->assertStringNotContainsString('PK36HABB', $response->getContent());
    }

    public function test_menu_with_the_switch_off_still_follows_the_cod_rule(): void
    {
        // Pickup-only restaurant that never enabled cash: delivery off, cod_enabled false -> no method at all.
        $this->business->update(['metadata' => array_merge($this->business->metadata, ['delivery_enabled' => false])]);
        $this->setSettings(['web_online_payments_enabled' => false, 'cod_enabled' => false]);
        $this->assertSame([], $this->getJson('/api/v1/storefront/pay-kitchen/menu')->assertOk()->json('data.restaurant.paymentMethods'));
        $this->setSettings(['cod_enabled' => true]);
        $this->assertSame(['cod'], array_column($this->getJson('/api/v1/storefront/pay-kitchen/menu')->json('data.restaurant.paymentMethods'), 'code'));
    }

    public function test_the_switch_does_not_change_what_the_whatsapp_bot_resolves(): void
    {
        $this->setSettings(['web_online_payments_enabled' => false]);
        $service = app(\App\Services\BusinessPaymentMethodService::class);
        $fresh = $this->business->fresh();
        $this->assertSame(['cod', 'jazzcash', 'easypaisa', 'bank_transfer'], array_column($service->resolve($fresh)['methods'], 'code'));
        $this->assertSame('jazzcash', $service->validateForOrder($fresh, 'jazzcash')['method']);
    }

    public function test_menu_hides_instructions_when_no_online_method_is_configured(): void
    {
        $this->setSettings(['jazzcash' => ['enabled' => false], 'easypaisa' => ['enabled' => false], 'bank_transfer' => ['enabled' => false]]);
        $response = $this->getJson('/api/v1/storefront/pay-kitchen/menu')->assertOk();
        $this->assertSame(['cod'], array_column($response->json('data.restaurant.paymentMethods'), 'code'));
        $response->assertJsonPath('data.restaurant.paymentInstructions', null);
    }

    // ---------- Owner switch: dashboard settings ----------

    public function test_dashboard_saves_and_reads_the_switch_and_keeps_unknown_keys(): void
    {
        $headers = ['X-Business-Id' => $this->business->id];
        $this->actingAs($this->owner)->withHeaders($headers)->getJson('/api/v1/workspace')
            ->assertOk()->assertJsonPath('data.payment_settings.web_online_payments_enabled', true);

        $this->actingAs($this->owner)->withHeaders($headers)->patchJson('/api/v1/workspace', ['payment_settings' => ['web_online_payments_enabled' => false]])
            ->assertOk()->assertJsonPath('data.payment_settings.web_online_payments_enabled', false)
            ->assertJsonPath('data.payment_settings.jazzcash.account_number', '03001112223');
        $stored = $this->business->fresh()->metadata['payment_settings'];
        $this->assertFalse($stored['web_online_payments_enabled']);
        $this->assertSame('keep-me', $stored['unknown_future_key']);

        $this->actingAs($this->owner)->withHeaders($headers)->patchJson('/api/v1/workspace', ['payment_settings' => ['cod_enabled' => true]])->assertOk();
        $this->assertFalse($this->business->fresh()->metadata['payment_settings']['web_online_payments_enabled'], 'an unrelated payment save must not flip the switch');

        $this->actingAs($this->owner)->withHeaders($headers)->patchJson('/api/v1/workspace', ['payment_settings' => ['web_online_payments_enabled' => 'maybe']])->assertStatus(422);
        $this->actingAs($this->owner)->withHeaders($headers)->patchJson('/api/v1/workspace', ['payment_settings' => ['web_online_payments_enabled' => true]])
            ->assertOk()->assertJsonPath('data.payment_settings.web_online_payments_enabled', true);
    }

    // ---------- placeWebOrder ----------

    /** @dataProvider onlineMethods */
    public function test_each_online_method_creates_an_awaiting_receipt_order(string $method): void
    {
        foreach (['pickup', 'delivery'] as $fulfillment) {
            $response = $this->place(['payment_method' => $method, 'fulfillment_type' => $fulfillment, 'delivery_address' => 'Somewhere 12'])->assertCreated();
            $response->assertJsonPath('data.paymentMethod', $method)->assertJsonPath('data.paymentStatus', 'awaiting_receipt')->assertJsonPath('data.status', 'new');
            $this->assertNotNull($response->json('data.paymentInstructions.methodName'));
            $order = RestaurantOrder::findOrFail($response->json('data.id'));
            $this->assertSame('awaiting_receipt', $order->payment_status);
            $this->assertSame('web', $order->source);
            $this->assertNull($order->payment_receipt_path);
        }
    }

    public static function onlineMethods(): array
    {
        return ['jazzcash' => ['jazzcash'], 'easypaisa' => ['easypaisa'], 'bank_transfer' => ['bank_transfer']];
    }

    public function test_cash_orders_are_unchanged(): void
    {
        $this->place(['payment_method' => 'cod'])->assertCreated()->assertJsonPath('data.paymentStatus', 'pending')->assertJsonPath('data.paymentInstructions', null);
    }

    public function test_an_online_method_is_refused_when_the_switch_is_off_but_cash_still_works(): void
    {
        $this->setSettings(['web_online_payments_enabled' => false]);
        $this->place(['payment_method' => 'jazzcash'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->place(['payment_method' => 'bank_transfer'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->place(['payment_method' => 'cod'])->assertCreated();
        $this->assertSame(1, RestaurantOrder::where('business_id', $this->business->id)->count());
    }

    public function test_a_disabled_or_unconfigured_method_is_refused(): void
    {
        $this->setSettings(['easypaisa' => ['enabled' => false, 'account_title' => 'x', 'account_number' => '1']]);
        $this->place(['payment_method' => 'easypaisa'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->setSettings(['jazzcash' => ['enabled' => true, 'account_title' => '', 'account_number' => '']]);
        $this->place(['payment_method' => 'jazzcash'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->setSettings(['bank_transfer' => ['enabled' => true, 'bank_name' => '', 'account_number' => '', 'iban' => '']]);
        $this->place(['payment_method' => 'bank_transfer'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->place(['payment_method' => 'bitcoin'])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_INVALID');
        $this->assertSame(0, RestaurantOrder::count());
    }

    public function test_dine_in_stays_cash_only(): void
    {
        $this->place(['fulfillment_type' => 'dine_in', 'payment_method' => 'cod'])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertSame(0, RestaurantOrder::count());
    }

    public function test_idempotency_closed_store_and_paused_checks_still_apply_to_online_orders(): void
    {
        $first = $this->place(['payment_method' => 'jazzcash', 'idempotency_key' => 'k1'])->assertCreated();
        $this->place(['payment_method' => 'jazzcash', 'idempotency_key' => 'k1'])->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, RestaurantOrder::count());

        $meta = $this->business->metadata;
        $meta['opening_time'] = '03:00';
        $meta['closing_time'] = '03:01';
        $this->business->update(['metadata' => $meta]);
        $this->place(['payment_method' => 'jazzcash', 'idempotency_key' => 'k2'])->assertStatus(422)->assertJsonPath('error.code', 'RESTAURANT_CLOSED');
    }

    // ---------- Status payload ----------

    public function test_status_exposes_payment_fields_and_instructions_until_verified(): void
    {
        [$id, $token] = $this->placeOnline('bank_transfer');
        $payload = $this->track($id, $token)->assertOk()
            ->assertJsonPath('data.paymentMethod', 'bank_transfer')
            ->assertJsonPath('data.paymentStatus', 'awaiting_receipt')
            ->assertJsonPath('data.paymentRejectionReason', null)
            ->assertJsonPath('data.paymentInstructions', [
                'methodName' => 'Bank Transfer', 'accountTitle' => 'Pay Kitchen Ltd', 'accountNumber' => '1234567',
                'bankName' => 'HBL', 'iban' => 'PK36HABB0000001234567', 'instructions' => 'Send the exact total and keep the screenshot.',
            ])->json('data');
        $this->assertArrayNotHasKey('metadata', $payload);
        $this->assertStringNotContainsString('keep-me', json_encode($payload));
        $this->assertStringNotContainsString('03001112223', json_encode($payload));

        [$jid, $jtoken] = $this->placeOnline('jazzcash');
        $this->assertSame(
            ['methodName' => 'JazzCash', 'accountTitle' => 'Pay Kitchen JC', 'accountNumber' => '03001112223', 'instructions' => 'Send the exact total and keep the screenshot.'],
            $this->track($jid, $jtoken)->json('data.paymentInstructions'),
        );

        $cash = $this->place(['payment_method' => 'cod'])->assertCreated();
        $this->track($cash->json('data.id'), $cash->json('data.trackingToken'))->assertOk()->assertJsonPath('data.paymentInstructions', null)->assertJsonPath('data.paymentMethod', 'cod');
    }

    // ---------- Upload endpoint ----------

    public function test_receipt_endpoint_is_public_and_throttled(): void
    {
        $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/storefront/orders/'.\Illuminate\Support\Str::uuid().'/payment-receipt', 'POST'));
        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:payment-receipt', $middleware);
        $this->assertContains('throttle:payment-receipt-ip', $middleware);
        $this->assertNotContains('auth:sanctum', $middleware);
    }

    public function test_one_address_has_a_higher_ceiling_across_many_orders(): void
    {
        $server = ['REMOTE_ADDR' => '198.51.100.30'];
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables($server)->post('/api/v1/storefront/orders/'.\Illuminate\Support\Str::uuid().'/payment-receipt', [], ['Accept' => 'application/json'])
                ->assertStatus(404);
        }
        $this->withServerVariables($server)->post('/api/v1/storefront/orders/'.\Illuminate\Support\Str::uuid().'/payment-receipt', [], ['Accept' => 'application/json'])
            ->assertStatus(429);
    }

    public function test_two_orders_on_one_address_each_get_their_own_ten_uploads_and_the_eleventh_on_one_order_is_refused(): void
    {
        [$idA, $tokenA] = $this->placeOnline('jazzcash');
        [$idB, $tokenB] = $this->placeOnline('jazzcash');
        $server = ['REMOTE_ADDR' => '198.51.100.20'];

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables($server)->post("/api/v1/storefront/orders/{$idA}/payment-receipt", [], ['X-Order-Tracking-Token' => $tokenA, 'Accept' => 'application/json'])
                ->assertStatus(422); // no file: refused by validation, but it counts
        }
        $this->withServerVariables($server)->post("/api/v1/storefront/orders/{$idA}/payment-receipt", [], ['X-Order-Tracking-Token' => $tokenA, 'Accept' => 'application/json'])
            ->assertStatus(429);
        // The second customer on the same address is not blocked.
        $this->withServerVariables($server)->post("/api/v1/storefront/orders/{$idB}/payment-receipt", [], ['X-Order-Tracking-Token' => $tokenB, 'Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_full_flow_upload_verify_then_the_order_can_advance(): void
    {
        [$id, $token] = $this->placeOnline('jazzcash');

        // Not advanceable and not alerted before verification.
        $this->staff('patchJson', "orders/{$id}/status", ['status' => 'confirmed'])->assertStatus(422);
        $this->assertSame('new', RestaurantOrder::find($id)->status);

        $response = $this->upload($id, $token, $this->jpeg())->assertOk();
        $this->assertSame(['success' => true, 'data' => ['paymentStatus' => 'verification_pending']], $response->json());
        $order = RestaurantOrder::find($id);
        $this->assertSame('verification_pending', $order->payment_status);
        $this->assertStringStartsWith('private/payment_receipts/receipt_'.$this->business->id.'_web_'.$id.'_', $order->payment_receipt_path);
        $this->assertFileExists(storage_path('app/'.$order->payment_receipt_path));
        $this->assertTrue(RestaurantOrderStatusEvent::where('order_id', $id)->where('action', 'receipt_submitted')->exists());
        $this->track($id, $token)->assertJsonPath('data.paymentStatus', 'verification_pending');

        // The dashboard orders API shows it as a web order with the receipt reference.
        $row = $this->staff('getJson', "orders/{$id}")->assertOk()->json('data');
        $this->assertSame('web', $row['source']);
        $this->assertSame('jazzcash', $row['paymentMethod']);
        $this->assertSame('verification_pending', $row['paymentStatus']);
        $this->assertArrayNotHasKey('paymentReceiptPath', $row, 'the internal storage path is not exposed');
        $this->assertTrue($row['hasPaymentReceipt']);
        $this->assertSame('image', $row['paymentReceiptKind']);
        $this->assertSame("/api/v1/restaurant/orders/{$id}/receipt", $row['paymentReceiptUrl']);

        // Staff can see and serve the receipt, and still cannot advance it.
        $this->staff('get', "orders/{$id}/receipt")->assertOk();
        $this->staff('patchJson', "orders/{$id}/status", ['status' => 'confirmed'])->assertStatus(422);

        $this->staff('postJson', "orders/{$id}/verify-payment")->assertOk();
        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('confirmed', $order->status);
        $this->track($id, $token)->assertOk()->assertJsonPath('data.paymentStatus', 'paid')->assertJsonPath('data.paymentInstructions', null);
        $this->staff('postJson', "orders/{$id}/start-preparing")->assertOk();
        $this->assertSame('preparing', $order->fresh()->status);

        $this->upload($id, $token, $this->jpeg())->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_ALREADY_VERIFIED');
    }

    public function test_reject_then_reupload_then_verify(): void
    {
        [$id, $token] = $this->placeOnline('easypaisa');
        $this->upload($id, $token, $this->jpeg())->assertOk();
        $firstPath = RestaurantOrder::find($id)->payment_receipt_path;

        $this->staff('postJson', "orders/{$id}/reject-payment", ['rejection_reason' => 'Amount does not match'])->assertOk();
        $this->track($id, $token)->assertOk()
            ->assertJsonPath('data.paymentStatus', 'rejected')
            ->assertJsonPath('data.paymentRejectionReason', 'Amount does not match')
            ->assertJsonPath('data.paymentInstructions.methodName', 'EasyPaisa');

        $this->upload($id, $token, UploadedFile::fake()->createWithContent('second.pdf', self::PDF))->assertOk()->assertJsonPath('data.paymentStatus', 'verification_pending');
        $order = RestaurantOrder::find($id);
        $this->assertNotSame($firstPath, $order->payment_receipt_path);
        $this->assertStringEndsWith('.pdf', $order->payment_receipt_path);
        $this->assertNull($order->payment_rejection_reason);
        $this->track($id, $token)->assertJsonPath('data.paymentRejectionReason', null);

        $this->staff('postJson', "orders/{$id}/verify-payment")->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_a_second_upload_while_under_review_is_refused_and_keeps_the_first_receipt(): void
    {
        [$id, $token] = $this->placeOnline();
        $this->upload($id, $token, $this->jpeg())->assertOk();
        $path = RestaurantOrder::find($id)->payment_receipt_path;
        $this->upload($id, $token, $this->jpeg('again.jpg'))->assertStatus(422)->assertJsonPath('error.code', 'RECEIPT_ALREADY_SUBMITTED');
        $this->assertSame($path, RestaurantOrder::find($id)->payment_receipt_path);
    }

    public function test_cash_orders_do_not_take_receipts(): void
    {
        $created = $this->place(['payment_method' => 'cod'])->assertCreated();
        $this->upload($created->json('data.id'), $created->json('data.trackingToken'), $this->jpeg())
            ->assertStatus(422)->assertJsonPath('error.code', 'RECEIPT_NOT_REQUIRED');
    }

    public function test_a_cancelled_order_cannot_receive_a_receipt_and_cancel_leaves_no_paid_state(): void
    {
        [$id, $token] = $this->placeOnline();
        $this->staff('postJson', "orders/{$id}/cancel", ['reason' => 'Out of stock'])->assertOk();
        $this->upload($id, $token, $this->jpeg())->assertStatus(422)->assertJsonPath('error.code', 'ORDER_NOT_ACTIVE');
        $this->assertNull(RestaurantOrder::find($id)->payment_receipt_path);
        $this->track($id, $token)->assertJsonPath('data.paymentInstructions', null);
    }

    public function test_a_rejected_then_cancelled_order_is_never_billed_or_paid(): void
    {
        [$id, $token] = $this->placeOnline();
        $this->upload($id, $token, $this->jpeg())->assertOk();
        $this->staff('postJson', "orders/{$id}/reject-payment", ['rejection_reason' => 'Fake'])->assertOk();
        $this->staff('postJson', "orders/{$id}/cancel", ['reason' => 'Payment failed'])->assertOk();
        $order = RestaurantOrder::find($id);
        $this->assertSame('cancelled', $order->status);
        $this->assertNotSame('paid', $order->payment_status);
        $this->assertNull($order->completed_at);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('order_billing_entries')->where('restaurant_order_id', $id)->count());
    }

    public function test_the_tracking_token_is_required_and_a_wrong_one_does_not_reveal_the_order(): void
    {
        [$id, $token, $created] = $this->placeOnline();
        $other = $this->placeOnline()[1];

        $this->upload($id, null, $this->jpeg())->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->upload($id, 'wrong', $this->jpeg())->assertNotFound();
        $this->upload($id, $other, $this->jpeg())->assertNotFound();
        $this->upload((string) \Illuminate\Support\Str::uuid(), $token, $this->jpeg())->assertNotFound();
        $this->upload('not-a-uuid', $token, $this->jpeg())->assertNotFound();
        $this->assertSame('awaiting_receipt', RestaurantOrder::find($id)->payment_status);
        $this->assertSame($this->upload($id, 'wrong', $this->jpeg())->json('error.message'), $this->upload((string) \Illuminate\Support\Str::uuid(), 'wrong', $this->jpeg())->json('error.message'));
    }

    public function test_another_businesss_order_cannot_be_reached_with_this_businesss_token(): void
    {
        $other = $this->makeBusiness('Other Kitchen', 'other-kitchen');
        $cat = MenuCategory::create(['business_id' => $other->id, 'name' => 'M', 'sort_order' => 1]);
        MenuItem::create(['business_id' => $other->id, 'category_id' => $cat->id, 'name' => 'Other dish', 'price' => 1000, 'is_available' => true]);
        $theirs = $this->place([], 'other-kitchen', $other)->assertCreated();
        [$myId, $myToken] = $this->placeOnline();

        $this->upload($theirs->json('data.id'), $myToken, $this->jpeg())->assertNotFound();
        $this->track($theirs->json('data.id'), $myToken)->assertNotFound();
        $this->assertSame('awaiting_receipt', RestaurantOrder::find($theirs->json('data.id'))->payment_status);

        // Their order's payment details never appear in my order's status.
        $this->assertStringNotContainsString('Other', json_encode($this->track($myId, $myToken)->json()));
        // Their upload lands under their own business id.
        $this->upload($theirs->json('data.id'), $theirs->json('data.trackingToken'), $this->jpeg())->assertOk();
        $this->assertStringContainsString($other->id, RestaurantOrder::find($theirs->json('data.id'))->payment_receipt_path);
        $this->staff('get', 'orders/'.$theirs->json('data.id').'/receipt')->assertNotFound();
    }

    public function test_invalid_files_are_refused_and_change_nothing(): void
    {
        [$id, $token] = $this->placeOnline();
        $cases = [
            'missing file' => null,
            'svg as png' => UploadedFile::fake()->createWithContent('r.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'html as jpg' => UploadedFile::fake()->createWithContent('r.jpg', '<html><script>alert(1)</script></html>'),
            'php as webp' => UploadedFile::fake()->createWithContent('r.webp', '<?php echo 1;'),
            'svg extension' => UploadedFile::fake()->createWithContent('r.svg', self::JPEG),
            'exe extension' => UploadedFile::fake()->createWithContent('r.exe', self::JPEG),
            'empty' => UploadedFile::fake()->createWithContent('r.jpg', ''),
            'too large' => UploadedFile::fake()->createWithContent('big.jpg', self::JPEG.str_repeat('a', 5 * 1024 * 1024)),
        ];
        foreach ($cases as $label => $file) {
            $this->upload($id, $token, $file)->assertStatus(422)->assertJsonPath('error.code', 'RECEIPT_INVALID_FILE');
            $order = RestaurantOrder::find($id);
            $this->assertSame('awaiting_receipt', $order->payment_status, $label);
            $this->assertNull($order->payment_receipt_path, $label);
        }
        $this->assertFalse(RestaurantOrderStatusEvent::where('order_id', $id)->where('action', 'receipt_submitted')->exists());
    }

    public function test_the_staff_receipt_is_private_never_cached_nosniff_and_served_with_its_detected_type(): void
    {
        [$id, $token] = $this->placeOnline('jazzcash');
        $this->upload($id, $token, $this->jpeg('claims-to-be.png'))->assertOk();

        $response = $this->staff('get', "orders/{$id}/receipt")->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'), 'the real type, not the name the guest gave');
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringNotContainsString('public', $cache);
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^inline; filename="receipt-[A-Za-z0-9_-]+\.jpg"$/', $disposition);
    }

    public function test_a_png_with_trailing_html_bytes_is_always_served_as_a_png_with_nosniff_never_as_html(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==');
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        [$id, $token] = $this->placeOnline('jazzcash');
        $this->upload($id, $token, UploadedFile::fake()->createWithContent('proof.png', $png.'<html><script>alert(1)</script></html>'))->assertOk();

        $response = $this->staff('get', "orders/{$id}/receipt")->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringNotContainsString('html', strtolower((string) $response->headers->get('Content-Type')));
        $this->assertStringStartsWith('inline; filename="receipt-', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_file_of_exactly_five_megabytes_is_accepted(): void
    {
        [$id, $token] = $this->placeOnline();
        $bytes = self::JPEG.str_repeat('a', 5 * 1024 * 1024 - strlen(self::JPEG));
        $this->upload($id, $token, UploadedFile::fake()->createWithContent('exact.jpg', $bytes))->assertOk();
    }

    public function test_an_old_order_without_a_receipt_requirement_state_is_refused_cleanly(): void
    {
        [$id, $token] = $this->placeOnline();
        RestaurantOrder::whereKey($id)->update(['payment_status' => 'failed']);
        $this->upload($id, $token, $this->jpeg())->assertStatus(422)->assertJsonPath('error.code', 'RECEIPT_NOT_REQUIRED');
    }

    public function test_qr_table_orders_are_not_reachable_through_the_receipt_endpoint(): void
    {
        [$id, $token] = $this->placeOnline();
        RestaurantOrder::whereKey($id)->update(['source' => 'qr_menu']);
        $this->upload($id, $token, $this->jpeg())->assertNotFound();
    }
}

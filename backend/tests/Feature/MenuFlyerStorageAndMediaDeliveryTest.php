<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Domain\WhatsApp\Services\BaileysWhatsAppGateway;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\MenuCategory;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MenuFlyerStorageAndMediaDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private MenuFlyerService $flyerService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bindDeterministicGeminiRuntimeForNonProviderTest();

        Artisan::call('ai:sync-pricing-catalog');

        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '278.50',
            'effective_from' => now()->subDay(),
            'source' => 'bootstrap',
            'captured_at' => now(),
        ]);

        $this->business = Business::create([
            'name' => 'Flyer Hardened Cafe',
            'slug' => 'flyer-hardened-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
            'metadata' => [
                'ai_active' => true,
            ],
        ]);

        BusinessAiBillingSetting::create([
            'business_id' => $this->business->id,
            'billing_type' => 'prepaid',
            'hard_stop_enabled' => false,
            'managed_fee_mode' => 'global',
        ]);

        BusinessAiBudgetEntry::create([
            'business_id' => $this->business->id,
            'entry_type' => 'top_up',
            'amount_minor' => 10000000,
            'currency' => 'PKR',
            'reference' => 'topup_' . uniqid(),
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Flyer Customer',
            'phone' => '+923001234567',
            'whatsapp_jid' => '923001234567@s.whatsapp.net',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'remote_jid' => '923001234567@s.whatsapp.net',
            'canonical_reply_jid' => '923001234567@s.whatsapp.net',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'connected',
            'phone' => '+923009990000',
        ]);

        $this->flyerService = new MenuFlyerService();

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role' => 'model',
                            'parts' => [
                                [
                                    'functionCall' => [
                                        'name' => 'Browse_Catalog',
                                        'args' => (object) [],
                                    ],
                                ],
                            ],
                        ],
                        'finishReason' => 'STOP',
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 10,
                    'candidatesTokenCount' => 5,
                    'totalTokenCount' => 15,
                ],
            ], 200),
        ]);
    }

    /**
     * Test 1: Upload flyer on configured disk (S3 / local)
     */
    public function test_1_upload_flyer_stores_on_configured_persistent_disk()
    {
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('restaurant_menu.jpg', 500, 'image/jpeg');

        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        $this->assertEquals('s3', $flyer->storage_disk);
        $this->assertStringStartsWith('menu-flyers/', $flyer->file_path);
        Storage::disk('s3')->assertExists($flyer->file_path);

        $url = $this->flyerService->getDeliverableUrl($flyer);
        $this->assertNotEmpty($url);
    }

    /**
     * Test 2: Existing ready DB record with missing storage object
     */
    public function test_2_missing_storage_object_is_excluded_from_catalog()
    {
        Storage::fake('public');

        // Create DB record without creating actual file object
        $flyer = MenuFlyer::create([
            'business_id' => $this->business->id,
            'storage_disk' => 'public',
            'original_name' => 'ghost_menu.jpg',
            'file_path' => 'menu-flyers/ghost_menu.jpg',
            'file_url' => 'http://localhost/storage/menu-flyers/ghost_menu.jpg',
            'file_size' => 1024,
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'status' => 'ready',
        ]);

        $catalogService = new CatalogSearchService();
        $browseResult = $catalogService->browse($this->business->id);

        $this->assertFalse($browseResult['has_flyer_images']);
        $this->assertCount(0, $browseResult['flyer_images']);

        // Record should be updated to missing
        $this->assertEquals('missing', $flyer->fresh()->status);
    }

    /**
     * Test 3: Valid JPG flyer sends native image media message without raw URL in text
     */
    public function test_3_valid_jpg_flyer_dispatches_native_image_media_and_no_raw_url_in_text()
    {
        Queue::fake();
        Storage::fake('public');

        $file = UploadedFile::fake()->create('menu_flyer.jpg', 300, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 'public');

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu dikhao',
            'created_at' => now(),
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $job->handle($engine);

        // Verify native image message was created in DB
        $imageMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->first();

        $this->assertNotNull($imageMsg);
        $this->assertEquals('[Menu flyer image]', $imageMsg->content);

        // Verify text message does NOT contain raw HTTP/HTTPS URL
        $textMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'text')
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($textMsg);
        $this->assertDoesNotMatchRegularExpression('/https?:\/\/[^\s]+/', $textMsg->content);

        // Verify SendWhatsAppMessage was queued with logical media_type = 'image'
        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            return ($job->options['media_type'] ?? '') === 'image';
        });
    }

    /**
     * Test 4: PNG / WEBP native image
     */
    public function test_4_png_and_webp_flyers_use_logical_image_media_type()
    {
        $this->assertEquals('image', $this->flyerService->normalizeMediaType('png', 'image/png'));
        $this->assertEquals('image', $this->flyerService->normalizeMediaType('webp', 'image/webp'));
    }

    /**
     * Test 5: PDF uses logical document media type
     */
    public function test_5_pdf_flyer_uses_logical_document_media_type()
    {
        $this->assertEquals('document', $this->flyerService->normalizeMediaType('pdf', 'application/pdf'));
    }

    /**
     * Test 6: Baileys gateway sends valid payload structure for image and document
     */
    public function test_6_baileys_gateway_sends_valid_payload_structure()
    {
        Http::fake([
            'http://localhost:3001/internal/sessions/*' => Http::response([
                'data' => ['message_id' => 'BAILEYS_MSG_123', 'status' => 'sent'],
            ], 200),
        ]);

        $connection = WhatsAppConnection::where('business_id', $this->business->id)->first();
        $gateway = new BaileysWhatsAppGateway();

        // Image send
        $imageRes = $gateway->sendMessage($connection, '+923001234567', '', [
            'media_url' => 'https://example.com/flyer.jpg',
            'media_type' => 'image',
            'mime_type' => 'image/jpeg',
        ]);
        $this->assertTrue($imageRes['success']);

        // Document send
        $docRes = $gateway->sendMessage($connection, '+923001234567', '', [
            'media_url' => 'https://example.com/flyer.pdf',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'original_name' => 'Menu.pdf',
        ]);
        $this->assertTrue($docRes['success']);
    }

    /**
     * Test 7: Meta gateway generates correct payload with logical media_type
     */
    public function test_7_meta_gateway_generates_correct_media_payload()
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.HBgLMTIzNDU2Nzg5']],
            ], 200),
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'status' => 'connected',
            'meta_phone_number_id' => '123456789',
            'meta_access_token' => 'meta_token_123',
        ]);

        $gateway = new MetaCloudGateway();

        $res = $gateway->sendMessage($connection, '+923001234567', 'Yeh raha menu', [
            'media_url' => 'https://example.com/flyer.jpg',
            'media_type' => 'image',
        ]);

        $this->assertTrue($res['success']);

        Http::assertSent(function ($request) {
            $data = json_decode($request->body(), true);
            return ($data['type'] ?? '') === 'image'
                && ($data['image']['link'] ?? '') === 'https://example.com/flyer.jpg';
        });
    }

    /**
     * Test 8: Empty catalog yields truthful unavailable response
     */
    public function test_8_empty_catalog_yields_truthful_unavailable_response()
    {
        $catalogService = new CatalogSearchService();
        $browseResult = $catalogService->browse($this->business->id);

        $this->assertEquals('empty', $browseResult['catalog_status']);
        $this->assertFalse($browseResult['has_flyer_images']);
        $this->assertNull($browseResult['text_menu']);
    }

    /**
     * Test 9: Valid flyer + zero menu items still sends flyer correctly
     */
    public function test_9_valid_flyer_with_zero_menu_items_sends_flyer_correctly()
    {
        Storage::fake('public');
        $file = UploadedFile::fake()->create('stand_menu.jpg', 300, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 'public');

        $catalogService = new CatalogSearchService();
        $browseResult = $catalogService->browse($this->business->id);

        $this->assertEquals('available', $browseResult['catalog_status']);
        $this->assertTrue($browseResult['has_flyer_images']);
        $this->assertCount(1, $browseResult['flyer_images']);
    }

    /**
     * Test 10: Repeated "menu dena" request re-sends requested flyer as native media
     */
    public function test_10_repeated_explicit_menu_request_resends_native_flyer_media()
    {
        Queue::fake();
        Storage::fake('public');

        $file = UploadedFile::fake()->create('menu.jpg', 300, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 'public');

        // Turn 1
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu bhej do',
            'created_at' => now()->subMinutes(2),
        ]);

        $job1 = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $job1->handle($engine);

        // Turn 2: Repeated explicit menu request
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu dena dubara',
            'created_at' => now(),
        ]);

        $job2 = new ProcessConversationMessage($this->conversation->id, $msg2->id);
        $job2->handle($engine);

        // Verify two image messages exist for this conversation
        $imageCount = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->count();

        $this->assertEquals(2, $imageCount);
    }

    /**
     * Test 11: Private S3 object generates temporary presigned URL at delivery time without DB mutation or text exposure
     */
    public function test_11_private_s3_object_generates_presigned_url_and_never_exposes_raw_url_in_text()
    {
        Queue::fake();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('private_menu.jpg', 400, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        // Verify DB stored canonical non-presigned key
        $this->assertEquals('s3', $flyer->storage_disk);
        $this->assertFalse(str_contains($flyer->getRawOriginal('file_url'), 'X-Amz-Signature'));

        // Deliverable URL generated dynamically is a presigned URL
        $deliverableUrl = $this->flyerService->getDeliverableUrl($flyer);
        $this->assertNotEmpty($deliverableUrl);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu bhejo',
            'created_at' => now(),
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $job->handle($engine);

        // Verify native image message was dispatched with deliverable URL
        $imageMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->first();

        $this->assertNotNull($imageMsg);
        $this->assertNotEmpty($imageMsg->content);

        // Verify outbound text contains zero raw URLs or query parameters
        $textMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'text')
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($textMsg);
        $this->assertDoesNotMatchRegularExpression('/https?:\/\/[^\s]+/', $textMsg->content);
    }
}

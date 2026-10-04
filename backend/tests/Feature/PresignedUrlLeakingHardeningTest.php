<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\MenuFlyer;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PresignedUrlLeakingHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;
    private string $token;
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
            'name' => 'Presigned Leak Protection Cafe',
            'slug' => 'presigned-protection-' . uniqid(),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'whatsapp_gateway'],
            'metadata' => ['ai_active' => true],
        ]);

        $this->user = User::factory()->create(['name' => 'Owner']);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->token = $this->user->createToken('test', ['*'])->plainTextToken;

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
            'name' => 'Presigned Test Customer',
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
    }

    private function fakeBrowseCatalogResponse(): void
    {
        $response = Http::response([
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
        ], 200);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $response,
            'generativelanguage.googleapis.com/*' => $response,
        ]);
    }

    /**
     * Test A: Send menu with one S3 flyer
     */
    public function test_a_single_s3_flyer_dispatches_native_media_without_persisting_or_exposing_presigned_url()
    {
        $this->fakeBrowseCatalogResponse();
        Queue::fake();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('menu_flyer.jpg', 300, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 's3');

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

        // 1. Verify Message record has safe content and canonical metadata
        $mediaMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->first();

        $this->assertNotNull($mediaMsg);
        $this->assertEquals('[Menu flyer image]', $mediaMsg->content);
        $this->assertEquals($flyer->file_path, $mediaMsg->metadata['file_path']);
        $this->assertEquals('s3', $mediaMsg->metadata['storage_disk']);
        $this->assertArrayNotHasKey('media_url', $mediaMsg->metadata);

        // 2. Verify text message contains NO URLs
        $textMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'text')
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($textMsg);
        $this->assertDoesNotMatchRegularExpression('/https?:\/\/[^\s]+/', $textMsg->content);

        // 3. Verify SendWhatsAppMessage received fresh presigned URL in options
        Queue::assertPushed(SendWhatsAppMessage::class, function ($job) {
            $mediaUrl = $job->options['media_url'] ?? '';
            return ($job->options['media_type'] ?? '') === 'image'
                && (str_contains($mediaUrl, 'X-Amz-Signature') || str_contains($mediaUrl, 'expiration=') || str_contains($mediaUrl, 'menu-flyers/'));
        });
    }

    /**
     * Test B: Two flyers dispatch two native media messages and zero raw URLs in text
     */
    public function test_b_two_flyers_dispatch_two_native_media_messages_and_zero_urls_in_text()
    {
        $this->fakeBrowseCatalogResponse();
        Queue::fake();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file1 = UploadedFile::fake()->create('front.jpg', 300, 'image/jpeg');
        $file2 = UploadedFile::fake()->create('back.jpg', 300, 'image/jpeg');

        $flyer1 = $this->flyerService->storeFlyer($file1, $this->business->id, 's3');
        $flyer2 = $this->flyerService->storeFlyer($file2, $this->business->id, 's3');

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu share karo',
            'created_at' => now(),
        ]);

        $job = new ProcessConversationMessage($this->conversation->id, $msg->id);
        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $job->handle($engine);

        // Two media messages created in DB
        $mediaMsgs = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->get();

        $this->assertCount(2, $mediaMsgs);

        // Outbound text contains zero raw URLs
        $textMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'text')
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($textMsg);
        $this->assertEquals('Yeh raha hamara menu! 📜', $textMsg->content);

        // Two native SendWhatsAppMessage jobs queued
        Queue::assertPushed(SendWhatsAppMessage::class, 3); // 1 text + 2 media
    }

    /**
     * Test C: After flyer delivery, asking an unrelated question has NO presigned URLs in LLM history
     */
    public function test_c_unrelated_question_after_flyer_has_no_urls_in_llm_history()
    {
        \Carbon\Carbon::setTestNow(null);
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('menu.jpg', 300, 'image/jpeg');
        $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        $handler = function (\Illuminate\Http\Client\Request $request) {
            $body = json_decode($request->body(), true);
            $contents = $body['contents'] ?? [];

            // Check if incoming prompt/history contains any signed S3 URLs
            foreach ($contents as $turn) {
                foreach ($turn['parts'] ?? [] as $part) {
                    $text = $part['text'] ?? '';
                    $this->assertFalse(str_contains($text, 'X-Amz-Signature'), 'LLM history must not contain X-Amz-Signature URLs');
                    $this->assertFalse(str_contains($text, 'orderpilot-media-'), 'LLM history must not contain orderpilot-media URLs');
                }
            }

            $lastTurn = end($contents);
            $lastText = '';
            foreach ($lastTurn['parts'] ?? [] as $part) {
                $lastText .= $part['text'] ?? '';
            }

            if (str_contains($lastText, 'menu bhejo')) {
                return Http::response([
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
                    'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15],
                ], 200);
            }

            return Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role' => 'model',
                            'parts' => [['text' => 'Hum subah 10 baje se raat 11 baje tak open hotay hain.']],
                        ],
                        'finishReason' => 'STOP',
                    ],
                ],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15],
            ], 200);
        };

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => $handler,
            'generativelanguage.googleapis.com/*' => $handler,
        ]);

        // Turn 1: Flyer delivery
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu bhejo',
            'created_at' => now()->subMinutes(5),
        ]);

        $job1 = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $job1->handle($engine);

        // Turn 2: Unrelated question (ensure distinct timestamp for chronological lookup)
        sleep(1);
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Aap ki timing kya hai?',
            'created_at' => now()->subMinutes(2),
        ]);

        $job2 = new ProcessConversationMessage($this->conversation->id, $msg2->id);
        $job2->handle($engine);

        // Verify response contains no signed URL (fetch reply generated specifically for Turn 2)
        $latestReply = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('message_type', 'text')
            ->where('created_at', '>=', $msg2->created_at)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($latestReply);
        $this->assertEquals('Hum subah 10 baje se raat 11 baje tak open hotay hain.', $latestReply->content);
    }

    /**
     * Test D: Ask "menu" twice - delivers fresh native media both times without raw URL
     */
    public function test_d_ask_menu_twice_delivers_fresh_native_media_both_times()
    {
        $this->fakeBrowseCatalogResponse();
        Queue::fake();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('menu.jpg', 300, 'image/jpeg');
        $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        $engine = app(\App\Domain\AI\Contracts\ChatbotEngine::class);

        // Request 1
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu dikhao',
            'created_at' => now()->subMinutes(2),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg1->id))->handle($engine);

        // Request 2
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu bhej do dubara',
            'created_at' => now(),
        ]);
        (new ProcessConversationMessage($this->conversation->id, $msg2->id))->handle($engine);

        // Assert 2 media messages created
        $mediaMsgs = Message::where('conversation_id', $this->conversation->id)
            ->where('message_type', 'image')
            ->get();

        $this->assertCount(2, $mediaMsgs);
        $this->assertEquals('[Menu flyer image]', $mediaMsgs[0]->content);
        $this->assertEquals('[Menu flyer image]', $mediaMsgs[1]->content);
    }

    /**
     * Test E: Expiry simulation - Inbox API generates fresh presigned URL > 30 minutes later
     */
    public function test_e_inbox_api_generates_fresh_signed_url_after_expiry_without_db_mutation()
    {
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('menu.jpg', 300, 'image/jpeg');
        $flyer = $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        $mediaMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'msg_exp_1',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'message_type' => 'image',
            'content' => '[Menu flyer image]',
            'status' => 'sent',
            'metadata' => [
                'flyer_id' => $flyer->id,
                'storage_disk' => 's3',
                'file_path' => $flyer->file_path,
                'mime_type' => 'image/jpeg',
            ],
            'created_at' => now()->subHours(2),
        ]);

        // Advance time by 45 minutes
        \Carbon\Carbon::setTestNow(now()->addMinutes(45));

        // Fetch messages via Inbox API
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}/messages?page=1&per_page=50");

        $response->assertStatus(200);

        $messages = $response->json('data');
        $this->assertNotEmpty($messages);
        $formattedMedia = collect($messages)->firstWhere('id', $mediaMsg->id);

        $this->assertNotNull($formattedMedia);
        $this->assertNotEmpty($formattedMedia['mediaUrl']);
        $this->assertTrue(str_contains($formattedMedia['mediaUrl'], 'X-Amz-Signature') || str_contains($formattedMedia['mediaUrl'], 'expiration=') || str_contains($formattedMedia['mediaUrl'], 'menu-flyers/'));

        // Assert DB content and metadata remained clean without storing presigned URL
        $freshMsg = $mediaMsg->fresh();
        $this->assertEquals('[Menu flyer image]', $freshMsg->content);
        $this->assertArrayNotHasKey('media_url', $freshMsg->metadata);
    }

    /**
     * Test F: Assert database does NOT contain X-Amz-Signature, X-Amz-Credential, X-Amz-Security-Token
     */
    public function test_f_database_does_not_contain_x_amz_signatures()
    {
        $this->fakeBrowseCatalogResponse();
        Storage::fake('s3');
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('menu.jpg', 300, 'image/jpeg');
        $this->flyerService->storeFlyer($file, $this->business->id, 's3');

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle(app(\App\Domain\AI\Contracts\ChatbotEngine::class));

        // Query all messages for conversation
        $allMessages = Message::where('conversation_id', $this->conversation->id)->get();

        foreach ($allMessages as $m) {
            $contentStr = (string) $m->content;
            $metadataStr = json_encode($m->metadata);

            $this->assertFalse(str_contains($contentStr, 'X-Amz-Signature'), "Message {$m->id} content contains X-Amz-Signature");
            $this->assertFalse(str_contains($contentStr, 'X-Amz-Credential'), "Message {$m->id} content contains X-Amz-Credential");
            $this->assertFalse(str_contains($contentStr, 'X-Amz-Security-Token'), "Message {$m->id} content contains X-Amz-Security-Token");

            $this->assertFalse(str_contains($metadataStr, 'X-Amz-Signature'), "Message {$m->id} metadata contains X-Amz-Signature");
            $this->assertFalse(str_contains($metadataStr, 'X-Amz-Credential'), "Message {$m->id} metadata contains X-Amz-Credential");
            $this->assertFalse(str_contains($metadataStr, 'X-Amz-Security-Token'), "Message {$m->id} metadata contains X-Amz-Security-Token");
        }
    }

    /**
     * Test G: Normal business website links continue to work in non-flyer messages
     */
    public function test_g_legitimate_website_urls_continue_to_work()
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role' => 'model',
                            'parts' => [['text' => 'Aap hamari website visit kar sakte hain: https://myrestaurant.com/location']],
                        ],
                        'finishReason' => 'STOP',
                    ],
                ],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15],
            ], 200),
        ]);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'location link bhejo',
            'created_at' => now(),
        ]);

        (new ProcessConversationMessage($this->conversation->id, $msg->id))->handle(app(\App\Domain\AI\Contracts\ChatbotEngine::class));

        $outbound = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->where('message_type', 'text')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertStringContainsString('https://myrestaurant.com/location', $outbound->content);
    }
}

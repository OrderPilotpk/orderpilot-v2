<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetaCloudGatewayTest extends TestCase
{
    use RefreshDatabase;

    private string $verifyToken = 'test_meta_verify_token_secure_456';
    private string $appSecret = 'test_meta_app_secret_789';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.meta.webhook_verify_token' => $this->verifyToken,
            'services.meta.app_secret' => $this->appSecret,
        ]);
    }

    private function postMetaWebhook(array $payload, ?string $secret = null): \Illuminate\Testing\TestResponse
    {
        $rawBody = json_encode($payload);
        $signingSecret = $secret !== null ? $secret : $this->appSecret;
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];
        if ($signingSecret !== '') {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $rawBody, $signingSecret);
        }
        return $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], $headers, $rawBody);
    }

    public function test_verify_token_success(): void
    {
        $response = $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => $this->verifyToken,
            'hub_challenge' => 'test_challenge_12345',
        ]));

        $response->assertStatus(200);
        $this->assertEquals('test_challenge_12345', $response->getContent());
    }

    public function test_incorrect_verify_token_failure(): void
    {
        $response = $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'wrong_token',
            'hub_challenge' => 'test_challenge_12345',
        ]));

        $response->assertStatus(403);
    }

    public function test_missing_verify_token_fails_closed(): void
    {
        config(['services.meta.webhook_verify_token' => null]);

        $response = $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'some_token',
            'hub_challenge' => 'test_challenge_12345',
        ]));

        $response->assertStatus(403);
    }

    public function test_correct_signature_accepted(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ];

        $response = $this->postMetaWebhook($payload);
        $response->assertStatus(200);
    }

    public function test_incorrect_signature_rejected(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ];

        $rawBody = json_encode($payload);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid_hmac_signature_00000000',
        ];

        $response = $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], $headers, $rawBody);
        $response->assertStatus(403);
        $this->assertEquals('Invalid signature', $response->json('error'));
    }

    public function test_missing_signature_rejected(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ];

        $rawBody = json_encode($payload);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ];

        $response = $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], $headers, $rawBody);
        $response->assertStatus(403);
        $this->assertEquals('Missing signature', $response->json('error'));
    }

    public function test_missing_app_secret_fails_closed(): void
    {
        config(['services.meta.app_secret' => null]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ];

        $response = $this->postMetaWebhook($payload);
        $response->assertStatus(403);
        $this->assertEquals('Webhook secret not configured', $response->json('error'));
    }

    public function test_no_secrets_present_in_logs(): void
    {
        \Illuminate\Support\Facades\Log::shouldReceive('warning')
            ->atLeast()->once()
            ->withArgs(function ($message, $context = []) {
                // Ensure no verify token or secret appears in message or context
                $serialized = json_encode([$message, $context]);
                return !str_contains($serialized, 'secret_token_12345') &&
                       !str_contains($serialized, 'test_meta_app_secret_789');
            });

        // Trigger verification failure
        $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'secret_token_12345',
            'hub_challenge' => 'test_challenge_12345',
        ]));
    }

    public function test_meta_connect_saves_connection_and_enables_coex(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'display_phone_number' => '+15552009065',
                'verified_name' => 'Meta Test Restaurant',
                'success' => true,
            ], 200),
        ]);

        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Meta Test Restaurant',
            'slug' => 'meta-test-restaurant',
            'email' => 'meta@test.com',
            'phone' => '+923001234567',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'mock_meta_access_token_12345',
                'waba_id' => '813552291591250',
                'phone_number_id' => '1040851302454864',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.transport', 'meta_cloud')
            ->assertJsonPath('data.coex_enabled', true)
            ->assertJsonPath('data.meta_waba_id', '813552291591250')
            ->assertJsonPath('data.meta_phone_number_id', '1040851302454864');

        $this->assertDatabaseHas('whatsapp_connections', [
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'coex_enabled' => true,
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
        ]);
    }

    public function test_meta_connect_fails_when_graph_api_returns_error(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'error' => [
                    'message' => 'Invalid OAuth access token.',
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 400),
        ]);

        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Meta Test Fail Resto',
            'slug' => 'meta-test-fail-resto',
            'email' => 'fail@test.com',
            'phone' => '+923001234567',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->withHeaders(['X-Business-Id' => $business->id])
            ->postJson('/api/v1/whatsapp/meta-connect', [
                'access_token' => 'invalid_token',
                'waba_id' => '813552291591250',
                'phone_number_id' => '1040851302454864',
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['error']);
    }

    public function test_meta_inbound_webhook_processes_message(): void
    {
        $business = Business::create([
            'name' => 'Webhook Test Resto',
            'slug' => 'webhook-test-resto',
            'email' => 'wh@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'coex_enabled' => true,
            'status' => 'connected',
        ]);

        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '813552291591250',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15552009065',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Customer Ali'],
                                        'wa_id' => '923009998877',
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923009998877',
                                        'id' => 'wamid.HBgLOTEzMDA5OTk4ODc3FQIAERgSQjU1RDAyOENBNEI4NUI1NkE2AA==',
                                        'timestamp' => '1726388400',
                                        'text' => ['body' => 'I want to order a zinger burger'],
                                        'type' => 'text',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($webhookPayload);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('customers', [
            'business_id' => $business->id,
            'phone' => '+923009998877',
            'name' => 'Customer Ali',
        ]);

        $this->assertDatabaseHas('messages', [
            'business_id' => $business->id,
            'whatsapp_message_id' => 'wamid.HBgLOTEzMDA5OTk4ODc3FQIAERgSQjU1RDAyOENBNEI4NUI1NkE2AA==',
            'content' => 'I want to order a zinger burger',
        ]);
    }

    public function test_meta_inbound_audio_webhook_downloads_and_saves_voice_file(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'url' => 'https://cdn.facebook.com/voice_test.ogg',
                'mime_type' => 'audio/ogg; codecs=opus',
                'display_phone_number' => '+15552009065',
            ], 200),
            'https://cdn.facebook.com/*' => \Illuminate\Support\Facades\Http::response('DUMMY_OPUS_AUDIO_BYTES_FROM_META', 200),
        ]);

        $business = Business::create([
            'name' => 'Voice Resto',
            'slug' => 'voice-resto',
            'email' => 'vr@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'meta_access_token' => 'mock_token_12345',
            'coex_enabled' => true,
            'status' => 'connected',
        ]);

        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '813552291591250',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15552009065',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Voice Customer'],
                                        'wa_id' => '923009998877',
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923009998877',
                                        'id' => 'wamid.META_AUDIO_MSG_123',
                                        'timestamp' => '1726388400',
                                        'type' => 'audio',
                                        'audio' => [
                                            'id' => 'media_audio_999',
                                            'mime_type' => 'audio/ogg; codecs=opus',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($webhookPayload);

        $response->assertStatus(200);

        $message = \App\Models\Message::where('whatsapp_message_id', 'wamid.META_AUDIO_MSG_123')->first();
        $this->assertNotNull($message);
        $this->assertEquals('audio', $message->message_type);
        $this->assertEquals('🎤 [Voice Note / Audio Message]', $message->content);
        $this->assertArrayHasKey('audio_base64', $message->metadata);
        $this->assertEquals(base64_encode('DUMMY_OPUS_AUDIO_BYTES_FROM_META'), $message->metadata['audio_base64']);
    }

    public function test_meta_inbound_image_webhook_downloads_and_saves_receipt_file(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'url' => 'https://cdn.facebook.com/receipt_test.jpg',
                'mime_type' => 'image/jpeg',
                'display_phone_number' => '+15552009065',
            ], 200),
            'https://cdn.facebook.com/*' => \Illuminate\Support\Facades\Http::response('DUMMY_RECEIPT_IMAGE_BYTES', 200),
        ]);

        $business = Business::create([
            'name' => 'Receipt Resto',
            'slug' => 'receipt-resto',
            'email' => 'rc@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'meta_access_token' => 'mock_token_12345',
            'coex_enabled' => true,
            'status' => 'connected',
        ]);

        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '813552291591250',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15552009065',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Receipt Customer'],
                                        'wa_id' => '923009998877',
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923009998877',
                                        'id' => 'wamid.META_IMG_MSG_999',
                                        'timestamp' => '1726388400',
                                        'type' => 'image',
                                        'image' => [
                                            'id' => 'media_img_888',
                                            'mime_type' => 'image/jpeg',
                                            'caption' => 'Here is my payment receipt',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($webhookPayload);

        $response->assertStatus(200);

        $message = \App\Models\Message::where('whatsapp_message_id', 'wamid.META_IMG_MSG_999')->first();
        $this->assertNotNull($message);
        $this->assertEquals('image', $message->message_type);
        $this->assertEquals('Here is my payment receipt', $message->content);
        $this->assertArrayHasKey('media_url', $message->metadata);
        $this->assertStringContainsString('payment_receipts', $message->metadata['media_url']);
    }

    public function test_meta_smb_message_echo_saves_operator_outbound_and_does_not_increment_unread(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\ProcessConversationMessage::class]);

        $business = Business::create([
            'name' => 'Echo Resto',
            'slug' => 'echo-resto',
            'email' => 'echo@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'meta_access_token' => 'mock_token_12345',
            'coex_enabled' => true,
            'status' => 'connected',
        ]);

        $echoPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '813552291591250',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15552009065',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'smb_message_echoes' => [
                                    [
                                        'to' => '923009998877',
                                        'id' => 'wamid.META_SMB_ECHO_777',
                                        'timestamp' => '1726388410',
                                        'type' => 'text',
                                        'text' => ['body' => 'Your order is on the way! Sent from WhatsApp Business app'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($echoPayload);

        $response->assertStatus(200);

        $message = \App\Models\Message::where('whatsapp_message_id', 'wamid.META_SMB_ECHO_777')->first();
        $this->assertNotNull($message);
        $this->assertEquals('outbound', $message->direction);
        $this->assertEquals('operator', $message->sender_type);
        $this->assertEquals('Your order is on the way! Sent from WhatsApp Business app', $message->content);
        $this->assertTrue($message->metadata['is_echo'] ?? false);

        $conv = \App\Models\Conversation::find($message->conversation_id);
        $this->assertEquals(0, $conv->unread_count);

        // Assert AI was NEVER dispatched for owner echo message
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\ProcessConversationMessage::class);
    }

    public function test_meta_cloud_gateway_send_message_returns_standard_message_id_contract(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            'https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '923001234567', 'wa_id' => '923001234567']],
                'messages' => [['id' => 'wamid.HBgLOTEzMDAxMjM0NTY3FQIAERgSQjU1RDAyOENBNEI4NUI1NkE2AA==']],
            ], 200),
        ]);

        $business = Business::create([
            'name' => 'Send Msg Resto',
            'slug' => 'send-msg-resto',
            'email' => 'send@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'meta_access_token' => 'mock_token_12345',
            'status' => 'connected',
        ]);

        $gateway = new \App\Domain\WhatsApp\Services\MetaCloudGateway();
        $result = $gateway->sendMessage($connection, '+923001234567', 'Hello from OrderPilot Meta Gateway');

        $this->assertTrue($result['success']);
        $this->assertEquals('wamid.HBgLOTEzMDAxMjM0NTY3FQIAERgSQjU1RDAyOENBNEI4NUI1NkE2AA==', $result['message_id']);
        $this->assertEquals('wamid.HBgLOTEzMDAxMjM0NTY3FQIAERgSQjU1RDAyOENBNEI4NUI1NkE2AA==', $result['messageId']);
    }

    public function test_meta_delivery_status_webhook_resolves_connection_and_updates_status(): void
    {
        $business = Business::create([
            'name' => 'Status Webhook Test Resto',
            'slug' => 'status-wh-test-resto',
            'email' => 'statuswh@test.com',
            'phone' => '+923001234567',
        ]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'status' => 'connected',
        ]);

        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923009998877',
            'whatsapp_jid' => '923009998877@s.whatsapp.net',
        ]);

        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
            'remote_jid' => '923009998877@s.whatsapp.net',
        ]);

        $message = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'meta_client_status_001',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Your meal is being prepared',
            'status' => 'sent',
            'whatsapp_message_id' => 'wamid.META_STATUS_TEST_001',
        ]);

        $claim = \App\Models\WhatsAppOutboundClaim::create([
            'business_id' => $business->id,
            'connection_id' => (string) $connection->id,
            'message_id' => $message->id,
            'client_message_id' => $message->client_message_id,
            'provider_message_id' => $message->whatsapp_message_id,
            'status' => 'sent',
            'attempts' => 1,
        ]);

        $statusPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => '813552291591250',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15552009065',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'statuses' => [
                                    [
                                        'id' => 'wamid.META_STATUS_TEST_001',
                                        'status' => 'delivered',
                                        'timestamp' => '1729191500',
                                        'recipient_id' => '923009998877',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($statusPayload);
        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');

        $this->assertSame('delivered', $message->fresh()->status);
        $this->assertSame('delivered', $claim->fresh()->status);
    }
}

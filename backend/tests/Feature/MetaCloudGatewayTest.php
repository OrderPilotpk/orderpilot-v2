<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

    public function test_merchant_disconnect_is_local_only_and_makes_zero_meta_api_calls_while_preserving_credentials(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = Business::create([
            'name' => 'Disconnect Test Resto',
            'slug' => 'disconnect-test-resto',
            'phone' => '+923001234567',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'waba_999888',
            'meta_phone_number_id' => 'phone_id_777666',
            'meta_access_token' => 'meta_token_secret_123',
            'display_phone_number' => '+923001234567',
            'coex_enabled' => true,
            'coex_status' => 'linked',
        ]);

        Http::fake();

        $res = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->deleteJson('/api/v1/whatsapp/connection');

        $res->assertStatus(200);
        $res->assertJsonPath('data.message', 'WhatsApp disconnected successfully.');

        // Zero calls to Meta Graph API
        Http::assertNothingSent();

        // Credentials preserved
        $connection->refresh();
        $this->assertSame('disconnected', $connection->status);
        $this->assertSame('waba_999888', $connection->meta_waba_id);
        $this->assertSame('phone_id_777666', $connection->meta_phone_number_id);
        $this->assertSame('meta_token_secret_123', $connection->meta_access_token);
        $this->assertNotNull($connection->disconnected_at);
    }

    public function test_connection_pause_and_resume_lifecycle_and_api(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $business = Business::create([
            'name' => 'Pause Resume Resto',
            'slug' => 'pause-resume-resto',
            'phone' => '+923001234567',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'waba_pause_123',
            'meta_phone_number_id' => 'phone_pause_456',
            'meta_access_token' => 'token_pause_789',
            'display_phone_number' => '+923001234567',
        ]);

        // 1. Pause
        $pauseRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/pause');

        $pauseRes->assertStatus(200);
        $this->assertSame('paused', $connection->fresh()->status);

        // 2. Show endpoint exposes connection data while paused
        $showRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->getJson('/api/v1/whatsapp/connection');

        $showRes->assertStatus(200);
        $showRes->assertJsonPath('data.status', 'paused');
        $showRes->assertJsonPath('data.meta_phone_number_id', 'phone_pause_456');

        // 3. Second pause fails with 400
        $secondPause = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/pause');
        $secondPause->assertStatus(400);

        // 4. Resume
        $resumeRes = $this->actingAs($user)
            ->withHeader('X-Business-ID', $business->id)
            ->postJson('/api/v1/whatsapp/resume');

        $resumeRes->assertStatus(200);
        $this->assertSame('connected', $connection->fresh()->status);
    }

    public function test_inbound_message_on_paused_connection_stores_and_broadcasts_without_ai_dispatch(): void
    {
        Queue::fake();

        $business = Business::create([
            'name' => 'Pause Inbox Resto',
            'slug' => 'pause-inbox-resto',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'paused',
            'meta_waba_id' => '813552291591250',
            'meta_phone_number_id' => '1040851302454864',
            'display_phone_number' => '+923001234567',
        ]);

        $payload = [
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
                                    'display_phone_number' => '+923001234567',
                                    'phone_number_id' => '1040851302454864',
                                ],
                                'contacts' => [
                                    ['profile' => ['name' => 'Paused Customer'], 'wa_id' => '923007654321'],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923007654321',
                                        'id' => 'wamid.PAUSED_TEST_001',
                                        'timestamp' => '1729191600',
                                        'type' => 'text',
                                        'text' => ['body' => 'Hello while paused!'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($payload);
        $response->assertStatus(200);

        // Message was stored in database
        $this->assertDatabaseHas('messages', [
            'business_id' => $business->id,
            'whatsapp_message_id' => 'wamid.PAUSED_TEST_001',
            'content' => 'Hello while paused!',
        ]);

        // Connection remained paused (not overwritten to connected)
        $this->assertSame('paused', $connection->fresh()->status);

        // AI processing was NOT dispatched
        Queue::assertNotPushed(ProcessConversationMessage::class);
    }

    public function test_send_whatsapp_message_fails_closed_when_disconnected_with_retained_credentials(): void
    {
        $business = Business::create([
            'name' => 'Send Disconnected Resto',
            'slug' => 'send-disconnected-resto',
            'phone' => '+923001234567',
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'disconnected',
            'meta_phone_number_id' => 'phone_disc_123',
            'meta_access_token' => 'token_disc_456',
        ]);
        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Cust Disconnected',
            'phone' => '+923001112233',
        ]);
        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'open',
            'channel' => 'whatsapp',
        ]);
        $message = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'client_disc_001',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Test send when disconnected',
            'status' => 'queued',
        ]);

        Http::fake();

        $job = new SendWhatsAppMessage(
            businessId: $business->id,
            toPhone: '+923001112233',
            content: 'Test send when disconnected',
            options: ['client_message_id' => 'client_disc_001'],
        );
        $job->handle(app(MetaCloudGateway::class));

        Http::assertNothingSent();

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('whatsapp_disconnected', $message->metadata['failure_reason'] ?? null);
    }

    public function test_send_whatsapp_message_fails_closed_when_paused(): void
    {
        $business = Business::create([
            'name' => 'Send Paused Resto',
            'slug' => 'send-paused-resto',
            'phone' => '+923001234567',
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'paused',
            'meta_phone_number_id' => 'phone_paused_123',
            'meta_access_token' => 'token_paused_456',
        ]);
        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Cust Paused',
            'phone' => '+923001112233',
        ]);
        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'open',
            'channel' => 'whatsapp',
        ]);
        $message = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'client_paused_001',
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Test send when paused',
            'status' => 'queued',
        ]);

        Http::fake();

        $job = new SendWhatsAppMessage(
            businessId: $business->id,
            toPhone: '+923001112233',
            content: 'Test send when paused',
            options: ['client_message_id' => 'client_paused_001'],
        );
        $job->handle(app(MetaCloudGateway::class));

        Http::assertNothingSent();

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('whatsapp_paused', $message->metadata['failure_reason'] ?? null);
    }

    public function test_superadmin_explicit_phone_webhook_unsubscribe_is_disabled_and_protects_waba_subscriptions(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'SuperAdmin Meta Resto',
            'slug' => 'superadmin-meta-resto',
            'phone' => '+923001234567',
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'waba_shared_777',
            'meta_phone_number_id' => 'phone_target_888',
            'meta_access_token' => 'meta_admin_token_999',
        ]);

        Http::fake();

        $res = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/unsubscribe-phone");

        $res->assertStatus(422);
        $res->assertJsonPath('error.code', 'META_UNSUBSCRIBE_UNSUPPORTED');
        $this->assertStringContainsString('does not support phone-level webhook unsubscription', $res->json('error.message'));

        // Verified: Zero HTTP calls sent to Meta Graph API, WABA webhooks NEVER touched
        Http::assertNothingSent();
    }

    public function test_queued_process_conversation_message_skips_ai_when_connection_is_paused_or_disconnected(): void
    {
        $business = Business::create([
            'name' => 'Queued AI Resto',
            'slug' => 'queued-ai-resto',
            'phone' => '+923001234567',
            'is_active' => true,
        ]);
        $business->update(['metadata' => ['effective_tier' => 'scale', 'ai_enabled' => true]]);

        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'paused',
            'meta_waba_id' => 'waba_queued_111',
            'meta_phone_number_id' => 'phone_queued_222',
            'meta_access_token' => 'token_queued_333',
        ]);

        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Queued Cust',
            'phone' => '+923005556677',
        ]);

        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'open',
            'handling_mode' => 'ai',
            'channel' => 'whatsapp',
        ]);

        $message = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'client_queued_turn_001',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'What is on your menu?',
            'status' => 'received',
            'turn_sequence' => 1,
        ]);

        $mockEngine = $this->createMock(\App\Domain\AI\Contracts\ChatbotEngine::class);
        $mockEngine->expects($this->never())->method('respond');

        $job = new ProcessConversationMessage($conversation->id, $message->id);
        $job->handle($mockEngine);

        // Turn claim completed normally without dispatching outbound reply
        $this->assertEquals(1, $conversation->fresh()->last_processed_inbound_sequence);
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
        ]);
    }

    public function test_superadmin_explicit_phone_deregister_requires_confirmation_and_reports_truthfully(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Deregister Test Resto',
            'slug' => 'deregister-test-resto',
            'phone' => '+923001234567',
        ]);
        WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_dereg_555',
            'meta_access_token' => 'meta_dereg_token',
        ]);

        // 1. Missing confirmation rejected
        $rejectRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/deregister", []);
        $rejectRes->assertStatus(422);

        // 2. Provider error reported truthfully followed by success via sequence
        Http::fake([
            'https://graph.facebook.com/*/phone_dereg_555/deregister' => Http::sequence()
                ->push([
                    'error' => [
                        'message' => 'Rate limit exceeded for deregister',
                        'code' => 100,
                    ],
                ], 400)
                ->push(['success' => true], 200),
        ]);

        $failRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/deregister", [
                'confirm_deregister' => true,
            ]);

        $failRes->assertStatus(400);
        $failRes->assertJsonPath('error.code', 'META_DEREGISTER_FAILED');
        $failRes->assertJsonPath('error.message', 'Rate limit exceeded for deregister');

        // 3. Successful deregister
        $succRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/deregister", [
                'confirm_deregister' => true,
            ]);

        $succRes->assertStatus(200);
        $succRes->assertJsonPath('data.message', 'Meta phone number deregistered successfully.');
    }

    public function test_superadmin_explicit_token_revocation_protects_system_user_token(): void
    {
        config(['services.meta.system_user_token' => 'system_token_critical_global_123']);
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Revoke Token Resto',
            'slug' => 'revoke-token-resto',
            'phone' => '+923001234567',
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_tok_111',
            'meta_access_token' => 'system_token_critical_global_123',
        ]);

        Http::fake();

        // 1. Missing confirm_revoke fails with 422
        $noConfirmRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/revoke-token", []);
        $noConfirmRes->assertStatus(422);

        // 2. Attempt to revoke system user token fails with 422 and makes 0 Http calls
        $sysRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/revoke-token", [
                'confirm_revoke' => true,
            ]);

        $sysRes->assertStatus(422);
        $sysRes->assertJsonPath('error.code', 'META_REVOKE_FAILED');
        $this->assertStringContainsString('protected', $sysRes->json('error.message'));
        Http::assertNothingSent();

        // 3. Revoke custom merchant token succeeds
        $connection->update(['meta_access_token' => 'custom_merchant_token_456']);
        Http::fake([
            'https://graph.facebook.com/*/me/permissions' => Http::response(['success' => true], 200),
        ]);

        $succRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/meta/revoke-token", [
                'confirm_revoke' => true,
            ]);

        $succRes->assertStatus(200);
        $succRes->assertJsonPath('data.message', 'Meta access token revoked successfully.');
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/me/permissions') && $request->method() === 'DELETE';
        });
    }

    public function test_superadmin_clean_disconnect_is_local_only(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'SA Clean Disconnect Resto',
            'slug' => 'sa-clean-disconnect-resto',
            'phone' => '+923001234567',
        ]);
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'waba_sa_111',
            'meta_phone_number_id' => 'phone_sa_222',
            'meta_access_token' => 'token_sa_333',
        ]);

        Http::fake();

        $res = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/whatsapp/disconnect");

        $res->assertStatus(200);
        Http::assertNothingSent();

        $connection->refresh();
        $this->assertSame('disconnected', $connection->status);
        $this->assertSame('waba_sa_111', $connection->meta_waba_id);
        $this->assertSame('phone_sa_222', $connection->meta_phone_number_id);
    }

    public function test_shared_waba_between_two_businesses_routes_inbound_by_exact_phone_number_id(): void
    {
        $bizA = Business::create([
            'name' => 'Shared WABA Resto A',
            'slug' => 'shared-waba-resto-a',
            'phone' => '+923001111111',
            'is_active' => true,
        ]);
        $connA = WhatsAppConnection::create([
            'business_id' => $bizA->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'shared_waba_999',
            'meta_phone_number_id' => 'phone_a_111',
            'display_phone_number' => '+923001111111',
        ]);

        $bizB = Business::create([
            'name' => 'Shared WABA Resto B',
            'slug' => 'shared-waba-resto-b',
            'phone' => '+923002222222',
            'is_active' => true,
        ]);
        $connB = WhatsAppConnection::create([
            'business_id' => $bizB->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_waba_id' => 'shared_waba_999',
            'meta_phone_number_id' => 'phone_b_222',
            'display_phone_number' => '+923002222222',
        ]);

        // 1. Inbound message for phone A routes exclusively to Business A
        $payloadA = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'shared_waba_999',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '923001111111',
                                    'phone_number_id' => 'phone_a_111',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Customer A'],
                                        'wa_id' => '923111111111',
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923111111111',
                                        'id' => 'wamid.HBgLMTEwA',
                                        'timestamp' => '1710000001',
                                        'text' => ['body' => 'Hello Resto A'],
                                        'type' => 'text',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $appSecret = config('services.meta.app_secret') ?: env('META_APP_SECRET', 'test_app_secret');
        $rawPayloadA = json_encode($payloadA);
        $signatureA = 'sha256='.hash_hmac('sha256', $rawPayloadA, $appSecret);

        $resA = $this->postMetaWebhook($payloadA);
        $resA->assertStatus(200);

        $this->assertDatabaseHas('messages', [
            'business_id' => $bizA->id,
            'content' => 'Hello Resto A',
            'whatsapp_message_id' => 'wamid.HBgLMTEwA',
        ]);
        $this->assertDatabaseMissing('messages', [
            'business_id' => $bizB->id,
            'content' => 'Hello Resto A',
        ]);

        // 2. Ambiguous WABA-only event without phone number ID is ignored and does not route to arbitrary business
        $ambiguousPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'shared_waba_999',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'messages' => [
                                    [
                                        'from' => '923333333333',
                                        'id' => 'wamid.AMBIGUOUS_999',
                                        'timestamp' => '1710000002',
                                        'text' => ['body' => 'Ambiguous msg'],
                                        'type' => 'text',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resAmb = $this->postMetaWebhook($ambiguousPayload);
        $resAmb->assertStatus(200);
        $this->assertDatabaseMissing('messages', [
            'whatsapp_message_id' => 'wamid.AMBIGUOUS_999',
        ]);

        // 3. Ambiguous shared-WABA uninstall event does not wipe either business's credentials
        $uninstallPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'shared_waba_999',
                    'changes' => [
                        [
                            'field' => 'account_update',
                            'value' => [
                                'event' => 'PARTNER_APP_UNINSTALLED',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $resUninst = $this->postMetaWebhook($uninstallPayload);
        $resUninst->assertStatus(200);

        $connA->refresh();
        $connB->refresh();
        $this->assertSame('connected', $connA->status);
        $this->assertSame('phone_a_111', $connA->meta_phone_number_id);
        $this->assertSame('connected', $connB->status);
        $this->assertSame('phone_b_222', $connB->meta_phone_number_id);
    }

    public function test_multi_connection_isolation_and_ambiguous_ownership_fail_closed(): void
    {
        $business = Business::create([
            'name' => 'Multi-Conn Resto',
            'slug' => 'multi-conn-resto',
            'phone' => '+923005555555',
            'is_active' => true,
        ]);

        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Multi-Conn Customer',
            'phone' => '+923119999999',
        ]);

        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        // Connection 1: Paused
        $conn1 = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'baileys',
            'status' => 'paused',
            'phone_number_id' => '+923005555551',
        ]);

        // Connection 2: Connected
        $conn2 = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'meta_phone_5552',
            'meta_access_token' => 'custom_merchant_token_5552',
            'display_phone_number' => '+923005555552',
        ]);

        // 1. Message bound to Connection 1 (paused) fails closed with whatsapp_paused,
        // and does NOT let Connection 2 (connected) bypass Connection 1!
        $clientMsgId1 = (string) \Illuminate\Support\Str::uuid();
        $msg1 = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMsgId1,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Replying on paused connection',
            'status' => 'queued',
            'metadata' => [
                'connection_id' => (string) $conn1->id,
            ],
        ]);

        $job1 = new SendWhatsAppMessage(
            $business->id,
            '+923119999999',
            'Replying on paused connection',
            [
                'client_message_id' => $clientMsgId1,
                'connection_id' => (string) $conn1->id,
            ]
        );

        $gateway = app(\App\Domain\WhatsApp\Contracts\WhatsAppGateway::class);
        $job1->handle($gateway);

        $msg1->refresh();
        $this->assertSame('failed', $msg1->status);
        $this->assertSame('whatsapp_paused', $msg1->metadata['failure_reason'] ?? null);

        // 2. Ambiguous connection ownership (>1 connections exist and no connection_id bound) fails closed
        $clientMsgId2 = (string) \Illuminate\Support\Str::uuid();
        $msg2 = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => $clientMsgId2,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'Ambiguous reply without connection_id',
            'status' => 'queued',
            'metadata' => [],
        ]);

        $job2 = new SendWhatsAppMessage(
            $business->id,
            '+923119999999',
            'Ambiguous reply without connection_id',
            [
                'client_message_id' => $clientMsgId2,
            ]
        );

        $job2->handle($gateway);

        $msg2->refresh();
        $this->assertSame('failed', $msg2->status);
        $this->assertSame('ambiguous_connection_ownership', $msg2->metadata['failure_reason'] ?? null);

        // 3. Test conversation bypasses external gateway cleanly
        $jobTest = new SendWhatsAppMessage(
            $business->id,
            'customer@test.local',
            'Test message',
            [
                'client_message_id' => (string) \Illuminate\Support\Str::uuid(),
            ]
        );
        $jobTest->handle($gateway);
        // Exits cleanly without exceptions or changing status
        $this->assertTrue(true);
    }

    public function test_merchant_pause_and_disconnect_multi_connection_selection(): void
    {
        $business = Business::create([
            'name' => 'Selection Resto',
            'slug' => 'selection-resto',
            'phone' => '+923007777777',
        ]);
        $owner = User::factory()->create();
        $business->users()->attach($owner->id, ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'owner']);

        $conn1 = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'baileys',
            'status' => 'connected',
            'phone_number_id' => '+923007777771',
        ]);

        $conn2 = WhatsAppConnection::create([
            'business_id' => $business->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_meta_7772',
            'meta_access_token' => 'custom_merchant_token_7772',
        ]);

        // 1. Pause without connection_id fails with 400 because target is ambiguous
        $resAmbPause = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/whatsapp/pause');

        $resAmbPause->assertStatus(400);
        $resAmbPause->assertJsonPath('error.code', 'PAUSE_FAILED');

        // 2. Pause with connection_id targets the specific connection
        $resPause = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/whatsapp/pause', [
                'connection_id' => (string) $conn2->id,
            ]);

        $resPause->assertStatus(200);
        $conn2->refresh();
        $conn1->refresh();
        $this->assertSame('paused', $conn2->status);
        $this->assertSame('connected', $conn1->status);

        // 3. Disconnect without connection_id fails with 400 because target is ambiguous
        $resAmbDisc = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->deleteJson('/api/v1/whatsapp/connection');

        $resAmbDisc->assertStatus(400);
        $resAmbDisc->assertJsonPath('error.code', 'DISCONNECT_FAILED');

        // 4. Disconnect with connection_id disconnects the target
        $resDisc = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->deleteJson('/api/v1/whatsapp/connection', [
                'connection_id' => (string) $conn2->id,
            ]);

        $resDisc->assertStatus(200);
        $conn2->refresh();
        $this->assertSame('disconnected', $conn2->status);
    }

    public function test_token_revocation_exclusive_ownership_and_provenance_validation(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $biz1 = Business::create([
            'name' => 'Revoke Provenance Resto 1',
            'slug' => 'revoke-prov-resto-1',
            'phone' => '+923008888881',
        ]);
        $conn1 = WhatsAppConnection::create([
            'business_id' => $biz1->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_prov_1',
            'meta_access_token' => 'invalid_unsupported_token_format',
        ]);

        Http::fake();

        // 1. Unsupported token provenance / type fails with 422 META_REVOKE_UNSUPPORTED with 0 HTTP calls
        $unsupportedRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$biz1->id}/whatsapp/meta/revoke-token", [
                'confirm_revoke' => true,
            ]);

        $unsupportedRes->assertStatus(422);
        $unsupportedRes->assertJsonPath('error.code', 'META_REVOKE_UNSUPPORTED');
        $this->assertStringContainsString('unsupported token type or unverified OAuth provenance', $unsupportedRes->json('error.message'));
        Http::assertNothingSent();

        // 2. Token shared across two connections fails with 422 META_REVOKE_UNSUPPORTED with 0 HTTP calls
        $biz2 = Business::create([
            'name' => 'Revoke Provenance Resto 2',
            'slug' => 'revoke-prov-resto-2',
            'phone' => '+923008888882',
        ]);
        $sharedToken = 'EAAB_shared_merchant_token_across_conns_123';
        $conn1->update(['meta_access_token' => $sharedToken]);
        $conn2 = WhatsAppConnection::create([
            'business_id' => $biz2->id,
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'meta_phone_number_id' => 'phone_prov_2',
            'meta_access_token' => $sharedToken,
        ]);

        $sharedRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$biz1->id}/whatsapp/meta/revoke-token", [
                'confirm_revoke' => true,
            ]);

        $sharedRes->assertStatus(422);
        $sharedRes->assertJsonPath('error.code', 'META_REVOKE_UNSUPPORTED');
        $this->assertStringContainsString('shared across multiple connections', $sharedRes->json('error.message'));
        Http::assertNothingSent();

        // 3. Exclusive valid token starting with EAAB succeeds
        $conn2->update(['meta_access_token' => 'EAAC_different_token_456']);
        Http::fake([
            'https://graph.facebook.com/*/me/permissions' => Http::response(['success' => true], 200),
        ]);

        $succRes = $this->actingAs($superAdmin)
            ->postJson("/api/v1/superadmin/businesses/{$biz1->id}/whatsapp/meta/revoke-token", [
                'confirm_revoke' => true,
            ]);

        $succRes->assertStatus(200);
        $succRes->assertJsonPath('data.message', 'Meta access token revoked successfully.');
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/me/permissions') && $request->method() === 'DELETE';
        });
    }
}

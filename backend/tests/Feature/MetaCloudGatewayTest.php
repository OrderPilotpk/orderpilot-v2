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

    public function test_meta_webhook_verification_returns_challenge(): void
    {
        $response = $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'orderpilot_meta_webhook_secret_2026',
            'hub_challenge' => 'test_challenge_12345',
        ]));

        $response->assertStatus(200);
        $this->assertEquals('test_challenge_12345', $response->getContent());
    }

    public function test_meta_webhook_verification_fails_with_invalid_token(): void
    {
        $response = $this->get('/api/v1/whatsapp/meta-webhook?' . http_build_query([
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'wrong_token',
            'hub_challenge' => 'test_challenge_12345',
        ]));

        $response->assertStatus(403);
    }

    public function test_meta_connect_saves_connection_and_enables_coex(): void
    {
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

        $response = $this->postJson('/api/v1/whatsapp/meta-webhook', $webhookPayload);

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

        $response = $this->postJson('/api/v1/whatsapp/meta-webhook', $webhookPayload);

        $response->assertStatus(200);

        $message = \App\Models\Message::where('whatsapp_message_id', 'wamid.META_AUDIO_MSG_123')->first();
        $this->assertNotNull($message);
        $this->assertEquals('audio', $message->message_type);
        $this->assertEquals('🎤 [Voice Note / Audio Message]', $message->content);
        $this->assertArrayHasKey('audio_base64', $message->metadata);
        $this->assertEquals(base64_encode('DUMMY_OPUS_AUDIO_BYTES_FROM_META'), $message->metadata['audio_base64']);
    }
}

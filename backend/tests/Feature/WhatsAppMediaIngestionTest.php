<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppMediaIngestionTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Media Safety Test Restaurant',
            'slug' => 'media-safety-restaurant',
            'type' => 'restaurant',
            'phone' => '+923001112233',
        ]);
        \App\Models\BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => 'media-test-session',
            'transport' => 'meta_cloud',
            'status' => 'connected',
            'phone_number_id' => '923001112233',
            'meta_phone_number_id' => '923001112233',
            'meta_access_token' => 'test_meta_token',
        ]);

        config([
            'services.meta.webhook_verify_token' => 'test_verify_token',
            'services.meta.app_secret' => 'test_meta_app_secret',
        ]);
    }

    private function postMetaWebhook(array $payload): \Illuminate\Testing\TestResponse
    {
        $rawBody = json_encode($payload);
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $rawBody, 'test_meta_app_secret'),
        ];
        return $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], $headers, $rawBody);
    }

    public function test_oversized_audio_payload_is_rejected_without_decoding(): void
    {
        // MAX_VOICE_BASE64_LENGTH = 23068672. Create a string slightly over limit
        // Using string repeat with length just over limit
        $oversizedBase64 = str_repeat('A', GatewayEventProcessor::MAX_VOICE_BASE64_LENGTH + 10);

        $payload = [
            'event_id' => 'evt_oversized_audio_01',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_OVERSIZED_01',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'audio',
                'content' => '',
                'audio' => [
                    'base64' => $oversizedBase64,
                    'seconds' => 120,
                    'mimeType' => 'audio/ogg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $processor = app(GatewayEventProcessor::class);
        $result = $processor->process($payload);

        $this->assertEquals('processed', $result['status']);
        $message = Message::where('whatsapp_message_id', 'WAMID_OVERSIZED_01')->first();
        $this->assertNotNull($message);
        $this->assertEquals('payload_too_large', $message->metadata['media_error'] ?? null);
        $this->assertArrayNotHasKey('voice_file_path', $message->metadata);
    }

    public function test_executable_and_script_payloads_are_rejected(): void
    {
        // 1. Windows MZ executable signature
        $mzPayload = base64_encode("MZ\x90\x00\x03\x00\x00\x00malicious_windows_executable");
        $processor = app(GatewayEventProcessor::class);

        $payload1 = [
            'event_id' => 'evt_exec_mz_01',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_EXEC_MZ',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'audio',
                'content' => '',
                'audio' => [
                    'base64' => $mzPayload,
                    'seconds' => 10,
                    'mimeType' => 'audio/ogg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $result1 = $processor->process($payload1);
        $this->assertEquals('processed', $result1['status']);
        $msg1 = Message::where('whatsapp_message_id', 'WAMID_EXEC_MZ')->first();
        $this->assertNotNull($msg1);
        $this->assertEquals('invalid_media_signature', $msg1->metadata['media_error'] ?? null);
        $this->assertArrayNotHasKey('voice_file_path', $msg1->metadata);

        // 2. Linux ELF executable signature in image
        $elfPayload = base64_encode("\x7fELF\x02\x01\x01\x00malicious_linux_binary");
        $payload2 = [
            'event_id' => 'evt_exec_elf_01',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_EXEC_ELF',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'image',
                'content' => '',
                'image' => [
                    'base64' => $elfPayload,
                    'mimeType' => 'image/jpeg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $result2 = $processor->process($payload2);
        $this->assertEquals('processed', $result2['status']);
        $msg2 = Message::where('whatsapp_message_id', 'WAMID_EXEC_ELF')->first();
        $this->assertNotNull($msg2);
        $this->assertEquals('invalid_media_signature', $msg2->metadata['media_error'] ?? null);

        // 3. PHP script injection in document
        $phpPayload = base64_encode("<?php phpinfo(); ?>");
        $payload3 = [
            'event_id' => 'evt_exec_php_01',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_EXEC_PHP',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'document',
                'content' => '',
                'document' => [
                    'base64' => $phpPayload,
                    'mimeType' => 'application/pdf',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $result3 = $processor->process($payload3);
        $this->assertEquals('processed', $result3['status']);
        $msg3 = Message::where('whatsapp_message_id', 'WAMID_EXEC_PHP')->first();
        $this->assertNotNull($msg3);
        $this->assertEquals('invalid_media_signature', $msg3->metadata['media_error'] ?? null);
    }

    public function test_valid_audio_image_and_document_signatures_are_accepted(): void
    {
        $processor = app(GatewayEventProcessor::class);

        // Valid Ogg audio
        $oggPayload = base64_encode("OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00valid_audio_stream");
        $result = $processor->process([
            'event_id' => 'evt_valid_ogg',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_VALID_OGG',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'audio',
                'content' => '',
                'audio' => [
                    'base64' => $oggPayload,
                    'seconds' => 4,
                    'mimeType' => 'audio/ogg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ]);
        $this->assertEquals('processed', $result['status']);
        $msg = Message::where('whatsapp_message_id', 'WAMID_VALID_OGG')->first();
        $this->assertNotNull($msg);
        $this->assertArrayHasKey('voice_file_path', $msg->metadata);
        $this->assertFileExists($msg->metadata['voice_file_path']);
        @unlink($msg->metadata['voice_file_path']);

        // Valid JPEG image
        $jpegPayload = base64_encode("\xFF\xD8\xFF\xE0\x00\x10JFIFvalid_jpeg_stream");
        $result = $processor->process([
            'event_id' => 'evt_valid_jpg',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_VALID_JPG',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'image',
                'content' => '',
                'image' => [
                    'base64' => $jpegPayload,
                    'mimeType' => 'image/jpeg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ]);
        $this->assertEquals('processed', $result['status']);
        $msg = Message::where('whatsapp_message_id', 'WAMID_VALID_JPG')->first();
        $this->assertNotNull($msg);
        $this->assertArrayHasKey('media_path', $msg->metadata);
        $storedPath = storage_path('app/private/' . $msg->metadata['media_path']);
        $this->assertFileExists($storedPath);
        @unlink($storedPath);

        // Valid PDF document
        $pdfPayload = base64_encode("%PDF-1.4\nvalid_pdf_stream\n%%EOF");
        $result = $processor->process([
            'event_id' => 'evt_valid_pdf',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_VALID_PDF',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'document',
                'content' => '',
                'document' => [
                    'base64' => $pdfPayload,
                    'mimeType' => 'application/pdf',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ]);
        $this->assertEquals('processed', $result['status']);
        $msg = Message::where('whatsapp_message_id', 'WAMID_VALID_PDF')->first();
        $this->assertNotNull($msg);
        $this->assertArrayHasKey('media_path', $msg->metadata);
        $storedPath = storage_path('app/private/' . $msg->metadata['media_path']);
        $this->assertFileExists($storedPath);
        @unlink($storedPath);
    }

    public function test_path_traversal_is_sanitized_to_private_storage(): void
    {
        $oggPayload = base64_encode("OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00valid_audio_stream");
        $processor = app(GatewayEventProcessor::class);

        $result = $processor->process([
            'event_id' => 'evt_traversal_test',
            'event_type' => 'message.received',
            'session_id' => 'media-test-session',
            'payload' => [
                'whatsapp_message_id' => '../../etc/passwd_exploit',
                'from_phone' => '+923009998877',
                'remote_jid' => '923009998877@s.whatsapp.net',
                'message_type' => 'audio',
                'content' => '',
                'audio' => [
                    'base64' => $oggPayload,
                    'seconds' => 4,
                    'mimeType' => 'audio/ogg',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ]);

        $this->assertEquals('processed', $result['status']);
        $msg = Message::where('whatsapp_message_id', '../../etc/passwd_exploit')->first();
        $this->assertNotNull($msg);
        $filePath = $msg->metadata['voice_file_path'];

        // File path must be contained inside storage/app/private/whatsapp_media/{business_id}/
        $expectedPrefix = storage_path("app/private/whatsapp_media/{$this->business->id}");
        $this->assertStringStartsWith($expectedPrefix, $filePath);
        $this->assertStringNotContainsString('../', $filePath);
        $this->assertFileExists($filePath);
        @unlink($filePath);
    }

    public function test_native_chatbot_engine_loads_audio_on_demand_from_private_storage(): void
    {
        // Set voice_ordering feature on business
        $this->business->metadata = array_merge($this->business->metadata ?? [], [
            'feature_overrides' => [
                'voice_ordering' => ['enabled' => true],
            ],
        ]);
        $this->business->save();

        // Create private audio file on disk
        $privateDir = storage_path("app/private/whatsapp_media/{$this->business->id}");
        if (! file_exists($privateDir)) {
            mkdir($privateDir, 0755, true);
        }
        $rawAudioData = "OggS\x00\x02\x00\x00\x00\x00\x00\x00\x00\x00sample_ondemand_audio_data";
        $fileName = "voice_{$this->business->id}_ondemand_test.ogg";
        $fullPath = "{$privateDir}/{$fileName}";
        file_put_contents($fullPath, $rawAudioData);

        $customer = \App\Models\Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Voice Customer',
            'phone' => '+923001234567',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'customer_phone' => '+923001234567',
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        // Message has relative media_path and NO audio_base64
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'sender_id' => '923001234567',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'media_path' => "whatsapp_media/{$this->business->id}/{$fileName}",
                'voice_file_path' => $fullPath,
                'audio_mime_type' => 'audio/ogg',
                // Explicitly no audio_base64 to test on-demand resolution
            ],
        ]);

        $mockLlm = $this->createMock(AiLlmClient::class);
        $mockLlm->expects($this->once())
            ->method('generateContent')
            ->with(
                $this->callback(function ($messages) use ($rawAudioData) {
                    $userMessage = collect($messages)->first(fn ($m) => $m instanceof \App\Domain\AI\DTOs\AiMessage && $m->role === 'user');
                    if (! $userMessage) return false;

                    $audioPart = collect($userMessage->parts)->first(fn ($p) => $p instanceof \App\Domain\AI\DTOs\AiMessagePart && $p->type === 'audio');
                    if (! $audioPart) return false;

                    return $audioPart->base64Data === base64_encode($rawAudioData);
                }),
                $this->anything(),
                $this->anything()
            )
            ->willReturn(new \App\Domain\AI\DTOs\AiLlmResponse(
                text: 'I understood your voice note',
                httpStatus: 200,
                latencyMs: 50
            ));

        $runtime = new \App\Domain\AI\Runtime\AgentRuntime($mockLlm, app(\App\Domain\AI\Tools\AiToolRegistry::class));
        $engine = new NativeChatbotEngine($runtime, app(\App\Domain\AI\Profiles\AiProfileResolver::class));

        $response = $engine->respond($conversation, $message, [
            'diagnostic_read_only' => true,
        ]);

        if (! $response['success']) {
            dump($response['error']);
        }
        $this->assertTrue($response['success']);
        $this->assertEquals('I understood your voice note', $response['reply']);
        @unlink($fullPath);
    }

    public function test_meta_webhook_handles_download_failure_gracefully_with_prompt_200(): void
    {
        // Fake Meta Cloud API failure for media URL lookup
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['error' => 'Media not found'], 404),
        ]);

        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WHATSAPP_BUSINESS_ACCOUNT_ID',
                    'changes' => [
                        [
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '15550001',
                                    'phone_number_id' => '923001112233',
                                ],
                                'contacts' => [
                                    [
                                        'profile' => ['name' => 'Test Customer'],
                                        'wa_id' => '923009998877',
                                    ],
                                ],
                                'messages' => [
                                    [
                                        'from' => '923009998877',
                                        'id' => 'wamid.HBgLMjYwMTA0NDUzMTIVAgASGCBEMUNB',
                                        'timestamp' => '1710000000',
                                        'type' => 'audio',
                                        'audio' => [
                                            'id' => 'invalid_media_id_999',
                                            'mime_type' => 'audio/ogg',
                                        ],
                                    ],
                                ],
                            ],
                            'field' => 'messages',
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->postMetaWebhook($webhookPayload);

        // Webhook must promptly return HTTP 200 EVENT_RECEIVED
        $response->assertStatus(200);
        $response->assertJson(['status' => 'success']);

        // Inbound message is persisted with media_status recorded as download_failed
        $msg = Message::where('whatsapp_message_id', 'wamid.HBgLMjYwMTA0NDUzMTIVAgASGCBEMUNB')->first();
        $this->assertNotNull($msg);
        $this->assertEquals('download_failed', $msg->metadata['media_status'] ?? null);
        $this->assertEquals('invalid_media_id_999', $msg->metadata['media_id'] ?? null);
    }
}

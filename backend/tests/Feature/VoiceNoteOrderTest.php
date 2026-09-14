<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Runtime\AgentRuntime;

use App\Models\Business;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Services\GatewayEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VoiceNoteOrderTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private WhatsAppConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Voice Test Restaurant',
            'slug' => 'voice-test-restaurant',
            'type' => 'restaurant',
            'phone' => '+923001234567',
        ]);
        \App\Models\BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $this->connection = WhatsAppConnection::create([
            'business_id' => $this->business->id,
            'session_id' => 'voice-test-session',
            'status' => 'connected',
            'phone_number_id' => '923001234567',
        ]);
    }

    public function test_inbound_voice_note_webhook_saves_audio_metadata_and_voice_file(): void
    {
        $dummyAudioBase64 = base64_encode('OggS_DUMMY_OPUS_AUDIO_HEADER_DATA_STREAM_TEST');

        $payload = [
            'event_id' => 'evt_voice_001',
            'event_type' => 'message.received',
            'session_id' => 'voice-test-session',
            'payload' => [
                'whatsapp_message_id' => 'WAMID_VOICE_999',
                'from_phone' => '+923361815141',
                'remote_jid' => '923361815141@s.whatsapp.net',
                'message_type' => 'audio',
                'content' => '',
                'audio' => [
                    'base64' => $dummyAudioBase64,
                    'seconds' => 5,
                    'ptt' => true,
                    'mimeType' => 'audio/ogg; codecs=opus',
                ],
                'timestamp' => now()->timestamp * 1000,
            ],
        ];

        $processor = app(GatewayEventProcessor::class);
        $result = $processor->process($payload);

        $this->assertEquals('processed', $result['status']);

        $message = Message::where('whatsapp_message_id', 'WAMID_VOICE_999')->first();
        $this->assertNotNull($message);
        $this->assertEquals('audio', $message->message_type);
        $this->assertEquals('🎤 [Voice Note / Audio Message]', $message->content);
        $this->assertArrayHasKey('audio_base64', $message->metadata);
        $this->assertArrayHasKey('voice_file_path', $message->metadata);
        $this->assertEquals($dummyAudioBase64, $message->metadata['audio_base64']);

        $filePath = $message->metadata['voice_file_path'];
        $this->assertFileExists($filePath);

        // Clean up test file
        if (file_exists($filePath)) {
            @unlink($filePath);
        }
    }

    public function test_agent_runtime_includes_multimodal_audio_in_contents(): void
    {
        $mockClient = $this->createMock(GeminiLlmClient::class);
        $mockClient->expects($this->once())
            ->method('generateContent')
            ->with(
                $this->callback(function ($contents) {
                    // Find user message in contents
                    $userContent = collect($contents)->firstWhere('role', 'user');
                    if (!$userContent) return false;

                    $inlinePart = collect($userContent['parts'])->firstWhere('inlineData', '!==', null);
                    if (!$inlinePart) return false;

                    return $inlinePart['inlineData']['mimeType'] === 'audio/ogg'
                        && $inlinePart['inlineData']['data'] === 'TEST_BASE64_AUDIO';
                }),
                $this->anything(),
                $this->anything()
            )
            ->willReturn([
                'text' => 'Order processed from voice note!',
                'function_calls' => [],
                'raw_content' => null,
                'raw_response' => [],
                'http_status' => 200,
                'latency_ms' => 120,
            ]);

        $runtime = new AgentRuntime($mockClient, app(\App\Domain\AI\Tools\AiToolRegistry::class));

        $context = [
            'business_id' => $this->business->id,
            'audio_base64' => 'TEST_BASE64_AUDIO',
            'audio_mime_type' => 'audio/ogg',
        ];

        $result = $runtime->run(
            'System Prompt Test',
            [],
            '🎤 Voice message',
            $context
        );

        $this->assertEquals('Order processed from voice note!', $result['reply']);
    }
}

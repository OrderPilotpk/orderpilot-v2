<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\GeminiSpeechToTextClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiSpeechToTextClient;
use App\Domain\AI\Clients\SageMakerSpeechToTextClient;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\AiSpeechToTextClient;
use App\Domain\AI\Data\AiSpeechTranscription;
use App\Domain\AI\DTOs\AiLlmResponse;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Aws\SageMakerRuntime\SageMakerRuntimeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class ManagedVoiceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Conversation $conversation;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Voice Migration Test Store',
            'slug' => 'voice-migration-test-store',
            'type' => 'restaurant',
            'phone' => '+923000000000',
            'metadata' => [
                'ai_languages' => [
                    'english' => true,
                    'urdu' => false,
                    'romanUrdu' => true,
                    'sindhi' => true,
                ],
                'features' => ['voice_ordering' => true],
            ],
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '+923001112223',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);
    }

    public function test_sagemaker_client_success_persists_telemetry(): void
    {
        $mockAwsClient = $this->getMockBuilder(SageMakerRuntimeClient::class)
            ->disableOriginalConstructor()
            ->addMethods(['invokeEndpoint'])
            ->getMock();

        $mockAwsClient->expects($this->once())
            ->method('invokeEndpoint')
            ->with($this->callback(function ($params) {
                return $params['EndpointName'] === 'orderpilot-voice-asr-staging'
                    && str_contains($params['Body'], 'dGVzdF9hdWRpb19kYXRh');
            }))
            ->willReturn(new \Aws\Result([
                'Body' => json_encode([
                    'text' => 'Do you deliver to Qasimabad?',
                    'model' => 'omniASR_CTC_300M_v2',
                    'duration_seconds' => 12.5,
                    'chunk_count' => 1,
                ]),
            ]));

        $client = new SageMakerSpeechToTextClient($mockAwsClient, 'orderpilot-voice-asr-staging', 'omniASR_CTC_300M_v2');

        $meteringContext = new AiProviderCallContext($this->business->id, null, (string) $this->conversation->id, 'managed', null, null, 'apac.amazon.nova-lite-v1:0');
        $transcription = $client->transcribe(base64_encode('test_audio_data'), 'audio/ogg', $meteringContext);

        $this->assertEquals('Do you deliver to Qasimabad?', $transcription->text);
        $this->assertEquals('sagemaker', $transcription->provider);
        $this->assertEquals('omniASR_CTC_300M_v2', $transcription->model);

        $call = AiProviderCall::where('business_id', $this->business->id)->first();
        $this->assertNotNull($call);
        $this->assertEquals('sagemaker', $call->provider);
        $this->assertEquals('speech_to_text', $call->call_type);
        $this->assertEquals('managed', $call->provider_mode);
        $this->assertEquals('omniASR_CTC_300M_v2', $call->actual_model);
        $this->assertEquals('success', $call->status);
        $this->assertEquals('finalized', $call->metering_state);
        $this->assertEquals('unresolved', $call->cost_status);
        $this->assertEquals(12.5, $call->raw_usage_metadata['audio_seconds']);
    }

    public function test_sagemaker_client_rejects_empty_or_invalid_base64(): void
    {
        $client = new SageMakerSpeechToTextClient(null, 'orderpilot-voice-asr-staging');

        $this->expectException(InvalidArgumentException::class);
        $client->transcribe('', 'audio/ogg');
    }

    public function test_mode_aware_speech_client_routes_managed_to_sagemaker_and_byok_to_gemini(): void
    {
        $mockSageMaker = $this->createMock(SageMakerSpeechToTextClient::class);
        $mockSageMaker->expects($this->once())
            ->method('transcribe')
            ->willReturn(new AiSpeechTranscription('Managed transcript', 'sagemaker', 'omniASR_CTC_300M_v2'));

        $mockGemini = $this->createMock(GeminiSpeechToTextClient::class);
        $mockGemini->expects($this->once())
            ->method('transcribe')
            ->willReturn(new AiSpeechTranscription('BYOK transcript', 'gemini', 'gemini-1.5-flash'));

        $router = new ModeAwareAiSpeechToTextClient($mockSageMaker, $mockGemini);

        $managedCtx = new AiProviderCallContext($this->business->id, null, (string) $this->conversation->id, BusinessAiSetting::PROVIDER_MODE_MANAGED);
        $res1 = $router->transcribe(base64_encode('audio1'), 'audio/ogg', $managedCtx);
        $this->assertEquals('Managed transcript', $res1->text);

        $byokCtx = new AiProviderCallContext($this->business->id, null, (string) $this->conversation->id, BusinessAiSetting::PROVIDER_MODE_BUSINESS_API);
        $res2 = $router->transcribe(base64_encode('audio2'), 'audio/ogg', $byokCtx);
        $this->assertEquals('BYOK transcript', $res2->text);
    }

    public function test_managed_voice_pipeline_uses_sagemaker_transcript_and_bedrock_text_with_zero_gemini_calls(): void
    {
        $mockSpeechClient = $this->createMock(AiSpeechToTextClient::class);
        $mockSpeechClient->expects($this->once())
            ->method('transcribe')
            ->willReturn(new AiSpeechTranscription(
                text: 'Do you deliver to Qasimabad? Also, according to your restaurant information, what delivery time is mentioned?',
                provider: 'sagemaker',
                model: 'omniASR_CTC_300M_v2',
                detectedLanguage: 'en',
                durationSeconds: 15.0,
                latencyMs: 120
            ));

        $mockLlmClient = $this->createMock(AiLlmClient::class);
        $mockLlmClient->expects($this->once())
            ->method('generateContent')
            ->with(
                $this->callback(function ($messages) {
                    $userMsg = collect($messages)->first(fn ($m) => $m instanceof AiMessage && $m->role === 'user');
                    if (! $userMsg) return false;

                    $hasAudio = collect($userMsg->parts)->contains(fn ($p) => $p instanceof AiMessagePart && $p->type === 'audio');
                    $hasTranscript = collect($userMsg->parts)->contains(fn ($p) => $p instanceof AiMessagePart && $p->type === 'text' && str_contains($p->text, 'Qasimabad'));

                    return ! $hasAudio && $hasTranscript;
                }),
                $this->anything(),
                $this->anything(),
                $this->anything()
            )
            ->willReturn(new AiLlmResponse(
                text: 'Yes, we deliver to Latifabad. Delivery takes 30-45 minutes.',
                httpStatus: 200,
                provider: 'bedrock',
                model: 'apac.amazon.nova-lite-v1:0'
            ));

        $runtime = new AgentRuntime($mockLlmClient, app(AiToolRegistry::class));
        $engine = new NativeChatbotEngine(
            $runtime,
            app(\App\Domain\AI\Profiles\AiProfileResolver::class),
            speechClient: $mockSpeechClient
        );

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'audio_base64' => base64_encode('dummy_voice_audio'),
                'audio_mime_type' => 'audio/ogg; codecs=opus',
            ],
        ]);

        $response = $engine->respond($this->conversation, $incomingMessage);

        $this->assertTrue($response['success']);
        $this->assertEquals('bedrock', $response['provider']);
        $this->assertEquals('apac.amazon.nova-lite-v1:0', $response['model']);

        $incomingMessage->refresh();
        $this->assertEquals('Do you deliver to Qasimabad? Also, according to your restaurant information, what delivery time is mentioned?', $incomingMessage->metadata['voice_transcript']);
        $this->assertEquals('sagemaker', $incomingMessage->metadata['voice_transcription_provider']);
        $this->assertEquals('omniASR_CTC_300M_v2', $incomingMessage->metadata['voice_transcription_model']);

        $callCount = AiProviderCall::where('provider', 'gemini')->count();
        $this->assertEquals(0, $callCount, 'Managed voice pipeline must execute ZERO Gemini provider calls.');
    }

    public function test_disabled_voice_ordering_feature_prevents_speech_and_llm_provider_calls(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'features' => ['voice_ordering' => false],
            ]),
        ]);

        $mockSpeechClient = $this->createMock(AiSpeechToTextClient::class);
        $mockSpeechClient->expects($this->never())->method('transcribe');

        $mockLlmClient = $this->createMock(AiLlmClient::class);
        $mockLlmClient->expects($this->never())->method('generateContent');

        $runtime = new AgentRuntime($mockLlmClient, app(AiToolRegistry::class));
        $engine = new NativeChatbotEngine(
            $runtime,
            app(\App\Domain\AI\Profiles\AiProfileResolver::class),
            speechClient: $mockSpeechClient
        );

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'audio_base64' => base64_encode('dummy_audio'),
            ],
        ]);

        $response = $engine->respond($this->conversation, $incomingMessage);

        $this->assertTrue($response['success']);
        $this->assertStringContainsString('disabled', strtolower($response['reply']));

        $providerCallCount = AiProviderCall::where('business_id', $this->business->id)->count();
        $this->assertEquals(0, $providerCallCount, 'Disabled voice feature must generate zero provider calls.');
    }

    public function test_sagemaker_transcription_failure_fails_closed_without_gemini_fallback(): void
    {
        $mockSpeechClient = $this->createMock(AiSpeechToTextClient::class);
        $mockSpeechClient->expects($this->once())
            ->method('transcribe')
            ->willThrowException(new RuntimeException('SageMaker Speech-to-Text failed: Endpoint unavailable.'));

        $mockLlmClient = $this->createMock(AiLlmClient::class);
        $mockLlmClient->expects($this->never())->method('generateContent');

        $runtime = new AgentRuntime($mockLlmClient, app(AiToolRegistry::class));
        $engine = new NativeChatbotEngine(
            $runtime,
            app(\App\Domain\AI\Profiles\AiProfileResolver::class),
            speechClient: $mockSpeechClient
        );

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'audio_base64' => base64_encode('dummy_audio'),
            ],
        ]);

        $response = $engine->respond($this->conversation, $incomingMessage);

        $this->assertFalse($response['success']);
        $this->assertStringContainsString('SageMaker Speech-to-Text failed', $response['error']);

        $geminiCallCount = AiProviderCall::where('provider', 'gemini')->count();
        $this->assertEquals(0, $geminiCallCount, 'No cross-provider fallback to Gemini on SageMaker failure.');
    }

    public function test_byok_voice_uses_encrypted_gemini_key_path_and_never_sagemaker(): void
    {
        BusinessAiSetting::create([
            'business_id' => $this->business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'encrypted_api_key' => encrypt('test_encrypted_byok_gemini_key'),
            'api_key_status' => 'verified',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'Menu mein kya available hai?'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $mockResolver = $this->createMock(BusinessAiCredentialResolver::class);
        $mockResolver->expects($this->once())
            ->method('resolve')
            ->with($this->business->id)
            ->willReturn('test_encrypted_byok_gemini_key');

        $geminiClient = new GeminiSpeechToTextClient($mockResolver, 'gemini-1.5-flash');

        $meteringContext = new AiProviderCallContext(
            $this->business->id,
            null,
            (string) $this->conversation->id,
            BusinessAiSetting::PROVIDER_MODE_BUSINESS_API
        );

        $transcription = $geminiClient->transcribe(base64_encode('byok_audio_data'), 'audio/ogg', $meteringContext);

        $this->assertEquals('Menu mein kya available hai?', $transcription->text);
        $this->assertEquals('gemini', $transcription->provider);

        $call = AiProviderCall::where('business_id', $this->business->id)->where('call_type', 'speech_to_text')->first();
        $this->assertNotNull($call);
        $this->assertEquals('gemini', $call->provider);
        $this->assertEquals('business_api', $call->provider_mode);

        $sagemakerCallCount = AiProviderCall::where('provider', 'sagemaker')->count();
        $this->assertEquals(0, $sagemakerCallCount, 'BYOK voice must never invoke SageMaker.');
    }

    public function test_sindhi_voice_transcript_resolves_sindhi_language(): void
    {
        $mockSpeechClient = $this->createMock(AiSpeechToTextClient::class);
        $mockSpeechClient->expects($this->once())
            ->method('transcribe')
            ->willReturn(new AiSpeechTranscription(
                text: 'ڇا توهان قاسم آباد ۾ ڊليوري ڪندا آهيو؟',
                provider: 'sagemaker',
                model: 'omniASR_CTC_300M_v2'
            ));

        $mockLlmClient = $this->createMock(AiLlmClient::class);
        $mockLlmClient->expects($this->once())
            ->method('generateContent')
            ->willReturn(new AiLlmResponse(
                text: 'اسان قاسم آباد ۾ ڊليوري ڪندا آهيون.',
                httpStatus: 200,
                provider: 'bedrock',
                model: 'apac.amazon.nova-lite-v1:0'
            ));

        $runtime = new AgentRuntime($mockLlmClient, app(AiToolRegistry::class));
        $engine = new NativeChatbotEngine(
            $runtime,
            app(\App\Domain\AI\Profiles\AiProfileResolver::class),
            speechClient: $mockSpeechClient
        );

        $incomingMessage = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'audio',
            'content' => '🎤 [Voice Note / Audio Message]',
            'metadata' => [
                'audio_base64' => base64_encode('sindhi_audio_data'),
            ],
        ]);

        $response = $engine->respond($this->conversation, $incomingMessage);

        $this->assertTrue($response['success']);
        $this->assertEquals(CustomerLanguageResolver::LANG_SINDHI, $response['target_language']);
    }
}

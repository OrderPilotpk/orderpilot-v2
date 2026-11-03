<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\BedrockLlmClient;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\BedrockProviderCallRecorder;
use App\Models\AiProviderCall;
use App\Models\Business;
use Aws\Api\Validator;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Command;
use Aws\Exception\AwsException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use stdClass;
use Tests\TestCase;

/**
 * Bedrock adapter boundary: tool results are always sent as valid Converse JSON
 * documents, and transient provider failures are retried a bounded number of
 * times on the same model, with every attempt metered on its own.
 */
class BedrockReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private const MODEL = 'apac.amazon.nova-lite-v1:0';

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Config::set('ai.bedrock.max_attempts', 3);
        $this->business = Business::create(['name' => 'Bedrock Reliability', 'slug' => 'bedrock-rel-'.uniqid(), 'phone' => '+923000000001', 'currency' => 'PKR']);
    }

    private function awsClient(): object
    {
        return $this->getMockBuilder(BedrockRuntimeClient::class)->disableOriginalConstructor()->addMethods(['converse'])->getMock();
    }

    private function context(): AiProviderCallContext
    {
        return new AiProviderCallContext($this->business->id, null, null, 'managed', 1, null, self::MODEL);
    }

    private function textResponse(string $text = 'Done.'): array
    {
        return [
            '@metadata' => ['statusCode' => 200],
            'stopReason' => 'end_turn',
            'usage' => ['inputTokens' => 12, 'outputTokens' => 4, 'totalTokens' => 16],
            'output' => ['message' => ['role' => 'assistant', 'content' => [['text' => $text]]]],
        ];
    }

    private function awsError(string $code, int $status): AwsException
    {
        return new AwsException("{$code} from Bedrock", new Command('Converse'), ['code' => $code, 'response' => new Response($status)]);
    }

    /** A user turn, an assistant tool call and the tool result, as the tool loop sends them. */
    private function conversationWithToolResult(mixed $result): array
    {
        return [
            AiMessage::user('add 2 zinger burgers and a coke'),
            AiMessage::assistant([AiMessagePart::toolCall('Add_To_Cart', ['quantity' => 2], 'tool_1')]),
            new AiMessage('user', [AiMessagePart::toolResult('Add_To_Cart', $result, 'tool_1')]),
        ];
    }

    /** Sends one turn and returns the Converse parameters Bedrock received, validated like the SDK does. */
    private function sentParams(mixed $toolResult): array
    {
        $sent = null;
        $aws = $this->awsClient();
        $aws->expects($this->once())->method('converse')->willReturnCallback(function (array $params) use (&$sent) {
            $sent = $params;

            return $this->textResponse();
        });

        (new BedrockLlmClient(bedrockClient: $aws))->generateContent($this->conversationWithToolResult($toolResult), [], null, $this->context());

        $api = (new BedrockRuntimeClient(['version' => 'latest', 'region' => 'ap-south-1', 'credentials' => false]))->getApi();
        (new Validator)->validate('Converse', $api->getOperation('Converse')->getInput(), $sent);

        return $sent;
    }

    private function document(array $params): mixed
    {
        // messages: [0] user, [1] assistant tool call, [2] user tool result
        return $params['messages'][2]['content'][0]['toolResult']['content'][0]['json'];
    }

    // ---- Tool-result serialization

    public function test_an_object_result_keeps_its_field_names_and_values(): void
    {
        $result = ['success' => true, 'cart' => ['total' => 1100.0, 'items' => [['name' => 'Zinger Burger', 'quantity' => 2]]]];

        $document = $this->document($this->sentParams($result));

        $this->assertInstanceOf(stdClass::class, $document);
        $this->assertSame(json_encode($result, JSON_PRESERVE_ZERO_FRACTION), json_encode($document, JSON_PRESERVE_ZERO_FRACTION));
    }

    public function test_a_nonempty_list_result_is_wrapped_as_an_object(): void
    {
        $document = $this->document($this->sentParams([['item' => 'Coke'], ['item' => 'Fries']]));

        $this->assertSame('{"result":[{"item":"Coke"},{"item":"Fries"}]}', json_encode($document));
    }

    public function test_an_empty_result_is_an_empty_object(): void
    {
        $this->assertSame('{}', json_encode($this->document($this->sentParams([]))));
    }

    public function test_scalar_results_are_wrapped_as_an_object(): void
    {
        foreach (['added' => '{"result":"added"}', 'n' => '{"result":3}', 'b' => '{"result":false}'] as $key => $expected) {
            $value = ['added' => 'added', 'n' => 3, 'b' => false][$key];
            $this->assertSame($expected, json_encode((new BedrockLlmClient)->toolResultDocument($value)));
        }
        $this->assertSame('{"result":"added"}', json_encode($this->document($this->sentParams('added'))));
    }

    public function test_nested_models_and_collections_become_plain_documents(): void
    {
        // The multi-item Add_To_Cart path returns Eloquent models inside the result; the SDK rejected those.
        $result = ['items_added' => [['item' => $this->business, 'quantity' => 2]], 'lines' => collect([['name' => 'Coke']]), 'none' => []];

        $document = $this->document($this->sentParams($result));

        $this->assertSame($this->business->name, $document->items_added[0]->item->name);
        $this->assertSame(2, $document->items_added[0]->quantity);
        $this->assertSame([['name' => 'Coke']], json_decode(json_encode($document->lines), true));
        $this->assertSame([], $document->none);
    }

    public function test_an_object_mixing_numeric_and_named_fields_is_kept_as_exact_json_text(): void
    {
        $document = $this->document($this->sentParams(['options' => ['label' => 'Size', 0 => 'Small', 1 => 'Large']]));

        $this->assertSame('{"label":"Size","0":"Small","1":"Large"}', $document->options);
    }

    public function test_an_unserialisable_result_fails_before_any_attempt_is_metered(): void
    {
        $aws = $this->awsClient();
        $aws->expects($this->never())->method('converse');

        try {
            (new BedrockLlmClient(bedrockClient: $aws))->generateContent($this->conversationWithToolResult(['total' => INF]), [], null, $this->context());
            $this->fail('Expected a serialisation failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be serialised for Bedrock', $e->getMessage());
        }

        $this->assertSame(0, AiProviderCall::count(), 'Nothing was prepared, so nothing is left unfinalized.');
    }

    // ---- Bounded transient retries

    public function test_a_throttled_call_recovers_on_the_same_model_with_each_attempt_metered(): void
    {
        $models = [];
        $aws = $this->awsClient();
        $aws->expects($this->exactly(3))->method('converse')->willReturnCallback(function (array $params) use (&$models) {
            $models[] = $params['modelId'];
            if (count($models) === 1) {
                throw $this->awsError('ThrottlingException', 429);
            }
            if (count($models) === 2) {
                throw $this->awsError('ServiceUnavailableException', 503);
            }

            return $this->textResponse('Recovered.');
        });

        $response = (new BedrockLlmClient(bedrockClient: $aws))->generateContent([AiMessage::user('hi')], [], null, $this->context());

        $this->assertSame('Recovered.', $response->text);
        $this->assertSame([self::MODEL, self::MODEL, self::MODEL], $models, 'Never another model.');
        $calls = AiProviderCall::orderBy('attempt_index')->get();
        $this->assertSame([1, 2, 3], $calls->pluck('attempt_index')->all());
        $this->assertSame(['failed', 'failed', 'success'], $calls->pluck('status')->all());
        $this->assertSame(['ThrottlingException', 'ServiceUnavailableException', null], $calls->pluck('provider_error_code')->all());
        $this->assertSame([null, null, 16], $calls->pluck('total_tokens')->all(), 'Only the successful attempt carries usage.');
        $this->assertSame(0, AiProviderCall::where('metering_state', '!=', AiProviderCall::METERING_STATE_FINALIZED)->count());
        Sleep::assertSleptTimes(2);
    }

    public function test_a_permanent_failure_is_not_retried(): void
    {
        foreach ([$this->awsError('ValidationException', 400), $this->awsError('AccessDeniedException', 403), $this->awsError('ModelTimeoutException', 408), new \RuntimeException('connection reset')] as $error) {
            AiProviderCall::query()->delete();
            $aws = $this->awsClient();
            $aws->expects($this->once())->method('converse')->willThrowException($error);

            try {
                (new BedrockLlmClient(bedrockClient: $aws))->generateContent([AiMessage::user('hi')], [], null, $this->context());
                $this->fail('Expected a failure.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Bedrock API request failed', $e->getMessage());
            }

            $this->assertSame(1, AiProviderCall::where('status', 'failed')->where('metering_state', AiProviderCall::METERING_STATE_FINALIZED)->count());
        }
        Sleep::assertNeverSlept();
    }

    public function test_retry_exhaustion_fails_closed_without_gemini(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => 'must not be called'], 500)]);
        $aws = $this->awsClient();
        $aws->expects($this->exactly(3))->method('converse')->willThrowException($this->awsError('ThrottlingException', 429));
        $router = new ModeAwareAiLlmClient(new BedrockLlmClient(bedrockClient: $aws), new GeminiLlmClient('dummy_platform_key'));

        try {
            $router->generateContent([AiMessage::user('hi')], [], null, $this->context());
            $this->fail('Expected the call to fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Bedrock API request failed', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame([1, 2, 3], AiProviderCall::orderBy('attempt_index')->pluck('attempt_index')->all());
        $this->assertSame(3, AiProviderCall::where('status', 'failed')->where('metering_state', AiProviderCall::METERING_STATE_FINALIZED)->count());
        Sleep::assertSleptTimes(2);
    }

    public function test_a_successful_call_is_never_retried_for_metering_or_parsing_failures(): void
    {
        // Metering finalization fails after Bedrock answered: one call, the exception propagates.
        $aws = $this->awsClient();
        $aws->expects($this->once())->method('converse')->willReturn($this->textResponse());
        $prepared = AiProviderCall::create(['business_id' => $this->business->id, 'provider' => 'bedrock', 'call_type' => 'converse', 'provider_mode' => 'managed',
            'requested_model' => self::MODEL, 'status' => 'prepared', 'metering_state' => 'prepared', 'cost_status' => 'unresolved', 'financial_status' => 'pending', 'started_at' => now()]);
        $recorder = $this->createMock(BedrockProviderCallRecorder::class);
        $recorder->expects($this->once())->method('prepare')->willReturn($prepared);
        $recorder->expects($this->once())->method('finalize')->willThrowException(new AiProviderAttemptFinalizationException($prepared->id, new \RuntimeException('lock timeout')));

        try {
            (new BedrockLlmClient(bedrockClient: $aws, providerCallRecorder: $recorder))->generateContent([AiMessage::user('hi')], [], null, $this->context());
            $this->fail('Expected the finalization failure.');
        } catch (AiProviderAttemptFinalizationException) {
        }

        // An unusable answer after success: one call, finalized as success, then the application fails.
        AiProviderCall::query()->delete();
        $aws = $this->awsClient();
        $aws->expects($this->once())->method('converse')->willReturn(['@metadata' => ['statusCode' => 200], 'stopReason' => 'end_turn', 'output' => ['message' => ['role' => 'assistant', 'content' => []]]]);
        try {
            (new BedrockLlmClient(bedrockClient: $aws))->generateContent([AiMessage::user('hi')], [], null, $this->context());
            $this->fail('Expected no usable text.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no usable response text', $e->getMessage());
        }
        $this->assertSame(['success'], AiProviderCall::pluck('status')->all());
        Sleep::assertNeverSlept();
    }

    public function test_the_sdk_client_has_its_own_retries_disabled(): void
    {
        $client = new BedrockLlmClient(region: 'ap-south-1');
        $getClient = new \ReflectionMethod($client, 'getClient');
        $sdk = $getClient->invoke($client);

        $default = new BedrockRuntimeClient(['version' => 'latest', 'region' => 'ap-south-1', 'credentials' => false]);
        $this->assertStringContainsString('retry', (string) $default->getHandlerList(), 'Precondition: the SDK retries by default.');
        $this->assertStringNotContainsString('retry', (string) $sdk->getHandlerList(), 'The adapter owns the retry budget, so attempts never compound.');
        $this->assertSame($sdk, $getClient->invoke($client), 'One SDK client per adapter.');
    }
}

<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\TitanEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Models\AiProviderCall;
use App\Models\Business;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class TitanEmbeddingClientTest extends TestCase
{
    use RefreshDatabase;

    private function createBusiness(string $slug = 'test-biz'): Business
    {
        return Business::query()->create([
            'name' => 'Test Business',
            'slug' => $slug.'-'.uniqid(),
            'type' => 'restaurant',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
    }

    private function createDummyVector(int $dimension = 1024): array
    {
        return array_fill(0, $dimension, 0.123456);
    }

    public function test_titan_embedding_request_structure_and_successful_response(): void
    {
        $business = $this->createBusiness('titan-1');

        $dummyVector = $this->createDummyVector(1024);
        $mockResponseBody = json_encode([
            'embedding' => $dummyVector,
            'inputTextTokenCount' => 15,
        ]);

        $mockStream = Mockery::mock();
        $mockStream->shouldReceive('getContents')->andReturn($mockResponseBody);
        $mockStream->shouldReceive('__toString')->andReturn($mockResponseBody);

        $mockResult = Mockery::mock();
        $mockResult->shouldReceive('get')->with('body')->andReturn($mockStream);
        $mockResult->shouldReceive('get')->with('@metadata')->andReturn(['statusCode' => 200]);

        $mockBedrockClient = Mockery::mock(BedrockRuntimeClient::class);
        $mockBedrockClient->shouldReceive('invokeModelAsync')
            ->once()
            ->withArgs(function ($args) {
                if (($args['modelId'] ?? '') !== 'amazon.titan-embed-text-v2:0') {
                    return false;
                }
                if (($args['contentType'] ?? '') !== 'application/json' || ($args['accept'] ?? '') !== 'application/json') {
                    return false;
                }
                $body = json_decode($args['body'], true);

                return ($body['inputText'] ?? '') === 'Hello Titan RAG'
                    && ($body['dimensions'] ?? 0) === 1024
                    && ($body['normalize'] ?? false) === true;
            })
            ->andReturn(\GuzzleHttp\Promise\Create::promiseFor($mockResult));

        $client = new TitanEmbeddingClient(bedrockClient: $mockBedrockClient);
        $result = $client->embedResult('Hello Titan RAG', $business->id);

        $this->assertInstanceOf(AiEmbeddingResult::class, $result);
        $this->assertEquals('bedrock', $result->provider);
        $this->assertEquals('amazon.titan-embed-text-v2:0', $result->model);
        $this->assertEquals(1024, $result->dimension);
        $this->assertCount(1024, $result->vector);

        $this->assertDatabaseHas('ai_provider_calls', [
            'business_id' => $business->id,
            'provider' => 'bedrock',
            'call_type' => 'embedding',
            'provider_mode' => 'managed',
            'actual_model' => 'amazon.titan-embed-text-v2:0',
            'status' => 'success',
            'input_tokens' => 15,
            'cost_status' => 'unresolved',
        ]);
    }

    public function test_malformed_vector_dimension_fails_closed(): void
    {
        $business = $this->createBusiness();

        // 512 dimensions instead of expected 1024
        $wrongVector = $this->createDummyVector(512);
        $mockResponseBody = json_encode([
            'embedding' => $wrongVector,
            'inputTextTokenCount' => 15,
        ]);

        $mockStream = Mockery::mock();
        $mockStream->shouldReceive('getContents')->andReturn($mockResponseBody);
        $mockStream->shouldReceive('__toString')->andReturn($mockResponseBody);

        $mockResult = Mockery::mock();
        $mockResult->shouldReceive('get')->with('body')->andReturn($mockStream);
        $mockResult->shouldReceive('get')->with('@metadata')->andReturn(['statusCode' => 200]);

        $mockBedrockClient = Mockery::mock(BedrockRuntimeClient::class);
        $mockBedrockClient->shouldReceive('invokeModelAsync')->once()->andReturn(\GuzzleHttp\Promise\Create::promiseFor($mockResult));

        $client = new TitanEmbeddingClient(bedrockClient: $mockBedrockClient);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MALFORMED_EMBEDDING_RESPONSE');

        $client->embedResult('Test text', $business->id);
    }

    public function test_missing_input_text_token_count_fails_closed_for_managed_metering(): void
    {
        $business = $this->createBusiness();

        $dummyVector = $this->createDummyVector(1024);
        // Omit inputTextTokenCount
        $mockResponseBody = json_encode([
            'embedding' => $dummyVector,
        ]);

        $mockStream = Mockery::mock();
        $mockStream->shouldReceive('getContents')->andReturn($mockResponseBody);
        $mockStream->shouldReceive('__toString')->andReturn($mockResponseBody);

        $mockResult = Mockery::mock();
        $mockResult->shouldReceive('get')->with('body')->andReturn($mockStream);
        $mockResult->shouldReceive('get')->with('@metadata')->andReturn(['statusCode' => 200]);

        $mockBedrockClient = Mockery::mock(BedrockRuntimeClient::class);
        $mockBedrockClient->shouldReceive('invokeModelAsync')->once()->andReturn(\GuzzleHttp\Promise\Create::promiseFor($mockResult));

        $client = new TitanEmbeddingClient(bedrockClient: $mockBedrockClient);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('INCOMPLETE_PROVIDER_METERING');

        try {
            $client->embedResult('Test text', $business->id);
        } finally {
            $this->assertDatabaseHas('ai_provider_calls', [
                'business_id' => $business->id,
                'provider' => 'bedrock',
                'status' => 'success',
                'metering_state' => 'incomplete',
                'failure_stage' => 'missing_usage',
                'cost_status' => 'unresolved',
            ]);
        }
    }

    public function test_access_denied_exception_fails_closed_without_retry(): void
    {
        $business = $this->createBusiness();

        $cmd = Mockery::mock(CommandInterface::class);
        $req = Mockery::mock(RequestInterface::class);
        $res = new GuzzleResponse(403, [], 'AccessDeniedException');
        $awsException = new AwsException('Access Denied to Bedrock Model', $cmd, ['response' => $res, 'code' => 'AccessDeniedException', 'status_code' => 403]);

        $mockBedrockClient = Mockery::mock(BedrockRuntimeClient::class);
        $mockBedrockClient->shouldReceive('invokeModelAsync')->once()->andReturn(\GuzzleHttp\Promise\Create::rejectionFor($awsException));

        $client = new TitanEmbeddingClient(bedrockClient: $mockBedrockClient);

        $this->expectException(AwsException::class);
        $this->expectExceptionMessage('Access Denied to Bedrock Model');

        $client->embedResult('Test text', $business->id);
    }

    public function test_max_in_flight_requests_never_exceeds_configured_concurrency(): void
    {
        $business = $this->createBusiness();
        $dummyVector = $this->createDummyVector(1024);
        $mockResponseBody = json_encode([
            'embedding' => $dummyVector,
            'inputTextTokenCount' => 10,
        ]);

        $mockStream = Mockery::mock();
        $mockStream->shouldReceive('getContents')->andReturn($mockResponseBody);
        $mockStream->shouldReceive('__toString')->andReturn($mockResponseBody);

        $mockResult = Mockery::mock();
        $mockResult->shouldReceive('get')->with('body')->andReturn($mockStream);
        $mockResult->shouldReceive('get')->with('@metadata')->andReturn(['statusCode' => 200]);

        $inFlight = 0;
        $maxObservedInFlight = 0;

        $mockBedrockClient = Mockery::mock(BedrockRuntimeClient::class);
        $mockBedrockClient->shouldReceive('invokeModelAsync')
            ->times(12)
            ->andReturnUsing(function () use (&$inFlight, &$maxObservedInFlight, $mockResult) {
                $inFlight++;
                if ($inFlight > $maxObservedInFlight) {
                    $maxObservedInFlight = $inFlight;
                }

                return \GuzzleHttp\Promise\Create::promiseFor($mockResult)->then(function ($res) use (&$inFlight) {
                    $inFlight--;

                    return $res;
                });
            });

        $client = new TitanEmbeddingClient(bedrockClient: $mockBedrockClient, concurrency: 5);
        $texts = array_map(fn ($i) => "Text chunk number {$i}", range(1, 12));
        $results = $client->batchEmbedResults($texts, $business->id);

        $this->assertCount(12, $results);
        $this->assertGreaterThan(1, $maxObservedInFlight, 'Must prove actual parallel async concurrency occurred (maxObservedInFlight > 1)');
        $this->assertLessThanOrEqual(5, $maxObservedInFlight, 'Max observed in-flight requests must not exceed configured limit of 5');
    }
}

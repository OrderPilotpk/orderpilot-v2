<?php

namespace Tests\Unit\AI;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\AI\Clients\ModeAwareAiEmbeddingClient;
use App\Domain\AI\Clients\TitanEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ModeAwareAiEmbeddingClientTest extends TestCase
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

    public function test_managed_mode_routes_to_titan_only_without_fallback(): void
    {
        $business = $this->createBusiness('managed');
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_MANAGED,
        ]);

        $titanResult = new AiEmbeddingResult(
            vector: array_fill(0, 1024, 0.5),
            provider: 'bedrock',
            model: 'amazon.titan-embed-text-v2:0',
            dimension: 1024,
        );

        $mockTitan = Mockery::mock(TitanEmbeddingClient::class);
        $mockTitan->shouldReceive('batchEmbedResults')
            ->once()
            ->with(['Hello World'], $business->id, 'RETRIEVAL_DOCUMENT')
            ->andReturn([$titanResult]);

        $mockGemini = Mockery::mock(GeminiEmbeddingClient::class);
        $mockGemini->shouldReceive('batchEmbedResults')->never();

        $client = new ModeAwareAiEmbeddingClient(titanClient: $mockTitan, geminiClient: $mockGemini);
        $res = $client->embedResult('Hello World', $business->id);

        $this->assertEquals('bedrock', $res->provider);
        $this->assertEquals(1024, $res->dimension);
    }

    public function test_byok_mode_routes_to_gemini_only_without_fallback(): void
    {
        $business = $this->createBusiness();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ]);

        $geminiResult = new AiEmbeddingResult(
            vector: array_fill(0, 768, 0.1),
            provider: 'gemini',
            model: 'gemini-embedding-001',
            dimension: 768,
        );

        $mockTitan = Mockery::mock(TitanEmbeddingClient::class);
        $mockTitan->shouldReceive('batchEmbedResults')->never();

        $mockGemini = Mockery::mock(GeminiEmbeddingClient::class);
        $mockGemini->shouldReceive('batchEmbedResults')
            ->once()
            ->with(['Hello World'], $business->id, 'RETRIEVAL_DOCUMENT')
            ->andReturn([$geminiResult]);

        $client = new ModeAwareAiEmbeddingClient(titanClient: $mockTitan, geminiClient: $mockGemini);
        $res = $client->embedResult('Hello World', $business->id);

        $this->assertEquals('gemini', $res->provider);
        $this->assertEquals(768, $res->dimension);
    }

    public function test_managed_titan_failure_fails_closed_without_calling_gemini(): void
    {
        $business = $this->createBusiness();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_MANAGED,
        ]);

        $mockTitan = Mockery::mock(TitanEmbeddingClient::class);
        $mockTitan->shouldReceive('batchEmbedResults')
            ->once()
            ->andThrow(new \RuntimeException('Bedrock Titan Outage'));

        $mockGemini = Mockery::mock(GeminiEmbeddingClient::class);
        $mockGemini->shouldReceive('batchEmbedResults')->never();

        $client = new ModeAwareAiEmbeddingClient(titanClient: $mockTitan, geminiClient: $mockGemini);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bedrock Titan Outage');

        $client->embedResult('Hello World', $business->id);
    }

    public function test_byok_gemini_failure_fails_closed_without_calling_titan(): void
    {
        $business = $this->createBusiness();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
        ]);

        $mockTitan = Mockery::mock(TitanEmbeddingClient::class);
        $mockTitan->shouldReceive('batchEmbedResults')->never();

        $mockGemini = Mockery::mock(GeminiEmbeddingClient::class);
        $mockGemini->shouldReceive('batchEmbedResults')
            ->once()
            ->andThrow(new \RuntimeException('BYOK Gemini Key Invalid'));

        $client = new ModeAwareAiEmbeddingClient(titanClient: $mockTitan, geminiClient: $mockGemini);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('BYOK Gemini Key Invalid');

        $client->embedResult('Hello World', $business->id);
    }
}

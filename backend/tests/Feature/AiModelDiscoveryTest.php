<?php

namespace Tests\Feature;

use App\Domain\AI\Pricing\GeminiModelDiscoveryService;
use App\Models\AiModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class AiModelDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_discovery_classifies_known_and_unknown_models(): void
    {
        config(['ai.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.1-flash-lite', 'displayName' => 'Gemini 3.1 Flash-Lite', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/new-future-model', 'displayName' => 'Future', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-embedding-new', 'displayName' => 'Embedding', 'supportedGenerationMethods' => ['embedContent']],
        ]])]);

        $summary = app(GeminiModelDiscoveryService::class)->sync();
        $this->assertSame(3, $summary['discovered']);
        $this->assertDatabaseHas('ai_models', ['provider_model_id' => 'new-future-model', 'approval_status' => 'discovered', 'status' => 'disabled', 'runtime_compatible' => 0, 'business_selectable' => 0]);
        $known = AiModel::where('provider_model_id', 'gemini-3.1-flash-lite')->firstOrFail();
        $this->assertSame('approved', $known->approval_status);
        $this->assertTrue($known->isRuntimeCompatible());
        $this->assertTrue($known->isBusinessSelectable());
        $this->assertDatabaseHas('ai_models', ['provider_model_id' => 'gemini-embedding-new', 'is_internal' => 1, 'runtime_compatible' => 0]);
    }

    public function test_provider_failure_preserves_existing_catalog(): void
    {
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'local-model', 'display_name' => 'Local', 'tier' => 'standard', 'status' => 'active', 'enabled_for_businesses' => true, 'is_default' => true, 'capabilities' => ['function_calling'], 'metadata' => []]);
        config(['ai.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $this->expectException(\RuntimeException::class);
        try { app(GeminiModelDiscoveryService::class)->sync(); } finally { $this->assertDatabaseHas('ai_models', ['id' => $model->id, 'provider_model_id' => 'local-model']); }
    }

    public function test_global_default_rejects_incompatible_discovered_model(): void
    {
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'unknown', 'display_name' => 'Unknown', 'tier' => 'unclassified', 'status' => 'disabled', 'enabled_for_businesses' => false, 'is_default' => false, 'capabilities' => [], 'metadata' => [], 'approval_status' => 'discovered', 'runtime_compatible' => false, 'business_selectable' => false]);
        $this->expectException(InvalidArgumentException::class);
        app(\App\Domain\AI\Runtime\GlobalAiModelService::class)->setDefault($model->id, null, 'test');
    }

    public function test_deprecated_and_embedding_models_are_not_runtime_selectable(): void
    {
        foreach ([['deprecated', 'deprecated-model'], ['active', 'embedding-model']] as [$status, $id]) {
            $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => $id, 'display_name' => $id, 'tier' => 'internal', 'status' => $status, 'enabled_for_businesses' => false, 'is_default' => false, 'capabilities' => ['embeddings'], 'metadata' => [], 'runtime_compatible' => false, 'business_selectable' => false]);
            try { app(\App\Domain\AI\Runtime\GlobalAiModelService::class)->setDefault($model->id, null, 'test'); $this->fail('incompatible model was accepted'); } catch (InvalidArgumentException) { $this->assertTrue(true); }
        }
    }
}

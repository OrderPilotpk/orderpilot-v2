<?php

namespace Tests\Feature;

use App\Domain\AI\Pricing\GeminiModelDiscoveryService;
use App\Domain\AI\Runtime\GlobalAiModelService;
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
        try {
            app(GeminiModelDiscoveryService::class)->sync();
        } finally {
            $this->assertDatabaseHas('ai_models', ['id' => $model->id, 'provider_model_id' => 'local-model']);
        }
    }

    public function test_global_default_rejects_incompatible_discovered_model(): void
    {
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'unknown', 'display_name' => 'Unknown', 'tier' => 'unclassified', 'status' => 'disabled', 'enabled_for_businesses' => false, 'is_default' => false, 'capabilities' => [], 'metadata' => [], 'approval_status' => 'discovered', 'runtime_compatible' => false, 'business_selectable' => false]);
        $this->expectException(InvalidArgumentException::class);
        app(GlobalAiModelService::class)->setDefault($model->id, null, 'test');
    }

    public function test_deprecated_and_embedding_models_are_not_runtime_selectable(): void
    {
        foreach ([['deprecated', 'deprecated-model'], ['active', 'embedding-model']] as [$status, $id]) {
            $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => $id, 'display_name' => $id, 'tier' => 'internal', 'status' => $status, 'enabled_for_businesses' => false, 'is_default' => false, 'capabilities' => ['embeddings'], 'metadata' => [], 'runtime_compatible' => false, 'business_selectable' => false]);
            try {
                app(GlobalAiModelService::class)->setDefault($model->id, null, 'test');
                $this->fail('incompatible model was accepted');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_stale_models_are_disabled_without_deleting_history(): void
    {
        config(['ai.gemini.api_key' => 'test-key']);
        $oldDiscovered = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'stale-gemini-model',
            'display_name' => 'Stale Model',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_default' => false,
            'metadata' => ['discovery_source' => 'google_models_api'],
        ]);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.1-flash-lite', 'displayName' => 'Gemini 3.1 Flash-Lite', 'supportedGenerationMethods' => ['generateContent']],
        ]])]);

        app(GeminiModelDiscoveryService::class)->sync();

        // Stale model is NOT deleted
        $this->assertDatabaseHas('ai_models', ['id' => $oldDiscovered->id]);
        $fresh = $oldDiscovered->fresh();
        $this->assertSame('disabled', $fresh->status);
        $this->assertFalse((bool) $fresh->business_selectable);
        $this->assertFalse((bool) $fresh->runtime_compatible);
        $this->assertFalse((bool) $fresh->enabled_for_businesses);
        $this->assertFalse($fresh->metadata['discovered_available'] ?? true);
    }

    public function test_stale_default_model_triggers_safe_fallback_default(): void
    {
        config(['ai.gemini.api_key' => 'test-key']);
        $oldDefault = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'stale-default-model',
            'display_name' => 'Stale Default Model',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_default' => true,
            'metadata' => [],
        ]);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.1-flash-lite', 'displayName' => 'Gemini 3.1 Flash-Lite', 'supportedGenerationMethods' => ['generateContent']],
        ]])]);

        app(GeminiModelDiscoveryService::class)->sync();

        $this->assertFalse((bool) $oldDefault->fresh()->is_default);
        $newDefault = AiModel::where('provider_model_id', 'gemini-3.1-flash-lite')->firstOrFail();
        $this->assertTrue((bool) $newDefault->is_default);
    }
}

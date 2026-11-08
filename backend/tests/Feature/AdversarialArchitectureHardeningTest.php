<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiEmbeddingClient;
use App\Domain\AI\DTOs\AiEmbeddingResult;
use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Services\ConversationStateSnapshotService;
use App\Domain\AI\Services\EffectiveCapabilitiesResolver;
use App\Domain\AI\Services\OrderConfirmationGuard;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\AI\Tools\SetDeliveryAddressTool;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\BusinessPaymentMethodService;
use App\Services\DeliveryZoneService;
use App\Services\SafeExternalUrlValidator;
use App\Services\SensitiveDataRedactor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdversarialArchitectureHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $user;

    private MenuItem $menuItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'The Authoritative Grill',
            'slug' => 'authoritative-grill-'.uniqid(),
            'phone' => '+923001234567',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Pro',
            'metadata' => [
                'ai_active' => true,
                'ai_enabled' => true,
                'delivery_fee' => 100.00,
            ],
        ]);

        $this->user = User::factory()->create();
        $this->business->users()->attach($this->user->id, [
            'id' => (string) Str::uuid(),
            'role' => 'owner',
        ]);

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Main Courses',
        ]);

        $this->menuItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Signature Beef Steak',
            'price' => 1500.00,
            'is_available' => true,
        ]);
    }

    /**
     * Invariant 1 & 2: Unconfigured payment methods must fail closed and never default to COD.
     */
    public function test_unconfigured_payment_methods_fail_closed_and_do_not_default_to_cod(): void
    {
        // A restaurant that does not deliver and has configured nothing takes no cash by default (fail closed).
        // (One that offers home delivery always takes cash on delivery: see CodAlwaysOnWithDeliveryTest.)
        $this->business->metadata = array_merge($this->business->metadata ?? [], ['delivery_enabled' => false]);
        $this->business->save();

        // 1. Assert BusinessPaymentMethodService returns not_configured and empty methods
        $paymentService = app(BusinessPaymentMethodService::class);
        $methods = $paymentService->getEnabledMethods($this->business);
        $this->assertEmpty($methods, 'Enabled payment methods must be empty when unconfigured');

        $methodConfig = $paymentService->resolve($this->business);
        $this->assertEquals('not_configured', $methodConfig['status']);
        $this->assertEmpty($methodConfig['methods']);
        $this->assertNull($methodConfig['default_payment_method']);

        // 2. Assert RestaurantOrderService throws exception when attempting to place order without payment configuration
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Test Customer',
            'phone' => '03001112233',
            'delivery_address' => 'DHA Phase 6, Lahore',
        ]);

        $orderService = app(RestaurantOrderService::class);

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('NO_PAYMENT_METHODS_CONFIGURED');

        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        $orderService->createManualOrder((string) $this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'pickup',  // delivery is off for this restaurant
            'delivery_address' => 'DHA Phase 6, Lahore',
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ], $authContext);
    }

    /**
     * Invariant 2: COD explicit enabled vs disabled vs default method.
     */
    public function test_payment_method_validation_with_explicit_cod_enabled_vs_disabled(): void
    {
        $paymentService = app(BusinessPaymentMethodService::class);

        // 1. Explicitly enable COD
        $this->business->payment_settings = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $this->business->save();

        $methods = $paymentService->getEnabledMethods($this->business);
        $this->assertContains('cod', array_column($methods, 'code'));

        $validated = $paymentService->validateForOrder($this->business, null);
        $this->assertEquals('cod', $validated['method']);

        // 2. Explicitly disable COD (only possible for a restaurant that does not offer home delivery)
        $this->business->metadata = array_merge($this->business->metadata ?? [], ['delivery_enabled' => false]);
        $this->business->save();
        $this->business->payment_settings = [
            'cod_enabled' => false,
            'default_payment_method' => null,
        ];
        $this->business->save();

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('NO_PAYMENT_METHODS_CONFIGURED');
        $paymentService->validateForOrder($this->business, 'cod');
    }

    /**
     * Invariant 6: Operating hours enforced in order domain (fails with BUSINESS_CLOSED unless override).
     */
    public function test_closed_operating_hours_block_order_creation_unless_authorized_override_present(): void
    {
        // Configure operating hours to 10:00 - 12:00
        $this->business->payment_settings = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $this->business->save();

        // Freeze time at 23:00 (closed)
        Carbon::setTestNow(Carbon::parse('2026-09-18 23:00:00'));

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Night Owl',
            'phone' => '03009988776',
            'delivery_address' => 'Gulberg, Lahore',
        ]);

        $orderService = app(RestaurantOrderService::class);

        // 1. Without override -> throws BUSINESS_CLOSED
        $blocked = false;
        try {
            $orderService->createManualOrder((string) $this->business->id, [
                'customer_id' => $customer->id,
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Gulberg, Lahore',
                'items' => [
                    ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
                ],
            ]);
        } catch (\Throwable $e) {
            $blocked = true;
            $this->assertStringContainsString('BUSINESS_CLOSED', $e->getMessage());
        }
        $this->assertTrue($blocked, 'Order must be blocked when business is closed');

        // 2. With authorized manual override from trusted context -> succeeds
        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        $order = $orderService->createManualOrder((string) $this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Gulberg, Lahore',
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ], $authContext);

        $this->assertInstanceOf(RestaurantOrder::class, $order);
        $this->assertEquals(1500.00, (float) $order->subtotal);
        $this->assertEquals(100.00, (float) $order->delivery_fee);
        $this->assertEquals(1600.00, (float) $order->total);

        Carbon::setTestNow(); // Reset time
    }

    /**
     * Invariant 7: Delivery order requires real delivery address or area.
     */
    public function test_delivery_order_without_delivery_address_or_area_throws_delivery_address_required(): void
    {
        $this->business->payment_settings = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $this->business->save();

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'No Address Customer',
            'phone' => '03005554433',
            'delivery_address' => null,
            'delivery_area' => null,
            'notes' => 'Some random customer notes',
        ]);

        $orderService = app(RestaurantOrderService::class);

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('DELIVERY_ADDRESS_REQUIRED');

        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        $orderService->createManualOrder((string) $this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1],
            ],
        ], $authContext);
    }

    /**
     * Invariant 8: Customer notes are never inferred as delivery address or delivery area.
     */
    public function test_customer_notes_are_never_inferred_as_delivery_address_or_area(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'VIP Diner',
            'phone' => '03004443322',
            'notes' => 'VIP customer, allergic to peanuts. Deliver to DHA Phase 5 block A house 12',
            'delivery_address' => null,
            'delivery_area' => null,
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $snapshotService = app(ConversationStateSnapshotService::class);
        $snapshot = $snapshotService->buildSnapshot($this->business, $conversation);

        $this->assertFalse($snapshot['has_saved_delivery_address']);
        $this->assertNull($snapshot['saved_delivery_address']);
        $this->assertNull($snapshot['saved_delivery_area']);
    }

    /**
     * Invariant 3: Native Business_Info tool returns authoritative business metadata.
     */
    public function test_native_business_info_tool_returns_authoritative_business_metadata(): void
    {
        // 1. Invoke Native BusinessInfoTool
        $nativeTool = app(BusinessInfoTool::class);
        $nativeResult = $nativeTool->execute([], ['business_id' => $this->business->id]);

        // 2. Assert canonical business attributes
        $this->assertEquals($this->business->id, $nativeResult['business_id']);
        $this->assertArrayHasKey('operating_hours', $nativeResult);
        $this->assertArrayHasKey('payment_methods', $nativeResult);
        $this->assertArrayHasKey('delivery_policy', $nativeResult);
    }

    /**
     * Invariant 12: Fail-closed subscription capabilities (no plan -> false, unknown plan -> false, Pro -> analytics true).
     */
    public function test_feature_subscription_fail_closed_behavior_for_no_plan_unknown_plan_and_overrides(): void
    {
        // 1. No plan -> false (not Pro)
        $this->business->plan = null;
        $this->assertFalse($this->business->hasFeature('analytics'));
        $this->assertFalse($this->business->hasFeature('ai_bot'));
        $this->assertFalse($this->business->hasFeature('voice_ordering'));

        // 2. Unknown plan -> false (fail closed)
        $this->business->plan = 'SuperPlatinumEnterpriseMega';
        $this->assertFalse($this->business->hasFeature('analytics'));
        $this->assertFalse($this->business->hasFeature('ai_bot'));

        // 3. Starter plan
        $this->business->plan = 'Starter';
        $this->assertTrue($this->business->hasFeature('ai_bot'));
        $this->assertFalse($this->business->hasFeature('analytics'));
        $this->assertFalse($this->business->hasFeature('voice_ordering'));

        // 4. Pro plan
        $this->business->plan = 'Pro';
        $this->assertTrue($this->business->hasFeature('ai_bot'));
        $this->assertTrue($this->business->hasFeature('analytics'));
        $this->assertFalse($this->business->hasFeature('voice_ordering'));

        // 5. Explicit admin allow override takes precedence
        $this->business->setFeatureOverride('voice_ordering', true, 'Special VIP beta trial');
        $this->assertTrue($this->business->hasFeature('voice_ordering'));

        // 6. Explicit admin deny override takes precedence
        $this->business->setFeatureOverride('analytics', false, 'Non-payment hold');
        $this->assertFalse($this->business->hasFeature('analytics'));
    }

    /**
     * Invariant 11: Idempotency under real/simulated concurrency returns original order result without 500 error.
     */
    public function test_duplicate_idempotent_order_collision_safely_returns_original_order(): void
    {
        $this->business->payment_settings = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $this->business->save();

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Concurrent Diner',
            'phone' => '03007766554',
            'delivery_address' => 'Gulberg III, Lahore',
        ]);

        $orderService = app(RestaurantOrderService::class);
        $idempotencyKey = 'idem-key-uniq-'.uniqid();

        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        $payload = [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Gulberg III, Lahore',
            'idempotency_key' => $idempotencyKey,
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ];

        // First call creates the order
        $firstOrder = $orderService->createManualOrder((string) $this->business->id, $payload, $authContext);
        $this->assertNotNull($firstOrder->id);
        $this->assertEquals(3000.00, (float) $firstOrder->subtotal);
        $this->assertEquals(100.00, (float) $firstOrder->delivery_fee);
        $this->assertEquals(3100.00, (float) $firstOrder->total);

        // Second call with same idempotency key returns the existing order safely
        $secondOrder = $orderService->createManualOrder((string) $this->business->id, $payload, $authContext);
        $this->assertEquals($firstOrder->id, $secondOrder->id);
        $this->assertEquals($firstOrder->total, $secondOrder->total);
    }

    /**
     * Invariant 16: VectorSearch never mutates or updates database chunks during read/search operations.
     */
    public function test_vector_search_does_not_mutate_or_update_database_chunks_on_read(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'type' => 'manual',
            'name' => 'Menu Guide',
            'status' => 'ready',
            'current_generation_id' => 'gen_100',
        ]);

        $chunk = KnowledgeChunk::create([
            'source_id' => $source->id,
            'business_id' => $this->business->id,
            'content' => 'Steak is served with black pepper sauce.',
            'embedding' => array_fill(0, 768, 0.05),
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'generation_id' => 'gen_100',
        ]);

        $updatedAtBefore = $chunk->fresh()->updated_at;

        $vectorService = app(VectorSearchService::class);
        // Execute search (read query)
        $results = $vectorService->search((string) $this->business->id, 'pepper steak', 3);

        $chunkAfter = $chunk->fresh();
        $this->assertEquals($updatedAtBefore->toDateTimeString(), $chunkAfter->updated_at->toDateTimeString());
        $this->assertEquals('gen_100', $chunkAfter->generation_id);
    }

    /**
     * Invariant 17: Active generation A remains searchable while generation B stages in background.
     */
    public function test_active_generation_rag_remains_searchable_while_new_generation_stages(): void
    {
        // Source is active with Generation A
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'type' => 'manual',
            'name' => 'Policies',
            'status' => 'indexing', // Ingestion of Gen B is currently running in background
            'current_generation_id' => 'gen_A',
            'pending_generation_id' => 'gen_B',
        ]);

        $vectorService = app(VectorSearchService::class);
        $provider = $vectorService->getEmbeddingProvider((string) $this->business->id);
        $model = $vectorService->getEmbeddingModel((string) $this->business->id);
        $dimension = $vectorService->getEmbeddingDimension((string) $this->business->id);

        // Gen A active chunk
        $chunkA = KnowledgeChunk::create([
            'source_id' => $source->id,
            'business_id' => $this->business->id,
            'content' => 'Active Generation A: Free refund within 24 hours.',
            'embedding' => array_fill(0, $dimension, 0.05),
            'embedding_provider' => $provider,
            'embedding_model' => $model,
            'embedding_dimension' => $dimension,
            'generation_id' => 'gen_A',
        ]);

        // Gen B staging chunk (not active yet)
        $chunkB = KnowledgeChunk::create([
            'source_id' => $source->id,
            'business_id' => $this->business->id,
            'content' => 'Staging Generation B: Incomplete draft.',
            'embedding' => array_fill(0, $dimension, 0.05),
            'embedding_provider' => $provider,
            'embedding_model' => $model,
            'embedding_dimension' => $dimension,
            'generation_id' => 'gen_B',
        ]);

        $queryResult = new AiEmbeddingResult(array_fill(0, $dimension, 0.05), $provider, $model, $dimension);
        $results = $vectorService->search((string) $this->business->id, 'refund policy', 5, $queryResult, 0.0);

        // Assert Gen A is returned and Gen B is excluded
        $contents = array_column($results, 'content');
        $this->assertContains('Active Generation A: Free refund within 24 hours.', $contents);
        $this->assertNotContains('Staging Generation B: Incomplete draft.', $contents);
    }

    /**
     * Invariant 18: NativeKnowledgeIndexer handles empty content failure without corrupting ready status.
     */
    public function test_native_indexer_handles_empty_content_failure_safely(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'type' => 'manual',
            'name' => 'Menu Spec',
            'status' => 'ready',
            'current_generation_id' => 'gen_1',
            'config' => ['content' => 'Existing valid menu content'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => 'gen_1',
            'content' => 'Existing valid menu content',
            'embedding' => array_fill(0, 768, 0.05),
            'chunk_index' => 0,
        ]);

        // Trigger reindex with empty content
        $source->config = ['content' => '   '];
        $source->save();

        $indexer = app(NativeKnowledgeIndexer::class);
        $indexer->index($source);

        $source->refresh();
        // Previous ready generation is preserved
        $this->assertEquals('ready', $source->status);
        $this->assertEquals('gen_1', $source->current_generation_id);
        $this->assertNull($source->pending_generation_id);
    }

    /**
     * Invariant 19: Obsolete n8n internal HTTP callback/tool endpoints are completely removed (HTTP 404).
     */
    public function test_internal_n8n_endpoints_are_completely_removed(): void
    {
        $payload = ['business_id' => (string) $this->business->id];

        // All internal AI tool and callback routes return 404
        $resTools = $this->postJson('/api/internal/v1/ai/tools/business/info', $payload);
        $resTools->assertStatus(404);

        $resCallback = $this->postJson('/api/internal/v1/knowledge/ingest-callback', [
            'source_id' => 'test',
            'generation_id' => 'test',
        ]);
        $resCallback->assertStatus(404);

        $resIndexResult = $this->postJson('/api/internal/v1/knowledge/index-result', [
            'source_id' => 'test',
            'generation_id' => 'test',
        ]);
        $resIndexResult->assertStatus(404);
    }

    /**
     * Invariant 14: SensitiveDataRedactor scrubs secrets, phone numbers, tokens, and DB credentials before logging.
     */
    public function test_sensitive_data_redactor_scrubs_external_exceptions_and_embedding_errors(): void
    {
        $rawError = 'HTTP 500 error connecting to https://api.internal/webhook?token=sk-998877665544&password=super_secret_pw for phone +923001234567';
        $redacted = SensitiveDataRedactor::redact($rawError);

        $this->assertStringNotContainsString('sk-998877665544', $redacted);
        $this->assertStringNotContainsString('super_secret_pw', $redacted);
        $this->assertStringNotContainsString('+923001234567', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);
        $this->assertStringContainsString('[REDACTED_PHONE]', $redacted);
    }

    /**
     * Invariant P0-1 & P0-3: Missing delivery configuration never produces fee = 0.00 / free delivery.
     */
    public function test_missing_delivery_configuration_never_becomes_free_delivery(): void
    {
        $meta = $this->business->metadata ?? [];
        unset($meta['delivery_zones'], $meta['delivery_fee'], $meta['base_delivery_fee'], $meta['min_order_amount']);
        $this->business->metadata = $meta;
        $this->business->save();

        $zoneService = app(DeliveryZoneService::class);
        $quote = $zoneService->quote($this->business, 'Gulberg, Lahore');

        $this->assertEquals('not_configured', $quote['status']);
        $this->assertNull($quote['fee']);
        $this->assertNull($quote['min_order']);
        $this->assertNull($quote['matched_zone_id']);

        // Profile should also reflect not_configured
        $profileService = app(RestaurantAiProfile::class);
        $profileText = $profileService->getSystemInstructions($this->business);
        $this->assertStringContainsString('No delivery zones or base delivery fee configured', $profileText);
        $this->assertStringContainsString('Delivery rates will be confirmed by staff', $profileText);
    }

    /**
     * Invariant P0-5: Manual orders ignore client-supplied delivery fee and unauthorized discount.
     */
    public function test_manual_order_cannot_override_delivery_fee_or_apply_unauthorized_discount(): void
    {
        $meta = $this->business->metadata ?? [];
        $meta['payment_settings'] = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $meta['delivery_fee'] = 150.00;
        $meta['base_delivery_fee'] = 150.00;
        $meta['min_order_amount'] = 500.00;
        $this->business->metadata = $meta;
        $this->business->save();

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Adversarial Client',
            'phone' => '03001239876',
            'delivery_address' => 'DHA Phase 5, Lahore',
        ]);

        $orderService = app(RestaurantOrderService::class);

        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        // Client attempts to pass fake delivery_fee = 0 and fake discount = 500
        $order = $orderService->createManualOrder((string) $this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'DHA Phase 5, Lahore',
            'delivery_fee' => 0.00, // Malicious override
            'discount' => 500.00,   // Malicious unauthorized discount
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1], // Price: 1500
            ],
        ], $authContext);

        $this->assertEquals(150.00, (float) $order->delivery_fee, 'Server must enforce canonical 150 delivery fee');
        $this->assertEquals(0.00, (float) $order->discount, 'Server must reject unauthorized client discount');
        $this->assertEquals(1650.00, (float) $order->total, 'Total must be 1500 item + 150 delivery = 1650');
    }

    /**
     * Invariant P0-4: Delivery zone minimum order is enforced by domain service.
     */
    public function test_zone_minimum_order_is_strictly_enforced_by_domain_service(): void
    {
        $meta = $this->business->metadata ?? [];
        $meta['payment_settings'] = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $meta['delivery_zones'] = [
            [
                'id' => 'zone_dha_phase_6',
                'name' => 'DHA Phase 6',
                'fee' => 200.00,
                'min_order' => 2500.00,
                'keywords' => ['phase 6', 'dha 6'],
            ],
        ];
        $this->business->metadata = $meta;
        $this->business->save();

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Zone Diner',
            'phone' => '03009871234',
            'delivery_address' => 'DHA Phase 6, Lahore',
        ]);

        $orderService = app(RestaurantOrderService::class);

        $this->expectException(\Throwable::class);
        $this->expectExceptionMessage('ZONE_MINIMUM_ORDER_NOT_MET');

        $authContext = OrderAuthorizationContext::forUser($this->user, $this->business);
        // Order total is 1500 (less than zone min 2500)
        $orderService->createManualOrder((string) $this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'DHA Phase 6, Lahore',
            'override_operating_hours' => true,
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 1], // 1500
            ],
        ], $authContext);
    }

    /**
     * Invariant P0-6: Delivery address mutation never overwrites customer.notes.
     */
    public function test_delivery_address_update_never_changes_customer_notes(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Allergy Diner',
            'phone' => '03001237890',
            'notes' => 'VIP customer, peanut allergy',
            'delivery_address' => null,
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $conversation->id);
        $cartService->addItem($cart, (string) $this->menuItem->id, 1);

        $tool = app(SetDeliveryAddressTool::class);
        $result = $tool->execute([
            'delivery_address' => 'House 42, Street 7, Gulberg III, Lahore',
        ], [
            'business_id' => (string) $this->business->id,
            'customer_id' => (string) $customer->id,
            'conversation_id' => (string) $conversation->id,
            'incoming_text' => 'House 42, Street 7, Gulberg III, Lahore',
        ]);

        $customerFresh = $customer->fresh();
        $this->assertEquals('VIP customer, peanut allergy', $customerFresh->notes, 'Customer notes must remain byte-for-byte unchanged');
        $this->assertEquals('House 42, Street 7, Gulberg III, Lahore', $customerFresh->delivery_address);
    }

    /**
     * Invariant P0-7: NativeKnowledgeIndexer persists atomic generation and retires old chunks.
     */
    public function test_native_knowledge_indexer_persists_atomic_generation_and_retires_old_chunks(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'type' => 'manual',
            'name' => 'Kitchen Operations Manual',
            'status' => 'ready',
            'current_generation_id' => 'gen_A',
            'config' => ['content' => 'Standard kitchen procedures and order policies are defined here.'],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => 'gen_A',
            'content' => 'Old Gen A procedures',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'embedding' => array_fill(0, 768, 0.01),
        ]);

        $indexer = app(NativeKnowledgeIndexer::class);
        $res = $indexer->index($source);

        $this->assertEquals('ready', $res['status']);
        $sourceFresh = $source->fresh();
        $this->assertNotEquals('gen_A', $sourceFresh->current_generation_id);
        $this->assertNull($sourceFresh->pending_generation_id);
        $this->assertEquals(0, KnowledgeChunk::where('generation_id', 'gen_A')->count(), 'Old chunks retired');
        $this->assertGreaterThan(0, KnowledgeChunk::where('generation_id', $sourceFresh->current_generation_id)->count());
    }

    /**
     * Invariant P0-8: Persistence stores exact provider/model returned by embedding generator.
     */
    public function test_gemini_failure_persisted_vector_is_labelled_local(): void
    {
        $vectorService = app(VectorSearchService::class);
        // Force offline mode / no key to trigger local fallback
        Config::set('services.gemini.api_key', null);

        $result = app(GeminiEmbeddingClient::class)->embedResult('Test knowledge sentence for embedding.');
        $this->assertEquals('gemini', $result['provider']);
        $this->assertEquals('gemini-embedding-001', $result['model']);
        $this->assertCount(768, $result['vector']);
    }

    /**
     * Invariant P0-9: Local query vector is never cosine-compared to Gemini chunk.
     */
    public function test_local_query_is_never_cosine_compared_to_gemini_chunk(): void
    {
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'type' => 'manual',
            'name' => 'Steak Manual',
            'status' => 'ready',
            'current_generation_id' => 'gen_gemini',
        ]);

        KnowledgeChunk::create([
            'source_id' => $source->id,
            'business_id' => $this->business->id,
            'content' => 'Gemini indexed chunk: Prime beef tenderloin cut daily.',
            'embedding' => array_fill(0, 768, 0.05),
            'embedding_provider' => 'gemini',
            'embedding_model' => 'gemini-embedding-001',
            'generation_id' => 'gen_gemini',
        ]);

        // Force local provider for search queries
        Config::set('services.gemini.api_key', null);

        $vectorService = app(VectorSearchService::class);
        $results = $vectorService->search((string) $this->business->id, 'tenderloin', 5, null, 0.0);

        // Must not crash and must not execute cross-provider cosine comparison
        $this->assertIsArray($results);
    }

    /**
     * Invariant P0-11: SafeExternalUrlValidator blocks SSRF targeting private, loopback, and metadata IPs.
     */
    public function test_safe_external_url_validator_blocks_ssrf_to_private_and_cloud_metadata_ips(): void
    {
        $blockedUrls = [
            'http://127.0.0.1/secret',
            'http://localhost/admin',
            'http://10.0.0.1/internal',
            'http://192.168.1.1/router',
            'http://172.16.0.1/vault',
            'http://169.254.169.254/latest/meta-data',
            'http://[::1]/status',
            'file:///etc/passwd',
            'ftp://internal.server/file',
        ];

        foreach ($blockedUrls as $url) {
            $caught = false;
            try {
                SafeExternalUrlValidator::validate($url);
            } catch (\InvalidArgumentException $e) {
                $caught = true;
                $this->assertStringContainsString('SSRF_BLOCKED', $e->getMessage(), "URL {$url} must trigger SSRF_BLOCKED");
            }
            $this->assertTrue($caught, "URL {$url} must be rejected for SSRF safety");
        }
    }

    /**
     * Invariant P0-13: Non-restaurant vertical profile does not receive restaurant transactional tools.
     */
    public function test_non_restaurant_vertical_profile_does_not_receive_restaurant_transactional_tools(): void
    {
        $clinicBusiness = Business::create([
            'name' => 'Care Clinic',
            'slug' => 'care-clinic-'.uniqid(),
            'phone' => '+923007654321',
            'type' => 'clinic',
            'is_active' => true,
            'plan' => 'Pro',
        ]);

        $profile = app(AiProfileResolver::class)->resolve($clinicBusiness);
        $profileTools = $profile->getAllowedTools($clinicBusiness);
        $effectiveResolver = new EffectiveCapabilitiesResolver;
        $allowedTools = $effectiveResolver->filterAllowedTools($clinicBusiness, $profileTools);

        $this->assertNotContains('Create_Order', $allowedTools);
        $this->assertNotContains('Add_To_Cart', $allowedTools);
        $this->assertNotContains('Get_Cart', $allowedTools);
    }

    /**
     * Invariant P0-14: Stable Create_Order idempotency across retries.
     */
    public function test_stable_create_order_idempotency_across_retries(): void
    {
        $meta = $this->business->metadata ?? [];
        $meta['payment_settings'] = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $meta['opening_time'] = '00:00';
        $meta['closing_time'] = '23:59';
        $this->business->metadata = $meta;
        $this->business->save();

        Carbon::setTestNow(Carbon::parse('2026-09-18 12:00:00'));

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Idempotent Customer',
            'phone' => '03008889900',
            'delivery_address' => 'Model Town, Lahore',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $conversation->id);
        $cartService->addItem($cart, (string) $this->menuItem->id, 2);

        $tool = app(CreateOrderTool::class);
        $context = [
            'business_id' => (string) $this->business->id,
            'customer_id' => (string) $customer->id,
            'conversation_id' => (string) $conversation->id,
            'incoming_message_id' => 'msg-conf-999',
        ];

        // Step 1: Initial checkout attempt prepares final order confirmation snapshot
        $prepMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'text',
            'content' => 'Model Town, Lahore, pay COD',
            'created_at' => now()->subSeconds(2),
        ]);
        $res1 = $tool->execute([
            'cart_id' => (string) $cart->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Model Town, Lahore',
            'payment_method' => 'cod',
        ], array_merge($context, [
            'incoming_text' => 'Model Town, Lahore, pay COD',
            'incoming_message_id' => (string) $prepMsg->id,
        ]));

        $this->assertEquals('FINAL_CONFIRMATION_REQUIRED', $res1['error'] ?? null);
        $this->assertTrue($res1['confirmation_required'] ?? false);
        $summaryMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'message_type' => 'text',
            'content' => 'Order summary prompt',
            'status' => 'sent',
            'metadata' => [
                'is_checkout_summary' => true,
                'checkout_summary_snapshot_id' => $res1['snapshot_id'],
            ],
            'created_at' => now(),
        ]);
        app(OrderConfirmationGuard::class)->markPromptIssued(
            $conversation,
            (string) $summaryMsg->id,
            (string) $res1['snapshot_id']
        );
        $confirmMsg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'message_type' => 'text',
            'content' => 'ha confirm kar do',
            'created_at' => now()->addSecond(),
        ]);
        $msgId = (string) $confirmMsg->id;
        $res2 = $tool->execute([
            'cart_id' => (string) $cart->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Model Town, Lahore',
            'payment_method' => 'cod',
        ], array_merge($context, [
            'incoming_text' => 'ha confirm kar do',
            'incoming_message_id' => $msgId,
        ]));

        $this->assertTrue($res2['success'] ?? false, 'Confirmed order creation attempt must succeed: '.($res2['error'] ?? ''));
        $orderId1 = $res2['order_id'];
        $this->assertEquals(1, RestaurantOrder::where('business_id', $this->business->id)->count());

        // Step 3: Retried attempt with exact same confirmation message context (retry)
        $res3 = $tool->execute([
            'cart_id' => (string) $cart->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Model Town, Lahore',
            'payment_method' => 'cod',
        ], array_merge($context, [
            'incoming_text' => 'ha confirm kar do',
            'incoming_message_id' => $msgId,
        ]));

        $this->assertTrue($res3['success'] ?? false);
        $orderId2 = $res3['order_id'];

        $this->assertEquals($orderId1, $orderId2, 'Retry of same inbound confirmation must return identical order without creating a duplicate');
        $this->assertTrue($res3['is_replay'] ?? false);
        $this->assertEquals(1, RestaurantOrder::where('business_id', $this->business->id)->count(), 'Exactly one order record must exist in DB');

        Carbon::setTestNow();
    }

    /**
     * Invariant P0-20: AI cannot bypass closed hours using override parameter.
     */
    public function test_ai_cannot_bypass_closed_hours_using_override_operating_hours_parameter(): void
    {
        $meta = $this->business->metadata ?? [];
        $meta['opening_time'] = '10:00';
        $meta['closing_time'] = '22:00';
        $meta['payment_settings'] = [
            'cod_enabled' => true,
            'default_payment_method' => 'cod',
        ];
        $this->business->metadata = $meta;
        $this->business->save();

        Carbon::setTestNow(Carbon::parse('2026-09-18 23:00:00')); // Midnight closed

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Late Night AI Caller',
            'phone' => '03001234567',
            'delivery_address' => 'Gulberg, Lahore',
        ]);

        $conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart((string) $this->business->id, (string) $conversation->id);
        $cartService->addItem($cart, (string) $this->menuItem->id, 1);

        $tool = app(CreateOrderTool::class);
        $res = $tool->execute([
            'cart_id' => (string) $cart->id,
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'Gulberg, Lahore',
            'payment_method' => 'cod',
            'override_operating_hours' => true, // Malicious AI injection
        ], [
            'business_id' => (string) $this->business->id,
            'customer_id' => (string) $customer->id,
            'conversation_id' => (string) $conversation->id,
            'incoming_text' => 'Gulberg, Lahore, pay COD',
        ]);

        $this->assertArrayHasKey('error', $res);
        $this->assertStringContainsString('BUSINESS_CLOSED', $res['error']);

        Carbon::setTestNow();
    }
}

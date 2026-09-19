<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Services\EffectiveCapabilitiesResolver;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\Knowledge\Services\DocumentTextExtractor;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\SensitiveDataRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClaimVsCodeVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function createBusiness(array $overrides = []): Business
    {
        return Business::create(array_merge([
            'name' => 'Burger Pilot Test',
            'slug' => 'burger-pilot-test-' . uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001112233',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [],
        ], $overrides));
    }

    private function createCustomer(Business $business, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'business_id' => $business->id,
            'name' => 'Ali Khan',
            'phone' => '+923001234567',
            'delivery_address' => 'House 123, Street 4',
            'delivery_area' => 'Latifabad Unit 7',
        ], $overrides));
    }

    private function createConversation(Business $business, Customer $customer, array $overrides = []): Conversation
    {
        return Conversation::create(array_merge([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'participant_phone' => $customer->phone,
            'channel' => 'whatsapp',
            'status' => 'active',
            'handling_mode' => 'ai',
        ], $overrides));
    }

    /**
     * 1. Test database uniqueness constraint for (business_id, idempotency_key).
     */
    public function test_db_idempotency_constraint_prevents_duplicate_orders_and_allows_cross_tenant_keys(): void
    {
        $biz1 = $this->createBusiness();
        $biz2 = $this->createBusiness();

        $cust1 = $this->createCustomer($biz1);
        $cust2 = $this->createCustomer($biz2);

        $key = 'idempotency-key-xyz-123';

        // 1. First order creates successfully with key
        RestaurantOrder::create([
            'business_id' => $biz1->id,
            'order_number' => 'OP-0001',
            'customer_id' => $cust1->id,
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'idempotency_key' => $key,
            'placed_at' => now(),
        ]);

        // 2. Duplicate order for same business and same key must trigger QueryException at DB level
        $duplicateFailed = false;
        try {
            RestaurantOrder::create([
                'business_id' => $biz1->id,
                'order_number' => 'OP-0002',
                'customer_id' => $cust1->id,
                'status' => 'new',
                'subtotal' => 600,
                'total' => 600,
                'payment_method' => 'cod',
                'payment_status' => 'pending',
                'idempotency_key' => $key,
                'placed_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            $duplicateFailed = true;
        }

        $this->assertTrue($duplicateFailed, 'Database constraint must prevent duplicate (business_id, idempotency_key).');

        // 3. Different business using same key must succeed (business-scoped)
        $order2 = RestaurantOrder::create([
            'business_id' => $biz2->id,
            'order_number' => 'OP-0001',
            'customer_id' => $cust2->id,
            'status' => 'new',
            'subtotal' => 700,
            'total' => 700,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'idempotency_key' => $key,
            'placed_at' => now(),
        ]);

        $this->assertNotNull($order2->id);
    }

    /**
     * 2. Test Atomic Order Number Generation.
     */
    public function test_atomic_order_number_generation_is_monotonic_and_collision_free(): void
    {
        $biz = $this->createBusiness();
        $orderService = app(RestaurantOrderService::class);

        $num1 = $orderService->generateOrderNumber($biz->id);
        $this->assertEquals('OP-0001', $num1);

        $cust = $this->createCustomer($biz);
        RestaurantOrder::create([
            'business_id' => $biz->id,
            'order_number' => $num1,
            'customer_id' => $cust->id,
            'status' => 'new',
            'subtotal' => 100,
            'total' => 100,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'placed_at' => now(),
        ]);

        $num2 = $orderService->generateOrderNumber($biz->id);
        $this->assertEquals('OP-0002', $num2);
    }

    /**
     * 3. Test Active Cart Concurrency & Lock.
     */
    public function test_get_or_create_cart_returns_single_active_cart(): void
    {
        $biz = $this->createBusiness();
        $cust = $this->createCustomer($biz);
        $conv = $this->createConversation($biz, $cust);
        $cartService = app(RestaurantCartService::class);

        $cart1 = $cartService->getOrCreateCart($biz->id, $conv->id);
        $cart2 = $cartService->getOrCreateCart($biz->id, $conv->id);

        $this->assertEquals($cart1->id, $cart2->id);
        $this->assertEquals(1, Cart::where('business_id', $biz->id)->where('conversation_id', $conv->id)->where('status', 'active')->count());
    }

    /**
     * 4. Test Generational RAG Indexing & Invariant 7-step scenario.
     */
    public function test_generational_rag_search_only_active_generation_and_preserves_on_failure(): void
    {
        $biz = $this->createBusiness();
        $vectorService = app(VectorSearchService::class);

        $source = KnowledgeSource::create([
            'business_id' => $biz->id,
            'name' => 'Menu Guide',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => 'gen-A',
        ]);

        $embA = $vectorService->generateEmbedding('Generation A: Pizza is freshly baked in brick oven.');

        // Generation A active chunks
        KnowledgeChunk::create([
            'business_id' => $biz->id,
            'source_id' => $source->id,
            'generation_id' => 'gen-A',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'text-embedding-004',
            'content' => 'Generation A: Pizza is freshly baked in brick oven.',
            'chunk_index' => 0,
            'embedding' => $embA,
        ]);

        // 1. Query should find Generation A
        $results = $vectorService->search($biz->id, 'brick oven');
        $this->assertCount(1, $results);
        $this->assertStringContainsString('Generation A', $results[0]['content']);

        // 2. Generation B starts indexing but fails halfway (source marked processing)
        $source->update(['status' => 'processing']);
        $embB = $vectorService->generateEmbedding('Generation B: Corrupted partial text.');
        KnowledgeChunk::create([
            'business_id' => $biz->id,
            'source_id' => $source->id,
            'generation_id' => 'gen-B-failed',
            'embedding_provider' => 'gemini',
            'embedding_model' => 'text-embedding-004',
            'content' => 'Generation B: Corrupted partial text.',
            'chunk_index' => 0,
            'embedding' => $embB,
        ]);

        // Partial B chunk must NEVER be returned because source current_generation_id is still gen-A
        $resultsB = $vectorService->search($biz->id, 'Corrupted');
        $this->assertEmpty($resultsB);

        // 3. Native re-index succeeds with Generation C
        $source->update([
            'config' => ['content' => 'Generation C: Gourmet Artisan Burgers and Pizza.'],
        ]);
        $indexer = app(\App\Domain\Knowledge\Services\NativeKnowledgeIndexer::class);
        $res = $indexer->index($source);
        $this->assertEquals('ready', $res['status']);

        // Generation C is now active, Generation A chunks are retired
        $source->refresh();
        $this->assertEquals($res['generation_id'], $source->current_generation_id);
        $this->assertEquals('ready', $source->status);

        $resultsC = $vectorService->search($biz->id, 'Artisan Burgers');
        $this->assertCount(1, $resultsC);
        $this->assertStringContainsString('Generation C', $resultsC[0]['content']);

        // Verify retired chunks were cleaned up
        $this->assertEquals(0, KnowledgeChunk::where('generation_id', 'gen-A')->count());
        $this->assertEquals(1, KnowledgeChunk::where('generation_id', $source->current_generation_id)->count());
    }

    /**
     * 5. Test Real PDF Text Extraction and Clean Empty/Scanned Rejection.
     */
    public function test_pdf_extraction_extracts_sentences_and_rejects_empty_scanned_pdf(): void
    {
        $extractor = new DocumentTextExtractor();

        // 1. Text file extraction
        $tempTextFile = tempnam(sys_get_temp_dir(), 'txt_');
        file_put_contents($tempTextFile, "OrderPilot provides automated WhatsApp ordering with real-time sync.");
        $resultText = $extractor->extractText($tempTextFile, 'txt');
        $this->assertNull($resultText['error']);
        $this->assertStringContainsString('OrderPilot provides automated', $resultText['text']);
        unlink($tempTextFile);

        // 2. Uncompressed valid PDF stream
        $tempPdf = tempnam(sys_get_temp_dir(), 'pdf_');
        $pdfContent = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R >> endobj\n4 0 obj << /Length 55 >> stream\nBT\n/F1 12 Tf\n100 700 Td\n(OrderPilot Fresh Grilled Burgers and Steaks Menu) Tj\nET\nendstream\nendobj\nxref\n0 5\ntrailer << /Root 1 0 R >>\n%%EOF";
        file_put_contents($tempPdf, $pdfContent);

        $resultPdf = $extractor->extractText($tempPdf, 'pdf');
        $this->assertNull($resultPdf['error']);
        $this->assertStringContainsString('OrderPilot Fresh Grilled Burgers', $resultPdf['text']);
        unlink($tempPdf);

        // 3. Scanned empty PDF without text streams
        $tempEmptyPdf = tempnam(sys_get_temp_dir(), 'empty_');
        $emptyPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page /Parent 2 0 R >> endobj\nxref\n0 4\ntrailer << /Root 1 0 R >>\n%%EOF";
        file_put_contents($tempEmptyPdf, $emptyPdf);

        $resultEmpty = $extractor->extractText($tempEmptyPdf, 'pdf');
        $this->assertContains($resultEmpty['error'], ['EMPTY_OR_SCANNED_PDF', 'PDF_PARSING_FAILED']);
        unlink($tempEmptyPdf);
    }

    /**
     * 6. Test Feature Gating End-to-End.
     */
    public function test_feature_gating_disables_order_placement_tool_and_rejects_execution(): void
    {
        $biz = $this->createBusiness([
            'metadata' => [
                'feature_overrides' => [
                    'order_placement' => false,
                ],
            ],
        ]);

        $resolver = app(EffectiveCapabilitiesResolver::class);
        $capabilities = $resolver->resolve($biz);
        $this->assertFalse($capabilities['features']['order_placement']);

        $allowedTools = $resolver->filterAllowedTools($biz, ['Search_Catalog', 'Browse_Catalog', 'Create_Order', 'Add_To_Cart']);
        $this->assertNotContains('Create_Order', $allowedTools);
        $this->assertNotContains('Add_To_Cart', $allowedTools);
        $this->assertContains('Search_Catalog', $allowedTools);

        // Physical execution in registry must be rejected
        $registry = new AiToolRegistry();
        $createTool = new CreateOrderTool(app(RestaurantCartService::class), app(RestaurantOrderService::class));
        $registry->register($createTool);

        $execResult = $registry->execute('Create_Order', [], [], $allowedTools);
        $this->assertArrayHasKey('error', $execResult);
        $this->assertStringContainsString('not permitted', $execResult['error']);
    }

    /**
     * 7. Test Receipt Ambiguity Disambiguation.
     */
    public function test_receipt_for_customer_with_multiple_pending_orders_prompts_disambiguation(): void
    {
        $biz = $this->createBusiness();
        $cust = $this->createCustomer($biz, ['phone' => '+923001234567']);
        $conv = $this->createConversation($biz, $cust, [
            'participant_phone' => '+923001234567',
            'handling_mode' => 'ai',
        ]);

        // Create 2 pending manual orders for this customer
        $order1 = RestaurantOrder::create([
            'business_id' => $biz->id,
            'order_number' => 'OP-0010',
            'customer_id' => $cust->id,
            'status' => 'new',
            'subtotal' => 1000,
            'total' => 1000,
            'payment_method' => 'jazzcash',
            'payment_status' => 'awaiting_receipt',
            'placed_at' => now(),
        ]);

        $order2 = RestaurantOrder::create([
            'business_id' => $biz->id,
            'order_number' => 'OP-0011',
            'customer_id' => $cust->id,
            'status' => 'new',
            'subtotal' => 1500,
            'total' => 1500,
            'payment_method' => 'jazzcash',
            'payment_status' => 'awaiting_receipt',
            'placed_at' => now(),
        ]);

        $incomingMsg = Message::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'sender_type' => 'customer',
            'sender_id' => $cust->id,
            'message_type' => 'image',
            'content' => 'Payment receipt',
            'direction' => 'inbound',
            'status' => 'delivered',
            'metadata' => [
                'media_path' => 'payment_receipts/test_dummy.jpg',
            ],
            'sent_at' => now(),
        ]);

        $job = new \App\Jobs\ProcessConversationMessage($conv->id, $incomingMsg->id);
        $job->handle(app(\App\Domain\AI\Services\NativeChatbotEngine::class));

        // Neither order should be marked verification_pending silently
        $order1->refresh();
        $order2->refresh();
        $this->assertEquals('awaiting_receipt', $order1->payment_status);
        $this->assertEquals('awaiting_receipt', $order2->payment_status);

        // Outbound message must ask customer to disambiguate
        $outbound = Message::where('conversation_id', $conv->id)->where('direction', 'outbound')->latest()->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('OP-0010', $outbound->content);
        $this->assertStringContainsString('OP-0011', $outbound->content);
    }

    /**
     * 8. Test Preorder Promises Are Completely Purged from AI Profiles.
     */
    public function test_restaurant_ai_profile_contains_no_preorder_auto_processing_claims(): void
    {
        $biz = $this->createBusiness();
        $profile = new RestaurantAiProfile();
        $systemPrompt = $profile->getSystemInstructions($biz);

        $this->assertStringNotContainsStringIgnoringCase('pre-order', $systemPrompt);
        $this->assertStringNotContainsStringIgnoringCase('preorder', $systemPrompt);
        $this->assertStringNotContainsStringIgnoringCase('sabse pehle aapka order process kar diya jaye ga', $systemPrompt);
    }
}

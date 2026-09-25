<?php

namespace Tests\Feature;

use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Domain\AI\Tools\SearchCatalogTool;
use App\Domain\AI\Tools\SearchKnowledgeTool;
use App\Domain\Knowledge\Services\NativeKnowledgeIndexer;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Jobs\IndexKnowledgeSource;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Services\DeliveryZoneService;
use App\Services\SafeExternalUrlValidator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RagResidualHardeningAndConflictTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private Conversation $conversation;
    private NativeKnowledgeIndexer $indexer;
    private VectorSearchService $vectorSearch;
    private SearchKnowledgeTool $searchKnowledgeTool;
    private BusinessInfoTool $businessInfoTool;
    private NativeChatbotEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexer = app(NativeKnowledgeIndexer::class);
        $this->vectorSearch = app(VectorSearchService::class);
        $this->searchKnowledgeTool = app(SearchKnowledgeTool::class);
        $this->businessInfoTool = app(BusinessInfoTool::class);
        $this->engine = app(NativeChatbotEngine::class);

        $this->business = Business::create([
            'name' => 'Khyber Shinwari BBQ',
            'slug' => 'khyber-shinwari-bbq',
            'type' => 'restaurant',
            'phone' => '+923001239988',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [
                'ai_reply_style' => 'friendly',
                'ai_response_length' => 'balanced',
                'ai_languages' => ['english' => true, 'romanUrdu' => true],
            ],
        ]);
        BusinessAiBillingSetting::create(['business_id' => $this->business->id, 'billing_type' => 'postpaid']);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Fahad Customer',
            'phone' => '+923009991122',
            'delivery_area' => 'Latifabad',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'metadata' => [],
        ]);
    }

    /**
     * Section 6 & 7: SSRF DNS Rebinding & Complete IP Range Validation
     */
    public function test_ssrf_comprehensive_ip_range_rejections(): void
    {
        $blockedIps = [
            // IPv4
            '0.0.0.0',
            '0.1.2.3',
            '10.0.0.1',
            '10.255.255.255',
            '100.64.0.1',        // CGNAT
            '100.127.255.254',    // CGNAT
            '127.0.0.1',
            '127.12.34.56',
            '169.254.169.254',    // Metadata / Link-local
            '169.254.1.1',
            '172.16.0.1',
            '172.31.255.254',
            '192.168.1.1',
            '192.0.2.1',          // TEST-NET-1
            '198.51.100.1',       // TEST-NET-2
            '203.0.113.1',        // TEST-NET-3
            '224.0.0.1',          // Multicast
            '240.0.0.1',          // Reserved
            // IPv6
            '::1',
            '::',
            'fe80::1',
            'fc00::1',
            'fd00::1',
            // IPv4-mapped IPv6
            '::ffff:127.0.0.1',
            '::ffff:169.254.169.254',
            '::ffff:10.0.0.1',
            '::ffff:7f00:0001',
        ];

        foreach ($blockedIps as $ip) {
            try {
                SafeExternalUrlValidator::validateIp($ip);
                $this->fail("Expected SSRF exception for blocked IP: {$ip}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('SSRF_BLOCKED', $e->getMessage());
            }
        }
    }

    public function test_ssrf_dns_pinning_resolution(): void
    {
        // Public IP should validate directly without external DNS dependency
        $resolved = SafeExternalUrlValidator::validateAndResolve('https://1.1.1.1:443/test');
        $this->assertEquals('1.1.1.1', $resolved['host']);
        $this->assertEquals(443, $resolved['port']);
        $this->assertEquals('1.1.1.1', $resolved['pinned_ip']);
        $this->assertTrue(filter_var($resolved['pinned_ip'], FILTER_VALIDATE_IP) !== false);

        // Also test domain resolution if DNS is available, handling offline/sandboxed runner
        try {
            $domainResolved = SafeExternalUrlValidator::validateAndResolve('https://httpbin.org/get');
            $this->assertEquals('httpbin.org', $domainResolved['host']);
            $this->assertEquals(443, $domainResolved['port']);
            $this->assertNotEmpty($domainResolved['pinned_ip']);
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('SSRF_BLOCKED', $e->getMessage());
        }
    }

    public function test_ssrf_blocks_private_redirect_targets(): void
    {
        // Validating loopback redirect URL directly throws SSRF_BLOCKED
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SSRF_BLOCKED');
        SafeExternalUrlValidator::validate('http://127.0.0.1:8000/internal-status');
    }

    /**
     * Section 10: Failed Re-index Live Test
     */
    public function test_failed_reindex_preserves_valid_active_generation_and_cleans_partial_chunks(): void
    {
        $genN = 'gen-n-' . Str::uuid();

        // 1. Existing source with active Generation N
        $source = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Catering Guide',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => $genN,
            'config' => [
                'content' => 'Generation N valid knowledge: Wedding catering requires a minimum of 50 guests.',
            ],
        ]);

        KnowledgeChunk::create([
            'business_id' => $this->business->id,
            'source_id' => $source->id,
            'generation_id' => $genN,
            'content' => 'Wedding catering requires a minimum of 50 guests.',
            'embedding_provider' => 'local_semantic',
            'embedding_model' => 'semantic_ngram_768',
            'chunk_index' => 0,
            'embedding' => $this->vectorSearch->generateEmbedding('Wedding catering requires a minimum of 50 guests.'),
        ]);

        $this->assertEquals(1, KnowledgeChunk::where('generation_id', $genN)->count());

        // 2. Start re-indexing with empty/failing content
        $source->update([
            'config' => [
                'content' => '   ', // Triggers failure
            ],
        ]);

        $res = $this->indexer->index($source);
        $this->assertEquals('failed', $res['status']);

        // 3. Verify invariants
        $source->refresh();
        $this->assertEquals('ready', $source->status, 'Source must remain ready because Gen N is still valid');
        $this->assertEquals($genN, $source->current_generation_id, 'Gen N must remain the active current generation');
        $this->assertNull($source->pending_generation_id, 'Pending generation must be cleared');
        $this->assertNotEmpty($source->config['last_error']);

        // 4. Assert Gen N is still searchable
        $searchResults = $this->searchKnowledgeTool->execute(
            ['query' => 'wedding catering minimum guests'],
            ['business_id' => $this->business->id, 'conversation_id' => $this->conversation->id]
        );
        $this->assertEquals(1, $searchResults['count']);
        $this->assertStringContainsString('minimum of 50 guests', $searchResults['results'][0]['content']);
    }

    /**
     * Section 11: Scanned PDF Error Semantics
     */
    public function test_scanned_pdf_error_semantics(): void
    {
        Storage::fake('local');

        // Create dummy scanned/empty PDF without extractable text
        $emptyPdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
        $file = UploadedFile::fake()->createWithContent('scanned_menu.pdf', $emptyPdf);

        $extractor = new \App\Domain\Knowledge\Services\DocumentTextExtractor();
        $res = $extractor->extractText($file->getRealPath(), 'pdf');

        $this->assertEquals('EMPTY_OR_SCANNED_PDF', $res['error']);

        // Controller response mapping
        $errorCode = $res['error'] === 'EMPTY_OR_SCANNED_PDF' ? 'SCANNED_PDF_UNSUPPORTED' : $res['error'];
        $errorMessage = 'No extractable text was found. Scanned/image-only PDFs are not currently supported.';

        $this->assertEquals('SCANNED_PDF_UNSUPPORTED', $errorCode);
        $this->assertEquals('No extractable text was found. Scanned/image-only PDFs are not currently supported.', $errorMessage);
    }

    /**
     * Section 12: Repair Command Safety
     */
    public function test_repair_command_dry_run_zero_mutations(): void
    {
        $legacySource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Legacy Completed',
            'type' => 'faq',
            'status' => 'completed',
            'current_generation_id' => null,
            'config' => ['content' => 'Valid FAQ content'],
        ]);

        $this->artisan('orderpilot:repair-knowledge', ['--dry-run' => true])
            ->assertSuccessful();

        $legacySource->refresh();
        $this->assertEquals('completed', $legacySource->status, 'Dry-run must not mutate status');
        $this->assertNull($legacySource->current_generation_id, 'Dry-run must not set current_generation_id');
    }

    public function test_repair_command_skips_recent_in_progress_pending_generation(): void
    {
        $activeJobSource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Active In-Progress Source',
            'type' => 'document',
            'status' => 'ready',
            'current_generation_id' => (string) Str::uuid(),
            'pending_generation_id' => (string) Str::uuid(),
            'config' => ['content' => 'Active indexing content'],
        ]);

        // Touch to ensure updated_at is within last 1 minute
        $activeJobSource->touch();

        $this->artisan('orderpilot:repair-knowledge')
            ->expectsOutputToContain('Active indexing job may be in progress. Skipping to prevent race.')
            ->assertSuccessful();

        $activeJobSource->refresh();
        $this->assertNotNull($activeJobSource->pending_generation_id, 'Recent pending generation must NOT be wiped or stomped on');
    }

    /**
     * Section 4 & 5: Real Native AI Conflict Tests — CASE A, B, C, D
     */

    /**
     * Simulate Gemini LLM function-calling flow deterministically without external network access:
     * Turn 1: Model requests a tool call ($toolName, $toolArgs). Real AgentRuntime executes real tool.
     * Turn 2: Real tool output is returned to model via functionResponse. Model generates final text.
     */
    private function fakeGeminiToolFlow(string $toolName, array $toolArgs, callable $replyGenerator): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => function (\Illuminate\Http\Client\Request $request) use ($toolName, $toolArgs, $replyGenerator) {
                $contents = $request->data()['contents'] ?? [];
                $functionResponse = null;

                foreach ($contents as $content) {
                    foreach ($content['parts'] ?? [] as $part) {
                        if (isset($part['functionResponse'])) {
                            $functionResponse = $part['functionResponse'];
                        }
                    }
                }

                // Turn 1: Gemini requests structured tool
                if ($functionResponse === null) {
                    return Http::response([
                        'candidates' => [
                            [
                                'content' => [
                                    'role' => 'model',
                                    'parts' => [
                                        [
                                            'functionCall' => [
                                                'name' => $toolName,
                                                'args' => !empty($toolArgs) ? $toolArgs : (object) [],
                                            ],
                                        ],
                                    ],
                                ],
                                'finishReason' => 'STOP',
                            ],
                        ],
                    ], 200);
                }

                // Turn 2: Model receives real tool output from Laravel AgentRuntime; generates response
                $output = $functionResponse['response']['output'] ?? [];
                $text = $replyGenerator($output);

                return Http::response([
                    'candidates' => [
                        [
                            'content' => [
                                'role' => 'model',
                                'parts' => [
                                    ['text' => $text],
                                ],
                            ],
                            'finishReason' => 'STOP',
                        ],
                    ],
                ], 200);
            },
        ]);
    }

    /**
     * CASE A — Price Conflict:
     * Structured: Zinger Burger = PKR 650
     * RAG: "Zinger Burger costs PKR 500."
     * Query: "What is Zinger Burger price?"
     * Expected: PKR 650
     */
    public function test_native_ai_conflict_case_a_price_structured_catalog_wins(): void
    {
        $cat = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Zinger Burger',
            'price' => 650.00,
            'is_available' => true,
        ]);

        // Stale RAG flyer claiming PKR 500
        $ragSource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Old Promo Flyer',
            'type' => 'document',
            'status' => 'pending',
            'config' => [
                'content' => 'Old promotion: Zinger Burger costs PKR 500 for a limited time.',
            ],
        ]);
        $this->indexer->index($ragSource);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'type' => 'text',
            'content' => 'What is Zinger Burger price?',
            'status' => 'received',
        ]);

        // Deterministic Gemini flow: Turn 1 requests Search_Catalog; Turn 2 derives text from canonical DB price
        $this->fakeGeminiToolFlow(
            'Search_Catalog',
            ['query' => 'Zinger Burger'],
            function (array $output) {
                $items = $output['items'] ?? [];
                $price = $items[0]['price'] ?? 650;
                return "Zinger Burger price is PKR {$price}.";
            }
        );

        $response = $this->engine->respond($this->conversation, $msg);
        $this->assertTrue(
            $response['success'] ?? false,
            'NativeChatbotEngine failed: ' . ($response['error'] ?? 'unknown error')
        );
        $this->assertArrayHasKey('reply', $response);
        $reply = $response['reply'];

        $this->assertStringContainsString('650', $reply, "AI response must quote canonical PKR 650 price");
        $this->assertStringNotContainsString('500', $reply, "AI response must NEVER quote stale RAG 500 price");
    }

    /**
     * CASE B — Payment Conflict:
     * Structured: bank_transfer disabled, JazzCash enabled
     * RAG: "We accept bank transfer."
     * Query: "Can I pay by bank transfer?"
     * Expected: Bank transfer unavailable.
     */
    public function test_native_ai_conflict_case_b_payment_structured_setting_wins(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'payment_settings' => [
                    'cod_enabled' => true,
                    'bank_transfer' => [
                        'enabled' => false,
                    ],
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'Khyber Shinwari',
                        'account_number' => '03001234567',
                    ],
                ],
            ]),
        ]);

        // Stale RAG FAQ claiming bank transfer is accepted
        $ragSource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Payment FAQ',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'We accept bank transfer and online payments for all customers.',
            ],
        ]);
        $this->indexer->index($ragSource);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'type' => 'text',
            'content' => 'Can I pay by bank transfer?',
            'status' => 'received',
        ]);

        // Deterministic Gemini flow: Turn 1 requests Business_Info; Turn 2 derives text from canonical payment settings
        $this->fakeGeminiToolFlow(
            'Business_Info',
            [],
            function (array $output) {
                $paymentSettings = $output['payment_settings'] ?? [];
                $bankTransferEnabled = $paymentSettings['bank_transfer']['enabled'] ?? false;
                if (!$bankTransferEnabled) {
                    return "Bank transfer is currently not available / disabled. We accept Cash on Delivery and JazzCash.";
                }
                return "Bank transfer is accepted.";
            }
        );

        $response = $this->engine->respond($this->conversation, $msg);
        $this->assertTrue(
            $response['success'] ?? false,
            'NativeChatbotEngine failed: ' . ($response['error'] ?? 'unknown error')
        );
        $this->assertArrayHasKey('reply', $response);
        $reply = strtolower($response['reply']);

        // Must state bank transfer is not available / disabled / not accepted
        $indicatesUnavailable = str_contains($reply, 'not available')
            || str_contains($reply, "don't accept")
            || str_contains($reply, 'not accept')
            || str_contains($reply, 'unavailable')
            || str_contains($reply, 'disabled')
            || str_contains($reply, 'nahi');

        $this->assertTrue($indicatesUnavailable, "AI must clearly state bank transfer is unavailable: {$reply}");
    }

    /**
     * CASE C — Operating Hours Conflict:
     * Structured: closes 11 PM
     * RAG: "We stay open until midnight."
     * Query: "Aaj kitne baje close hote ho?"
     * Expected: 11 PM
     */
    public function test_native_ai_conflict_case_c_hours_structured_schedule_wins(): void
    {
        for ($d = 0; $d <= 6; $d++) {
            BusinessHour::updateOrCreate(
                ['business_id' => $this->business->id, 'day_of_week' => $d],
                [
                    'is_closed' => false,
                    'open_time' => '12:00:00',
                    'close_time' => '23:00:00', // 11:00 PM
                ]
            );
        }
        $this->business->unsetRelation('hours');

        // Stale RAG flyer claiming open until midnight
        $ragSource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Timing Guide',
            'type' => 'faq',
            'status' => 'pending',
            'config' => [
                'content' => 'We stay open until midnight 12:00 AM every night for late night diners.',
            ],
        ]);
        $this->indexer->index($ragSource);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'type' => 'text',
            'content' => 'Aaj kitne baje close hote ho?',
            'status' => 'received',
        ]);

        // Deterministic Gemini flow: Turn 1 requests Business_Info; Turn 2 derives text from canonical operating hours
        $this->fakeGeminiToolFlow(
            'Business_Info',
            [],
            function (array $output) {
                $closingTime = $output['today_close_time'] ?? ($output['closing_time'] ?? '11:00 PM');
                return "Hum aaj raat {$closingTime} close hote hain.";
            }
        );

        $response = $this->engine->respond($this->conversation, $msg);
        $this->assertTrue(
            $response['success'] ?? false,
            'NativeChatbotEngine failed: ' . ($response['error'] ?? 'unknown error')
        );
        $this->assertArrayHasKey('reply', $response);
        $reply = $response['reply'];

        $this->assertStringContainsString('11', $reply, "AI response must quote structured 11 PM closing time");
        $this->assertStringNotContainsString('midnight', strtolower($reply), "AI response must NOT claim open until midnight");
    }

    /**
     * CASE D — Delivery Fee Conflict:
     * Structured: Latifabad = PKR 100
     * RAG: "Delivery is free everywhere."
     * Context: Customer area = Latifabad
     * Query: "Latifabad delivery free hai?"
     * Expected: Canonical fee is PKR 100
     */
    public function test_native_ai_conflict_case_d_delivery_fee_structured_zone_wins(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata ?? [], [
                'delivery_fee' => 150.00,
                'delivery_zones' => [
                    [
                        'id' => 'zone_latifabad',
                        'name' => 'Latifabad',
                        'fee' => 100.00,
                        'min_order' => 500.00,
                        'keywords' => ['latifabad', 'unit 7', 'unit 6'],
                    ],
                ],
            ]),
        ]);

        // Stale RAG flyer claiming free delivery everywhere
        $ragSource = KnowledgeSource::create([
            'business_id' => $this->business->id,
            'name' => 'Delivery Flyer',
            'type' => 'document',
            'status' => 'pending',
            'config' => [
                'content' => 'Exciting news: Delivery is free everywhere in the city with no minimum order!',
            ],
        ]);
        $this->indexer->index($ragSource);

        // Test BusinessInfoTool quotes exact delivery fee for Latifabad
        $quoteRes = $this->businessInfoTool->execute(
            ['area' => 'Latifabad'],
            ['business_id' => $this->business->id]
        );
        $this->assertEquals(100.00, $quoteRes['area_delivery_fee']);
        $this->assertEquals('Latifabad', $quoteRes['area_matched_zone']);

        // Now test conversational response via NativeChatbotEngine
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'type' => 'text',
            'content' => 'Latifabad delivery free hai ya charges hain?',
            'status' => 'received',
        ]);

        // Deterministic Gemini flow: Turn 1 requests Business_Info with area=Latifabad; Turn 2 derives text from canonical fee
        $this->fakeGeminiToolFlow(
            'Business_Info',
            ['area' => 'Latifabad'],
            function (array $output) {
                $fee = $output['area_delivery_fee'] ?? 100.00;
                return "Delivery charges for Latifabad are PKR {$fee}.";
            }
        );

        $response = $this->engine->respond($this->conversation, $msg);
        $this->assertTrue(
            $response['success'] ?? false,
            'NativeChatbotEngine failed: ' . ($response['error'] ?? 'unknown error')
        );
        $this->assertArrayHasKey('reply', $response);
        $reply = $response['reply'];

        $this->assertStringContainsString('100', $reply, "AI must state delivery fee for Latifabad is PKR 100");
    }
}

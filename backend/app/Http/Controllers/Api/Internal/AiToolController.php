<?php

namespace App\Http\Controllers\Api\Internal;

use App\Domain\AI\Services\AiToolTokenService;
use App\Domain\Knowledge\Services\VectorSearchService;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AiToolController extends Controller
{
    public function __construct(
        private readonly AiToolTokenService $tokenService,
        private readonly VectorSearchService $vectorService,
        private readonly RestaurantCartService $cartService,
        private readonly RestaurantOrderService $orderService,
        private readonly CatalogSearchService $catalogService
    ) {}

    /**
     * Helper to authenticate tool token and extract verified claims.
     */
    private function authenticateToolToken(Request $request, string $toolName, bool $requireAiMode = false): array
    {
        $token = $request->bearerToken() ?: $request->header('X-Tool-Token');
        if (!$token) {
            abort(401, 'Missing AI tool authentication token.');
        }

        try {
            $claims = $this->tokenService->verifyToken($token, $toolName);
        } catch (\InvalidArgumentException $e) {
            abort(403, $e->getMessage());
        }

        if ($requireAiMode) {
            $conversation = Conversation::with('business')->find($claims['conversation_id']);
            if (!$conversation || $conversation->handling_mode !== 'ai') {
                abort(403, 'Transactional tools are disabled while conversation is in human mode.');
            }
            if (!$conversation->business || !$conversation->business->isAiEnabled()) {
                abort(403, 'Transactional tools are disabled because business AI is disabled.');
            }
        }

        return $claims;
    }

    /**
     * Search catalog (menu items for restaurants).
     * POST /api/internal/v1/ai/tools/catalog/search
     */
    public function searchCatalog(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'search_catalog');
        $businessId = $claims['business_id'];

        $query = trim((string) $request->input('query', ''));
        $category = $request->input('category');
        $limit = (int) $request->input('limit', 10);

        $items = $this->catalogService->search($businessId, $query, $category, $limit);

        return response()->json([
            'query' => $query,
            'count' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * Browse menu & get menu flyers or text fallback.
     * POST /api/internal/v1/ai/tools/menu/get
     */
    public function getMenu(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'browse_catalog');
        $businessId = $claims['business_id'];

        $category = $request->input('category');
        $result = $this->catalogService->browse($businessId, $category);

        return response()->json($result);
    }

    /**
     * Get specific catalog item by ID.
     * GET /api/internal/v1/ai/tools/catalog/items/{id}
     */
    public function getCatalogItem(Request $request, string $id): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'search_catalog');
        $businessId = $claims['business_id'];

        $item = MenuItem::where('business_id', $businessId)
            ->where('id', $id)
            ->with(['category', 'variants', 'addOns'])
            ->first();

        if (!$item) {
            return response()->json(['error' => 'Catalog item not found.'], 404);
        }

        return response()->json([
            'id' => $item->id,
            'name' => $item->name,
            'description' => $item->description,
            'price' => (float) $item->price,
            'category' => $item->category?->name,
            'is_available' => (bool) $item->is_available,
            'variants' => $item->variants->map(fn ($v) => [
                'id' => $v->id,
                'name' => $v->name,
                'price' => (float) ($v->price_override ?? $item->price),
            ])->values()->all(),
            'add_ons' => $item->addOns->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->name,
                'price' => (float) $a->price,
            ])->values()->all(),
        ]);
    }

    /**
     * Get business profile, operating hours, delivery fees.
     * GET /api/internal/v1/ai/tools/business/info
     */
    public function getBusinessInfo(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'get_business_info');
        $businessId = $claims['business_id'];

        $business = Business::with('hours')->find($businessId);
        if (!$business) {
            return response()->json(['error' => 'Business not found.'], 404);
        }

        $metadata = $business->metadata ?? [];
        $daysMap = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

        $paymentSettings = $metadata['payment_settings'] ?? null;
        $enabledMethods = [];
        if (is_array($paymentSettings)) {
            if (!empty($paymentSettings['cod_enabled'])) {
                $enabledMethods[] = [
                    'method' => 'Cash on Delivery (COD)',
                    'code' => 'cod',
                    'details' => 'Pay cash upon delivery.',
                ];
            }
            if (!empty($paymentSettings['jazzcash']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'JazzCash',
                    'code' => 'jazzcash',
                    'account_title' => $paymentSettings['jazzcash']['account_title'] ?? null,
                    'account_number' => $paymentSettings['jazzcash']['account_number'] ?? null,
                ];
            }
            if (!empty($paymentSettings['easypaisa']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'EasyPaisa',
                    'code' => 'easypaisa',
                    'account_title' => $paymentSettings['easypaisa']['account_title'] ?? null,
                    'account_number' => $paymentSettings['easypaisa']['account_number'] ?? null,
                ];
            }
            if (!empty($paymentSettings['bank_transfer']['enabled'])) {
                $enabledMethods[] = [
                    'method' => 'Bank Transfer',
                    'code' => 'bank_transfer',
                    'bank_name' => $paymentSettings['bank_transfer']['bank_name'] ?? null,
                    'account_title' => $paymentSettings['bank_transfer']['account_title'] ?? null,
                    'account_number' => $paymentSettings['bank_transfer']['account_number'] ?? null,
                    'iban' => $paymentSettings['bank_transfer']['iban'] ?? null,
                ];
            }
        } else {
            $enabledMethods[] = [
                'method' => 'Cash on Delivery (COD)',
                'code' => 'cod',
                'details' => 'Pay cash upon delivery.',
            ];
        }

        return response()->json([
            'business_id' => $business->id,
            'name' => $business->name,
            'type' => $business->type instanceof \App\Enums\BusinessType ? $business->type->value : (string) $business->type,
            'phone' => $business->phone,
            'currency' => $business->currency,
            'timezone' => $business->timezone,
            'base_delivery_fee' => (float) ($metadata['delivery_fee'] ?? 0),
            'delivery_fee' => (float) ($metadata['delivery_fee'] ?? 0),
            'min_order_amount' => (float) ($metadata['min_order_amount'] ?? 500),
            'delivery_zones' => $metadata['delivery_zones'] ?? [],
            'address' => $metadata['address'] ?? null,
            'payment_methods' => $enabledMethods,
            'payment_instructions' => !empty($paymentSettings['instructions']) ? $paymentSettings['instructions'] : null,
            'receipt_required' => !empty($paymentSettings['receipt_required']),
            'operating_hours' => $business->hours->map(fn ($h) => [
                'day' => is_numeric($h->day_of_week) ? ($daysMap[(int) $h->day_of_week] ?? $h->day_of_week) : $h->day_of_week,
                'day_index' => (int) $h->day_of_week,
                'open' => $h->open_time,
                'close' => $h->close_time,
                'is_closed' => (bool) $h->is_closed,
            ])->values()->all(),
            'instructions' => $metadata['ai_instructions'] ?? null,
        ]);
    }

    /**
     * Search knowledge base (RAG: Real Vector Cosine Similarity Search + FAQs).
     * POST /api/internal/v1/ai/tools/knowledge/search
     */
    public function searchKnowledge(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'search_knowledge');
        $businessId = $claims['business_id'];

        $query = trim($request->input('query', ''));
        $queryEmbedding = $request->input('embedding');
        $limit = min(max((int) $request->input('limit', 5), 1), 20);

        $results = [];

        // 1. Real Vector Cosine Similarity Search on Knowledge Chunks
        if (!empty($query) || !empty($queryEmbedding)) {
            $vectorResults = $this->vectorService->search(
                $businessId,
                $query,
                $limit,
                is_array($queryEmbedding) ? $queryEmbedding : null
            );

            foreach ($vectorResults as $vr) {
                $results[] = [
                    'id' => $vr['id'],
                    'source_type' => 'vector_chunk',
                    'title' => $vr['title'],
                    'content' => $vr['content'],
                    'score' => $vr['score'],
                ];
            }
        }

        // 2. Search FAQs (exact/keyword supplement)
        if (!empty($query) && count($results) < $limit) {
            $faqs = KnowledgeFaq::where('business_id', $businessId)
                ->where('is_active', true)
                ->where(function ($q) use ($query) {
                    $q->where('question', 'like', "%{$query}%")
                      ->orWhere('answer', 'like', "%{$query}%");
                })
                ->limit($limit - count($results))
                ->get();

            foreach ($faqs as $faq) {
                $results[] = [
                    'id' => $faq->id,
                    'source_type' => 'faq',
                    'title' => $faq->question,
                    'content' => "Q: {$faq->question}\nA: {$faq->answer}",
                    'score' => 1.0,
                ];
            }
        }

        // Sort combined results by similarity score descending
        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return response()->json([
            'query' => $query,
            'business_id' => $businessId,
            'count' => count($results),
            'results' => array_slice($results, 0, $limit),
        ]);
    }

    /**
     * Knowledge Ingestion Callback from n8n workflow.
     * POST /api/internal/v1/knowledge/index-result
     */
    public function indexResult(Request $request): JsonResponse
    {
        $sourceId = $request->input('source_id');
        $chunks = $request->input('chunks', []);

        if (!$sourceId || !is_array($chunks)) {
            return response()->json(['error' => 'Invalid index result payload.'], 400);
        }

        $source = KnowledgeSource::find($sourceId);
        if (!$source) {
            return response()->json(['error' => 'Knowledge source not found.'], 404);
        }

        $businessId = $source->business_id;

        // Clear existing chunks for this source to re-index cleanly
        KnowledgeChunk::where('source_id', $source->id)->delete();

        $indexedCount = 0;
        foreach ($chunks as $c) {
            $content = trim($c['content'] ?? '');
            if (empty($content)) continue;

            $embedding = $c['embedding'] ?? null;
            if (!is_array($embedding) || count($embedding) !== VectorSearchService::VECTOR_DIMENSION) {
                // Generate 768-dim embedding if missing
                $embedding = $this->vectorService->generateEmbedding($content);
            }

            KnowledgeChunk::create([
                'business_id' => $businessId,
                'source_id' => $source->id,
                'content' => $content,
                'chunk_index' => (int) ($c['chunk_index'] ?? $indexedCount),
                'metadata' => $c['metadata'] ?? ['title' => $source->name],
                'embedding' => $embedding,
            ]);

            $indexedCount++;
        }

        $source->update(['status' => 'ready']);

        return response()->json([
            'success' => true,
            'source_id' => $source->id,
            'chunks_indexed' => $indexedCount,
        ]);
    }

    /**
     * Get active cart for the conversation.
     * GET /api/internal/v1/ai/tools/cart
     */
    public function getCart(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'get_cart');
        $cart = $this->cartService->getOrCreateCart($claims['business_id'], $claims['conversation_id']);

        return response()->json($this->cartService->formatForAi($cart));
    }

    /**
     * Add item to active cart.
     * POST /api/internal/v1/ai/tools/cart/items
     */
    public function addToCart(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'add_to_cart', true);

        $itemId = $request->input('item_id') ?: $request->input('catalog_item_id') ?: $request->input('menu_item_id');
        if (!$itemId) {
            return response()->json(['error' => 'item_id is required.'], 422);
        }

        $quantity = max((int) $request->input('quantity', 1), 1);
        $variantId = $request->input('variant_id');
        $addOnIds = (array) $request->input('add_on_ids', []);
        $instructions = $request->input('special_instructions') ?: $request->input('notes');

        try {
            $cart = $this->cartService->getOrCreateCart($claims['business_id'], $claims['conversation_id']);
            $cart = $this->cartService->addItem($cart, $itemId, $quantity, $variantId, $addOnIds, $instructions);

            return response()->json($this->cartService->formatForAi($cart), 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Update quantity of an item in the cart.
     * PATCH /api/internal/v1/ai/tools/cart/items/{id}
     * POST  /api/internal/v1/ai/tools/cart/items/update
     */
    public function updateQuantity(Request $request, ?string $id = null): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'update_quantity', true);

        $cartItemId = $id ?: $request->input('cart_item_id') ?: $request->input('item_id');
        if (!$cartItemId) {
            return response()->json(['error' => 'cart_item_id is required.'], 422);
        }

        $quantity = (int) $request->input('quantity', 1);

        try {
            $cart = $this->cartService->getOrCreateCart($claims['business_id'], $claims['conversation_id']);
            $cart = $this->cartService->updateQuantity($cart, $cartItemId, $quantity);

            return response()->json($this->cartService->formatForAi($cart), 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Remove an item from the cart.
     * DELETE /api/internal/v1/ai/tools/cart/items/{id}
     * POST   /api/internal/v1/ai/tools/cart/items/remove
     */
    public function removeFromCart(Request $request, ?string $id = null): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'remove_from_cart', true);

        $cartItemId = $id ?: $request->input('cart_item_id') ?: $request->input('item_id');
        if (!$cartItemId) {
            return response()->json(['error' => 'cart_item_id is required.'], 422);
        }

        try {
            $cart = $this->cartService->getOrCreateCart($claims['business_id'], $claims['conversation_id']);
            $cart = $this->cartService->removeItem($cart, $cartItemId);

            return response()->json($this->cartService->formatForAi($cart), 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /**
     * Create an order from active cart.
     * POST /api/internal/v1/ai/tools/orders
     */
    public function createOrder(Request $request): JsonResponse
    {
        $claims = $this->authenticateToolToken($request, 'create_order', true);

        $idempotencyKey = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');

        try {
            $orderData = $this->orderService->createFromCart(
                $claims['business_id'],
                $claims['conversation_id'],
                $request->all(),
                $idempotencyKey
            );

            return response()->json($orderData, 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }
}

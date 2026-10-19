<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\ModeAwareAiLlmClient;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiProviderCall;
use App\Models\AiRun;
use App\Models\AiToolCall;
use App\Models\Business;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\Cart;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use App\Models\RestaurantOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Opt-in live-provider smoke coverage. This test never runs in the default
 * suite: it needs both ORDERPILOT_REAL_AI_E2E=1 and a local Gemini key.
 *
 * Run locally only:
 *   $env:ORDERPILOT_REAL_AI_E2E='1'
 *   php artisan test tests/Feature/RealAiConversationalE2ESmokeTest.php
 */
#[Group('real-ai')]
class RealAiConversationalE2ESmokeTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Customer $customer;
    private MenuItem $chickenTikkaPizza;
    private MenuItem $zingerBurger;

    /** @var array<int, array<string, mixed>> */
    private array $report = [];

    private string $reportPath;

    private float $deadline;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('ORDERPILOT_REAL_AI_E2E') !== '1') {
            $this->markTestSkipped('Real AI E2E is opt-in. Set ORDERPILOT_REAL_AI_E2E=1 to run locally.');
        }

        $apiKey = $this->localGeminiApiKey();
        if ($apiKey === null) {
            $this->markTestSkipped('No local Gemini credential is available for the opt-in real AI E2E harness.');
        }

        Config::set('ai.gemini.timeout', min(8, max(1, (int) (getenv('ORDERPILOT_REAL_AI_E2E_TIMEOUT') ?: 8))));
        Config::set('ai.gemini.model', (string) (getenv('ORDERPILOT_REAL_AI_E2E_MODEL') ?: config('ai.gemini.model')));
        $this->deadline = microtime(true) + min(90, max(30, (int) (getenv('ORDERPILOT_REAL_AI_E2E_BUDGET_SECONDS') ?: 90)));
        $this->reportPath = 'real-ai-e2e/real-ai-smoke-'.now()->format('Ymd-His-u').'.json';
        $this->assertInstanceOf(ModeAwareAiLlmClient::class, app(AiLlmClient::class));
        Queue::fake([SendWhatsAppMessage::class]);

        $this->business = Business::create([
            'name' => 'Local AI E2E Fixture Restaurant',
            'slug' => 'local-ai-e2e-fixture-'.uniqid(),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'ai_enabled' => true,
            'metadata' => [
                'accept_orders_when_closed' => true,
                'delivery_enabled' => true,
                'pickup_enabled' => true,
                'delivery_fee' => 120,
                'delivery_zones' => [[
                    'name' => 'Fixture Zone',
                    'fee' => 120,
                    'keywords' => ['fixture road'],
                ]],
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
            ],
        ]);

        BusinessAiSetting::create([
            'business_id' => $this->business->id,
            'provider' => BusinessAiSetting::PROVIDER_GEMINI,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'connection_status' => BusinessAiSetting::CONNECTION_CONNECTED,
            'configured_by_type' => BusinessAiSetting::CONFIGURED_BY_SYSTEM,
        ]);
        BusinessAiCredential::create([
            'business_id' => $this->business->id,
            'provider' => BusinessAiCredential::PROVIDER_GEMINI,
            'credential_type' => BusinessAiCredential::TYPE_API_KEY,
            'encrypted_secret' => $apiKey,
            'key_last_four' => substr($apiKey, -4),
            'status' => BusinessAiCredential::STATUS_VALID,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Local E2E Customer',
            'phone' => '+923000000001',
        ]);
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Fixture Menu',
        ]);

        $this->chickenTikkaPizza = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Tikka Pizza',
            'aliases' => ['chicken tikka'],
            'price' => 900,
            'is_available' => true,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->chickenTikkaPizza->id,
            'name' => 'Regular',
            'price_override' => 900,
        ]);
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->chickenTikkaPizza->id,
            'name' => 'Large',
            'price_override' => 1200,
        ]);
        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'BBQ Chicken Tikka',
            'aliases' => ['chicken tikka'],
            'price' => 850,
            'is_available' => true,
        ]);
        $this->zingerBurger = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'aliases' => ['zingar', 'zinger'],
            'price' => 600,
            'is_available' => true,
        ]);
        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Mild Pasta',
            'price' => 700,
            'is_available' => true,
        ]);
    }

    public function test_real_gemini_menu_to_cart_smoke(): void
    {
        $menuConversation = $this->newConversation();
        $this->turn($menuConversation, 'Salam, full menu dikhao.', 'A-menu');
        $this->turn($menuConversation, '2 Zinger Burger cart mein add kar do.', 'A-add');
        $this->turn($menuConversation, 'Mera cart dikhao.', 'A-cart');
        $this->assertSame(2, $this->cartQuantity($menuConversation, $this->zingerBurger));
    }

    public function test_real_gemini_family_recommendation_to_cart_smoke(): void
    {
        $familyConversation = $this->newConversation();
        $this->turn($familyConversation, '10 logo ke liye khana suggest karo.', 'B-suggest');
        $this->turn($familyConversation, '2 Chicken Tikka Pizza aur 4 Zinger Burger add kar do.', 'B-accept');
        $this->turn($familyConversation, 'Cart aur total dikhao.', 'B-cart');
        $this->assertSame(4, $this->cartQuantity($familyConversation, $this->zingerBurger));
    }

    public function test_real_gemini_multi_item_checkout_and_replay_smoke(): void
    {
        $orderConversation = $this->newConversation();
        $this->turn($orderConversation, '2 chicken tikka aur 2 zingar add kar do.', 'C-request');
        $this->turn($orderConversation, 'Chicken Tikka Pizza.', 'C-item-choice');
        $this->turn($orderConversation, 'large wala.', 'C-variant-choice');
        $this->assertSame(2, $this->cartQuantity($orderConversation, $this->chickenTikkaPizza));
        $this->assertSame(2, $this->cartQuantity($orderConversation, $this->zingerBurger));

        $this->turn($orderConversation, 'Delivery chahiye. Fixture Road 12 par deliver karna hai aur cash on delivery.', 'C-checkout');
        $this->turn($orderConversation, 'Haan final summary bana dein.', 'C-summary');
        $confirmation = $this->turn($orderConversation, 'Krdo.', 'C-confirm');

        $orders = RestaurantOrder::query()
            ->where('business_id', $this->business->id)
            ->where('conversation_id', $orderConversation->id)
            ->with('items')
            ->get();
        $this->assertCount(1, $orders, 'A real-provider confirmation must create exactly one persisted order.');
        $this->assertSame('cod', $orders->sole()->payment_method);
        $this->assertNotEmpty($confirmation['outbound_text']);

        (new ProcessConversationMessage($orderConversation->id, $confirmation['message_id']))
            ->handle(app(\App\Domain\AI\Contracts\ChatbotEngine::class));
        $this->capture($orderConversation, null, 'C-confirm-replay');
        $this->assertSame(1, RestaurantOrder::query()
            ->where('business_id', $this->business->id)
            ->where('conversation_id', $orderConversation->id)
            ->count());

    }

    private function newConversation(): Conversation
    {
        return Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
        ]);
    }

    /** @return array{message_id: string, outbound_text: string} */
    private function turn(Conversation $conversation, string $text, string $label): array
    {
        $this->assertLessThan($this->deadline, microtime(true), "Real AI E2E budget expired before {$label}.");
        $message = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => $text,
            'message_type' => 'text',
            'status' => 'received',
        ]);

        $this->report[] = [
            'label' => $label,
            'status' => 'attempted',
            'customer_input' => $text,
        ];
        $this->writeReport();

        (new ProcessConversationMessage($conversation->id, $message->id))
            ->handle(app(\App\Domain\AI\Contracts\ChatbotEngine::class));

        return $this->capture($conversation, $message, $label);
    }

    /** @return array{message_id: string, outbound_text: string} */
    private function capture(Conversation $conversation, ?Message $incoming, string $label): array
    {
        $run = $incoming === null ? null : AiRun::query()
            ->where('conversation_id', $conversation->id)
            ->where('message_id', $incoming->id)
            ->latest('created_at')
            ->first();
        $outbound = $incoming === null ? null : Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('created_at', '>=', $incoming->created_at)
            ->latest('created_at')
            ->first();
        $cart = Cart::query()
            ->where('business_id', $this->business->id)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', ['active', 'open'])
            ->with(['items.menuItem', 'items.variant'])
            ->latest('created_at')
            ->first();
        $orders = RestaurantOrder::query()
            ->where('business_id', $this->business->id)
            ->where('conversation_id', $conversation->id)
            ->with('items')
            ->get();

        $entry = [
            'label' => $label,
            'status' => 'completed',
            'customer_input' => $incoming?->content,
            'outbound_text' => $outbound?->content,
            'outbound_media_metadata' => $outbound?->metadata['media'] ?? null,
            'ai_run' => $run === null ? null : [
                'status' => $run->status,
                'used_tools' => $run->used_tools,
                'latency_ms' => $run->latency_ms,
                'tool_calls' => AiToolCall::query()->where('ai_run_id', $run->id)->get()
                    ->map(fn (AiToolCall $call) => ['tool' => $call->tool_name, 'status' => $call->status, 'input' => $call->input, 'output' => $call->output])
                    ->all(),
                'provider_calls' => AiProviderCall::query()->where('ai_run_id', $run->id)->get()
                    ->map(fn (AiProviderCall $call) => [
                        'provider' => $call->provider,
                        'model' => $call->actual_model ?: $call->requested_model,
                        'status' => $call->status,
                        'http_status' => $call->http_status,
                        'input_tokens' => $call->input_tokens,
                        'output_tokens' => $call->output_tokens,
                        'total_tokens' => $call->total_tokens,
                        'provider_cost_usd' => $call->provider_cost_usd,
                    ])->all(),
            ],
            'cart' => $cart === null ? null : [
                'items' => $cart->items->map(fn ($item) => [
                    'item' => $item->menuItem?->name,
                    'variant' => $item->variant?->name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->total,
                ])->all(),
                'subtotal' => $cart->subtotal,
                'delivery_fee' => $cart->delivery_fee,
                'total' => $cart->total,
            ],
            'lifecycle' => collect($conversation->fresh()->metadata ?? [])
                ->only(['pending_clarification', 'pending_order_plan', 'pending_order_confirmation'])
                ->all(),
            'orders' => $orders->map(fn (RestaurantOrder $order) => [
                'order_number' => $order->order_number,
                'payment_method' => $order->payment_method,
                'fulfillment_type' => $order->fulfillment_type,
                'subtotal' => $order->subtotal,
                'delivery_fee' => $order->delivery_fee,
                'total' => $order->total,
                'items' => $order->items->map(fn ($item) => [
                    'menu_item_id' => $item->menu_item_id,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                ])->all(),
            ])->all(),
        ];
        $last = array_key_last($this->report);
        if ($last !== null && ($this->report[$last]['label'] ?? null) === $label && ($this->report[$last]['status'] ?? null) === 'attempted') {
            $this->report[$last] = $entry;
        } else {
            $this->report[] = $entry;
        }
        $this->writeReport();

        return [
            'message_id' => (string) ($incoming?->id ?? ''),
            'outbound_text' => (string) ($outbound?->content ?? ''),
        ];
    }

    private function cartQuantity(Conversation $conversation, MenuItem $item): int
    {
        $cart = Cart::query()
            ->where('business_id', $this->business->id)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', ['active', 'open'])
            ->with('items')
            ->latest('created_at')
            ->first();

        return (int) ($cart?->items->firstWhere('menu_item_id', $item->id)?->quantity ?? 0);
    }

    private function writeReport(): void
    {
        Storage::disk('local')->put(
            $this->reportPath,
            json_encode([
                'provider' => 'gemini',
                'model' => config('ai.gemini.model'),
                'timeout_seconds' => config('ai.gemini.timeout'),
                'deadline_at_epoch' => $this->deadline,
                'turns' => $this->report,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }

    private function localGeminiApiKey(): ?string
    {
        $path = base_path('.env');
        if (! is_file($path)) {
            return null;
        }

        $values = \Dotenv\Dotenv::parse((string) file_get_contents($path));
        $key = trim((string) ($values['GEMINI_API_KEY'] ?? ''));

        return $key === '' ? null : $key;
    }
}

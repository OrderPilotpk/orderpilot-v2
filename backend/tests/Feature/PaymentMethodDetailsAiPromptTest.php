<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\RestaurantAiProfile;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentMethodDetailsAiPromptTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_methods_normalize_details_and_ai_profile_generates_prompt_without_crash(): void
    {
        $this->bindDeterministicGeminiRuntimeForNonProviderTest();
        $business = Business::create([
            'name' => 'Spicy Feast Grill',
            'slug' => 'spicy-feast-grill',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [
                'ai_active' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'EB Khan',
                        'account_number' => '03110139271',
                    ],
                    'easypaisa' => [
                        'enabled' => true,
                        'account_title' => 'M. Ebad',
                        'account_number' => '03110139271',
                    ],
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'Meezan Bank',
                        'account_title' => 'Ebad Ur Rehman',
                        'account_number' => '010101010101',
                        'iban' => 'PK00MEZN010101010101',
                    ],
                    'receipt_required' => true,
                    'instructions' => 'Please share payment screenshot after transfer.',
                ],
            ],
        ]);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);

        // 1. Verify BusinessPaymentMethodService returns normalized details for each method
        $paymentService = new BusinessPaymentMethodService();
        $methods = $paymentService->getEnabledMethods($business);

        $this->assertCount(4, $methods);

        $cod = collect($methods)->firstWhere('code', 'cod');
        $this->assertNotNull($cod);
        $this->assertSame('Pay cash upon delivery.', $cod['details']);

        $jazzcash = collect($methods)->firstWhere('code', 'jazzcash');
        $this->assertNotNull($jazzcash);
        $this->assertSame('Account Title: EB Khan, Account Number: 03110139271', $jazzcash['details']);

        $easypaisa = collect($methods)->firstWhere('code', 'easypaisa');
        $this->assertNotNull($easypaisa);
        $this->assertSame('Account Title: M. Ebad, Account Number: 03110139271', $easypaisa['details']);

        $bank = collect($methods)->firstWhere('code', 'bank_transfer');
        $this->assertNotNull($bank);
        $this->assertSame('Bank: Meezan Bank, Account Title: Ebad Ur Rehman, Account Number: 010101010101, IBAN: PK00MEZN010101010101', $bank['details']);

        // 2. Verify RestaurantAiProfile::getSystemInstructions() executes without crashing on undefined array key
        $profile = new RestaurantAiProfile();
        $systemInstructions = $profile->getSystemInstructions($business);

        $this->assertStringContainsString('JazzCash: Account Title: EB Khan, Account Number: 03110139271', $systemInstructions);
        $this->assertStringContainsString('EasyPaisa: Account Title: M. Ebad, Account Number: 03110139271', $systemInstructions);
        $this->assertStringContainsString('Bank Transfer: Bank: Meezan Bank', $systemInstructions);
        $this->assertStringContainsString('Payment Instructions: Please share payment screenshot after transfer.', $systemInstructions);

        // 3. Test defensive handling with partial/missing payment details
        $partialBusiness = Business::create([
            'name' => 'Partial Payments Biz',
            'slug' => 'partial-payments-biz',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [
                'payment_settings' => [
                    'jazzcash' => [
                        'enabled' => true,
                        'account_title' => 'Only Title',
                    ],
                    'bank_transfer' => [
                        'enabled' => true,
                        'bank_name' => 'HBL',
                        'account_number' => '999888',
                    ],
                ],
            ],
        ]);

        $partialMethods = $paymentService->getEnabledMethods($partialBusiness);
        $partialJazz = collect($partialMethods)->firstWhere('code', 'jazzcash');
        $this->assertSame('Account Title: Only Title', $partialJazz['details']);

        $partialBank = collect($partialMethods)->firstWhere('code', 'bank_transfer');
        $this->assertSame('Bank: HBL, Account Number: 999888', $partialBank['details']);

        $partialInstructions = $profile->getSystemInstructions($partialBusiness);
        $this->assertStringContainsString('JazzCash: Account Title: Only Title', $partialInstructions);
        $this->assertStringContainsString('Bank Transfer: Bank: HBL, Account Number: 999888', $partialInstructions);

        // 4. Verify NativeChatbotEngine reaches Gemini/client layer without crashing during prompt building
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'role' => 'model',
                            'parts' => [
                                ['text' => 'Hello! Welcome to Spicy Feast Grill. How can I assist you today?'],
                            ],
                        ],
                        'finishReason' => 'STOP',
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 120,
                    'candidatesTokenCount' => 15,
                    'totalTokenCount' => 135,
                ],
            ], 200),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+923009988771',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'open',
            'channel' => 'whatsapp',
        ]);

        $message = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello',
            'message_type' => 'text',
        ]);

        $engine = app(NativeChatbotEngine::class);
        $response = $engine->respond($conversation, $message);

        $this->assertNotNull($response);
        $this->assertStringContainsString('Welcome to Spicy Feast Grill', $response['reply'] ?? '');
    }
}

<?php

namespace Tests\Support;

use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Enums\BusinessMemberRole;
use App\Models\Business;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialPayment;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KitchenStation;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderChangeRequest;
use App\Models\RestaurantOrderItem;
use App\Models\RestaurantTableServiceRequest;
use App\Models\RestaurantTableSession;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Illuminate\Support\Str;

/**
 * Builds a complete, fully populated restaurant ("tenant") for the launch-readiness audits: a business with an owner, a manager
 * and an operator, and at least one record of every tenant-owned kind the restaurant API can read or write. Every text value of
 * the tenant carries its own marker (for example "ZZB"), so a test can prove that a response never contains another tenant's data.
 */
trait SeedsTenantAuditData
{
    /**
     * @return array{business: Business, owner: User, manager: User, operator: User, marker: string, ids: array<string, string>}
     */
    protected function makeTenant(string $marker): array
    {
        $slug = strtolower($marker).'-'.substr(md5($marker.microtime(true).random_int(0, PHP_INT_MAX)), 0, 8);
        $business = Business::create([
            'name' => "{$marker} Restaurant",
            'slug' => $slug,
            'phone' => '+92300'.random_int(1000000, 9999999),
            'email' => "owner@{$slug}.test",
            'is_active' => true,
            'status' => 'approved',
            'vertical' => 'restaurant',
            'plan' => 'Business',
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
            'metadata' => [
                'ai_active' => true,
                'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'bank_transfer' => ['enabled' => true, 'bank_name' => "{$marker} Bank", 'account_title' => "{$marker} Title", 'account_number' => "PK00{$marker}123456"]],
            ],
        ]);

        $users = [];
        foreach ([BusinessMemberRole::OWNER, BusinessMemberRole::MANAGER, BusinessMemberRole::OPERATOR] as $role) {
            $user = User::factory()->create(['name' => "{$marker} {$role->value}", 'email' => "{$role->value}@{$slug}.test"]);
            BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role->value, 'is_active' => true]);
            $users[$role->value] = $user;
        }

        $ids = $this->seedTenantRecords($business, $marker, $users['owner']);

        return ['business' => $business, 'owner' => $users['owner'], 'manager' => $users['manager'], 'operator' => $users['operator'], 'marker' => $marker, 'ids' => $ids];
    }

    /** @return array<string, string> */
    private function seedTenantRecords(Business $business, string $marker, User $owner): array
    {
        $bid = $business->id;
        $ids = [];

        $ids['customer'] = Customer::create(['business_id' => $bid, 'name' => "{$marker} Customer", 'phone' => '+92301'.random_int(1000000, 9999999), 'delivery_address' => "{$marker} Street 1"])->id;
        $ids['category'] = MenuCategory::create(['business_id' => $bid, 'name' => "{$marker} Mains"])->id;
        $ids['item'] = MenuItem::create(['business_id' => $bid, 'category_id' => $ids['category'], 'name' => "{$marker} Burger", 'price' => 500, 'is_available' => true])->id;
        $ids['addon'] = MenuItem::create(['business_id' => $bid, 'category_id' => $ids['category'], 'name' => "{$marker} Fries", 'price' => 100, 'is_available' => true])->id;
        $ids['deal'] = MenuDeal::create(['business_id' => $bid, 'group_name' => "{$marker} Group", 'name' => "{$marker} Deal", 'description' => "{$marker} deal text", 'price' => 900, 'is_available' => true])->id;
        $ids['flyer'] = MenuFlyer::create([
            'business_id' => $bid, 'storage_disk' => 'public', 'original_name' => "{$marker}.jpg", 'file_path' => "flyers/{$marker}.jpg", 'file_url' => '',
            'file_size' => 11, 'mime_type' => 'image/jpeg', 'extension' => 'jpg', 'status' => 'ready',
        ])->id;

        $ids['menuimport'] = \App\Models\MenuImageImport::withoutGlobalScopes()->create([
            'business_id' => $bid, 'status' => 'done', 'images_key' => hash('sha256', $marker), 'image_hashes' => [], 'items_count' => 1,
            'items' => [['id' => 'r1', 'category' => "{$marker} Mains", 'name' => "{$marker} Photo Karahi", 'description' => '', 'price' => 900, 'variants' => [], 'confidence' => 'high', 'note' => '']],
        ])->id;

        $conversation = Conversation::create(['business_id' => $bid, 'customer_id' => $ids['customer'], 'channel' => 'whatsapp', 'status' => 'active', 'handling_mode' => 'ai']);
        $ids['conversation'] = $conversation->id;
        $ids['message'] = Message::create([
            'business_id' => $bid, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'message_type' => 'text',
            'content' => "{$marker} secret message", 'status' => 'delivered',
        ])->id;

        $session = RestaurantTableSession::create([
            'business_id' => $bid, 'table_number' => '07', 'primary_customer_id' => $ids['customer'], 'status' => 'active', 'active_slot' => 1,
            'session_token_hash' => hash('sha256', $marker.'tok'), 'encrypted_session_token' => encrypt($marker.'tok'), 'opened_at' => now(), 'last_activity_at' => now(),
        ]);
        $ids['session'] = $session->id;

        $order = RestaurantOrder::create([
            'business_id' => $bid, 'customer_id' => $ids['customer'], 'table_session_id' => $session->id, 'order_number' => "{$marker}-1001",
            'status' => 'pending', 'fulfillment_type' => 'dine_in', 'table_number' => '07', 'subtotal' => 500, 'delivery_fee' => 0, 'discount' => 0, 'total' => 500,
            'payment_method' => 'bank_transfer', 'payment_status' => 'verification_pending', 'payment_receipt_path' => "receipts/{$marker}.jpg",
            'source' => 'qr_menu', 'placed_at' => now(), 'customer_name' => "{$marker} Customer", 'customer_phone' => '+923000000000',
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => "{$marker} Burger", 'quantity' => 1, 'unit_price' => 500, 'line_total' => 500]);
        $ids['order'] = $order->id;

        $ids['changeRequest'] = RestaurantOrderChangeRequest::create([
            'business_id' => $bid, 'table_session_id' => $session->id, 'restaurant_order_id' => $order->id, 'type' => 'change_order', 'status' => 'requested',
            'active_slot' => 1, 'customer_note' => "{$marker} change note", 'requested_at' => now(),
        ])->id;
        $ids['serviceRequest'] = RestaurantTableServiceRequest::create([
            'business_id' => $bid, 'table_session_id' => $session->id, 'type' => 'request_bill', 'status' => 'requested', 'active_slot' => 1, 'requested_at' => now(),
        ])->id;

        $ids['station'] = KitchenStation::create(['business_id' => $bid, 'name' => "{$marker} Kitchen"])->id;
        $ids['faq'] = KnowledgeFaq::create(['business_id' => $bid, 'question' => "{$marker} question?", 'answer' => "{$marker} answer", 'is_active' => true])->id;
        $ids['source'] = KnowledgeSource::create(['business_id' => $bid, 'type' => 'manual', 'name' => "{$marker} Guide", 'status' => 'ready', 'current_generation_id' => (string) Str::uuid()])->id;

        // Money: a verified top-up credited to the wallet (so the wallet and its ledger have rows), and a second, still pending, claim.
        $admin = User::factory()->create(['is_superadmin' => true]);
        $verified = $this->makeTopUp($business, $owner, 100_000, "{$marker}REFV".random_int(1000, 9999), WalletTopUp::STATUS_VERIFIED, $admin);
        $credit = app(WalletService::class)->creditVerifiedTopUp((string) $bid, $verified);
        $verified->update(['wallet_transaction_id' => $credit['transaction']->id]);
        $ids['topUp'] = $this->makeTopUp($business, $owner, 60_000, "{$marker}REFP".random_int(1000, 9999), WalletTopUp::STATUS_PENDING)->id;
        $ids['walletTransaction'] = (string) WalletTransaction::withoutGlobalScopes()->where('business_id', $bid)->value('id');

        $ids['statement'] = BusinessBillingStatement::create([
            'business_id' => $bid, 'statement_number' => "STMT-{$marker}-".uniqid(), 'period_start' => now()->startOfWeek(), 'period_end' => now()->endOfWeek(),
            'gross_fee_minor' => 1000, 'adjustments_minor' => 0, 'final_payable_minor' => 1000, 'settled_minor' => 0, 'outstanding_minor' => 1000, 'currency' => 'PKR',
            'statement_status' => BusinessBillingStatement::STATUS_OPEN, 'collection_status' => 'unpaid',
        ])->id;
        $ids['payment'] = CommercialPayment::create([
            'business_id' => $bid, 'amount_minor' => 4000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'status' => CommercialPayment::STATUS_PENDING,
            'external_reference' => "{$marker}-PAYREF", 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $owner->id,
        ])->id;

        // Monthly billing Phase 3: a subscription with an open invoice and a pending payment on it (read through the invoice and receipt routes).
        $plan = SubscriptionPlan::create(['slug' => 'seed-'.Str::lower(Str::random(10)), 'internal_name' => "{$marker} Plan", 'status' => 'published', 'visibility' => 'private', 'display_order' => 1, 'is_recommended' => false, 'ever_published' => true]);
        $version = SubscriptionPlanVersion::create(['plan_id' => $plan->id, 'version' => 1, 'name' => "{$marker} Plan", 'price_minor' => 250000, 'currency' => 'PKR', 'interval' => 'month', 'features' => [], 'limits' => [], 'status' => 'published', 'published_at' => now()]);
        $subscription = BusinessSubscription::create(['business_id' => $bid, 'plan_id' => $plan->id, 'plan_version_id' => $version->id, 'started_at' => now()->subDay(), 'anchor_day' => 1, 'timezone' => 'UTC', 'current_guard' => 'current', 'lock_version' => 0]);
        $invoice = SubscriptionInvoice::create([
            'invoice_number' => 'OPS-'.$marker.'-'.random_int(100000, 999999), 'business_id' => $bid, 'subscription_id' => $subscription->id, 'plan_version_id' => $version->id,
            'plan_snapshot' => ['name' => "{$marker} Plan", 'version' => 1, 'price_minor' => 250000], 'amount_minor' => 250000, 'currency' => 'PKR', 'kind' => 'initial',
            'expected_period_start' => now(), 'issued_at' => now(), 'due_at' => now(), 'status' => 'open', 'terms_changed' => false, 'issue_key' => 'seed:'.Str::uuid(),
        ]);
        $ids['subscriptionInvoice'] = $invoice->id;
        $ids['subscriptionPayment'] = SubscriptionPayment::create([
            'business_id' => $bid, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => 250000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => "{$marker}-SUBREF",
            'reference_key' => "bank_transfer:{$marker}-SUBREF", 'status' => 'pending_verification', 'accepted_plan_version_id' => $version->id, 'accepted_amount_minor' => 250000, 'accepted_at' => now(),
            'submitted_by_id' => (string) $owner->id, 'submitted_at' => now(), 'idempotency_key' => 'seed-'.Str::uuid(),
        ])->id;
        $billed = RestaurantOrder::create([
            'business_id' => $bid, 'customer_id' => $ids['customer'], 'order_number' => "{$marker}-BILLED", 'status' => 'completed', 'total' => '100.00', 'subtotal' => '100.00',
            'payment_method' => 'cod', 'payment_status' => 'paid', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        $ids['billingOrder'] = OrderBillingEntry::create([
            'business_id' => $bid, 'restaurant_order_id' => $billed->id, 'order_number_snapshot' => $billed->order_number, 'source_snapshot' => 'web',
            'order_value_minor' => 10000, 'eligible_value_minor' => 10000, 'fee_amount_minor' => 300, 'currency' => 'PKR',
            'billing_status' => OrderBillingEntry::STATUS_CHARGED, 'calculated_at' => now(),
        ])->id;
        $ids['aiStatement'] = BusinessAiBillingStatement::create([
            'business_id' => $bid, 'statement_number' => "STMT-AI-{$marker}", 'billing_type' => 'managed_postpaid', 'statement_type' => 'postpaid_statement', 'currency' => 'PKR',
            'period_start' => now()->startOfMonth(), 'period_end' => now()->endOfMonth(), 'statement_status' => 'finalized', 'collection_status' => 'unpaid',
            'provider_cost_pkr' => 2.8, 'managed_service_fee_pkr' => 0.28, 'billable_ai_total_pkr' => 3.08, 'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 308, 'outstanding_amount_minor' => 308, 'usage_summary' => ['calls_count' => 1], 'financial_snapshot' => ['provider_cost_pkr' => 2.8], 'diagnostics' => [],
        ])->id;

        // A saved storefront banner (the file itself is not needed: the isolation check is that no other business can see or remove it).
        $ids['banner'] = (string) Str::uuid();
        $business->forceFill(['metadata' => array_merge($business->metadata ?? [], ['website' => ['banners' => [['id' => $ids['banner']]]]])])->save();

        return array_map('strval', $ids);
    }

    protected function makeTopUp(Business $business, User $submitter, int $amountMinor, string $reference, string $status, ?User $verifier = null): WalletTopUp
    {
        $unique = strtolower($reference);

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => $reference,
            'reference_key' => 'bank_transfer:'.strtoupper($reference), 'status' => $status, 'idempotency_key' => 'seed-'.$unique, 'minimum_applied_minor' => 50_000,
            'proof_disk' => 'local', 'proof_path' => "p/{$unique}.png", 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1, 'proof_sha256' => hash('sha256', $unique),
            'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $submitter->id,
            'verified_at' => $verifier ? now() : null, 'verified_by_type' => $verifier ? 'user' : null, 'verified_by_id' => $verifier ? (string) $verifier->id : null,
        ]);
    }
}

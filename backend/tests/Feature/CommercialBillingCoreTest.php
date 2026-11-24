<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialAuditRecord;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class CommercialBillingCoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_pricing_versions_are_effective_dated_non_overlapping_and_immutable_after_use(): void
    {
        $business = $this->business('pricing');
        $pricing = $this->pricing($business, [
            'effective_from' => Carbon::parse('2026-10-01'),
            'effective_until' => Carbon::parse('2026-12-01'),
            'rate_basis_points' => 1000,
        ]);
        $future = $this->pricing($business, [
            'effective_from' => Carbon::parse('2026-12-01'),
            'rate_basis_points' => 750,
        ]);

        $this->assertSame(1, $pricing->version);
        $this->assertSame(2, $future->version);
        $this->assertSame($pricing->id, app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::parse('2026-11-01'))->id);
        $this->assertSame($future->id, app(CommercialPricingVersionService::class)->resolve($business->id, Carbon::parse('2026-12-01'))->id);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('COMMERCIAL_PRICING_OVERLAP');
        app(CommercialPricingVersionService::class)->create($business->id, $this->pricingAttributes([
            'effective_from' => Carbon::parse('2026-11-15'),
        ]));
    }

    public function test_used_pricing_snapshot_cannot_be_changed(): void
    {
        $business = $this->business('immutable');
        $pricing = $this->pricing($business);
        $order = $this->order($business, 'qr_menu', 'completed', false);
        app(CommercialOrderBillingService::class)->process($order->id);

        $this->expectException(LogicException::class);
        $pricing->update(['rate_basis_points' => 750]);
    }

    public function test_open_ended_pricing_can_be_atomically_superseded_without_changing_historical_rate(): void
    {
        $business = $this->business('supersede');
        $old = $this->pricing($business, ['effective_from' => Carbon::parse('2026-09-01 00:00:00')]);
        $effective = Carbon::parse('2026-10-05 00:00:00');
        $new = app(CommercialPricingVersionService::class)->supersede($business->id, $this->pricingAttributes([
            'effective_from' => $effective, 'rate_basis_points' => 800,
        ]), 'Contract renewal');

        $this->assertSame(1000, $old->fresh()->rate_basis_points);
        $this->assertTrue($old->fresh()->effective_until->equalTo($effective));
        $this->assertSame(800, $new->rate_basis_points);
        $this->assertNull($new->effective_until);
        $this->assertSame($old->id, app(CommercialPricingVersionService::class)->resolve($business->id, $effective->copy()->subSecond())->id);
        $this->assertSame($new->id, app(CommercialPricingVersionService::class)->resolve($business->id, $effective)->id);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'pricing_changed')->firstOrFail();
        $this->assertSame($old->id, $audit->old_values['id']);
        $this->assertSame($new->id, $audit->new_values['id']);
        $this->assertSame('Contract renewal', $audit->reason);
    }

    public function test_inconsistent_order_financial_snapshots_require_review_instead_of_charging(): void
    {
        $business = $this->business('reconciliation');
        $this->pricing($business);
        $billing = app(CommercialOrderBillingService::class);

        $itemMismatch = $this->order($business, 'web', 'completed', false, ['subtotal' => '99.00']);
        $entry = $billing->process($itemMismatch->id);
        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $entry->billing_status);
        $this->assertSame('data_inconsistent', $entry->exclusion_reason);
        $this->assertSame('order_total_mismatch', $entry->calculation_breakdown['review_reason']);
        $this->assertSame(0, $entry->fee_amount_minor);

        $badDiscount = $this->order($business, 'web', 'completed', false, ['discount' => '130.00', 'total' => '0.00']);
        $entry = $billing->process($badDiscount->id);
        $this->assertSame('discount_exceeds_base', $entry->calculation_breakdown['review_reason']);

        $pickupWithDelivery = $this->order($business, 'web', 'completed', false, ['fulfillment_type' => 'pickup']);
        $entry = $billing->process($pickupWithDelivery->id);
        $this->assertSame('non_delivery_order_has_delivery_fee', $entry->calculation_breakdown['review_reason']);
    }

    public function test_only_a_held_whatsapp_ai_order_is_charged_and_every_other_source_or_state_is_free_or_excluded(): void
    {
        $business = $this->business('sources');
        $approved = now()->subDays(30)->startOfSecond();
        $business->forceFill(['trial_started_at' => $approved, 'trial_ends_at' => $approved->copy()->addDays(14)])->save();
        app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14));
        $this->fund($business, 1_000_000);
        $billing = app(CommercialOrderBillingService::class);

        // A WhatsApp AI order: its commission is held when it is accepted, then charged exactly that when it completes.
        $order = $this->order($business, 'whatsapp_ai', 'confirmed', false);
        $hold = app(WalletOrderLifecycle::class)->reserveForOrder($order);
        $this->assertGreaterThan(0, $hold['reservation']->amount_minor);
        $order->update(['status' => 'completed', 'completed_at' => now()]);
        $entry = $billing->process($order->id);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame((int) $hold['reservation']->amount_minor, $entry->fee_amount_minor);

        // QR and web orders (any spelling) are free under pay-as-you-go: recorded, never charged.
        foreach (['web', 'qr_menu'] as $source) {
            $free = $billing->process($this->order($business, $source, 'completed', false)->id);
            $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $free->billing_status, $source);
            $this->assertSame(0, $free->fee_amount_minor);
            $this->assertContains($free->exclusion_reason, ['prepaid_source_free', 'source_not_billable_by_policy'], 'free because the PAYG price only bills WhatsApp AI orders');
        }
        // Manual and human-handled sources are never commissionable.
        foreach (['dashboard', 'admin', 'whatsapp', 'whatsapp_human'] as $source) {
            $manual = $billing->process($this->order($business, $source, 'completed', false)->id);
            $this->assertSame(OrderBillingEntry::STATUS_EXCLUDED, $manual->billing_status, $source);
            $this->assertNotNull($manual->exclusion_reason);
            $this->assertSame(0, $manual->fee_amount_minor);
        }
        $this->assertSame('test_order', $billing->process($this->order($business, 'whatsapp_ai', 'completed', true)->id)->exclusion_reason);
        $this->assertSame('charge_trigger_not_reached', $billing->process($this->order($business, 'whatsapp_ai', 'cancelled', false)->id)->exclusion_reason);
    }

    public function test_pricing_and_entries_are_business_scoped(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $pricingA = $this->pricing($businessA);
        $orderB = $this->order($businessB, 'web', 'completed', false);

        $entry = app(CommercialOrderBillingService::class)->process($orderB->id);

        $this->assertSame(OrderBillingEntry::STATUS_PENDING, $entry->billing_status);
        $this->assertNull($entry->pricing_version_id);
        $this->assertNull(app(CommercialPricingVersionService::class)->resolve($businessB->id, now()));
        $this->assertNotNull(BusinessBillingPricingVersion::withoutGlobalScopes()->find($pricingA->id));
    }

    private function pricing(Business $business, array $overrides = []): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, $this->pricingAttributes($overrides));
    }

    private function pricingAttributes(array $overrides = []): array
    {
        return array_merge([
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['whatsapp_ai', 'web', 'table_qr'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => now()->subDay(),
        ], $overrides);
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Commercial '.$suffix.' '.uniqid(),
            'slug' => 'commercial-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }

    private function order(Business $business, string $source, string $status, bool $isTest, array $amounts = []): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Commercial Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create(array_merge([
            'business_id' => $business->id,
            'order_number' => strtoupper(substr($source, 0, 3)).'-'.uniqid(),
            'customer_id' => $customer->id,
            'status' => $status,
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '20.00',
            'discount' => '10.00',
            'total' => '110.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => $source,
            'is_test' => $isTest,
            'placed_at' => now()->subHour(),
            'completed_at' => $status === 'completed' ? now() : null,
        ], $amounts));
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Pizza',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => $amounts['subtotal'] ?? '100.00',
        ]);

        return $order->fresh('items');
    }

    private function fund(Business $business, int $amountMinor): void
    {
        $owner = User::factory()->create();
        $verifier = User::factory()->create();
        $verifier->forceFill(['is_superadmin' => true])->save();
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) $owner->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $verifier->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Replaces the pay-as-you-go invariants that the removed weekly tests only exercised through statements: the SuperAdmin and
 * restaurant commercial reads (order detail snapshot, overview accrual boundaries, business detail, tenant isolation), the retired
 * weekly endpoints answering truthfully, and the SuperAdmin notification list. Every restaurant is pay-as-you-go.
 */
class CommercialBillingPaygReadsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/superadmin/commercial-billing';

    public function test_superadmin_order_detail_returns_business_scoped_historical_snapshots(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('detail');
        $other = $this->business('other');
        $version = $this->version($business);
        $this->version($other);
        [$order, $entry] = $this->chargedOrder($business, $version, fee: 700, completedAt: now(), withItems: true);

        $response = $this->actingAs($admin)->getJson(self::ADMIN.'/businesses/'.$business->id.'/orders/'.$entry->id)->assertOk();
        $response->assertJsonPath('data.order.customer.name', 'Snapshot Customer')
            ->assertJsonPath('data.order.total.minor', 14000)
            ->assertJsonPath('data.order.items.0.name', 'Pizza')
            ->assertJsonPath('data.order.items.0.variant', 'Large')
            ->assertJsonPath('data.order.items.0.add_ons.0.name', 'Extra cheese')
            ->assertJsonPath('data.order.items.0.deal.name', 'Lunch deal')
            ->assertJsonPath('data.order.area', 'Lahore')
            ->assertJsonPath('data.commercial.pricing_version', 1)
            ->assertJsonPath('data.commercial.order_value.minor', 14000)
            ->assertJsonPath('data.commercial.eligible_value.minor', 14000)
            ->assertJsonPath('data.commercial.fee.minor', 700);
        $this->assertStringNotContainsString('password', strtolower($response->getContent()));

        // Tenant isolation: the same entry id under another business is not found, and a non-SuperAdmin is refused.
        $this->actingAs($admin)->getJson(self::ADMIN.'/businesses/'.$other->id.'/orders/'.$entry->id)->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson(self::ADMIN.'/businesses/'.$business->id.'/orders/'.$entry->id)->assertForbidden();
    }

    public function test_superadmin_overview_accrues_charged_fees_over_a_half_open_utc_period_and_reports_no_statement_figures(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('overview');
        $version = $this->version($business);
        $start = Carbon::parse('2026-10-01 00:00:00', 'UTC');
        $end = Carbon::parse('2026-11-01 00:00:00', 'UTC');

        $this->chargedOrder($business, $version, 700, $start->copy());                       // first instant: included
        $this->chargedOrder($business, $version, 300, $end->copy()->subSecond());            // last second: included
        $this->chargedOrder($business, $version, 900, $end->copy());                         // the end instant belongs to the next period
        $this->chargedOrder($business, $version, 500, $start->copy()->subSecond());          // before the period
        $this->chargedOrder($business, $version, 0, $start->copy()->addDay(), status: 'excluded');   // excluded: never accrues

        $data = $this->actingAs($admin)->getJson(self::ADMIN.'/overview?'.http_build_query(['period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String()]))
            ->assertOk()->json('data');

        $this->assertSame(2, $data['billable_orders']);
        $this->assertSame(1000, $data['accrued_gross_fee']['minor']);
        $this->assertSame(1000, $data['accrued_net_fee']['minor'], 'no refund was posted in the period');
        $this->assertSame('[start,end)', $data['period']['semantics']);
        $this->assertArrayHasKey('prepaid_wallet', $data);
        foreach (['statemented_payable', 'finalized_payable', 'collected', 'outstanding', 'receivables', 'gross_revenue', 'net_revenue'] as $retired) {
            $this->assertArrayNotHasKey($retired, $data, "{$retired} belonged to weekly statements and is gone");
        }
        $this->actingAs(User::factory()->create())->getJson(self::ADMIN.'/overview')->assertForbidden();
    }

    public function test_business_detail_resolves_the_current_price_on_the_server_and_carries_no_weekly_figures(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('detail-pricing');
        $this->version($business, 300, now()->subDays(60), now()->subDays(10));
        $this->version($business, 500, now()->subDays(10));

        $data = $this->actingAs($admin)->getJson(self::ADMIN.'/businesses/'.$business->id)->assertOk()->json('data');

        $this->assertSame(2, $data['current_pricing_version']['version'], 'the version in force now is chosen by the server, not the client');
        $this->assertSame('5.00%', $data['current_pricing_version']['percent']);
        $this->assertCount(2, $data['pricing_versions']);
        $this->assertSame('active', $data['billing_status']);
        $this->assertSame('not_configured', $data['account_limit']['state']);
        $this->assertFalse($data['restriction']['is_restricted']);
        foreach (['receivables', 'current_week'] as $retired) {
            $this->assertArrayNotHasKey($retired, $data['overview']);
        }
        $this->actingAs($admin)->getJson(self::ADMIN.'/businesses/'.Str::uuid())->assertNotFound();
        $this->actingAs(User::factory()->create())->getJson(self::ADMIN.'/businesses/'.$business->id)->assertForbidden();
    }

    public function test_the_restaurant_reads_only_its_own_orders_and_the_retired_weekly_endpoints_answer_truthfully(): void
    {
        [$owner, $business] = $this->businessWithOwner('mine');
        [, $other] = $this->businessWithOwner('theirs');
        $version = $this->version($business);
        [, $entry] = $this->chargedOrder($business, $version, 700, now());
        [, $foreign] = $this->chargedOrder($other, $this->version($other), 700, now());
        $as = fn () => $this->actingAs($owner)->withHeader('X-Business-Id', $business->id);

        $as()->getJson('/api/v1/billing/orders/'.$entry->id)->assertOk()->assertJsonPath('data.fee.minor', 700);
        $as()->getJson('/api/v1/billing/orders/'.$foreign->id)->assertNotFound();

        // Weekly billing is retired: nothing is owed, nothing is listed, and nothing can be submitted.
        $as()->getJson('/api/v1/billing/reminders')->assertOk()->assertJsonPath('data.state', 'clear')->assertJsonPath('data.outstanding.minor', 0);
        $as()->getJson('/api/v1/billing/statements')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $as()->getJson('/api/v1/billing/statements/'.Str::uuid())->assertNotFound();
        $as()->getJson('/api/v1/billing/payments')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $as()->postJson('/api/v1/billing/payments', ['amount_minor' => 1000, 'payment_method' => 'bank_transfer'])->assertStatus(410)->assertJsonPath('error.code', 'WEEKLY_BILLING_RETIRED');
    }

    public function test_the_restaurant_overview_shows_its_real_rate_and_this_months_charged_fees_and_nothing_internal(): void
    {
        [$owner, $business] = $this->businessWithOwner('overview');
        $version = $this->version($business, 500);
        $this->chargedOrder($business, $version, 700, now());
        $this->chargedOrder($business, $version, 300, now()->subMinute());
        $this->chargedOrder($business, $version, 0, now(), status: 'excluded');

        $response = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/overview')->assertOk();
        $response->assertJsonPath('data.current_fee_rate.configured', true)
            ->assertJsonPath('data.current_fee_rate.percent', '5.00%')
            ->assertJsonPath('data.estimated_charges.minor', 1000)
            ->assertJsonPath('data.orders_handled', 3);
        $body = strtolower($response->getContent());
        foreach (['ai_cost', 'provider_cost', 'managed_cost', 'token'] as $internal) {
            $this->assertStringNotContainsString($internal, $body, 'internal AI cost figures are never shown to the restaurant');
        }
        $data = $response->json('data');
        foreach (['receivables', 'current_week'] as $retired) {
            $this->assertArrayNotHasKey($retired, $data);
        }
    }

    public function test_the_superadmin_notification_list_shows_pending_wallet_top_ups_only_capped_at_ten_with_the_real_count(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('notify');
        foreach (range(1, 12) as $i) {
            $this->pendingTopUp($business, "ref-{$i}");
        }
        $this->pendingTopUp($business, 'ref-done', WalletTopUp::STATUS_REJECTED);

        $data = $this->actingAs($admin)->getJson('/api/v1/superadmin/notifications')->assertOk()->json('data');

        $this->assertSame(12, $data['pending_wallet_topups']['count'], 'the count is the real total, rejected claims are not pending');
        $this->assertCount(10, $data['pending_wallet_topups']['items']);
        $this->assertArrayNotHasKey('pending_payments', $data, 'weekly statement payments no longer exist');
        $item = $data['pending_wallet_topups']['items'][0];
        foreach (['proof_path', 'proof_sha256', 'proof_disk', 'submitted_by_id'] as $secret) {
            $this->assertArrayNotHasKey($secret, $item, 'only safe fields are exposed');
        }
        $this->actingAs(User::factory()->create())->getJson('/api/v1/superadmin/notifications')->assertForbidden();
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Reads '.$suffix.' '.uniqid(), 'slug' => 'reads-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
    }

    /** @return array{0: User, 1: Business} */
    private function businessWithOwner(string $suffix): array
    {
        $business = $this->business($suffix);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function version(Business $business, int $basisPoints = 500, mixed $from = null, mixed $until = null): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => $basisPoints, 'billable_sources' => ['whatsapp_ai'], 'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
            'effective_from' => $from ?? now()->subYear(), 'effective_until' => $until,
        ]);
    }

    /** A completed WhatsApp AI order with its (already settled) billing entry. @return array{0: RestaurantOrder, 1: OrderBillingEntry} */
    private function chargedOrder(Business $business, BusinessBillingPricingVersion $version, int $fee, mixed $completedAt, bool $withItems = false, string $status = 'charged'): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Snapshot Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'RD-'.uniqid(), 'status' => 'completed', 'fulfillment_type' => 'delivery',
            'delivery_address' => 'Unit 7', 'area' => 'Lahore', 'subtotal' => '120.00', 'delivery_fee' => '20.00', 'discount' => '0.00', 'total' => '140.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false,
            'placed_at' => Carbon::parse($completedAt)->subHour(), 'completed_at' => $completedAt,
        ]);
        if ($withItems) {
            RestaurantOrderItem::create([
                'restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1, 'variant_name_snapshot' => 'Large',
                'variant_price_adjustment' => '20.00', 'add_ons_snapshot' => [['name' => 'Extra cheese', 'price' => '10.00']], 'deal_snapshot' => ['name' => 'Lunch deal'], 'line_total' => '120.00',
            ]);
        }
        $entry = OrderBillingEntry::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
            'pricing_version_id' => $version->id, 'order_value_minor' => 14000, 'eligible_value_minor' => 14000, 'billing_model_snapshot' => 'percentage',
            'rate_snapshot_basis_points' => (int) $version->rate_basis_points, 'fee_amount_minor' => $fee, 'currency' => 'PKR', 'billing_status' => $status,
            'calculation_breakdown' => [], 'finalized_at' => $completedAt,
        ]);

        return [$order, $entry];
    }

    private function pendingTopUp(Business $business, string $reference, string $status = WalletTopUp::STATUS_PENDING): WalletTopUp
    {
        $submitter = User::factory()->create();
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $reference));

        return WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => 100_000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => $reference,
            'reference_key' => 'bank_transfer:'.$key.uniqid(), 'status' => $status, 'idempotency_key' => 'k-'.uniqid(), 'minimum_applied_minor' => 50_000,
            'proof_disk' => 'local', 'proof_path' => 'p/'.uniqid().'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', uniqid()), 'proof_key' => hash('sha256', uniqid()), 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $submitter->id,
        ]);
    }
}

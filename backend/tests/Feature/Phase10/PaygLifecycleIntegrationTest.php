<?php

namespace Tests\Feature\Phase10;

use App\Domain\CommercialBilling\Access\CommercialAccessLifecycle;
use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\CommercialFinanceIncident;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 10 release validation: ONE restaurant taken through the whole PAYG lifecycle across every phase of the stack, with a
 * deterministic clock, the real HTTP approval, the real order lifecycle and the real SuperAdmin endpoints — and the wallet checked
 * against its immutable ledger after every step. Alongside it a legacy weekly restaurant proves the two models never mix.
 * Nothing is guessed: the 5% rate is the approved default (decision D2), the grace length is an explicit test policy.
 */
class PaygLifecycleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/superadmin/commercial-billing';

    private User $admin;

    private WalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seed(PlanSeeder::class);
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        $this->wallet = app(WalletService::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_one_restaurant_from_signup_to_negative_wallet_recovery_reconciles_to_the_paisa_at_every_step(): void
    {
        $t0 = Carbon::parse('2026-12-01 09:00:00');

        // ---- T01: signup leaves the restaurant pending: no trial, no wallet money, no pricing, not prepaid yet
        Carbon::setTestNow($t0->copy()->subDays(2));
        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Lifecycle Owner', 'email' => 'lifecycle@example.com', 'password' => 'Password123!', 'business_name' => 'Lifecycle Kitchen',
            'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad', 'phone' => '+923001199001',
        ])->assertStatus(201);
        $business = Business::where('name', 'Lifecycle Kitchen')->firstOrFail();
        $this->assertSame('pending', $business->approval_status);
        $this->assertNull($business->trial_started_at);
        $this->assertNull($business->trial_ends_at);
        $this->assertSame(0, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // ---- T02/T05: approval starts exactly 14 days at the approval instant; a repeat approval is a 409 and changes nothing
        Carbon::setTestNow($t0);
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve")->assertOk();
        $business = $business->fresh();
        $this->assertTrue($business->trial_started_at->equalTo($t0));
        $this->assertTrue($business->trial_ends_at->equalTo($t0->copy()->addDays(14)), 'exactly 14 days, from approval not signup');
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        $trialVersion = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', 'payg_trial')->sole();
        $this->assertSame(0, (int) $trialVersion->rate_basis_points, 'the trial charges 0%');
        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/approve")->assertStatus(409);
        $this->assertTrue($business->fresh()->trial_ends_at->equalTo($t0->copy()->addDays(14)), 'no trial extension');
        $this->assertReconciled($business);

        // ---- T04: a top-up verified on day 3 is credited, and nothing is charged for it
        Carbon::setTestNow($t0->copy()->addDays(3));
        $topUp = $this->submitAndVerify($business, 100_000);
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'credit')->count());
        $this->assertTrue($business->fresh()->trial_ends_at->equalTo($t0->copy()->addDays(14)), 'a top-up never shifts the trial');

        // ---- T06/D1: an order created one second before the end keeps 0% even when it completes after the end
        Carbon::setTestNow($t0->copy()->addDays(14)->subSecond());
        $trialOrder = $this->rawOrder($business, '4000.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($trialOrder);
        $this->assertSame(0, (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $trialOrder->id)->value('amount_minor'), 'pinned to the trial version: no fee');
        Carbon::setTestNow($t0->copy()->addDays(14)->addMinutes(10));
        $this->complete($trialOrder);
        $this->assertSame(0, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $trialOrder->id)->value('fee_amount_minor'));
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business), 'top-ups were not consumed for commission during the trial');
        $this->assertReconciled($business);

        // ---- T07: after the trial an eligible order is charged 5% exactly (hold, then settlement), once
        Carbon::setTestNow($t0->copy()->addDays(15));
        $paidOrder = $this->rawOrder($business, '2000.00', delivery: '200.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($paidOrder);
        $this->assertSame(10_000, (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $paidOrder->id)->value('amount_minor'), 'Rs 100 hold: 5% of items only');
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 10_000], $this->pick($business));
        $this->complete($paidOrder);
        $this->assertSame(['balance_minor' => 90_000, 'reserved_minor' => 0], $this->pick($business));
        // T10: the completion repeated (duplicate webhook / retry) settles nothing again
        try {
            app(RestaurantOrderActionService::class)->complete($paidOrder->fresh());
        } catch (\Throwable) {
            // a refused repeat is as good as an ignored one: what matters is the ledger below
        }
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->where('source_id', (string) $paidOrder->id)->count(), 'one settlement for the order');
        $this->assertSame(['balance_minor' => 90_000, 'reserved_minor' => 0], $this->pick($business));
        $this->assertReconciled($business);

        // ---- T09: a cancelled order releases its hold and earns nothing
        $cancelled = $this->rawOrder($business, '3000.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($cancelled);
        $this->assertSame(['balance_minor' => 90_000, 'reserved_minor' => 15_000], $this->pick($business));
        app(RestaurantOrderActionService::class)->cancel($cancelled->fresh(), 'Customer cancelled');   // cancelling releases the hold
        $this->assertSame(['balance_minor' => 90_000, 'reserved_minor' => 0], $this->pick($business));

        // ---- D6: SuperAdmin-only full commission refund, exactly once
        $refundUrl = self::BASE."/businesses/{$business->id}/orders/{$paidOrder->id}/commission-refund";
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $body = ['reason_code' => 'duplicate_charge', 'reason' => 'Duplicate charge found in review', 'idempotency_key' => 'refund-key-lifecycle-1'];
        $this->actingAs($owner)->postJson($refundUrl, $body)->assertForbidden();
        $this->actingAs($this->admin)->postJson($refundUrl, $body)->assertOk();
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business));
        $this->actingAs($this->admin)->postJson($refundUrl, ['idempotency_key' => 'refund-key-lifecycle-2'] + $body)->assertStatus(409)->assertJsonPath('error.code', 'COMMISSION_ALREADY_REFUNDED');
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business), 'a repeated refund never credits twice');
        $this->assertSame(1, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'reversal')->where('source_type', WalletService::SOURCE_ORDER)->count());
        $this->assertReconciled($business);

        // ---- negative wallet: recall the top-up after the money was spent; the incident is raised, acknowledged, cleared, resolved
        config(['commercial_billing.access_lifecycle.mode' => 'observe']);
        $spent = $this->rawOrder($business, '2000.00');
        app(WalletOrderLifecycle::class)->reserveForOrder($spent);
        $this->complete($spent);                                                // another Rs 100
        $this->assertSame(['balance_minor' => 90_000, 'reserved_minor' => 0], $this->pick($business));
        $this->wallet->reverseTopUpCredit((string) $business->id, $topUp->fresh(), 'bank recall', (string) $this->admin->id);
        $this->assertSame(-10_000, $this->pick($business)['balance_minor'], 'the recalled top-up leaves the wallet negative; nothing is charged to recover it');
        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
        $this->assertSame(['open', true], [$incident->status(), $incident->outstanding()]);
        $this->assertReconciled($business);

        $this->actingAs($owner)->postJson(self::BASE."/finance-incidents/{$incident->id}/acknowledge", ['note' => 'owner acting'])->assertForbidden();
        $this->actingAs($this->admin)->postJson(self::BASE."/finance-incidents/{$incident->id}/acknowledge", ['note' => 'Owner called, new top-up promised'])->assertOk();
        $this->actingAs($this->admin)->postJson(self::BASE."/finance-incidents/{$incident->id}/resolve", ['reason' => 'too early'])->assertStatus(409);   // still negative
        $this->assertSame('acknowledged', $incident->fresh()->status());

        $this->submitAndVerify($business, 50_000);                                // recovery
        $this->assertSame(40_000, $this->pick($business)['balance_minor']);
        $this->assertSame('cleared', $incident->fresh()->status());
        $this->actingAs($this->admin)->postJson(self::BASE."/finance-incidents/{$incident->id}/resolve", ['reason' => 'Balance restored by verified top-up'])->assertOk();
        $this->assertSame('resolved', $incident->fresh()->status());
        $this->assertReconciled($business);

        // ---- the SuperAdmin read model agrees with the ledger and shows no mismatch
        $detail = $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$business->id}/prepaid-detail")->assertOk()->json('data');
        $this->assertTrue($detail['ledger']['matches_wallet'] && $detail['ledger']['integrity']['ok']);
        $this->assertSame($this->wallet->summary((string) $business->id)['balance_minor'], $detail['wallet']['balance_minor']);
        $this->assertSame([], app(PrepaidAdminReadService::class)->mismatchedBusinessIds());

        // ---- grace / pause under an EXPLICIT disposable policy (nothing is a default): wallet at zero after the trial
        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 2]);
        $this->drainWallet($business);
        $lifecycle = app(CommercialAccessLifecycle::class);
        $this->assertSame('grace', $lifecycle->decide($business->fresh())->state);
        Carbon::setTestNow(now()->addHours(2)->addMinute());
        $this->assertSame('paused', $lifecycle->decide($business->fresh())->state);
        $this->assertReconciled($business);
    }

    public function test_a_legacy_weekly_restaurant_never_touches_the_wallet_or_the_payg_cohort(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $weekly = Business::create([
            'name' => 'Weekly Legacy', 'slug' => 'weekly-legacy', 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $this->assertFalse(app(BillingModeService::class)->isPrepaid($weekly->id));
        $payg = Business::create([
            'name' => 'Payg One', 'slug' => 'payg-one', 'type' => 'restaurant', 'phone' => '+923001234568', 'currency' => 'PKR',
            'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        app(BillingModeService::class)->assignToNewBusiness($payg);

        $order = $this->rawOrder($weekly, '2000.00');
        try {
            app(WalletOrderLifecycle::class)->reserveForOrder($order);
            $this->fail('a weekly restaurant must not be able to hold wallet funds');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('WALLET_NOT_PREPAID', $e->getMessage());
        }
        $this->complete($order);

        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $weekly->id)->count(), 'a weekly restaurant has no wallet movement');
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $weekly->id)->count());
        $overview = $this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/overview')->assertOk()->json('data');
        $this->assertSame([1, 1], [$overview['cohorts']['payg_total'], $overview['cohorts']['legacy_weekly']], 'the PAYG overview counts the weekly restaurant only as legacy');
        $rows = collect($this->actingAs($this->admin)->getJson(self::BASE.'/prepaid/restaurants')->json('data'))->pluck('name')->all();
        $this->assertSame(['Payg One'], $rows);
        $detail = $this->actingAs($this->admin)->getJson(self::BASE."/businesses/{$weekly->id}/prepaid-detail")->assertOk()->json('data');
        $this->assertFalse($detail['is_prepaid']);
    }

    // ---- helpers -------------------------------------------------------------------------------------------------------

    private function assertReconciled(Business $business): void
    {
        $integrity = $this->wallet->verifyIntegrity((string) $business->id);
        $this->assertTrue($integrity['ok'], 'wallet disagrees with its ledger: '.json_encode($integrity));
        $summary = $this->wallet->summary((string) $business->id);
        $ledger = WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id);
        $this->assertSame((int) (clone $ledger)->sum('balance_delta_minor'), $summary['balance_minor'], 'balance equals the sum of the immutable ledger');
        $this->assertSame((int) (clone $ledger)->sum('reserved_delta_minor'), $summary['reserved_minor']);
        $this->assertSame($summary['balance_minor'] - $summary['reserved_minor'], $summary['available_minor']);
    }

    /** @return array{balance_minor: int, reserved_minor: int} */
    private function pick(Business $business): array
    {
        $s = $this->wallet->summary((string) $business->id);

        return ['balance_minor' => $s['balance_minor'], 'reserved_minor' => $s['reserved_minor']];
    }

    private function submitAndVerify(Business $business, int $amountMinor): WalletTopUp
    {
        $u = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ref-'.$u,
            'reference_key' => 'bank_transfer:REF'.strtoupper($u), 'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => 'k-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id,
        ]);
        app(WalletTopUpService::class)->verify((string) $topUp->id, (string) $this->admin->id);

        return $topUp->fresh();
    }

    private function drainWallet(Business $business): void
    {
        $balance = $this->pick($business)['balance_minor'];
        if ($balance > 0) {
            $source = (string) Str::uuid();
            $this->wallet->reserve((string) $business->id, $balance, WalletService::SOURCE_ORDER, $source, 'drain-hold-'.$source);
            $this->wallet->settle((string) $business->id, WalletService::SOURCE_ORDER, $source, $balance, 'drain-settle-'.$source);
        }
        app(CommercialAccessLifecycle::class)->walletChanged((string) $business->id, null);
        $this->assertSame(0, $this->pick($business)['balance_minor']);
    }

    private function rawOrder(Business $business, string $items, string $delivery = '0.00'): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'P10-'.strtoupper(Str::random(8)), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'delivery', 'subtotal' => $items, 'delivery_fee' => $delivery, 'discount' => '0.00',
            'total' => number_format((float) $items + (float) $delivery, 2, '.', ''), 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);

        return $order->fresh('items');
    }

    private function complete(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        $order = $order->fresh();
        if ($order->status === 'new') {
            $actions->confirm($order);
        }
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());
    }
}

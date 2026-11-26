<?php

namespace Tests\Feature;

use App\Domain\AI\Services\ServerIssuedAuthorizationContext;
use App\Domain\CommercialBilling\Access\BusinessAccessPolicy;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\EligibleOrderValueCalculator;
use App\Domain\CommercialBilling\Payg\PaygChannelPolicy;
use App\Domain\CommercialBilling\Payg\PaygChannels;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Payg\PaygPricingSettingsService;
use App\Domain\CommercialBilling\Wallet\WalletOrderLifecycle;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\OrderBillingEntry;
use App\Models\PaygPricingSetting;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Models\WalletReservation;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use App\Support\TableToken;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PAYG channel policy: the SuperAdmin chooses which channels (WhatsApp, web menu, dine-in) are charged commission and whether it
 * is taken before or after deals, versioned with the rest of the global PAYG terms. With the defaults (WhatsApp only, after
 * discounts) nothing changes; a charged web or dine-in channel holds its commission at order creation and pauses ordering when the
 * wallet cannot cover it; a free channel is never gated by the wallet.
 */
class PaygChannelPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/superadmin/commercial-billing/setup/payg-pricing';

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- registry, terms and the SuperAdmin API ---------------------------------------------------------------------------

    public function test_the_registry_lists_three_channels_with_labels_and_help(): void
    {
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], PaygChannels::keys());
        $available = PaygChannels::available();
        $this->assertSame(['WhatsApp', 'Web menu', 'Dine-in (table QR)'], array_column($available, 'label'));
        foreach ($available as $channel) {
            $this->assertNotSame('', $channel['help']);
        }
        $this->assertSame('whatsapp_ai', PaygChannels::forSource('whatsapp_ai'));
        $this->assertSame('web', PaygChannels::forSource('storefront'));
        $this->assertSame('table_qr', PaygChannels::forSource('qr_menu'));
        $this->assertNull(PaygChannels::forSource('dashboard'));
        $this->assertNull(PaygChannels::forSource('admin'));
        $this->assertNull(PaygChannels::forSource('something_else'));
    }

    public function test_the_superadmin_read_shape_with_the_defaults(): void
    {
        $view = $this->actingAs($this->admin)->getJson(self::ENDPOINT)->assertOk()->json('data');

        $this->assertSame(['whatsapp_ai'], $view['current']['billable_channels']);
        $this->assertSame('after_discount', $view['current']['discount_basis']);
        $this->assertSame(['whatsapp_ai'], $view['defaults']['billable_channels']);
        $this->assertSame('after_discount', $view['defaults']['discount_basis']);
        $this->assertSame(['whatsapp_ai'], $view['history'][0]['billable_channels']);
        $this->assertSame(['whatsapp_ai'], $view['fixed_rules']['billable_sources']);
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], array_column($view['fixed_rules']['available_channels'], 'key'));
        $this->assertSame(['key', 'label', 'help'], array_keys($view['fixed_rules']['available_channels'][0]));
        $this->assertSame(['after_discount', 'before_discount'], array_column($view['fixed_rules']['discount_bases'], 'key'));
        $this->assertSame(['key', 'label', 'sentence'], array_keys($view['fixed_rules']['discount_bases'][0]));
        $this->assertSame(['whatsapp_ai'], $view['fixed_rules']['default_billable_channels']);
        $this->assertSame('after_discount', $view['fixed_rules']['default_discount_basis']);
        fwrite(STDERR, "\nSHAPE read: ".json_encode(['current' => $view['current'], 'fixed_rules' => $view['fixed_rules']], JSON_UNESCAPED_SLASHES)."\n");
    }

    public function test_a_superadmin_saves_channels_and_basis_and_the_audit_records_old_and_new(): void
    {
        $response = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['billable_channels' => ['table_qr', 'whatsapp_ai', 'web'], 'discount_basis' => 'before_discount']))->assertOk();
        $current = $response->json('data.current');
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], $current['billable_channels'], 'stored in registry order');
        $this->assertSame('before_discount', $current['discount_basis']);
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], $response->json('data.history.0.billable_channels'));
        $this->assertSame('current', $response->json('data.history.0.status'));

        $row = PaygPricingSetting::query()->sole();
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], $row->billable_channels);
        $this->assertSame('before_discount', $row->discount_basis);

        $audit = CommercialPlatformPolicyAudit::query()->where('action', 'payg_pricing_changed')->latest('created_at')->firstOrFail();
        $this->assertSame(['whatsapp_ai'], $audit->old_values['billable_channels']);
        $this->assertSame('after_discount', $audit->old_values['discount_basis']);
        $this->assertSame(['whatsapp_ai', 'web', 'table_qr'], $audit->new_values['billable_channels']);
        $this->assertSame('before_discount', $audit->new_values['discount_basis']);
    }

    public function test_unknown_channels_and_bases_are_refused_and_nothing_is_saved(): void
    {
        $r = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['billable_channels' => ['whatsapp_ai', 'carrier_pigeon']]))->assertStatus(422);
        $this->assertStringContainsString('billable_channels.1', $r->getContent());
        $r = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['billable_channels' => ['web', 'web']]))->assertStatus(422);
        $this->assertStringContainsString('billable_channels.0', $r->getContent());
        $r = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['discount_basis' => 'sometimes']))->assertStatus(422);
        $this->assertStringContainsString('discount_basis', $r->getContent());
        fwrite(STDERR, "
SHAPE validation 422: ".$r->getContent()."
");
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['billable_channels' => 'web']))->assertStatus(422);
        $this->assertSame(0, PaygPricingSetting::query()->count());

        $this->expectExceptionMessage('PAYG_PRICING_CHANNELS_INVALID');
        app(PaygPricingSettingsService::class)->update($this->values(['billable_channels' => ['nope']]), 'Direct call', (string) $this->admin->id);
    }

    public function test_an_empty_list_is_valid_whatsapp_can_be_switched_off_and_omitted_fields_keep_what_is_in_force(): void
    {
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['billable_channels' => []]))->assertOk()
            ->assertJsonPath('data.current.billable_channels', [])->assertJsonPath('data.fixed_rules.billable_sources', []);
        $this->assertSame([], PaygPricingSetting::query()->sole()->billable_channels);

        Carbon::setTestNow(now()->addMinute());
        // A rate-only change that does not mention the channels or the basis keeps what is in force (the empty list).
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 700]))->assertOk()
            ->assertJsonPath('data.current.billable_channels', [])->assertJsonPath('data.current.discount_basis', 'after_discount');

        Carbon::setTestNow(now()->addMinute());
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 700]))->assertStatus(422); // unchanged
    }

    public function test_a_channel_or_basis_change_needs_the_confirmation_like_any_other_basis_change(): void
    {
        [, $business] = $this->restaurant(now()->subDay());
        // Put the restaurant on a SAVED global version first (a built-in default never moves a restaurant).
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 600]))->assertOk();
        Carbon::setTestNow(now()->addMinute());

        $preview = $this->actingAs($this->admin)->postJson(self::ENDPOINT.'/impact', ['max_fee_minor' => null, 'billable_channels' => ['whatsapp_ai', 'web'], 'discount_basis' => 'before_discount'])->assertOk()->json('data');
        $this->assertSame(1, $preview['restaurants_on_global_terms']);
        $this->assertSame(1, $preview['channel_change']);
        $this->assertSame(1, $preview['discount_basis_change']);
        $this->assertSame(['web'], $preview['newly_charged_channels']);
        $this->assertSame([], $preview['newly_free_channels']);
        $this->assertSame(1, $preview['affected_restaurants']);
        $this->assertTrue($preview['requires_confirmation']);
        fwrite(STDERR, "\nSHAPE impact: ".json_encode($preview, JSON_UNESCAPED_SLASHES)."\n");

        $blocked = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 600, 'billable_channels' => ['whatsapp_ai', 'web']]))->assertStatus(409);
        $this->assertSame('PAYG_PRICING_IMPACT_CONFIRMATION_REQUIRED', $blocked->json('error.code'));
        $this->assertSame(1, $blocked->json('error.details.impact.affected_restaurants'));
        $this->assertStringNotContainsString('PAYG_PRICING_', (string) $blocked->json('error.message'), 'the message is a plain sentence, the code is its own field');
        $this->assertStringStartsWith('This change would move 1 existing restaurant(s)', (string) $blocked->json('error.message'));
        $this->assertNotEmpty($blocked->json('error.request_id'));
        fwrite(STDERR, "\nSHAPE 409: ".$blocked->getContent()."\n");
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 600, 'billable_channels' => ['whatsapp_ai', 'web'], 'confirmed_affected_restaurants' => 5]))->assertStatus(409);
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 600, 'billable_channels' => ['whatsapp_ai', 'web'], 'confirmed_affected_restaurants' => 1]))->assertOk();

        // Freeing a channel counts too (the restaurant picks the new terms up at its next order).
        Carbon::setTestNow(now()->addMinute());
        $this->fund($business, 100_000);
        $this->webOrder($business)->assertCreated();
        $preview = $this->actingAs($this->admin)->postJson(self::ENDPOINT.'/impact', ['max_fee_minor' => null, 'billable_channels' => ['whatsapp_ai']])->assertOk()->json('data');
        $this->assertSame(['web'], $preview['newly_free_channels']);
        $this->assertSame(1, $preview['channel_change']);
    }

    // ---- defaults reproduce today ---------------------------------------------------------------------------------------------

    public function test_with_the_defaults_web_and_dine_in_are_free_and_never_gated_by_an_empty_wallet(): void
    {
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->assertSame(0, $this->wallet()->summary((string) $business->id)['available_minor']);

        $web = $this->orderFrom($this->webOrder($business, fundsRequired: false)->assertCreated());
        $qr = $this->orderFrom($this->qrOrder($business)->assertCreated());
        foreach ([$web, $qr] as $order) {
            $this->assertNull(WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->first(), 'a free channel holds nothing');
            $this->complete($order);
            $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
            $this->assertSame(['excluded', 0, 'source_not_billable_by_policy'], [$entry->billing_status, (int) $entry->fee_amount_minor, $entry->exclusion_reason]);
        }
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    // ---- web menu charged -------------------------------------------------------------------------------------------------------

    public function test_a_charged_web_order_holds_its_commission_settles_at_completion_and_is_reversible(): void
    {
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 100_000);

        $order = $this->orderFrom($this->webOrder($business)->assertCreated());
        $hold = WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->sole();
        $this->assertSame([7_500, 'active'], [(int) $hold->amount_minor, $hold->status], '5% of PKR 1,500');
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 7_500], $this->pick($business));

        $this->complete($order);
        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
        $this->assertSame(['charged', 7_500, 'web'], [$entry->billing_status, (int) $entry->fee_amount_minor, $entry->source_snapshot]);
        $this->assertSame(['balance_minor' => 92_500, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame('settled', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));

        app(WalletOrderLifecycle::class)->reverseSettlement($order->fresh(), 'Customer refund');
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business));
    }

    public function test_a_cancelled_charged_web_order_releases_its_hold_and_costs_nothing(): void
    {
        $this->setTerms(['billable_channels' => ['web']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 100_000);
        $order = $this->orderFrom($this->webOrder($business)->assertCreated());
        $this->assertSame(7_500, $this->pick($business)['reserved_minor']);

        app(RestaurantOrderActionService::class)->cancel($order->fresh(), 'Customer changed mind');

        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame('released', WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('status'));
        $this->assertSame(0, WalletTransaction::withoutGlobalScopes()->where('source_id', (string) $order->id)->where('type', 'debit')->count());
    }

    public function test_a_charged_web_channel_the_wallet_cannot_cover_is_paused_with_no_order_and_no_hold(): void
    {
        $this->setTerms(['billable_channels' => ['web']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 5_000); // PKR 50: less than the PKR 75 this order costs

        $response = $this->webOrder($business)->assertStatus(403);
        $this->assertSame('ONLINE_ORDERING_PAUSED', $response->json('error.code'));
        $this->assertStringNotContainsString('wallet', strtolower($response->getContent()));
        $this->assertStringNotContainsString('fund', strtolower($response->getContent()));
        $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no order is left behind');
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count(), 'no hold is left behind');
        $this->assertSame(0, Customer::where('business_id', $business->id)->count(), 'the guest customer record is undone too');
        $this->assertSame(['balance_minor' => 5_000, 'reserved_minor' => 0], $this->pick($business));
        fwrite(STDERR, "\nSHAPE paused: ".$response->getContent()."\n");
    }

    public function test_orders_race_for_the_same_funds_one_wins_and_the_other_is_paused_and_a_retry_never_double_holds(): void
    {
        $this->setTerms(['billable_channels' => ['web']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 7_500); // exactly one order

        $key = 'web-retry-1';
        $first = $this->webOrder($business, key: $key)->assertCreated();
        $this->webOrder($business, key: 'web-other')->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');
        // The same request again: the existing order comes back, nothing more is held.
        $again = $this->webOrder($business, key: $key)->assertOk();
        $this->assertSame($first->json('data.id'), $again->json('data.id'));

        $this->assertSame(1, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(['balance_minor' => 7_500, 'reserved_minor' => 7_500], $this->pick($business));
    }

    public function test_a_charged_web_channel_is_paused_on_the_menu_while_a_free_one_stays_open_and_whatsapp_keeps_working(): void
    {
        $this->setTerms(['billable_channels' => ['web']]); // WhatsApp is free now
        [$owner, $business] = $this->restaurant(now()->subDays(3));
        $this->assertSame(0, $this->wallet()->summary((string) $business->id)['available_minor']);

        $menu = $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk();
        $this->assertFalse($menu->json('data.restaurant.onlineOrdering.web'));
        $this->assertTrue($menu->json('data.restaurant.onlineOrdering.tableQr'));
        $this->assertSame('This restaurant is not taking online orders right now. Please contact the restaurant directly.', $menu->json('data.restaurant.onlineOrdering.pausedMessage'));

        $policy = app(BusinessAccessPolicy::class);
        $this->assertSame(1, $policy->admissionFloorMinor($business), 'web is charged, so the floor is the fee floor (1 paisa, uncapped), not zero');
        $this->assertTrue($business->fresh()->isAiEnabled(), 'WhatsApp is free: an empty wallet does not switch the bot off');
        $this->qrOrder($business)->assertCreated();

        $statuses = collect($this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertOk()->json('data.commission.channels'))->keyBy('key');
        $this->assertSame(['key' => 'web', 'label' => 'Web menu', 'charged' => true, 'open' => false, 'reason' => 'PREPAID_TOP_UP_REQUIRED'], $statuses['web']);
        $this->assertSame(['key' => 'whatsapp_ai', 'label' => 'WhatsApp', 'charged' => false, 'open' => true], $statuses['whatsapp_ai']);
        $this->assertSame(['key' => 'table_qr', 'label' => 'Dine-in (table QR)', 'charged' => false, 'open' => true], $statuses['table_qr']);

        $this->fund($business, 50_000);
        $menu = $this->getJson("/api/v1/storefront/{$business->slug}/menu")->assertOk();
        $this->assertTrue($menu->json('data.restaurant.onlineOrdering.web'));
        $this->assertNull($menu->json('data.restaurant.onlineOrdering.pausedMessage'));
    }

    public function test_the_access_policy_pauses_a_free_channel_only_unless_the_owner_switch_keeps_free_channels_open(): void
    {
        config(['commercial_billing.access_lifecycle.mode' => 'enforce', 'commercial_billing.access_lifecycle.grace_hours' => 72]);
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web']]); // dine-in is free, web is charged
        [, $business] = $this->restaurant(now()->subDays(10));
        $lifecycle = app(\App\Domain\CommercialBilling\Access\CommercialAccessLifecycle::class);

        \App\Models\BusinessCommercialAccessState::query()->updateOrCreate(['business_id' => $business->id], [
            'state' => 'paused', 'reason_code' => 'TEST', 'grace_started_at' => now()->subDays(10), 'grace_ends_at' => now()->subDays(7), 'grace_hours' => 72, 'grace_mode' => 'enforce', 'sequence' => 0,
        ]);
        // Grace is long over and the wallet is empty: the existing policy pauses both public channels.
        $this->assertFalse($lifecycle->decide($business)->channelOpen('web'));
        $this->assertFalse($lifecycle->decide($business)->channelOpen('table_qr'), 'default: the policy is unchanged, free or not');

        config(['commercial_billing.access_lifecycle.free_channels_stay_open' => true]);
        $this->assertFalse($lifecycle->decide($business)->channelOpen('web'), 'a charged channel still follows the funds');
        $this->assertTrue($lifecycle->decide($business)->channelOpen('table_qr'), 'a free channel is never paused by an empty wallet');
        $this->qrOrder($business)->assertCreated();
    }

    public function test_when_no_channel_is_charged_the_wallet_never_gates_anything(): void
    {
        $this->setTerms(['billable_channels' => []]);
        [, $business] = $this->restaurant(now()->subDays(3));

        $this->assertSame(0, app(BusinessAccessPolicy::class)->admissionFloorMinor($business));
        $this->assertTrue($business->fresh()->isAiEnabled());
        $this->assertSame([], app(PaygChannelPolicy::class)->chargedChannelsFor($business));
        $this->webOrder($business, fundsRequired: false)->assertCreated();
        $this->qrOrder($business)->assertCreated();
        $aiOrder = $this->aiOrder($business, 2000);
        $this->assertNull(WalletReservation::withoutGlobalScopes()->where('source_id', (string) $this->orderFrom($aiOrder)->id)->first(), 'WhatsApp switched off: no hold');
    }

    // ---- dine-in charged -----------------------------------------------------------------------------------------------------------

    public function test_a_charged_dine_in_order_and_its_supplemental_order_each_hold_and_are_charged_when_served(): void
    {
        $this->setTerms(['billable_channels' => ['table_qr']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 100_000);

        $first = $this->qrOrder($business)->assertCreated();
        $token = $first->json('data.tableSession.token');
        $this->assertNotEmpty($token);
        $second = $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1', 'idempotency_key' => 'qr-'.Str::random(12), 'items' => [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 2]],
        ], ['X-Table-Session-Token' => $token])->assertCreated();

        $a = $this->orderFrom($first);
        $b = $this->orderFrom($second);
        $this->assertSame([7_500, 15_000], [$this->holdOf($a), $this->holdOf($b)]);
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 22_500], $this->pick($business));

        $this->complete($a); // served: charged now, whether or not the table is ever paid
        $this->assertSame(['balance_minor' => 92_500, 'reserved_minor' => 15_000], $this->pick($business));
        app(RestaurantOrderActionService::class)->cancel($b->fresh(), 'Guest left');
        $this->assertSame(['balance_minor' => 92_500, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame('table_qr', OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $a->id)->value('source_snapshot'));
    }

    public function test_a_charged_dine_in_order_the_wallet_cannot_cover_is_paused_and_supplemental_orders_too(): void
    {
        $this->setTerms(['billable_channels' => ['table_qr']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 9_000); // one PKR 1,500 order (75) fits; two do not

        $first = $this->qrOrder($business)->assertCreated();
        $token = $first->json('data.tableSession.token');
        $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1', 'idempotency_key' => 'qr-'.Str::random(12), 'items' => [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 3]],
        ], ['X-Table-Session-Token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'ONLINE_ORDERING_PAUSED');

        $this->assertSame(1, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(1, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(['balance_minor' => 9_000, 'reserved_minor' => 7_500], $this->pick($business));
    }

    // ---- accepted orders keep their terms; custom prices; trial ------------------------------------------------------------------------

    public function test_a_policy_change_after_acceptance_never_alters_an_accepted_order(): void
    {
        $this->setTerms(['billable_channels' => ['web']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 100_000);
        $charged = $this->orderFrom($this->webOrder($business)->assertCreated()); // accepted while web is charged

        Carbon::setTestNow(now()->addMinute());
        $this->setTerms(['billable_channels' => []]); // web is free from now on
        Carbon::setTestNow(now()->addMinute());
        $free = $this->orderFrom($this->webOrder($business, fundsRequired: false)->assertCreated());
        $this->assertNull(WalletReservation::withoutGlobalScopes()->where('source_id', (string) $free->id)->first());

        $this->complete($charged);
        $this->complete($free);
        $this->assertSame(['charged', 7_500], $this->entry($charged));
        $this->assertSame(['excluded', 0], $this->entry($free));

        // And switching the channel on later never charges an order accepted while it was free.
        $pending = $this->orderFrom($this->webOrder($business, fundsRequired: false)->assertCreated());
        Carbon::setTestNow(now()->addMinute());
        $this->setTerms(['billable_channels' => ['web']]);
        Carbon::setTestNow(now()->addMinute());
        $this->complete($pending);
        $this->assertSame(['excluded', 0], $this->entry($pending));
        $this->assertSame(92_500, $this->pick($business)['balance_minor']);
    }

    public function test_a_restaurant_on_a_custom_price_keeps_charging_whatsapp_only(): void
    {
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web', 'table_qr']]);
        [, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 100_000);
        // A price set by hand for this restaurant (an override) that lists every channel.
        $global = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->where('pricing_source', PaygPricingResolver::SOURCE_GLOBAL)->firstOrFail();
        $global->forceFill(['pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE, 'billable_sources' => ['whatsapp_ai', 'web', 'table_qr']])->save();

        $web = $this->orderFrom($this->webOrder($business)->assertCreated());
        $qr = $this->orderFrom($this->qrOrder($business)->assertCreated());
        $this->assertNull(WalletReservation::withoutGlobalScopes()->whereIn('source_id', [(string) $web->id, (string) $qr->id])->first());
        $this->complete($web);
        $this->complete($qr);
        $this->assertSame(['excluded', 0], $this->entry($web));
        $this->assertSame(['excluded', 0], $this->entry($qr));
        $this->assertSame(['balance_minor' => 100_000, 'reserved_minor' => 0], $this->pick($business));
        $this->assertSame(['whatsapp_ai'], app(PaygChannelPolicy::class)->chargedChannelsFor($business));
    }

    public function test_a_trial_restaurant_is_charged_nothing_on_any_channel(): void
    {
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web', 'table_qr']]);
        [, $business] = $this->restaurant(now()->addDays(5));
        $this->assertSame(0, $this->wallet()->summary((string) $business->id)['available_minor']);

        $web = $this->orderFrom($this->webOrder($business, fundsRequired: false)->assertCreated());
        $qr = $this->orderFrom($this->qrOrder($business)->assertCreated());
        $this->complete($web);
        $this->complete($qr);

        $this->assertSame(0, (int) WalletTransaction::withoutGlobalScopes()->where('business_id', $business->id)->where('type', 'debit')->sum('amount_minor'));
        foreach ([$web, $qr] as $order) {
            $this->assertSame(0, (int) OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->value('fee_amount_minor'));
        }
        $statuses = collect(app(BusinessAccessPolicy::class)->channelStatuses($business))->keyBy('key');
        $this->assertTrue($statuses['web']['open'] && $statuses['table_qr']['open'], 'in the trial no channel is paused by the wallet');
    }

    // ---- discount basis --------------------------------------------------------------------------------------------------------------------

    public function test_the_basis_changes_the_fee_of_a_deal_order_and_the_breakdown_records_both_amounts(): void
    {
        [, $business] = $this->restaurant(now()->subDays(3));
        $deal = $this->deal($business, price: 800, original: 1000);
        $this->fund($business, 100_000);

        $fees = [];
        foreach (['after_discount', 'before_discount'] as $basis) {
            $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web'], 'discount_basis' => $basis]);
            Carbon::setTestNow(now()->addMinutes(2));
            $order = $this->orderFrom($this->webOrder($business, items: [['menu_deal_id' => $deal->id, 'quantity' => 2]])->assertCreated());
            $line = RestaurantOrderItem::where('restaurant_order_id', $order->id)->sole();
            $this->assertSame([800.0, 1000.0, 1600.0], [(float) $line->unit_price, (float) $line->list_price, (float) $line->line_total], 'the order keeps the paid price and the list price');
            $this->complete($order);
            $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();
            $fees[$basis] = (int) $entry->fee_amount_minor;
            $breakdown = $entry->calculation_breakdown;
            $this->assertSame($basis, $breakdown['basis']);
            $this->assertSame([160_000, 200_000], [$breakdown['paid_value_minor'], $breakdown['list_value_minor']]);
            $this->assertSame($basis === 'after_discount' ? 160_000 : 200_000, (int) $entry->eligible_value_minor);
            if ($basis === 'before_discount') {
                fwrite(STDERR, "\nSHAPE breakdown: ".json_encode($breakdown, JSON_UNESCAPED_SLASHES)."\n");
            }
        }
        $this->assertSame(['after_discount' => 8_000, 'before_discount' => 10_000], $fees);
    }

    public function test_every_creation_path_snapshots_the_deal_list_price_and_plain_items_carry_none(): void
    {
        [, $business] = $this->restaurant(now()->subDays(3));
        $deal = $this->deal($business, price: 800, original: 1000);
        $partsDeal = $this->deal($business, price: 1200, original: null, parts: true); // parts: Karahi 1500 x1 = 1500 > 1200

        // web
        $web = $this->orderFrom($this->webOrder($business, fundsRequired: false, items: [['menu_deal_id' => $deal->id, 'quantity' => 1], ['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1], ['menu_deal_id' => $partsDeal->id, 'quantity' => 1]])->assertCreated());
        $this->assertEqualsCanonicalizing([1000.0, null, 1500.0], $this->lists($web));

        // table QR
        $qr = $this->orderFrom($this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '2', 'table_token' => TableToken::generate($business->id, '2'), 'idempotency_key' => 'qr-'.Str::random(12),
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]], 'customer_name' => 'Guest', 'customer_phone' => '+923007654322',
        ])->assertCreated());
        $this->assertSame([1000.0], $this->lists($qr));

        // dashboard (manual)
        $manual = app(RestaurantOrderService::class)->createManualOrder((string) $business->id, [
            'customer_phone' => '+923001112233', 'customer_name' => 'Phone', 'fulfillment_type' => 'pickup',
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]],
        ], OrderAuthorizationContext::unauthorized());
        $this->assertSame([1000.0], $this->lists($manual->fresh('items')));

        // WhatsApp / bot cart (WhatsApp is charged by default, so the wallet must cover the hold)
        $this->fund($business, 100_000);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Bot Customer', 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $carts->addDeal($cart, (string) $deal->id, 1);
        $created = app(RestaurantOrderService::class)->createFromCart($business->id, (string) $conversation->id, ['fulfillment_type' => 'delivery', 'delivery_address' => 'Test Address 123', 'payment_method' => 'cod'], null,
            ServerIssuedAuthorizationContext::issue($business->id, (string) $conversation->id, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER));
        $this->assertSame([1000.0], $this->lists($this->orderFrom($created)));
    }

    public function test_orders_without_a_snapshot_and_after_discount_compute_exactly_as_before(): void
    {
        [, $business] = $this->restaurant(now()->subDays(3));
        $order = $this->rawOrder($business, items: '2000.00', delivery: '200.00', discount: '100.00'); // no list_price anywhere
        $calc = app(EligibleOrderValueCalculator::class);
        $policy = fn (string $basis, array $components) => ['eligible_value_components' => $components, 'discount_treatment' => $basis];

        $after = $calc->calculate($order, $policy('after_discount', ['items', 'delivery']));
        $this->assertSame(210_000, $after['eligible_value_minor'], 'items + delivery - discount, as ever');
        $this->assertSame(['components', 'discount_treatment', 'items_minor', 'item_lines', 'delivery_minor', 'discount_minor', 'order_total_minor', 'eligible_value_minor'], array_keys($after['breakdown']));

        $before = $calc->calculate($order, $policy('before_discount', ['items', 'delivery']));
        $this->assertSame(220_000, $before['eligible_value_minor'], 'the order discount is ignored under before_discount');
        $this->assertSame([210_000, 220_000, 'before_discount'], [$before['breakdown']['paid_value_minor'], $before['breakdown']['list_value_minor'], $before['breakdown']['basis']]);
        $this->assertSame(200_000, $calc->calculate($order, $policy('before_discount', ['items']))['eligible_value_minor']);
        $this->assertSame(190_000, $calc->calculate($order, $policy('after_discount', ['items']))['eligible_value_minor']);
    }

    // ---- restaurant-facing read model ------------------------------------------------------------------------------------------------------------

    public function test_the_restaurant_sees_what_is_charged_the_basis_in_words_and_each_channel_status(): void
    {
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'table_qr'], 'discount_basis' => 'before_discount']);
        [$owner, $business] = $this->restaurant(now()->subDays(3));
        $this->fund($business, 50_000);

        $data = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertOk()->json('data.commission');
        $current = $data['current'];
        $this->assertSame([['key' => 'whatsapp_ai', 'label' => 'WhatsApp'], ['key' => 'table_qr', 'label' => 'Dine-in (table QR)']], $current['billable_channels']);
        $this->assertSame([['key' => 'web', 'label' => 'Web menu']], $current['free_channels']);
        $this->assertSame('Commission applies to: WhatsApp, Dine-in (table QR). Not charged: Web menu.', $current['channels_sentence']);
        $this->assertSame('before_discount', $current['discount_basis']);
        $this->assertSame('Commission is calculated on the full menu price, before deals and discounts.', $current['discount_basis_sentence']);
        $this->assertSame(['whatsapp_ai', 'table_qr'], $current['billable_sources'], 'the existing field is kept');
        $this->assertSame([true, true, true], array_column($data['channels'], 'open'));
        $this->assertSame([true, false, true], array_column($data['channels'], 'charged'));
        fwrite(STDERR, "\nSHAPE restaurant commission: ".json_encode(['current' => $current, 'channels' => $data['channels']], JSON_UNESCAPED_SLASHES)."\n");
    }

    // ---- QA round 1 ----------------------------------------------------------------------------------------------------------------------------

    public function test_service_refusals_use_the_standard_error_envelope_with_a_plain_message_and_no_raw_code(): void
    {
        $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload())->assertOk();

        $unchanged = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload())->assertStatus(422);
        $this->assertSame('PAYG_PRICING_UNCHANGED', $unchanged->json('error.code'));
        $this->assertSame('These are already the terms in force at that time.', $unchanged->json('error.message'));
        $this->assertNotEmpty($unchanged->json('error.request_id'));
        $this->assertNull($unchanged->json('message'), 'no bare {message} body');

        $past = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 360, 'effective_from' => now()->subHour()->toIso8601String()]))->assertStatus(422);
        $this->assertSame('PAYG_PRICING_EFFECTIVE_PAST', $past->json('error.code'));
        $this->assertSame('The effective time cannot be in the past.', $past->json('error.message'));

        $far = $this->actingAs($this->admin)->patchJson(self::ENDPOINT, $this->payload(['commission_basis_points' => 360, 'effective_from' => now()->addDays(400)->toIso8601String()]))->assertStatus(422);
        $this->assertSame('PAYG_PRICING_EFFECTIVE_TOO_FAR', $far->json('error.code'));
        $this->assertStringNotContainsString('PAYG_PRICING_', (string) $far->json('error.message'));
    }

    public function test_a_web_or_dine_in_line_with_both_an_item_and_a_deal_is_refused_with_a_validation_error(): void
    {
        [, $business] = $this->restaurant(now()->addDays(5));
        $item = $this->menuItem($business);
        $deal = $this->deal($business, 800, 1000);
        $both = ['menu_item_id' => $item->id, 'menu_deal_id' => $deal->id, 'quantity' => 1];

        $web = $this->webOrder($business, items: [$both])->assertStatus(422);
        $this->assertSame('VALIDATION_ERROR', $web->json('error.code'));
        $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $qr = $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1', 'table_token' => TableToken::generate($business->id, '1'), 'idempotency_key' => 'qr-both-'.Str::random(6),
            'items' => [$both], 'customer_name' => 'Table Guest', 'customer_phone' => '+923007654321',
        ])->assertStatus(422);
        $this->assertSame('VALIDATION_ERROR', $qr->json('error.code'));
        $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // Exactly one of them is still fine.
        $this->webOrder($business, items: [['menu_deal_id' => $deal->id, 'quantity' => 1]])->assertCreated();
        $this->webOrder($business, items: [['menu_item_id' => $item->id, 'quantity' => 1]])->assertCreated();
    }

    public function test_the_summary_public_ordering_flags_agree_with_the_channel_statuses_when_a_charged_channel_is_paused(): void
    {
        $this->setTerms(['billable_channels' => ['web']]);
        [$owner, $business] = $this->restaurant(now()->subDays(3));
        $summary = fn () => $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertOk()->json('data');

        $data = $summary();
        $open = collect($data['commission']['channels'])->pluck('open', 'key')->all();
        $this->assertFalse($open['web']);
        $this->assertFalse($data['commercial_access']['public_ordering']['web'], 'web is charged and cannot be covered: paused');
        $this->assertTrue($data['commercial_access']['public_ordering']['table_qr']);
        foreach ($data['commercial_access']['public_ordering'] as $channel => $isOpen) {
            $this->assertSame($open[$channel], $isOpen, "public_ordering.{$channel} must equal commission.channels[{$channel}].open");
        }

        $this->fund($business, 50_000);
        $data = $summary();
        $this->assertTrue($data['commercial_access']['public_ordering']['web']);
        $this->assertTrue(collect($data['commission']['channels'])->firstWhere('key', 'web')['open']);
    }

    public function test_during_the_trial_the_payload_says_when_the_channel_list_applies_and_current_describes_the_trial(): void
    {
        $this->setTerms(['billable_channels' => ['whatsapp_ai', 'web', 'table_qr']]);
        [$owner, $business] = $this->restaurant(now()->addDays(5));
        $commission = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/summary')->assertOk()->json('data.commission');

        $this->assertSame($business->fresh()->trial_ends_at->toIso8601String(), Carbon::parse($commission['channels_apply_from'])->toIso8601String());
        $this->assertSame('No commission is charged during your free trial.', $commission['current']['channels_sentence']);
        $this->assertSame([true, true, true], array_column($commission['channels'], 'charged'), 'the list is what applies after the trial');
        $this->assertStringStartsWith('Commission applies to: ', $commission['after_trial']['channels_sentence'], 'the after-trial card keeps its own terms');

        $ended = $this->restaurant(now()->subDay());
        $commission = $this->actingAs($ended[0])->withHeader('X-Business-Id', $ended[1]->id)->getJson('/api/v1/billing/summary')->assertOk()->json('data.commission');
        $this->assertArrayHasKey('channels_apply_from', $commission);
        $this->assertNull($commission['channels_apply_from']);
        $this->assertStringStartsWith('Commission applies to: ', $commission['current']['channels_sentence']);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function values(array $overrides = []): array
    {
        return array_merge(['commission_basis_points' => 500, 'max_fee_minor' => null, 'minimum_topup_minor' => 50_000], $overrides);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge($this->values(['commission_basis_points' => 350]), ['reason' => 'Test change'], $overrides);
    }

    private function setTerms(array $overrides): void
    {
        $service = app(PaygPricingSettingsService::class);
        $values = $this->values($overrides);
        $impact = $service->previewImpact(array_intersect_key($values, array_flip(['max_fee_minor', 'billable_channels', 'discount_basis'])));
        $service->update($values, 'Test terms', (string) $this->admin->id, null, $impact['affected_restaurants']);
        Carbon::setTestNow(now()->addMinute());
    }

    private function wallet(): WalletService
    {
        return app(WalletService::class);
    }

    /** @return array{0: User, 1: Business} */
    private function restaurant(\DateTimeInterface $trialEndsAt): array
    {
        $n = ++$this->seq;
        $business = Business::create([
            'name' => "Channel Kitchen {$n}", 'slug' => "channel-kitchen-{$n}", 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => [
                'ai_active' => true, 'delivery_fee' => 0.0, 'accept_orders_when_closed' => true, 'opening_time' => '00:00', 'closing_time' => '00:00',
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
                'table_ordering' => ['enabled' => true, 'tables' => ['1', '2'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true],
            ],
        ]);
        $end = Carbon::instance($trialEndsAt);
        $start = $end->copy()->subDays(14);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $start, $end));
        $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $end, 'ai_enabled' => true])->save();
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        $owner = User::factory()->create(['password' => bcrypt('Password123!'), 'email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->menuItem($business);

        return [$owner, $business->fresh()];
    }

    private function menuItem(Business $business): MenuItem
    {
        $category = MenuCategory::firstOrCreate(['business_id' => $business->id, 'name' => 'Mains'], ['sort_order' => 1, 'is_active' => true]);

        return MenuItem::firstOrCreate(['business_id' => $business->id, 'name' => 'House Karahi'], ['category_id' => $category->id, 'price' => 1500, 'is_available' => true]);
    }

    private function deal(Business $business, float $price, ?float $original, bool $parts = false): MenuDeal
    {
        $deal = MenuDeal::create(['business_id' => $business->id, 'name' => 'Deal '.uniqid(), 'price' => $price, 'original_price' => $original, 'is_available' => true]);
        MenuDealItem::create(['menu_deal_id' => $deal->id, 'menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1]);

        return $deal;
    }

    /** @return list<float|null> the list price of each line of an order, in creation order */
    private function lists(RestaurantOrder $order): array
    {
        return RestaurantOrderItem::where('restaurant_order_id', $order->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn ($i) => $i->list_price === null ? null : (float) $i->list_price)->all();
    }

    private function webOrder(Business $business, bool $fundsRequired = true, ?string $key = null, ?array $items = null)
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/web-orders", [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => $key ?? 'web-'.Str::random(12),
            'items' => $items ?? [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1]],
        ]);
    }

    private function qrOrder(Business $business, string $table = '1')
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => $table, 'table_token' => TableToken::generate($business->id, $table), 'idempotency_key' => 'qr-'.Str::random(12),
            'items' => [['menu_item_id' => $this->menuItem($business)->id, 'quantity' => 1]],
            'customer_name' => 'Table Guest', 'customer_phone' => '+923007654321',
        ]);
    }

    /** @return array<string, mixed> */
    private function aiOrder(Business $business, int $pricePkr): array
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'AI Customer', 'phone' => '+92300'.random_int(1000000, 9999999), 'delivery_address' => 'Test Address 123']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp']);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $this->menuItem($business)->category_id, 'name' => 'Dish '.uniqid(), 'price' => $pricePkr, 'is_available' => true]);
        $carts = app(RestaurantCartService::class);
        $cart = $carts->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $carts->addItem($cart, $item->id, 1);

        return app(RestaurantOrderService::class)->createFromCart(
            $business->id, (string) $conversation->id,
            ['fulfillment_type' => 'delivery', 'delivery_address' => 'Test Address 123', 'payment_method' => 'cod'], null,
            ServerIssuedAuthorizationContext::issue($business->id, (string) $conversation->id, ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER),
        );
    }

    /** @param  array<string, mixed>|\Illuminate\Testing\TestResponse  $created */
    private function orderFrom($created): RestaurantOrder
    {
        if ($created instanceof \Illuminate\Testing\TestResponse) {
            return RestaurantOrder::withoutGlobalScopes()->findOrFail($created->json('data.id'));
        }

        return RestaurantOrder::withoutGlobalScopes()->where('order_number', $created['order_number'])->firstOrFail();
    }

    private function rawOrder(Business $business, string $items, string $delivery, string $discount): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Raw Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $total = number_format((float) $items + (float) $delivery - (float) $discount, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'CH-'.uniqid(), 'customer_id' => $customer->id, 'status' => 'confirmed',
            'fulfillment_type' => 'delivery', 'subtotal' => $items, 'delivery_fee' => $delivery, 'discount' => $discount, 'total' => $total,
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now()->subMinutes(10),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Feast', 'unit_price' => $items, 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => $items]);

        return $order->fresh('items');
    }

    private function complete(RestaurantOrder $order): void
    {
        $actions = app(RestaurantOrderActionService::class);
        if ($order->fresh()->status === 'new') {
            $actions->confirm($order->fresh());
        }
        $actions->startPreparing($order->fresh());
        $actions->markReady($order->fresh());
        $actions->complete($order->fresh());
        // The fee record of an order without a hold is written by the billing job (faked here): run it, as the queue would.
        app(\App\Domain\CommercialBilling\CommercialOrderBillingService::class)->process((string) $order->id);
    }

    /** @return array{0: string, 1: int} */
    private function entry(RestaurantOrder $order): array
    {
        $entry = OrderBillingEntry::withoutGlobalScopes()->where('restaurant_order_id', $order->id)->sole();

        return [$entry->billing_status, (int) $entry->fee_amount_minor];
    }

    private function holdOf(RestaurantOrder $order): int
    {
        return (int) WalletReservation::withoutGlobalScopes()->where('source_id', (string) $order->id)->value('amount_minor');
    }

    private function fund(Business $business, int $amountMinor): void
    {
        if ($amountMinor <= 0) {
            return;
        }
        $u = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);
        $this->wallet()->creditVerifiedTopUp((string) $business->id, $topUp);
    }

    /** @return array{balance_minor: int, reserved_minor: int} */
    private function pick(Business $business): array
    {
        $s = $this->wallet()->summary((string) $business->id);

        return ['balance_minor' => $s['balance_minor'], 'reserved_minor' => $s['reserved_minor']];
    }
}

<?php

namespace Tests\Feature\Phase5;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Contribution\RestaurantContributionService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\WhatsApp\Billing\CallingCode;
use App\Domain\WhatsApp\Billing\WhatsAppRateCardService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use App\Models\WhatsAppRateVersion;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 5 (plan §6, contract M-1..M-5): WhatsApp usage from Meta's own billing EVIDENCE (signed status facts), per WhatsApp
 * business number, with allowance, versioned rates, ownership that fails closed, estimates kept apart from invoices, bounded
 * retention, and never a wallet effect.
 */
class WhatsAppUsageMeteringTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'phase5_meta_app_secret';

    private const OCT = ['2026-10-01 00:00:00', '2026-11-01 00:00:00'];

    private User $admin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
        Config::set('services.meta.app_secret', self::SECRET);
        Config::set('services.meta.billing_capture_enabled', true);
        Carbon::setTestNow('2026-10-31 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- evidence, not send attempts ----------------------------------------------------------------------------------

    public function test_usage_comes_from_meta_delivery_and_pricing_evidence_not_from_send_attempts(): void
    {
        [$business, $connection] = $this->restaurant('pn-501', 'waba-501');
        $t = Carbon::parse('2026-10-10 10:00:00')->timestamp;
        $this->webhook('pn-501', 'waba-501', [
            $this->statusPayload('wamid.a', 'delivered', $t, ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']),
            $this->statusPayload('wamid.b', 'delivered', $t, ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'service', 'type' => 'free_customer_service']),
            $this->statusPayload('wamid.c', 'sent', $t, ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'marketing', 'type' => 'regular']), // never delivered
            $this->statusPayload('wamid.d', 'failed', $t, null),
            $this->statusPayload('wamid.e', 'delivered', $t, null), // delivered, Meta said nothing about pricing
        ]);
        Message::withoutGlobalScopes()->forceCreate([ // a send attempt only: no provider evidence, never counted
            'business_id' => $business->id, 'conversation_id' => $this->conversationId($business), 'direction' => 'outbound', 'sender_type' => 'bot',
            'message_type' => 'text', 'content' => 'Hello', 'status' => 'sent', 'whatsapp_message_id' => 'wamid.attempt',
        ]);

        $n = $this->number($business, 'pn-501');

        $this->assertSame([3, ['utility' => 1, 'service' => 1, 'unknown' => 1]], [$n['delivered'], $n['delivered_by_category']]);
        $this->assertSame([1, ['free_customer_service' => 1]], [$n['free'], $n['free_by_reason']]);
        $this->assertSame([1, ['utility' => 1]], [$n['billable'], $n['billable_by_category']]);
        $this->assertSame([1, 1], [$n['unknown_pricing'], $n['failed_not_delivered']]);
        $this->assertSame('92', WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.a')->value('recipient_country_code'));
        $this->assertSame((string) $connection->business_id, (string) $business->id);
    }

    public function test_duplicate_delayed_and_out_of_order_statuses_count_one_message_at_its_earliest_delivery(): void
    {
        [$business] = $this->restaurant('pn-502', 'waba-502');
        $pricing = ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular'];
        $read = Carbon::parse('2026-10-10 10:05:00')->timestamp;
        $delivered = Carbon::parse('2026-10-10 10:01:00')->timestamp;
        $this->webhook('pn-502', 'waba-502', [$this->statusPayload('wamid.x', 'read', $read, null)]);              // read arrives first
        $this->webhook('pn-502', 'waba-502', [$this->statusPayload('wamid.x', 'delivered', $delivered, $pricing)]); // then delivered
        $this->webhook('pn-502', 'waba-502', [$this->statusPayload('wamid.x', 'delivered', $delivered, $pricing), $this->statusPayload('wamid.x', 'delivered', $delivered, $pricing)]); // retries
        $this->webhook('pn-502', 'waba-502', [$this->statusPayload('wamid.x', 'sent', $delivered - 60, $pricing)]);  // late "sent"

        $n = $this->number($business, 'pn-502');
        $this->assertSame([1, 1, ['utility' => 1]], [$n['delivered'], $n['billable'], $n['billable_by_category']]);
        $this->assertSame(3, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.x')->count(), 'one row per status');
    }

    // ---- allowance per number and month -------------------------------------------------------------------------------

    public function test_the_free_service_allowance_is_counted_per_business_number_and_calendar_month(): void
    {
        config(['services.meta.free_service_messages_per_number_month' => 3]);
        [$business] = $this->restaurant('pn-503', 'waba-503');
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => 'second-'.$business->id, 'transport' => 'meta_cloud', 'meta_phone_number_id' => 'pn-504', 'phone_number_id' => 'pn-504', 'meta_waba_id' => 'waba-504', 'status' => 'connected']);
        foreach (range(1, 5) as $i) { // first 3 free per Meta, then billable
            $this->fact($business, 'pn-503', "svc-{$i}", "2026-10-0{$i} 09:00:00", 'service', $i <= 3 ? false : true, $i <= 3 ? 'free_customer_service' : 'regular');
        }
        $this->fact($business, 'pn-503', 'svc-6', '2026-10-05 09:00:00', 'service', true, 'regular'); // billable within? no: 6th
        $this->fact($business, 'pn-504', 'svc-other-number', '2026-10-02 09:00:00', 'service', false, 'free_customer_service');
        $this->fact($business, 'pn-503', 'svc-nov', '2026-11-01 00:00:00', 'service', false, 'free_customer_service'); // next month

        $oct = collect($this->ledger(self::OCT)[(string) $business->id]['numbers'])->keyBy('phone_number_id');
        $this->assertSame(['allowance_limit' => 3, 'service_delivered' => 6, 'allowance_used' => 3, 'allowance_remaining' => 0], $oct['pn-503']['months']['2026-10']);
        $this->assertSame(['allowance_limit' => 3, 'service_delivered' => 1, 'allowance_used' => 1, 'allowance_remaining' => 2], $oct['pn-504']['months']['2026-10'], 'each number has its own allowance');
        $this->assertSame(['billable_within_free_allowance' => 0, 'free_beyond_allowance' => 0], $oct['pn-503']['mismatches']);

        // A report starting mid-month still counts the allowance from the 1st of the month.
        $late = collect($this->ledger(['2026-10-04 00:00:00', '2026-11-01 00:00:00'])[(string) $business->id]['numbers'])->keyBy('phone_number_id');
        $this->assertSame([3, 6], [$late['pn-503']['delivered'], $late['pn-503']['months']['2026-10']['service_delivered']]);

        $nov = collect($this->ledger(['2026-11-01 00:00:00', '2026-12-01 00:00:00'])[(string) $business->id]['numbers'])->keyBy('phone_number_id');
        $this->assertSame(1, $nov['pn-503']['months']['2026-11']['allowance_used'], 'a new month starts a new allowance');
    }

    public function test_disagreement_between_the_allowance_and_metas_billable_flag_is_reported_not_corrected(): void
    {
        config(['services.meta.free_service_messages_per_number_month' => 1]);
        [$business] = $this->restaurant('pn-505', 'waba-505');
        $this->fact($business, 'pn-505', 'm1', '2026-10-01 09:00:00', 'service', true, 'regular');                 // within allowance, but Meta billed it
        $this->fact($business, 'pn-505', 'm2', '2026-10-02 09:00:00', 'service', false, 'free_entry_point');       // beyond allowance, but Meta says free

        $n = $this->number($business, 'pn-505');
        $this->assertSame(['billable_within_free_allowance' => 1, 'free_beyond_allowance' => 1], $n['mismatches']);
        $this->assertSame([1, 1], [$n['billable'], $n['free']], 'Meta\'s own billable flag stays the evidence');
    }

    // ---- versioned rates, market, currency; fails closed ------------------------------------------------------------

    public function test_cost_uses_the_rate_in_force_for_the_market_and_category_and_unknowns_stay_unresolved(): void
    {
        [$business] = $this->restaurant('pn-506', 'waba-506');
        $this->owner($business, 'pn-506', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        $rates = app(WhatsAppRateCardService::class);
        $first = $rates->record('92', 'utility', 'USD', '0.0115', Carbon::parse('2026-10-01'), 'Meta rate card 2026-10 (PK)', null, (string) $this->admin->id);
        $second = $rates->record('92', 'utility', 'USD', '0.012', Carbon::parse('2026-10-20'), 'Meta rate card 2026-10-20 (PK)', null, (string) $this->admin->id);
        FxRateSnapshot::query()->create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280', 'effective_from' => '2026-10-01 00:00:00', 'source' => 'manual']);
        $this->fact($business, 'pn-506', 'u1', '2026-10-10 09:00:00', 'utility', true, 'regular');
        $this->fact($business, 'pn-506', 'u2', '2026-10-25 09:00:00', 'utility', true, 'regular');
        $this->fact($business, 'pn-506', 'mk', '2026-10-25 09:00:00', 'marketing', true, 'regular');        // no marketing rate
        $this->fact($business, 'pn-506', 'nomkt', '2026-10-25 09:00:00', 'utility', true, 'regular', null); // no market

        $row = $this->ledger(self::OCT)[(string) $business->id];
        $n = $row['numbers'][0];
        $this->assertSame(['USD' => '0.023500000000'], $n['cost']['by_currency']);
        $this->assertEqualsCanonicalizing([(string) $first->id, (string) $second->id], $n['cost']['rate_version_ids'], 'the rate versions used are evidence');
        $this->assertSame([1, 1, false], [$n['cost']['unresolved_rate'], $n['cost']['unresolved_market'], $n['cost']['estimated_complete']]);
        $this->assertSame('6.580000000000', $row['orderpilot_borne']['estimated_pkr'], '0.0235 USD × 280');
    }

    // ---- ownership fails closed -------------------------------------------------------------------------------------

    public function test_only_orderpilot_billed_numbers_are_an_orderpilot_cost_and_unknown_fails_closed(): void
    {
        [$business] = $this->restaurant('pn-507', 'waba-507');
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => 'direct-'.$business->id, 'transport' => 'meta_cloud', 'meta_phone_number_id' => 'pn-508', 'phone_number_id' => 'pn-508', 'meta_waba_id' => 'waba-508', 'status' => 'connected']);
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => 'unknown-'.$business->id, 'transport' => 'meta_cloud', 'meta_phone_number_id' => 'pn-509', 'phone_number_id' => 'pn-509', 'meta_waba_id' => 'waba-509', 'status' => 'connected']);
        $this->owner($business, 'pn-507', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        $this->owner($business, 'pn-508', WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'utility', 'PKR', '3.25', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        foreach (['pn-507', 'pn-508', 'pn-509'] as $pn) {
            $this->fact($business, $pn, "msg-{$pn}", '2026-10-10 09:00:00', 'utility', true, 'regular');
        }

        $row = $this->ledger(self::OCT)[(string) $business->id];
        $this->assertSame('3.250000000000', $row['orderpilot_borne']['estimated_pkr'], 'only the OrderPilot-billed number');
        $this->assertSame(1, $row['unknown_owner_billable_messages'], 'the unknown number is counted, never attributed');
        $byNumber = collect($row['numbers'])->keyBy('phone_number_id');
        $this->assertSame(['restaurant_direct'], $byNumber['pn-508']['owners_seen']);
        $this->assertSame(['unknown'], $byNumber['pn-509']['owners_seen']);
    }

    public function test_ownership_is_forward_only_tenant_checked_and_superadmin_only(): void
    {
        [$business] = $this->restaurant('pn-510', 'waba-510');
        [$other] = $this->restaurant('pn-511', 'waba-511');
        $url = fn (Business $b, string $pn) => "/api/v1/superadmin/commercial-billing/businesses/{$b->id}/whatsapp-numbers/{$pn}/billing-owner";

        $this->actingAs($this->admin)->postJson($url($business, 'pn-510'), ['owner' => 'orderpilot', 'reason' => 'BSP credit line confirmed'])->assertStatus(201);
        $this->actingAs($this->admin)->postJson($url($business, 'pn-510'), ['owner' => 'orderpilot', 'reason' => 'Backdated', 'effective_from' => '2026-09-01'])->assertStatus(422)->assertJsonPath('error.code', 'WHATSAPP_BILLING_OWNER_RETROACTIVE');
        $this->actingAs($this->admin)->postJson($url($business, 'pn-511'), ['owner' => 'orderpilot', 'reason' => 'Another restaurant\'s number'])->assertStatus(404);
        $this->actingAs($this->admin)->postJson($url($business, 'pn-510'), ['owner' => 'free', 'reason' => 'Invalid owner'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson($url($business, 'pn-510'), ['owner' => 'restaurant_direct', 'reason' => 'Moved to own WABA', 'effective_from' => '2026-11-15'])->assertStatus(201);
        $this->assertSame(['orderpilot', 'restaurant_direct'], collect($this->actingAs($this->admin)->getJson($url($business, 'pn-510'))->assertOk()->json('data'))->pluck('owner')->all());

        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner)->postJson($url($business, 'pn-510'), ['owner' => 'restaurant_direct', 'reason' => 'Self-service'])->assertStatus(403);
        $this->expectException(\LogicException::class);
        WhatsAppNumberBillingOwner::query()->firstOrFail()->update(['owner' => 'unknown']);
        $this->assertNotNull($other);
    }

    // ---- reporting --------------------------------------------------------------------------------------------------

    public function test_contribution_subtracts_only_the_orderpilot_borne_meta_estimate(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        [$business] = $this->restaurant('pn-512', 'waba-512');
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->owner($business, 'pn-512', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'marketing', 'PKR', '12.345', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        $this->fact($business, 'pn-512', 'mk1', '2026-10-10 09:00:00', 'marketing', true, 'regular');
        $this->fact($business, 'pn-512', 'mk2', '2026-10-11 09:00:00', 'marketing', true, 'regular');

        $row = app(RestaurantContributionService::class)->forPeriod(Carbon::parse(self::OCT[0]), Carbon::parse(self::OCT[1]))['rows'][0];

        $this->assertSame(['payg', 2_469, '24.690000000000', true], [$row['billing_model'], $row['meta_cost']['orderpilot_borne_estimated']['minor'], $row['meta_cost']['orderpilot_borne_pkr_exact'], $row['meta_cost']['all_evidence_resolved']]);
        $this->assertSame([0, -2_469], [$row['contribution']['minor'], $row['contribution_after_ai_and_meta']['minor']], 'the AI-only figure is unchanged; Meta is a separate, labelled step');
        $this->assertSame(['estimated', false], [$row['meta_cost']['basis'], $row['meta_cost']['invoice_verified']]);
    }

    public function test_a_restaurant_sees_only_its_own_numbers_estimates_and_never_a_wallet_charge(): void
    {
        [$business] = $this->restaurant('pn-513', 'waba-513');
        [$other] = $this->restaurant('pn-514', 'waba-514');
        $this->owner($business, 'pn-513', WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'utility', 'USD', '0.01', Carbon::parse('2026-01-01'), 'Meta rate card', null, (string) $this->admin->id);
        $this->fact($business, 'pn-513', 'own', '2026-10-10 09:00:00', 'utility', true, 'regular');
        $this->fact($other, 'pn-514', 'theirs', '2026-10-10 09:00:00', 'utility', true, 'regular');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $data = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/whatsapp-usage?period_start=2026-10-01&period_end=2026-11-01')->assertOk()->json('data');

        $this->assertSame(['pn-513'], array_column($data['numbers'], 'phone_number_id'));
        $this->assertSame(['you_directly', ['USD' => '0.010000000000'], false], [$data['numbers'][0]['meta_bills'], $data['numbers'][0]['estimated_meta_charges'], $data['charged_to_wallet']]);
        $this->assertStringNotContainsString('orderpilot_borne', json_encode($data), 'no OrderPilot cost or margin');
        $this->actingAs($owner)->getJson('/api/v1/superadmin/commercial-billing/whatsapp-usage')->assertStatus(403);
    }

    public function test_a_delivery_belongs_to_its_own_month_end_exclusive(): void
    {
        [$business] = $this->restaurant('pn-515', 'waba-515');
        $this->fact($business, 'pn-515', 'last', '2026-10-31 23:59:59', 'utility', true, 'regular');
        $this->fact($business, 'pn-515', 'first-nov', '2026-11-01 00:00:00', 'utility', true, 'regular');

        $this->assertSame(1, $this->number($business, 'pn-515')['delivered']);
        $this->assertSame(1, $this->ledger(['2026-11-01 00:00:00', '2026-12-01 00:00:00'])[(string) $business->id]['numbers'][0]['delivered']);
    }

    // ---- invariants and retention -----------------------------------------------------------------------------------

    public function test_meta_usage_never_creates_a_wallet_transaction(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        [$business] = $this->restaurant('pn-516', 'waba-516');
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->owner($business, 'pn-516', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'marketing', 'PKR', '10', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        $before = [WalletTransaction::withoutGlobalScopes()->count(), app(WalletService::class)->summary($business->id)];

        $t = Carbon::parse('2026-10-12 10:00:00')->timestamp;
        $this->webhook('pn-516', 'waba-516', [$this->statusPayload('wamid.w', 'delivered', $t, ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'marketing', 'type' => 'regular'])]);
        $this->ledger(self::OCT);
        app(RestaurantContributionService::class)->forPeriod(Carbon::parse(self::OCT[0]), Carbon::parse(self::OCT[1]));
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/whatsapp-usage?period_start=2026-10-01&period_end=2026-11-01')->assertOk();

        $this->assertSame($before, [WalletTransaction::withoutGlobalScopes()->count(), app(WalletService::class)->summary($business->id)]);
        $this->assertSame(['restaurant_order', 'wallet_topup'], collect((new \ReflectionClass(WalletService::class))->getConstants())->filter(fn ($v, $k) => str_starts_with($k, 'SOURCE_'))->values()->sort()->values()->all(), 'no Meta source type exists on the wallet');
    }

    public function test_captured_billing_facts_are_pruned_after_the_retention_period_and_dry_run_deletes_nothing(): void
    {
        config(['services.meta.billing_capture_retention_days' => 400]);
        [$business] = $this->restaurant('pn-517', 'waba-517');
        $this->fact($business, 'pn-517', 'old', '2025-09-01 09:00:00', 'utility', true, 'regular');
        WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'old')->update(['received_at' => now()->subDays(401)]);
        $this->fact($business, 'pn-517', 'recent', '2026-10-20 09:00:00', 'utility', true, 'regular');

        $this->artisan('whatsapp:prune-billing-events', ['--dry-run' => true])->expectsOutputToContain('Would delete 1')->assertSuccessful();
        $this->assertSame(2, WhatsAppMessageBillingEvent::withoutGlobalScopes()->count());
        $this->artisan('whatsapp:prune-billing-events')->assertSuccessful();
        $this->assertSame(['recent'], WhatsAppMessageBillingEvent::withoutGlobalScopes()->pluck('provider_message_id')->all());

        config(['services.meta.billing_capture_retention_days' => 1]); // below the floor: still at least 30 days
        $this->artisan('whatsapp:prune-billing-events')->assertSuccessful();
        $this->assertSame(1, WhatsAppMessageBillingEvent::withoutGlobalScopes()->count());
    }

    public function test_calling_codes_are_recognised_and_unknown_numbers_are_not_guessed(): void
    {
        $this->assertSame(['92', '1', '44', '971', '7', null, null], [
            CallingCode::of('923001234567'), CallingCode::of('14155550100'), CallingCode::of('+44 20 7946 0958'), CallingCode::of('971501234567'),
            CallingCode::of('79161234567'), CallingCode::of('not-a-number'), CallingCode::of('123'),
        ]);
    }

    public function test_rate_cards_are_validated_append_only_and_superadmin_only(): void
    {
        $post = fn (array $body) => $this->actingAs($this->admin)->postJson('/api/v1/superadmin/commercial-billing/whatsapp-rates', $body + [
            'market' => '92', 'category' => 'utility', 'currency' => 'USD', 'rate' => '0.0115', 'effective_from' => '2026-10-01', 'source_reference' => 'Meta rate card 2026-10',
        ]);
        $post([])->assertStatus(201);
        $post([])->assertStatus(409)->assertJsonPath('error.code', 'WHATSAPP_RATE_DUPLICATE');
        $post(['category' => 'promo'])->assertStatus(422);
        $post(['market' => 'PK'])->assertStatus(422);
        $post(['rate' => '-1'])->assertStatus(422);
        $this->expectException(\LogicException::class);
        WhatsAppRateVersion::query()->firstOrFail()->update(['rate' => '0']);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** @return array{0: Business, 1: WhatsAppConnection} */
    private function restaurant(string $phoneNumberId, string $wabaId): array
    {
        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $business->forceFill(['name' => 'P5 '.(++$this->seq)])->save();
        $business->setFeatureOverride('meta_cloud_api', true);
        $business->save();
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud', 'meta_waba_id' => $wabaId,
            'meta_phone_number_id' => $phoneNumberId, 'phone_number_id' => $phoneNumberId, 'meta_access_token' => 'token_'.$this->seq,
            'display_phone_number' => '+9200000'.$this->seq, 'status' => 'connected',
        ]);

        return [$business, $connection];
    }

    private function owner(Business $business, string $phoneNumberId, string $owner, string $from): void
    {
        WhatsAppNumberBillingOwner::query()->create([ // a historical record (the API is forward-only)
            'phone_number_id' => $phoneNumberId, 'business_id' => $business->id, 'owner' => $owner, 'effective_from' => $from,
            'reason' => 'Test fixture', 'set_by_id' => (string) $this->admin->id, 'created_at' => $from,
        ]);
    }

    /** A captured delivered status, as the recorder writes it. */
    private function fact(Business $business, string $phoneNumberId, string $messageId, string $at, string $category, ?bool $billable, ?string $type, ?string $country = '92'): void
    {
        WhatsAppMessageBillingEvent::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'phone_number_id' => $phoneNumberId, 'provider_message_id' => $messageId, 'status' => 'delivered',
            'provider_status_at' => $at, 'billable' => $billable, 'pricing_model' => 'PMP', 'pricing_category' => $category, 'pricing_type' => $type,
            'recipient_country_code' => $country, 'capture_version' => 'v1', 'received_at' => $at,
        ]);
    }

    /** @return array<string, mixed> */
    private function ledger(array $period): array
    {
        return app(WhatsAppUsageLedger::class)->summarize(Carbon::parse($period[0]), Carbon::parse($period[1]));
    }

    /** @return array<string, mixed> */
    private function number(Business $business, string $phoneNumberId): array
    {
        return collect($this->ledger(self::OCT)[(string) $business->id]['numbers'])->firstWhere('phone_number_id', $phoneNumberId);
    }

    private function webhook(string $phoneNumberId, string $wabaId, array $statuses): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $wabaId, 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId], 'statuses' => $statuses,
        ]]]]]]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertOk();
    }

    /** @return array<string, mixed> */
    private function statusPayload(string $wamid, string $status, int $timestamp, ?array $pricing): array
    {
        return array_filter(['id' => $wamid, 'status' => $status, 'timestamp' => (string) $timestamp, 'recipient_id' => '923001112233', 'pricing' => $pricing], fn ($v) => $v !== null);
    }

    private function conversationId(Business $business): string
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'C '.Str::random(4), 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return (string) Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp'])->id;
    }
}

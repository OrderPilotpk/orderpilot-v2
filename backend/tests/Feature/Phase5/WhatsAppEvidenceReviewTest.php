<?php

namespace Tests\Feature\Phase5;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Contribution\RestaurantContributionService;
use App\Domain\WhatsApp\Billing\WhatsAppRateCardService;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Domain\WhatsApp\Services\MetaBillingStatusRecorder;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 5 review (PR #105): field-aware evidence with conflicts flagged, ownership counted independently of pricing,
 * richer same-status events kept without double counting, and no period without retained evidence shown as a complete zero.
 */
class WhatsAppEvidenceReviewTest extends TestCase
{
    use RefreshDatabase, WhatsAppMeteringFixtures;

    private const SECRET = 'phase5_review_meta_app_secret';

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
        Carbon::setTestNow('2026-11-02 12:00:00'); // October has fully elapsed
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- 1. field-aware evidence ------------------------------------------------------------------------------------

    public function test_a_field_missing_on_one_status_is_taken_from_another_status_of_the_same_message(): void
    {
        [$business] = $this->restaurant('pn-601', 'waba-601');
        $this->evidenceSince($business, '2026-09-01 00:00:00');
        $this->owner($business, 'pn-601', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'utility', 'PKR', '3', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        app(WhatsAppRateCardService::class)->record('92', 'marketing', 'PKR', '10', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        // m1: category on delivered, billable only on read.
        $this->fact($business, 'pn-601', 'm1', '2026-10-10 10:00:00', 'utility', null, null);
        $this->fact($business, 'pn-601', 'm1', '2026-10-10 10:05:00', null, true, null, '92', 'read');
        // m2: billable on delivered, category only on the earlier sent status.
        $this->fact($business, 'pn-601', 'm2', '2026-10-11 10:00:00', null, true, null);
        $this->fact($business, 'pn-601', 'm2', '2026-10-11 09:59:00', 'marketing', true, 'regular', '92', 'sent');
        // m3: nothing on delivered or read; the free classification is only on sent.
        $this->fact($business, 'pn-601', 'm3', '2026-10-12 10:00:00', null, null, null);
        $this->fact($business, 'pn-601', 'm3', '2026-10-12 09:59:00', 'service', false, 'free_customer_service', '92', 'sent');
        // m4: the market only on read.
        $this->fact($business, 'pn-601', 'm4', '2026-10-13 10:00:00', 'utility', true, 'regular', null);
        $this->fact($business, 'pn-601', 'm4', '2026-10-13 10:05:00', null, null, null, '92', 'read');

        $row = $this->ledger(self::OCT)[(string) $business->id];
        $n = $row['numbers'][0];

        $this->assertSame([4, 3, 1, 0, 0], [$n['delivered'], $n['billable'], $n['free'], $n['unknown_pricing'], $n['conflicting_pricing']]);
        $this->assertSame(['utility' => 2, 'marketing' => 1], $n['billable_by_category']);
        $this->assertSame(['free_customer_service' => 1], $n['free_by_reason']);
        $this->assertSame(0, $n['evidence']['conflicting_messages']);
        $this->assertSame(4, $n['evidence']['fields_from_several_statuses'], 'each message combined fields from two statuses');
        $this->assertSame(['16.000000000000', true, true], [$row['orderpilot_borne']['estimated_pkr'], $n['cost']['estimated_complete'], $row['orderpilot_borne']['complete']], '3 + 10 + 3');
    }

    public function test_contradictory_provider_evidence_is_flagged_and_never_classified(): void
    {
        [$business] = $this->restaurant('pn-602', 'waba-602');
        $this->evidenceSince($business, '2026-09-01 00:00:00');
        $this->owner($business, 'pn-602', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'utility', 'PKR', '3', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        // c1: billable true on delivered, false on read.
        $this->fact($business, 'pn-602', 'c1', '2026-10-10 10:00:00', 'utility', true, 'regular');
        $this->fact($business, 'pn-602', 'c1', '2026-10-10 10:05:00', 'utility', false, 'regular', '92', 'read');
        // c2: category utility vs marketing.
        $this->fact($business, 'pn-602', 'c2', '2026-10-11 10:00:00', 'utility', true, 'regular');
        $this->fact($business, 'pn-602', 'c2', '2026-10-11 10:05:00', 'marketing', true, 'regular', '92', 'read');
        // c3: market 92 vs 44.
        $this->fact($business, 'pn-602', 'c3', '2026-10-12 10:00:00', 'utility', true, 'regular', '92');
        $this->fact($business, 'pn-602', 'c3', '2026-10-12 10:05:00', 'utility', true, 'regular', '44', 'read');
        // c4: only the free reason differs (informational).
        $this->fact($business, 'pn-602', 'c4', '2026-10-13 10:00:00', 'service', false, 'free_customer_service');
        $this->fact($business, 'pn-602', 'c4', '2026-10-13 10:05:00', 'service', false, 'free_entry_point', '92', 'read');

        $first = $this->ledger(self::OCT);
        $n = $first[(string) $business->id]['numbers'][0];

        $this->assertSame([4, 1, 2, 1, 0], [$n['delivered'], $n['conflicting_pricing'], $n['billable'], $n['free'], $n['unknown_pricing']], 'c1 is neither free nor billable');
        $this->assertSame(['billable' => 1, 'category' => 1, 'country_code' => 1, 'pricing_type' => 1], $n['evidence']['conflicts']);
        $this->assertSame(4, $n['evidence']['conflicting_messages']);
        $this->assertSame(['conflicting' => 1, 'utility' => 1], $n['billable_by_category'], 'c2 is not given a category');
        $this->assertSame(['free_customer_service' => 1], $n['free_by_reason'], 'the delivered status wins for the informational reason');
        $this->assertSame([1, 1, 0], [$n['cost']['unresolved_category'], $n['cost']['unresolved_market'], $n['cost']['unresolved_rate']]);
        $this->assertSame(['0.000000000000', 1, 2, false, false], [$first[(string) $business->id]['orderpilot_borne']['estimated_pkr'], $first[(string) $business->id]['orderpilot_borne']['undetermined_messages'],
            $first[(string) $business->id]['orderpilot_borne']['unpriced_messages'], $first[(string) $business->id]['orderpilot_borne']['complete'], $n['cost']['estimated_complete']]);
        $this->assertSame($first, $this->ledger(self::OCT), 'deterministic');
    }

    public function test_partial_duplicated_and_out_of_order_signed_statuses_resolve_to_one_message(): void
    {
        [$business] = $this->restaurant('pn-603', 'waba-603');
        $at = Carbon::parse('2026-10-10 10:00:00')->timestamp;
        $read = $this->statusPayload('wamid.p', 'read', $at + 120, ['billable' => true, 'pricing_model' => 'PMP']);       // no category
        $delivered = $this->statusPayload('wamid.p', 'delivered', $at + 60, ['pricing_model' => 'PMP', 'category' => 'utility']); // no billable
        $sent = $this->statusPayload('wamid.p', 'sent', $at, ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']);
        $this->webhook('pn-603', 'waba-603', [$read]);
        $this->webhook('pn-603', 'waba-603', [$delivered, $read, $delivered]);
        $this->webhook('pn-603', 'waba-603', [$sent, $sent]);

        $n = $this->number($business, 'pn-603');
        $this->assertSame([1, 1, ['utility' => 1], 0], [$n['delivered'], $n['billable'], $n['billable_by_category'], $n['evidence']['conflicting_messages']]);
        $this->assertSame(Carbon::parse('2026-10-10 10:01:00')->toDateTimeString(), WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('status', 'delivered')->value('provider_status_at')->toDateTimeString());
        $this->assertSame(['delivered' => 1, 'read' => 1, 'sent' => 1], WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.p')->pluck('status')->countBy()->sortKeys()->all());
    }

    // ---- 2. ownership independent of pricing ------------------------------------------------------------------------

    public function test_unknown_ownership_is_counted_whether_or_not_a_price_exists_and_is_never_orderpilot_cost(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        [$business] = $this->restaurant('pn-604', 'waba-604');
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->evidenceSince($business, '2026-09-01 00:00:00');
        $this->connect($business, 'pn-605');
        $this->connect($business, 'pn-606');
        $this->owner($business, 'pn-606', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        // No rate card at all. pn-604, pn-605: unknown owner.
        $this->fact($business, 'pn-604', 'u-norate', '2026-10-10 09:00:00', 'utility', true, 'regular');         // billable, no rate
        $this->fact($business, 'pn-604', 'u-nomarket', '2026-10-10 09:01:00', 'utility', true, 'regular', null); // billable, no market
        $this->fact($business, 'pn-605', 'u-nopricing', '2026-10-10 09:02:00', null, null, null);                 // pricing unknown
        $this->fact($business, 'pn-606', 'op-norate', '2026-10-10 09:03:00', 'marketing', true, 'regular');      // OrderPilot, no rate

        $row = $this->ledger(self::OCT)[(string) $business->id];
        $byNumber = collect($row['numbers'])->keyBy('phone_number_id');

        $this->assertSame([2, 1], [$row['unknown_owner_billable_messages'], $row['unknown_owner_undetermined_messages']], 'counted although no price exists');
        $this->assertSame(['billable_messages' => 2, 'undetermined_messages' => 0, 'priced_messages' => 0, 'unpriced_messages' => 2, 'unconverted_messages' => 0, 'pkr' => '0.000000000000'], $byNumber['pn-604']['cost']['by_owner']['unknown']);
        $this->assertSame(1, $byNumber['pn-605']['cost']['by_owner']['unknown']['undetermined_messages']);
        $this->assertSame(['0.000000000000', 1, 1, 0, false], [$row['orderpilot_borne']['estimated_pkr'], $row['orderpilot_borne']['billable_messages'], $row['orderpilot_borne']['unpriced_messages'], $row['orderpilot_borne']['priced_messages'], $row['orderpilot_borne']['complete']]);

        $contribution = app(RestaurantContributionService::class)->forPeriod(Carbon::parse(self::OCT[0]), Carbon::parse(self::OCT[1]))['rows'][0]['meta_cost'];
        $this->assertSame([0, 2, 1, 1, false], [$contribution['orderpilot_borne_estimated']['minor'], $contribution['unknown_owner_billable_messages'],
            $contribution['unknown_owner_undetermined_messages'], $contribution['orderpilot_borne_unpriced_messages'], $contribution['all_evidence_resolved']]);
    }

    public function test_an_unpriced_direct_billed_number_does_not_make_orderpilots_own_cost_incomplete(): void
    {
        [$business] = $this->restaurant('pn-607', 'waba-607');
        $this->evidenceSince($business, '2026-09-01 00:00:00');
        $this->connect($business, 'pn-608');
        $this->owner($business, 'pn-607', WhatsAppNumberBillingOwner::OWNER_RESTAURANT_DIRECT, '2026-09-01 00:00:00');
        $this->owner($business, 'pn-608', WhatsAppNumberBillingOwner::OWNER_ORDERPILOT, '2026-09-01 00:00:00');
        app(WhatsAppRateCardService::class)->record('92', 'utility', 'PKR', '3', Carbon::parse('2026-01-01'), 'Meta rate card (PKR)', null, (string) $this->admin->id);
        $this->fact($business, 'pn-607', 'direct-marketing', '2026-10-10 09:00:00', 'marketing', true, 'regular'); // no marketing rate
        $this->fact($business, 'pn-608', 'op-utility', '2026-10-10 09:00:00', 'utility', true, 'regular');

        $row = $this->ledger(self::OCT)[(string) $business->id];
        $this->assertSame(['3.000000000000', true, 1], [$row['orderpilot_borne']['estimated_pkr'], $row['orderpilot_borne']['complete'], $row['unresolved_messages']]);
    }

    // ---- 3. enriched same-status capture ----------------------------------------------------------------------------

    public function test_a_later_same_status_event_with_more_evidence_is_kept_without_double_counting(): void
    {
        [$business, $connection] = $this->restaurant('pn-609', 'waba-609');
        $recorder = app(MetaBillingStatusRecorder::class);
        $at = Carbon::parse('2026-10-10 10:00:00')->timestamp;
        $bare = $this->statusPayload('wamid.e', 'delivered', $at, null);
        $priced = $this->statusPayload('wamid.e', 'delivered', $at, ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']);

        $this->assertSame(
            [MetaBillingStatusRecorder::CAPTURED, MetaBillingStatusRecorder::ENRICHED, MetaBillingStatusRecorder::DUPLICATE, MetaBillingStatusRecorder::DUPLICATE],
            [$recorder->record($connection, 'pn-609', $bare), $recorder->record($connection, 'pn-609', $priced), $recorder->record($connection, 'pn-609', $priced), $recorder->record($connection, 'pn-609', $bare)],
            'pricing added later is kept; an identical retry and a less informative repeat are duplicates',
        );
        $this->assertSame(2, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.e')->count());
        $n = $this->number($business, 'pn-609');
        $this->assertSame([1, 1, ['utility' => 1]], [$n['delivered'], $n['billable'], $n['billable_by_category']], 'one message, counted once');

        // A contradicting same-status event is evidence too: stored, and the message becomes conflicting, not reclassified.
        $this->assertSame(MetaBillingStatusRecorder::ENRICHED, $recorder->record($connection, 'pn-609', $this->statusPayload('wamid.e', 'delivered', $at, ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'free_customer_service'])));
        $n = $this->number($business, 'pn-609');
        $this->assertSame([1, 0, 1, 1], [$n['delivered'], $n['billable'], $n['conflicting_pricing'], $n['evidence']['conflicts']['billable']]);

        // Bounded: at most MAX_VARIANTS rows per (message, status).
        foreach (range(1, 5) as $i) {
            $outcomes[] = $recorder->record($connection, 'pn-609', $this->statusPayload('wamid.e', 'delivered', $at + $i, null));
        }
        $this->assertSame(['enriched', 'enriched', 'variant_limit', 'variant_limit', 'variant_limit'], $outcomes);
        $this->assertSame(MetaBillingStatusRecorder::MAX_VARIANTS, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.e')->count());
        $this->assertSame(1, $this->number($business, 'pn-609')['delivered']);
    }

    public function test_the_evidence_fingerprint_is_the_same_from_the_insert_and_from_the_stored_row(): void
    {
        [, $connection] = $this->restaurant('pn-610', 'waba-610');
        app(MetaBillingStatusRecorder::class)->record($connection, 'pn-610', $this->statusPayload('wamid.h', 'failed', Carbon::parse('2026-10-10')->timestamp, ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']) + ['errors' => [['code' => 131026, 'title' => 'x']]]);
        $raw = (array) DB::table('whatsapp_message_billing_events')->where('provider_message_id', 'wamid.h')->first();

        $this->assertSame($raw['evidence_hash'], WhatsAppMessageBillingEvent::evidenceHash($raw), 'the migration backfill computes the same fingerprint from raw rows');
    }

    // ---- 4. retention and completeness ------------------------------------------------------------------------------

    public function test_a_period_without_captured_or_retained_evidence_is_never_a_complete_zero(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        [$business] = $this->restaurant('pn-611', 'waba-611');
        app(BillingModeService::class)->assignToNewBusiness($business);
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $ledger = app(WhatsAppUsageLedger::class);
        $status = fn (string $from, string $to) => $ledger->coverage(Carbon::parse($from), Carbon::parse($to))['status'];

        config(['services.meta.billing_capture_enabled' => false]);
        $this->assertSame('capture_disabled', $status(...self::OCT));
        config(['services.meta.billing_capture_enabled' => true]);
        $this->assertSame('no_evidence', $status(...self::OCT));

        $this->evidenceSince($business, '2026-09-01 00:00:00');
        $this->assertSame('before_first_retained_evidence', $status('2026-08-01', '2026-09-01'));
        $this->assertSame('complete', $status(...self::OCT));
        $this->assertSame('out_of_retention', $status('2025-08-01', '2025-09-01'), 'older than 400 days (floor 2025-09-28)');

        // An old period with evidence still present (pruning has not run) is flagged, never complete.
        $this->fact($business, 'pn-611', 'old', '2025-08-10 09:00:00', 'utility', true, 'regular');
        $this->assertFalse($this->ledger(['2025-08-01', '2025-09-01'])[(string) $business->id]['numbers'][0]['cost']['estimated_complete']);

        // A covered period with no Meta cost (one free message) is a complete zero; an uncovered one is an incomplete zero.
        $this->fact($business, 'pn-611', 'free-oct', '2026-10-10 09:00:00', 'service', false, 'free_customer_service');
        $report = fn (string $from, string $to) => app(RestaurantContributionService::class)->forPeriod(Carbon::parse($from), Carbon::parse($to), (string) $business->id);
        $covered = $report(...self::OCT);
        $this->assertSame([0, 'complete', true, true], [$covered['rows'][0]['meta_cost']['orderpilot_borne_estimated']['minor'] ?? null, $covered['rows'][0]['meta_cost']['evidence_coverage'] ?? null,
            $covered['rows'][0]['meta_cost']['all_evidence_resolved'] ?? null, $covered['meta_evidence_coverage']['complete']]);
        $old = $report('2025-08-01', '2025-09-01');
        $this->assertSame(['out_of_retention', false, false], [$old['rows'][0]['meta_cost']['evidence_coverage'], $old['rows'][0]['meta_cost']['all_evidence_resolved'], $old['rows'][0]['contribution_after_ai_and_meta']['costs_resolved']]);
        $this->assertSame([0, false], [$old['totals']['payg']['meta_cost_orderpilot_borne_estimated']['minor'], $old['totals']['payg']['contribution_after_ai_and_meta']['costs_resolved']]);

        // After pruning, the pruned period is still flagged (now also before the oldest retained evidence).
        $this->artisan('whatsapp:prune-billing-events')->assertSuccessful();
        $empty = app(RestaurantContributionService::class)->forPeriod(Carbon::parse('2025-08-01'), Carbon::parse('2025-09-01'));
        $this->assertSame([[], false, false], [$empty['rows'], $empty['meta_evidence_coverage']['complete'], $empty['totals']['payg']['contribution_after_ai_and_meta']['costs_resolved']], 'no rows, and still not a complete zero');

        $data = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/whatsapp-usage?period_start=2025-08-01&period_end=2025-09-01')->assertOk()->json('data');
        $this->assertSame(['out_of_retention', false], [$data['evidence_coverage']['status'], $data['evidence_coverage']['complete']]);
    }

    // ---- final review: union duplicates, in-progress periods ------------------------------------------------------

    public function test_an_event_whose_values_are_all_already_stored_across_several_variants_is_a_duplicate(): void
    {
        [$business, $connection] = $this->restaurant('pn-612', 'waba-612');
        $recorder = app(MetaBillingStatusRecorder::class);
        $t = (string) Carbon::parse('2026-10-10 10:00:00')->timestamp;
        $pricingOnly = ['id' => 'wamid.u', 'status' => 'delivered', 'timestamp' => $t, 'pricing' => ['billable' => true, 'pricing_model' => 'PMP']];          // no recipient, no category
        $recipientAndCategory = ['id' => 'wamid.u', 'status' => 'delivered', 'timestamp' => $t, 'recipient_id' => '923001112233', 'pricing' => ['category' => 'utility']];
        $combined = ['id' => 'wamid.u', 'status' => 'delivered', 'timestamp' => $t, 'recipient_id' => '923001112233',
            'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility']];                                                          // every value already stored, split over two rows
        $contradicting = ['id' => 'wamid.u', 'status' => 'delivered', 'timestamp' => $t, 'recipient_id' => '923001112233',
            'pricing' => ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'utility']];

        $this->assertSame(
            [MetaBillingStatusRecorder::CAPTURED, MetaBillingStatusRecorder::ENRICHED, MetaBillingStatusRecorder::DUPLICATE, MetaBillingStatusRecorder::ENRICHED, MetaBillingStatusRecorder::DUPLICATE],
            [$recorder->record($connection, 'pn-612', $pricingOnly), $recorder->record($connection, 'pn-612', $recipientAndCategory), $recorder->record($connection, 'pn-612', $combined),
                $recorder->record($connection, 'pn-612', $contradicting), $recorder->record($connection, 'pn-612', $combined)],
            'the combined event adds nothing; the contradicting one adds billable=false and is kept for conflict detection',
        );
        $this->assertSame(3, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('provider_message_id', 'wamid.u')->count());
        $n = $this->number($business, 'pn-612');
        $this->assertSame([1, 1, 1, 0], [$n['delivered'], $n['conflicting_pricing'], $n['evidence']['conflicts']['billable'], $n['billable']]);
    }

    public function test_a_period_that_has_not_fully_elapsed_is_never_complete(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        Carbon::setTestNow('2026-10-15 12:00:00');
        [$business] = $this->restaurant('pn-613', 'waba-613');
        app(BillingModeService::class)->assignToNewBusiness($business);
        $this->evidenceSince($business, '2026-08-01 00:00:00');
        $this->fact($business, 'pn-613', 'sep', '2026-09-10 09:00:00', 'service', false, 'free_customer_service');
        $this->fact($business, 'pn-613', 'oct', '2026-10-10 09:00:00', 'service', false, 'free_customer_service');
        $ledger = app(WhatsAppUsageLedger::class);
        $coverage = fn (string $from, string $to) => $ledger->coverage(Carbon::parse($from), Carbon::parse($to));

        $current = $coverage('2026-10-01', '2026-11-01');
        $this->assertSame(['period_in_progress', false, false, '2026-10-15T12:00:00+00:00'], [$current['status'], $current['complete'], $current['period_elapsed'], $current['observed_until']]);
        $this->assertSame('period_in_progress', $coverage('2026-09-01', '2026-12-01')['status'], 'a period ending in the future, though it started in the past');
        $this->assertSame('period_in_progress', $coverage('2026-11-01', '2026-12-01')['status'], 'a future period');
        $elapsed = $coverage('2026-09-01', '2026-10-01');
        $this->assertSame(['complete', true, true, '2026-10-01T00:00:00+00:00'], [$elapsed['status'], $elapsed['complete'], $elapsed['period_elapsed'], $elapsed['observed_until']]);
        $this->assertSame('complete', $coverage('2026-10-15 00:00:00', '2026-10-15 12:00:00')['status'], 'a period ending exactly now has elapsed (end-exclusive)');

        $report = fn (string $from, string $to) => app(RestaurantContributionService::class)->forPeriod(Carbon::parse($from), Carbon::parse($to), (string) $business->id);
        $now = $report('2026-10-01', '2026-11-01');
        $this->assertSame(['period_in_progress', false, false], [$now['rows'][0]['meta_cost']['evidence_coverage'], $now['rows'][0]['meta_cost']['all_evidence_resolved'], $now['totals']['payg']['contribution_after_ai_and_meta']['costs_resolved']]);
        $this->assertFalse($this->ledger(['2026-10-01', '2026-11-01'])[(string) $business->id]['numbers'][0]['cost']['estimated_complete'], 'even with all evidence priced');
        $sep = $report('2026-09-01', '2026-10-01');
        $this->assertSame(['complete', true, true], [$sep['rows'][0]['meta_cost']['evidence_coverage'], $sep['rows'][0]['meta_cost']['all_evidence_resolved'], $sep['totals']['payg']['contribution_after_ai_and_meta']['costs_resolved']]);

        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $default = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/whatsapp-usage')->assertOk()->json('data');
        $this->assertSame(['period_in_progress', false], [$default['evidence_coverage']['status'], $default['evidence_coverage']['complete']], 'the default (current month) view is observed to date');
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function connect(Business $business, string $phoneNumberId): void
    {
        WhatsAppConnection::create(['business_id' => $business->id, 'session_id' => $phoneNumberId.'-'.$business->id, 'transport' => 'meta_cloud',
            'meta_phone_number_id' => $phoneNumberId, 'phone_number_id' => $phoneNumberId, 'meta_waba_id' => 'waba-'.$phoneNumberId, 'status' => 'connected']);
    }
}

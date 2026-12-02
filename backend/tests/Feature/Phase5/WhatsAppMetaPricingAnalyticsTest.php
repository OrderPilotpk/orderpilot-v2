<?php

namespace Tests\Feature\Phase5;

use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppMetaUsagePoint;
use App\Models\WhatsAppMetaUsageSync;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Meta's own counts (pricing_analytics) are read per number, stored, and merged into the restaurant's usage report: per category
 * the larger of Meta's figure and the webhook count, Meta's cost when it reports one, and a Meta day counted in the UTC month that
 * contains its middle. A Meta failure never breaks the report.
 */
class WhatsAppMetaPricingAnalyticsTest extends TestCase
{
    use RefreshDatabase;
    use WhatsAppMeteringFixtures;

    private const SECRET = 'test-app-secret';

    private const OCT = ['2026-10-01 00:00:00', '2026-11-01 00:00:00'];

    private User $admin;

    private int $seq = 0;

    /** @var list<array<string, mixed>> */
    private array $metaPoints = [];

    private int $metaStatus = 200;

    /** @var list<string> */
    private array $analyticsUrls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
        Config::set('services.meta.app_secret', self::SECRET);
        Config::set('services.meta.billing_capture_enabled', true);
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'pricing_analytics')) {
                $this->analyticsUrls[] = urldecode($request->url());

                return $this->metaStatus === 200
                    ? Http::response(['pricing_analytics' => ['data' => [['data_points' => $this->metaPoints]]], 'id' => 'waba-900'])
                    : Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], $this->metaStatus);
            }
            if (str_contains($request->url(), 'fields=currency')) {
                return Http::response(['currency' => 'USD', 'id' => 'waba-900']);
            }

            return Http::response(['error' => ['message' => 'unexpected '.$request->url()]], 500);
        });
    }

    /** A Meta DAILY point for a Pakistan-midnight day (the account's timezone): it starts at 19:00 UTC the evening before. */
    private function point(string $pkDay, string $category, string $type, int $volume, ?float $cost = 0.0): array
    {
        $start = Carbon::parse($pkDay.' 00:00:00', 'Asia/Karachi')->utc();

        return ['start' => $start->getTimestamp(), 'end' => $start->copy()->addDay()->getTimestamp(), 'pricing_category' => $category, 'pricing_type' => $type, 'volume' => $volume] + ($cost === null ? [] : ['cost' => $cost]);
    }

    private function usageFor($business): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/whatsapp-usage')->assertOk()->json('data');
    }

    public function test_meta_counts_fill_in_what_the_webhooks_missed_and_the_larger_figure_wins_per_category(): void
    {
        [$business] = $this->restaurant('pn-900', 'waba-900');
        // Webhook capture started on 5 Dec and saw three service replies.
        $this->evidenceSince($business, '2026-12-05 00:00:00');
        $this->fact($business, 'pn-900', 'w1', '2026-12-06 10:00:00', 'service', false, 'free_customer_service');
        $this->fact($business, 'pn-900', 'w2', '2026-12-07 10:00:00', 'service', false, 'free_customer_service');
        $this->fact($business, 'pn-900', 'w3', '2026-12-08 10:00:00', 'service', false, 'free_customer_service');
        // Meta reports six service replies (including four from before capture) and one billed utility template; a 30 Nov day
        // (which starts on 29 Nov in UTC) is not December's.
        $this->metaPoints = [
            $this->point('2026-11-30', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 50),
            $this->point('2026-12-01', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 4),
            $this->point('2026-12-07', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 2),
            $this->point('2026-12-03', 'UTILITY', 'REGULAR', 1, 0.0123),
        ];

        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();

        $this->assertCount(1, $this->analyticsUrls);
        $this->assertStringContainsString('granularity(DAILY)', $this->analyticsUrls[0]);
        $this->assertStringContainsString('phone_numbers(["92000001"])', $this->analyticsUrls[0]);   // only this number
        $this->assertStringContainsString('dimensions(["PRICING_CATEGORY","PRICING_TYPE"])', $this->analyticsUrls[0]);
        $this->assertSame(4, WhatsAppMetaUsagePoint::query()->count());

        $n = collect($this->usageFor($business)['numbers'])->firstWhere('phone_number_id', 'pn-900');
        $this->assertSame(['service' => 6, 'utility' => 1], $n['delivered_by_category']);   // max(3 webhook, 6 Meta) and Meta's utility
        $this->assertSame(7, $n['delivered']);
        $this->assertSame(1, $n['billable']);
        $this->assertSame(['allowance_limit' => 1000, 'service_delivered' => 6, 'allowance_used' => 6, 'allowance_remaining' => 994, 'evidence_complete' => true], $n['free_service_allowance']['2026-12']);
        $this->assertSame(['USD' => '0.012300'], $n['estimated_meta_charges']);           // Meta's own cost
        $this->assertFalse($n['estimated_complete']);                                       // the month is still running
        $this->assertTrue($n['meta']['covered']);
        $this->assertFalse($n['meta']['failing']);
        $this->assertSame(6, $n['meta']['free_tier_service']);
        $this->assertNotNull($n['meta']['synced_at']);
    }

    public function test_the_report_says_when_the_last_delivery_report_came_in_and_how_many_in_the_last_hour(): void
    {
        [$business] = $this->restaurant('pn-905', 'waba-900');
        $this->evidenceSince($business, '2026-12-01 00:00:00');
        $this->fact($business, 'pn-905', 'old', '2026-12-09 10:00:00', 'service', false, 'free_customer_service');   // 26 hours ago
        $this->fact($business, 'pn-905', 'new1', '2026-12-10 11:30:00', 'service', false, 'free_customer_service');  // 30 minutes ago
        $this->fact($business, 'pn-905', 'new2', '2026-12-10 11:50:00', 'service', false, 'free_customer_service');  // 10 minutes ago

        $n = collect($this->usageFor($business)['numbers'])->firstWhere('phone_number_id', 'pn-905');

        $this->assertSame(['last_received_at' => '2026-12-10T11:50:00+00:00', 'last_hour' => 2], $n['delivery_reports']);
    }

    public function test_a_number_with_no_delivery_report_at_all_says_so_instead_of_inventing_a_time(): void
    {
        [$business] = $this->restaurant('pn-906', 'waba-900');
        $this->metaPoints = [$this->point('2026-12-02', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 3, null)];
        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();

        $n = collect($this->usageFor($business)['numbers'])->firstWhere('phone_number_id', 'pn-906');

        $this->assertSame(['last_received_at' => null, 'last_hour' => 0], $n['delivery_reports']);
    }

    public function test_a_later_read_replaces_meta_figures_instead_of_adding_to_them(): void
    {
        [$business] = $this->restaurant('pn-901', 'waba-900');
        $this->metaPoints = [$this->point('2026-12-02', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 3, null)];
        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();
        $this->metaPoints = [$this->point('2026-12-02', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 5, null), $this->point('2026-12-09', 'MARKETING', 'REGULAR', 2, null)];
        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();

        $n = collect($this->usageFor($business)['numbers'])->firstWhere('phone_number_id', 'pn-901');
        $this->assertSame(['marketing' => 2, 'service' => 5], $n['delivered_by_category']);   // 5, not 3 + 5
        $this->assertSame(2, $n['billable']);
        $this->assertFalse($n['meta']['cost_reported']);          // a partner's credit line: no cost from Meta, never shown as 0
        $this->assertSame([], $n['estimated_meta_charges']);
    }

    public function test_a_meta_failure_is_recorded_and_the_report_still_shows_what_the_webhooks_saw(): void
    {
        [$business] = $this->restaurant('pn-902', 'waba-900');
        $this->evidenceSince($business, '2026-12-05 00:00:00');
        $this->fact($business, 'pn-902', 'w1', '2026-12-06 10:00:00', 'service', false, 'free_customer_service');
        $this->metaStatus = 400;

        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();   // one number failing never stops the run

        $sync = WhatsAppMetaUsageSync::query()->where('phone_number_id', 'pn-902')->sole();
        $this->assertStringContainsString('Meta refused the analytics request (400)', (string) $sync->last_error);
        $this->assertNull($sync->synced_at);
        $n = collect($this->usageFor($business)['numbers'])->firstWhere('phone_number_id', 'pn-902');
        $this->assertSame(['service' => 1], $n['delivered_by_category']);
        $this->assertFalse($n['meta']['covered']);
        $this->assertTrue($n['meta']['failing']);
    }

    public function test_only_connected_meta_cloud_numbers_are_read_and_each_restaurant_sees_only_its_own(): void
    {
        [$a] = $this->restaurant('pn-903', 'waba-900');
        [$b, $bConnection] = $this->restaurant('pn-904', 'waba-904');
        $bConnection->forceFill(['status' => 'disconnected'])->save();
        $this->metaPoints = [$this->point('2026-12-02', 'SERVICE', 'FREE_CUSTOMER_SERVICE', 3)];

        $this->artisan('whatsapp:sync-meta-usage')->assertSuccessful();

        $this->assertSame(['pn-903'], WhatsAppMetaUsagePoint::query()->pluck('phone_number_id')->unique()->values()->all());
        $this->assertSame([], $this->usageFor($b)['numbers']);
        $this->assertSame(['pn-903'], array_column($this->usageFor($a)['numbers'], 'phone_number_id'));
    }
}

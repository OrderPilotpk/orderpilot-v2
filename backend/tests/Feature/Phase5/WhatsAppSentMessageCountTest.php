<?php

namespace Tests\Feature\Phase5;

use App\Domain\WhatsApp\Billing\MetaSentMessageRecorder;
use App\Domain\WhatsApp\Services\MetaCloudGateway;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WhatsAppMessageSend;
use App\Models\WhatsAppMetaUsagePoint;
use App\Models\WhatsAppMetaUsageSync;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A message counts the moment Meta accepts it (whatsapp_message_sends), and the figure settles to Meta's own number as Meta's days
 * become final: Meta's final days, then the larger of Meta's recent figure and what OrderPilot sent since.
 */
class WhatsAppSentMessageCountTest extends TestCase
{
    use RefreshDatabase;
    use WhatsAppMeteringFixtures;

    private const SECRET = 'test-app-secret';

    private const OCT = ['2026-10-01 00:00:00', '2026-11-01 00:00:00'];

    private User $admin;

    private int $seq = 0;

    private int $metaSendStatus = 200;

    private int $messageNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Config::set('services.meta.app_secret', self::SECRET);
        Config::set('services.meta.billing_capture_enabled', true);
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        Http::fake(function () {
            return $this->metaSendStatus === 200
                ? Http::response(['messages' => [['id' => 'wamid.SENT'.(++$this->messageNo)]]])
                : Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], $this->metaSendStatus);
        });
    }

    private function send($connection, bool $template = false): array
    {
        return app(MetaCloudGateway::class)->sendMessage($connection, '+923001234567', 'hello', $template ? ['template_name' => 'order_update'] : []);
    }

    private function usageFor($business): array
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return collect($this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/whatsapp-usage')->assertOk()->json('data.numbers'))->keyBy('phone_number_id')->all();
    }

    private function point(string $utcDay, int $volume, string $category = 'SERVICE', string $type = 'FREE_CUSTOMER_SERVICE'): WhatsAppMetaUsagePoint
    {
        $start = Carbon::parse($utcDay.' 00:00:00', 'UTC');

        return WhatsAppMetaUsagePoint::query()->create([
            'business_id' => $this->business->id, 'phone_number_id' => 'pn-950', 'waba_id' => 'waba-950', 'bucket_start' => $start, 'bucket_end' => $start->copy()->addDay(),
            'pricing_category' => strtolower($category), 'pricing_type' => strtolower($type), 'volume' => $volume, 'cost' => null, 'currency' => null, 'fetched_at' => now(),
        ]);
    }

    private $business;

    private function metaRead(string $coveredFrom, string $coveredUntil): void
    {
        WhatsAppMetaUsageSync::query()->create([
            'business_id' => $this->business->id, 'phone_number_id' => 'pn-950', 'waba_id' => 'waba-950', 'covered_from' => $coveredFrom,
            'covered_until' => $coveredUntil, 'synced_at' => now(), 'last_attempt_at' => now(),
        ]);
    }

    public function test_a_message_counts_the_moment_meta_accepts_it_and_the_report_does_not_double_count(): void
    {
        [$business, $connection] = $this->restaurant('pn-950', 'waba-950');

        $this->send($connection);
        $this->send($connection);
        $this->send($connection);

        $this->assertSame(3, WhatsAppMessageSend::query()->count());
        $n = $this->usageFor($business)['pn-950'];
        $this->assertSame(3, $n['delivered_by_category']['service']);                       // no delivery report and no Meta read yet
        $this->assertSame(['allowance_limit' => 1000, 'service_delivered' => 3, 'allowance_used' => 3, 'allowance_remaining' => 997, 'evidence_complete' => false], $n['free_service_allowance']['2026-12']);
        $this->assertSame(3, $n['sent_by_orderpilot']);

        // Meta's delivery reports for the same three messages arrive: still three.
        foreach (WhatsAppMessageSend::query()->get() as $row) {
            $this->fact($business, 'pn-950', $row->provider_message_id, '2026-12-10 12:00:00', 'service', false, 'free_customer_service');
        }
        $this->evidenceSince($business, '2026-12-01 00:00:00');
        $this->assertSame(3, $this->usageFor($business)['pn-950']['delivered_by_category']['service']);
    }

    public function test_a_send_meta_refused_is_never_counted_and_a_recording_failure_never_stops_a_send(): void
    {
        [$business, $connection] = $this->restaurant('pn-951', 'waba-950');
        $this->metaSendStatus = 400;
        $refused = $this->send($connection);
        $this->assertFalse($refused['success']);
        $this->assertSame(0, WhatsAppMessageSend::query()->count());

        // The recorder blowing up (say the table is unavailable) must not change what the send returns.
        $this->metaSendStatus = 200;
        $this->app->bind(MetaSentMessageRecorder::class, fn () => new class extends MetaSentMessageRecorder
        {
            public function record($connection, ?string $providerMessageId, bool $isTemplate): void
            {
                throw new \RuntimeException('boom');
            }
        });
        try {
            $ok = $this->send($connection);
        } catch (\Throwable $e) {
            $this->fail('A recording failure must never reach the sender: '.$e->getMessage());
        }
        $this->assertTrue($ok['success']);
        $this->assertNotEmpty($ok['message_id']);
    }

    public function test_a_message_meta_reports_as_failed_is_not_counted_and_templates_are_not_added_to_service(): void
    {
        [$business, $connection] = $this->restaurant('pn-952', 'waba-950');
        $this->send($connection);
        $this->send($connection);
        $this->send($connection, true);   // a template: its category is unknown until Meta reports it
        $failedId = WhatsAppMessageSend::query()->where('kind', 'service')->orderBy('provider_message_id')->first()->provider_message_id;
        $this->fact($business, 'pn-952', $failedId, '2026-12-10 12:00:05', null, null, null, '92', 'failed');

        $n = $this->usageFor($business)['pn-952'];

        $this->assertSame(1, $n['delivered_by_category']['service']);   // 2 service sends, one reported failed; the template is not service
        $this->assertSame(3, WhatsAppMessageSend::query()->count());
    }

    public function test_the_same_message_recorded_twice_counts_once(): void
    {
        [, $connection] = $this->restaurant('pn-953', 'waba-950');
        $recorder = app(MetaSentMessageRecorder::class);
        $recorder->record($connection, 'wamid.SAME', false);
        $recorder->record($connection, 'wamid.SAME', false);
        $this->assertSame(1, WhatsAppMessageSend::query()->count());
    }

    public function test_metas_final_days_replace_our_sent_count_and_our_count_covers_only_what_meta_has_not_made_final_yet(): void
    {
        [$this->business, $connection] = $this->restaurant('pn-950', 'waba-950');
        // Meta was last read right now: its days are final up to 48 hours earlier (8 Dec 12:00), so 1 to 7 Dec are final.
        $this->metaRead('2026-12-01 00:00:00', '2026-12-10 12:00:00');
        $this->point('2026-12-02', 7);   // Meta's final figure; we "sent" 10 that day (3 never reached anyone): Meta wins
        $this->point('2026-12-09', 2);   // not final yet: Meta shows 2 so far
        Carbon::setTestNow('2026-12-02 09:00:00');
        for ($i = 0; $i < 10; $i++) {
            $this->send($connection);
        }
        Carbon::setTestNow('2026-12-10 10:00:00');
        for ($i = 0; $i < 5; $i++) {
            $this->send($connection);     // today's replies: Meta has not reported them yet
        }
        Carbon::setTestNow('2026-12-10 12:00:00');

        $n = $this->usageFor($this->business)['pn-950'];

        // 7 (Meta, final) + max(2 from Meta so far, 5 sent since) = 12, not 7 + 10 + 5.
        $this->assertSame(12, $n['delivered_by_category']['service']);
        $this->assertSame(15, $n['sent_by_orderpilot']);   // shown for information: everything sent this month (10 on 2 Dec, 5 today)
        $this->assertSame(12, $n['free_service_allowance']['2026-12']['service_delivered']);
        $this->assertTrue($n['free_service_allowance']['2026-12']['evidence_complete']);
    }

    public function test_new_replies_are_added_on_top_of_messages_meta_and_the_delivery_reports_already_know(): void
    {
        // The owner's case: 11 service replies from before sends were recorded are already in Meta's recent figure and in the
        // delivery reports; three new replies are then sent. The count must rise by three, not stay put.
        [$this->business, $connection] = $this->restaurant('pn-950', 'waba-950');
        $this->evidenceSince($this->business, '2026-12-01 00:00:00');
        $this->metaRead('2026-12-01 00:00:00', '2026-12-10 11:00:00');
        $this->point('2026-12-09', 11);                                    // Meta: 11 service messages in its latest (not final) days
        for ($i = 1; $i <= 11; $i++) {
            $this->fact($this->business, 'pn-950', 'old'.$i, '2026-12-09 10:00:00', 'service', false, 'free_customer_service');
        }
        $this->assertSame(11, $this->usageFor($this->business)['pn-950']['delivered_by_category']['service']);

        for ($i = 0; $i < 3; $i++) {
            $this->send($connection);
        }

        $n = $this->usageFor($this->business)['pn-950'];
        $this->assertSame(14, $n['delivered_by_category']['service']);
        $this->assertSame(986, $n['free_service_allowance']['2026-12']['allowance_remaining']);
        $this->assertSame(3, $n['sent_by_orderpilot']);

        // Meta's delivery reports for those three arrive: still fourteen, not seventeen.
        foreach (WhatsAppMessageSend::query()->get() as $row) {
            $this->fact($this->business, 'pn-950', $row->provider_message_id, '2026-12-10 12:00:00', 'service', false, 'free_customer_service');
        }
        $this->assertSame(14, $this->usageFor($this->business)['pn-950']['delivered_by_category']['service']);
    }

    public function test_when_meta_cannot_be_read_the_sent_count_still_counts_and_nothing_drops(): void
    {
        [$this->business, $connection] = $this->restaurant('pn-950', 'waba-950');
        WhatsAppMetaUsageSync::query()->create(['business_id' => $this->business->id, 'phone_number_id' => 'pn-950', 'waba_id' => 'waba-950', 'last_attempt_at' => now(), 'last_error' => 'Meta refused the analytics request (400)']);
        for ($i = 0; $i < 4; $i++) {
            $this->send($connection);
        }

        $n = $this->usageFor($this->business)['pn-950'];

        $this->assertSame(4, $n['delivered_by_category']['service']);
        $this->assertTrue($n['meta']['failing']);
        $this->assertFalse($n['meta']['covered']);
    }

    public function test_each_restaurant_counts_only_its_own_sends(): void
    {
        [$a, $aConnection] = $this->restaurant('pn-954', 'waba-954');
        [$b, $bConnection] = $this->restaurant('pn-955', 'waba-955');
        $this->send($aConnection);
        $this->send($aConnection);
        $this->send($bConnection);

        $this->assertSame(['pn-954'], array_keys($this->usageFor($a)));
        $this->assertSame(2, $this->usageFor($a)['pn-954']['delivered_by_category']['service']);
        $this->assertSame(1, $this->usageFor($b)['pn-955']['delivered_by_category']['service']);
    }

    public function test_pruning_removes_sent_records_older_than_the_retention_period(): void
    {
        [, $connection] = $this->restaurant('pn-956', 'waba-950');
        $this->send($connection);
        Carbon::setTestNow('2028-02-01 00:00:00');   // well past 400 days
        $this->artisan('whatsapp:prune-billing-events')->assertSuccessful();
        $this->assertSame(0, WhatsAppMessageSend::query()->count());
    }
}

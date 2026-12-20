<?php

namespace Tests\Feature\Notifications;

use App\Domain\CommercialBilling\Notifications\ConnectionNoticeDetector;
use App\Domain\CommercialBilling\Notifications\NoticeKinds;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Mail\PaygNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** WhatsApp connection notice: one email per disconnect episode, only for a connection that worked, never listed in the billing panel. */
class ConnectionNoticesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();   // the scheduler pass only queues the send; the tests run it by hand
        $this->now = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');
        // Freeze the clock at the fixture date; the test used to depend on the real date and began failing on 20 Dec.
        CarbonImmutable::setTestNow($this->now);
        \Carbon\Carbon::setTestNow($this->now);
        config([
            'commercial_notifications.mode' => 'on',
            'commercial_notifications.email_enabled' => true,
            'commercial_notifications.connection.enabled' => true,
        ]);
    }

    public function test_the_switch_is_off_by_default(): void
    {
        config(['commercial_notifications.connection.enabled' => false]);
        $this->connection($this->business(), disconnectedMinutesAgo: 60);

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame(0, Event::query()->count());
        $this->assertContains(ConnectionNoticeDetector::DISCONNECTED, NoticeKinds::disabled());
    }

    public function test_a_disconnect_is_noticed_once_after_it_has_lasted_long_enough(): void
    {
        $business = $this->business();
        $this->connection($business, disconnectedMinutesAgo: 10);
        $processor = app(PaygNotificationProcessor::class);

        $processor->run($this->now);
        $this->assertSame(0, Event::query()->count(), 'a short drop is not noticed');

        $processor->run($this->now->addMinutes(25));
        $processor->run($this->now->addMinutes(30));
        $processor->run($this->now->addMinutes(35));

        $event = Event::query()->sole();
        $this->assertSame([ConnectionNoticeDetector::DISCONNECTED, (string) $business->id], [$event->kind, (string) $event->business_id]);
    }

    public function test_only_a_connection_that_worked_and_is_still_disconnected_is_noticed(): void
    {
        $this->connection($this->business(), disconnectedMinutesAgo: 60, everConnected: false);                      // never worked
        $this->connection($this->business(), disconnectedMinutesAgo: 60, status: 'connected');                       // working
        $this->connection($this->business(), disconnectedMinutesAgo: 60, reconnectedMinutesAgo: 5);                  // came back
        $this->connection($this->business(), disconnectedMinutesAgo: 60 * 30);                                       // older than the lookback
        $inactive = $this->business();
        $inactive->forceFill(['is_active' => false])->save();
        $this->connection($inactive, disconnectedMinutesAgo: 60);
        $good = $this->business();
        $this->connection($good, disconnectedMinutesAgo: 60);

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame([(string) $good->id], Event::query()->pluck('business_id')->map(fn ($id) => (string) $id)->all());
    }

    public function test_a_new_disconnect_after_a_reconnect_is_a_new_episode(): void
    {
        $business = $this->business();
        $id = $this->connection($business, disconnectedMinutesAgo: 120);
        $processor = app(PaygNotificationProcessor::class);
        $processor->run($this->now);

        DB::table('whatsapp_connections')->where('id', $id)->update([
            'status' => 'connected', 'last_connected_at' => $this->now->subMinutes(90)->toDateTimeString(),
        ]);
        DB::table('whatsapp_connections')->where('id', $id)->update([
            'status' => 'disconnected', 'disconnected_at' => $this->now->subMinutes(45)->toDateTimeString(),
        ]);
        $processor->run($this->now);

        $this->assertSame(2, Event::query()->count());
    }

    public function test_the_owner_gets_one_email_that_points_to_settings_even_when_the_restaurant_is_not_prepaid(): void
    {
        Mail::fake();
        $business = $this->business(name: 'Turkish Hub');
        $owner = $this->owner($business);
        $this->connection($business, disconnectedMinutesAgo: 60);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();
        $this->assertSame(Delivery::PENDING, $delivery->status);

        $result = app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, $this->now);

        $this->assertSame('sent', $result);
        Mail::assertSent(PaygNoticeMail::class, function (PaygNoticeMail $mail) use ($owner) {
            $mail->assertHasSubject('Turkish Hub: Your WhatsApp is disconnected from OrderPilot');
            $html = $mail->render();
            $this->assertMatchesRegularExpression('#<a href="https?://[^"]+/settings"[^>]*>Open Settings</a>#', $html);
            $this->assertStringContainsString('cannot receive or answer customer messages on WhatsApp', $html);
            $this->assertStringContainsString('you can ignore this email', $html);
            $this->assertStringNotContainsString('Wallet', $html);

            return $mail->hasTo($owner->email);
        });
        Mail::assertSent(PaygNoticeMail::class, 1);
    }

    public function test_a_connection_that_came_back_before_the_send_cancels_the_email(): void
    {
        Mail::fake();
        $business = $this->business();
        $this->owner($business);
        $id = $this->connection($business, disconnectedMinutesAgo: 60);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();

        DB::table('whatsapp_connections')->where('id', $id)->update(['status' => 'connected', 'last_connected_at' => $this->now->toDateTimeString()]);
        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, $this->now);

        Mail::assertNothingSent();
        $this->assertSame([Delivery::CANCELLED, 'condition_cleared'], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason]);
    }

    public function test_it_is_never_listed_in_the_billing_notices_panel(): void
    {
        $business = $this->business();
        $owner = $this->owner($business);
        $this->connection($business, disconnectedMinutesAgo: 60);
        app(PaygNotificationProcessor::class)->run($this->now);
        $this->assertSame(1, Event::query()->count());

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->assertJsonCount(0, 'data');
    }

    // ---- fixtures ------------------------------------------------------------------------------------------------------

    private function business(string $name = 'Cafe'): Business
    {
        return Business::create([
            'name' => $name, 'slug' => 'conn-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function owner(Business $business): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return $user;
    }

    private function connection(Business $business, int $disconnectedMinutesAgo, bool $everConnected = true, string $status = 'disconnected', ?int $reconnectedMinutesAgo = null): string
    {
        $id = (string) Str::uuid();
        $disconnected = $this->now->subMinutes($disconnectedMinutesAgo);
        $connectedAt = $everConnected ? $disconnected->subHours(5)->toDateTimeString() : null;
        $last = $reconnectedMinutesAgo !== null ? $this->now->subMinutes($reconnectedMinutesAgo)->toDateTimeString() : $connectedAt;
        DB::table('whatsapp_connections')->insert([
            'id' => $id, 'business_id' => $business->id, 'status' => $status, 'transport' => 'meta_cloud',
            'connected_at' => $connectedAt, 'last_connected_at' => $last, 'disconnected_at' => $disconnected->toDateTimeString(),
            'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
        ]);

        return $id;
    }
}

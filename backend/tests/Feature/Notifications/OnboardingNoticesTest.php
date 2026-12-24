<?php

namespace Tests\Feature\Notifications;

use App\Domain\CommercialBilling\Notifications\NoticeKinds;
use App\Domain\CommercialBilling\Notifications\OnboardingNoticeDetector;
use App\Domain\CommercialBilling\Notifications\PaygNotificationDeliveryService;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Mail\PaygNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\Customer;
use App\Models\EmailPreference;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** Onboarding e-mails: a short ladder towards the first order, optional, never late, never for a restaurant that already has an order. */
class OnboardingNoticesTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->now = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');   // 15:00 in Karachi, inside the sending hours
        // Freeze the clock at the fixture date; the test used to depend on the real date and began failing on 20 Dec.
        CarbonImmutable::setTestNow($this->now);
        \Carbon\Carbon::setTestNow($this->now);
        config([
            'commercial_notifications.mode' => 'on',
            'commercial_notifications.email_enabled' => true,
            'commercial_notifications.onboarding.enabled' => true,
        ]);
    }

    public function test_the_switch_is_off_by_default(): void
    {
        config(['commercial_notifications.onboarding.enabled' => false]);
        $this->business(approvedHoursAgo: 25);

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame(0, Event::query()->count());
        $this->assertSame(OnboardingNoticeDetector::KINDS, array_values(array_intersect(OnboardingNoticeDetector::KINDS, NoticeKinds::disabled())));
    }

    public function test_the_ladder_is_one_event_per_kind_and_never_repeated(): void
    {
        $business = $this->business(approvedHoursAgo: 25);
        $processor = app(PaygNotificationProcessor::class);

        $processor->run($this->now);
        $processor->run($this->now->addMinutes(5));
        $processor->run($this->now->addMinutes(10));

        $event = Event::query()->sole();
        $this->assertSame([OnboardingNoticeDetector::NEXT_STEP, (string) $business->id, 'menu'], [$event->kind, (string) $event->business_id, $event->facts['step']]);
    }

    public function test_a_mail_that_is_more_than_a_day_late_is_not_produced(): void
    {
        $this->business(approvedHoursAgo: 49);   // welcome and +24 h are both past their 24 h grace; +3 d is not due yet

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_restaurant_with_an_order_gets_nothing_and_a_test_order_does_not_count(): void
    {
        $withOrder = $this->business(approvedHoursAgo: 25);
        $this->order($withOrder, isTest: false);
        $withTestOrder = $this->business(approvedHoursAgo: 25);
        $this->order($withTestOrder, isTest: true);

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame([(string) $withTestOrder->id], Event::query()->pluck('business_id')->map(fn ($id) => (string) $id)->all());
    }

    public function test_restaurants_approved_before_the_start_date_get_nothing(): void
    {
        config(['commercial_notifications.onboarding.start_at' => $this->now->subHours(2)->toIso8601String()]);
        $this->business(approvedHoursAgo: 25);

        app(PaygNotificationProcessor::class)->run($this->now);

        $this->assertSame(0, Event::query()->count());
    }

    public function test_the_next_step_follows_what_is_done_and_is_skipped_when_both_steps_are_done(): void
    {
        $menuDone = $this->business(approvedHoursAgo: 25);
        $this->menuItem($menuDone);
        $allDone = $this->business(approvedHoursAgo: 25);
        $this->menuItem($allDone);
        $this->whatsapp($allDone);

        app(PaygNotificationProcessor::class)->run($this->now);

        $event = Event::query()->sole();
        $this->assertSame([(string) $menuDone->id, 'whatsapp'], [(string) $event->business_id, $event->facts['step']]);
    }

    public function test_the_mail_names_the_restaurant_has_one_button_and_an_unsubscribe(): void
    {
        Mail::fake();
        $business = $this->business(approvedHoursAgo: 25, name: 'Burger Hub');
        $owner = $this->owner($business);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();

        $this->assertSame(0, Delivery::query()->where('channel', 'in_app')->count(), 'not an in-app billing item');
        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, $this->now);

        Mail::assertSent(PaygNoticeMail::class, function (PaygNoticeMail $mail) use ($owner) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo($owner->email));
            $this->assertSame('Burger Hub: Add your menu to get your first order', $mail->envelope()->subject);
            $this->assertMatchesRegularExpression('#<a href="[^"]+/menu"[^>]*>Add your menu</a>#', $html);
            $this->assertStringContainsString('<strong style="color: #18181b;">Burger Hub</strong>', $html);
            $this->assertStringContainsString('/email/unsubscribe', $html);
            $this->assertStringContainsString('This is an optional email.', $html);
            $mail->assertSeeInText('/email/unsubscribe');

            return true;
        });
        $this->assertSame(Delivery::SENT, $delivery->fresh()->status);
    }

    public function test_the_welcome_mail_has_the_progress_table_and_the_list_unsubscribe_headers(): void
    {
        $facts = ['menu_done' => true, 'whatsapp_done' => false, 'step' => null, 'timezone' => 'Asia/Karachi'];
        $mail = new PaygNoticeMail(OnboardingNoticeDetector::WELCOME, $facts, 'Burger Hub', 'delivery-1', 'user-1');

        $html = $mail->render();

        $this->assertSame('Burger Hub: Welcome to OrderPilot: three steps to your first order', $mail->envelope()->subject);
        $this->assertMatchesRegularExpression('#Add your menu</td>\s*<td[^>]*>Done#', $html);
        $this->assertMatchesRegularExpression('#Connect WhatsApp</td>\s*<td[^>]*>To do#', $html);
        $this->assertMatchesRegularExpression('#<a href="[^"]+/settings"[^>]*>Connect WhatsApp</a>#', $html);
        $message = new Email;
        $mail->build();
        foreach ($mail->callbacks as $callback) {
            $callback($message);
        }
        $this->assertStringContainsString('/email/unsubscribe', $message->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
    }

    public function test_a_billing_notice_has_no_unsubscribe_and_no_optional_wording(): void
    {
        $mail = new PaygNoticeMail('payg_trial_d4', ['trial_ends_at' => '2026-12-25T09:00:00+00:00', 'timezone' => 'Asia/Karachi'], 'Burger Hub', 'delivery-2', 'user-1');

        $this->assertNull($mail->unsubscribeUrl());
        $this->assertStringNotContainsString('Unsubscribe', $mail->render());
    }

    public function test_an_unsubscribed_owner_gets_nothing(): void
    {
        Mail::fake();
        $business = $this->business(approvedHoursAgo: 25);
        $owner = $this->owner($business);
        EmailPreference::optOut((string) $owner->id, EmailPreference::ONBOARDING);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();

        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, $this->now);

        Mail::assertNothingSent();
        $this->assertSame([Delivery::SUPPRESSED, 'unsubscribed'], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason]);
    }

    public function test_outside_the_daytime_hours_it_waits_and_inside_them_it_goes(): void
    {
        Mail::fake();
        $business = $this->business(approvedHoursAgo: 25);
        $this->owner($business);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();

        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, CarbonImmutable::parse('2026-12-20 21:00:00', 'UTC'));   // 02:00 in Karachi
        Mail::assertNothingSent();
        $this->assertSame(Delivery::PENDING, $delivery->fresh()->status);

        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, CarbonImmutable::parse('2026-12-21 05:00:00', 'UTC'));   // 10:00 next morning in Karachi
        Mail::assertSent(PaygNoticeMail::class, 1);
    }

    public function test_an_order_before_the_send_cancels_the_mail(): void
    {
        Mail::fake();
        $business = $this->business(approvedHoursAgo: 25);
        $this->owner($business);
        app(PaygNotificationProcessor::class)->run($this->now);
        $delivery = Delivery::query()->where('channel', 'email')->sole();

        $this->order($business, isTest: false);
        app(PaygNotificationDeliveryService::class)->process((string) $delivery->id, $this->now);

        Mail::assertNothingSent();
        $this->assertSame([Delivery::CANCELLED, 'condition_cleared'], [$delivery->fresh()->status, $delivery->fresh()->suppression_reason]);
    }

    public function test_it_is_never_listed_in_the_billing_notices_panel(): void
    {
        $business = $this->business(approvedHoursAgo: 25);
        $owner = $this->owner($business);
        app(PaygNotificationProcessor::class)->run($this->now);
        $this->assertSame(1, Event::query()->count());

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_signed_link_asks_first_and_only_a_post_unsubscribes(): void
    {
        $user = User::factory()->create();
        $url = URL::signedRoute('email.unsubscribe', ['user' => $user->id, 'category' => EmailPreference::ONBOARDING]);

        $this->get($url)->assertOk()->assertSee('Stop the getting-started emails?');
        $this->assertFalse(EmailPreference::optedOut((string) $user->id, EmailPreference::ONBOARDING), 'opening the link (a mail scanner does) changes nothing');

        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertSee('You are unsubscribed');
        $this->assertTrue(EmailPreference::optedOut((string) $user->id, EmailPreference::ONBOARDING));
    }

    public function test_an_unsigned_or_altered_link_does_nothing(): void
    {
        $user = User::factory()->create();

        $this->post('/api/v1/email/unsubscribe?user='.$user->id.'&category=onboarding')->assertStatus(403);
        $other = User::factory()->create();
        $url = URL::signedRoute('email.unsubscribe', ['user' => $user->id, 'category' => EmailPreference::ONBOARDING]);
        $this->post(str_replace((string) $user->id, (string) $other->id, $url))->assertStatus(403);

        $this->assertSame(0, EmailPreference::query()->count());
    }

    public function test_the_settings_switch_reads_and_changes_the_preference(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/auth/me/email-preferences')->assertOk()->assertJsonPath('data.onboarding', true);
        $this->actingAs($user)->putJson('/api/v1/auth/me/email-preferences', ['onboarding' => false])->assertOk()->assertJsonPath('data.onboarding', false);
        $this->assertTrue(EmailPreference::optedOut((string) $user->id, EmailPreference::ONBOARDING));
        $this->actingAs($user)->putJson('/api/v1/auth/me/email-preferences', ['onboarding' => true])->assertOk()->assertJsonPath('data.onboarding', true);
        $this->assertFalse(EmailPreference::optedOut((string) $user->id, EmailPreference::ONBOARDING));
    }

    // ---- fixtures ------------------------------------------------------------------------------------------------------

    private function business(int $approvedHoursAgo, string $name = 'Cafe'): Business
    {
        $business = Business::create([
            'name' => $name, 'slug' => 'onb-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $this->now->subHours($approvedHoursAgo), 'trial_ends_at' => $this->now->subHours($approvedHoursAgo)->addDays(14)])->save();

        return $business;
    }

    private function owner(Business $business): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner', 'is_active' => true]);

        return $user;
    }

    private function menuItem(Business $business): void
    {
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Mains']);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Zinger', 'price' => 500, 'is_available' => true]);
    }

    private function whatsapp(Business $business): void
    {
        DB::table('whatsapp_connections')->insert([
            'id' => (string) Str::uuid(), 'business_id' => $business->id, 'status' => 'disconnected', 'transport' => 'meta_cloud',
            'connected_at' => $this->now->subHours(5)->toDateTimeString(), 'created_at' => $this->now->toDateTimeString(), 'updated_at' => $this->now->toDateTimeString(),
        ]);
    }

    private function order(Business $business, bool $isTest): void
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Test Customer', 'phone' => '0300'.random_int(1000000, 9999999)]);
        RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'OP-'.random_int(1000, 9999), 'status' => 'confirmed', 'fulfillment_type' => 'pickup',
            'subtotal' => '500.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '500.00', 'payment_method' => 'cod',
            'payment_status' => 'pending', 'source' => 'whatsapp', 'is_test' => $isTest, 'placed_at' => $this->now,
        ]);
    }
}

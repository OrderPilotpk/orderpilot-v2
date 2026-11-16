<?php

namespace Tests\Feature\Notifications;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\PaygNotificationProcessor;
use App\Domain\CommercialBilling\Notifications\PaygNotificationRetention;
use App\Domain\CommercialBilling\Notifications\TrialNoticeDetector;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Mail\PaygNoticeMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\CommercialNotificationDelivery as Delivery;
use App\Models\CommercialNotificationEvent as Event;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * T35 approved first-slice policies (D2 wording, D3 recipients, D5 timing, D14 retention) and the restaurant-facing API payload.
 * Mode and email stay off by default; email is exercised only through Mail::fake.
 */
class PaygTrialPolicyTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $ends;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true]);
        $this->ends = CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- D2: wording -----------------------------------------------------------------------------------------------------------------

    public function test_the_wording_uses_the_exact_expiry_in_the_restaurant_time_zone_and_never_a_relative_date(): void
    {
        $facts = ['trial_ends_at' => $this->ends->toIso8601String(), 'timezone' => 'Asia/Karachi', 'needs_top_up' => false];

        foreach ([TrialNoticeDetector::D4, TrialNoticeDetector::D2] as $kind) {
            $this->assertSame('Your OrderPilot free trial ends on 15 Dec 2026, 2:00 pm PKT', NoticeCopy::subject($kind, $facts));
            $this->assertStringContainsString('ends on 15 Dec 2026, 2:00 pm PKT.', NoticeCopy::body($kind, $facts, 'Test Kitchen'));
        }
        $this->assertSame('Your OrderPilot free trial ended on 15 Dec 2026, 2:00 pm PKT', NoticeCopy::subject(TrialNoticeDetector::ENDED, $facts));
        $this->assertStringContainsString('ended on 15 Dec 2026, 2:00 pm PKT.', NoticeCopy::body(TrialNoticeDetector::ENDED, $facts, 'Test Kitchen'));
        foreach ([TrialNoticeDetector::D4, TrialNoticeDetector::D2, TrialNoticeDetector::ENDED] as $kind) {
            $text = NoticeCopy::subject($kind, $facts).' '.NoticeCopy::body($kind, $facts, 'Test Kitchen');
            $this->assertDoesNotMatchRegularExpression('/\b(in \d+ days?|tomorrow|today|days? left|hours? left)\b/i', $text);
            $this->assertDoesNotMatchRegularExpression('/\b(rate|commission|%|per cent|grace|fee|charged?|PKR|Rs)\b/i', $text, 'no unapproved charges, rates or grace periods');
        }
    }

    public function test_funded_and_insufficient_wallets_get_different_statements_limited_to_paid_whatsapp_ai_orders(): void
    {
        $base = ['trial_ends_at' => $this->ends->toIso8601String(), 'timezone' => 'Asia/Karachi'];
        $funded = NoticeCopy::body(TrialNoticeDetector::D2, $base + ['needs_top_up' => false], 'K');
        $unfunded = NoticeCopy::body(TrialNoticeDetector::D2, $base + ['needs_top_up' => true], 'K');
        $unknown = NoticeCopy::body(TrialNoticeDetector::D2, $base + ['needs_top_up' => null], 'K');

        $this->assertSame(['funded', 'unfunded', 'unknown'], [NoticeCopy::walletState(['needs_top_up' => false]), NoticeCopy::walletState(['needs_top_up' => true]), NoticeCopy::walletState([])]);
        $this->assertStringContainsString('passed the minimum funds check for new paid WhatsApp AI orders', $funded);
        $this->assertStringContainsString('checked separately for sufficient funds', $funded);
        $this->assertStringContainsString('does not guarantee that every order can be afforded', $funded);
        $this->assertDoesNotMatchRegularExpression('/had enough|has enough|sufficient funds for (all|every)/i', $funded, 'passing the minimum check is never worded as being able to afford orders');
        $this->assertStringContainsString('did not pass the minimum funds check for new paid WhatsApp AI orders', $unfunded);
        $this->assertStringContainsString('Add funds from Billing', $unfunded);
        $this->assertStringNotContainsString('Add funds', $funded);
        $this->assertStringNotContainsString('minimum funds check', $unknown, 'an unknown wallet state is never guessed');
        foreach ([$funded, $unfunded, $unknown] as $body) {
            $this->assertStringContainsString('paid WhatsApp AI orders only', $body);
            $this->assertStringContainsString('does not describe QR or web ordering', $body);
            $this->assertDoesNotMatchRegularExpression('/all orders (stop|are|will)|no orders|stop(s)? (all )?orders|QR (and|or) web ordering (will )?(stop|close|pause)/i', $body);
        }
    }

    public function test_the_wording_is_translation_ready_but_translation_is_not_active_the_locale_is_fixed_to_english(): void
    {
        $facts = ['trial_ends_at' => $this->ends->toIso8601String(), 'timezone' => 'UTC', 'needs_top_up' => true];
        $lines = require base_path('lang/en/payg_notices.php');
        foreach (['subject_ending', 'subject_ended', 'subject_fallback', 'intro_ending', 'intro_ended', 'wallet_funded', 'wallet_unfunded', 'scope'] as $key) {
            $this->assertArrayHasKey($key, $lines);
        }
        $this->assertFileDoesNotExist(base_path('lang/ur/payg_notices.php'), 'no Urdu text is invented');

        $english = NoticeCopy::subject(TrialNoticeDetector::D4, $facts);
        app()->setLocale('ur');   // the application locale does not change the notice: there is no locale selector yet

        $this->assertSame($english, NoticeCopy::subject(TrialNoticeDetector::D4, $facts));
        $this->assertSame('Your OrderPilot free trial ends on 15 Dec 2026, 9:00 am UTC', $english);
    }

    // ---- the funded statement is the minimum admission check only, as of preparation time -----------------------------------------------------------

    public function test_passing_the_minimum_check_does_not_mean_a_higher_order_fee_can_be_covered(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $this->member($business, 'owner');
        $this->fund($business, 100);                     // PKR 1.00: above the smallest possible fee (the admission floor) ...
        Carbon::setTestNow($this->ends->subHours(40));

        app(PaygNotificationProcessor::class)->run();

        $facts = Event::query()->sole()->publicFacts();
        $this->assertSame([100, false], [$facts['available_minor'], $facts['needs_top_up']]);
        $this->assertGreaterThanOrEqual($facts['admission_floor_minor'], $facts['available_minor']);
        $highOrderFee = intdiv(100_000 * 500, 10_000);    // ... but a PKR 1,000 order at the 5% platform rate costs PKR 50
        $this->assertGreaterThan($facts['available_minor'], $highOrderFee, 'the wallet cannot cover this order even though the notice says the check passed');
        $message = NoticeCopy::body(TrialNoticeDetector::D2, $facts, 'K');
        $this->assertStringContainsString('minimum funds check', $message);
        $this->assertStringContainsString('checked separately for sufficient funds', $message);
        $this->assertStringContainsString('does not guarantee that every order can be afforded', $message);
    }

    public function test_zero_fee_pricing_with_a_zero_balance_passes_the_minimum_check_with_the_same_careful_wording(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant(template: false);
        $this->member($business, 'owner');
        app(CommercialPricingVersionService::class)->create($business->id, [
            'rate_basis_points' => 0, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null, 'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
            'effective_from' => $this->ends->subDays(14), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
        ]);
        Carbon::setTestNow($this->ends->subHours(40));

        app(PaygNotificationProcessor::class)->run();

        $facts = Event::query()->sole()->publicFacts();
        $this->assertSame([0, 0, false], [$facts['available_minor'], $facts['admission_floor_minor'], $facts['needs_top_up']]);
        $message = NoticeCopy::body(TrialNoticeDetector::D2, $facts, 'K');
        $this->assertStringContainsString('passed the minimum funds check', $message);
        $this->assertStringContainsString('does not guarantee that every order can be afforded', $message);
        $this->assertStringNotContainsString('Add funds', $message);
    }

    public function test_the_wallet_facts_are_a_historical_snapshot_that_later_funding_never_rewrites(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');
        Carbon::setTestNow($this->ends->subHours(40));
        app(PaygNotificationProcessor::class)->run();
        $api = fn () => $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data.0');
        $before = $api();
        $this->assertSame('unfunded', $before['wallet_state']);

        $this->fund($business, 5_000_000);                  // the wallet is funded AFTER the notice was prepared
        app(PaygNotificationProcessor::class)->run();

        $after = $api();
        $this->assertSame(1, Event::query()->count());
        $this->assertSame([$before['wallet_state'], $before['message'], $before['facts']], [$after['wallet_state'], $after['message'], $after['facts']], 'the recorded snapshot is not recomputed');
        $this->assertStringContainsString('When this notice was prepared', $after['message']);
    }

    // ---- D5: timing; funded owners are still reminded ---------------------------------------------------------------------------------------

    public function test_a_funded_owner_still_gets_the_reminder_with_funded_wording(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $owner = $this->member($business, 'owner');
        $this->fund($business, 5_000_000);
        Carbon::setTestNow($this->ends->subHours(40));
        Mail::fake();

        app(PaygNotificationProcessor::class)->run();

        $event = Event::query()->sole();
        $this->assertSame([TrialNoticeDetector::D2, false], [$event->kind, $event->publicFacts()['needs_top_up']], 'funded: still an event, marked funded');
        $email = Delivery::query()->where('channel', 'email')->where('recipient_user_id', $owner->id)->sole();
        $this->assertSame(Delivery::SENT, $email->status, 'the funded owner is emailed too (Mail is faked)');
        Mail::assertSent(PaygNoticeMail::class, 1);
    }

    public function test_the_unfunded_boundary_instants_use_exact_utc_triggers(): void
    {
        $this->assertSame('payg_trial_d4', TrialNoticeDetector::kindAt($this->ends, $this->ends->subHours(96)));
        $this->assertNull(TrialNoticeDetector::kindAt($this->ends, $this->ends->subHours(96)->subSecond()));
        $this->assertSame('payg_trial_d2', TrialNoticeDetector::kindAt($this->ends, $this->ends->subHours(48)));
        $this->assertSame('payg_trial_d4', TrialNoticeDetector::kindAt($this->ends, $this->ends->subHours(48)->subSecond()));
        $this->assertSame('payg_trial_ended', TrialNoticeDetector::kindAt($this->ends, $this->ends));
        $this->assertSame('payg_trial_ended', TrialNoticeDetector::kindAt($this->ends, $this->ends->addHours(72)->subSecond()));
        $this->assertNull(TrialNoticeDetector::kindAt($this->ends, $this->ends->addHours(72)));
        $this->assertSame([96, 48, 72], [config('commercial_notifications.trial.d4_hours'), config('commercial_notifications.trial.d2_hours'), config('commercial_notifications.trial.ended_relevant_hours')]);
    }

    // ---- D3: recipients -------------------------------------------------------------------------------------------------------------------

    public function test_every_active_verified_owner_is_emailed_unverified_and_managers_are_not_and_managers_read_in_app(): void
    {
        config(['commercial_notifications.mode' => 'on', 'commercial_notifications.email_enabled' => true]);
        $business = $this->restaurant();
        $a = $this->member($business, 'owner');
        $b = $this->member($business, 'owner');
        $unverified = $this->member($business, 'owner', verified: false);
        $manager = $this->member($business, 'manager');
        Carbon::setTestNow($this->ends->subHours(40));
        Mail::fake();

        app(PaygNotificationProcessor::class)->run();

        $emailed = Delivery::query()->where('channel', 'email')->where('status', Delivery::SENT)->pluck('recipient_user_id')->all();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $emailed);
        $this->assertSame('no_verified_email', Delivery::query()->where('recipient_user_id', $unverified->id)->value('suppression_reason'));
        $this->assertNull(Delivery::query()->where('recipient_user_id', $manager->id)->first(), 'managers are not email recipients');
        Mail::assertSent(PaygNoticeMail::class, 2);
        $this->assertCount(1, $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data'), 'managers read it in-app');
    }

    // ---- no real email while disabled; D13 stays closed --------------------------------------------------------------------------------------------

    public function test_no_email_is_ever_sent_while_email_is_disabled_even_with_the_mode_on(): void
    {
        $this->assertSame('off', config('commercial_notifications.mode'));
        $this->assertFalse(config('commercial_notifications.email_enabled'));
        config(['commercial_notifications.mode' => 'on']);
        $business = $this->restaurant();
        $this->member($business, 'owner');
        Carbon::setTestNow($this->ends->subHours(40));
        Mail::fake();

        $stats = app(PaygNotificationProcessor::class)->run();

        $this->assertSame(0, $stats['dispatched']);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame('email_channel_not_enabled', Delivery::query()->where('channel', 'email')->value('suppression_reason'));
    }

    // ---- API payload for the Billing Hub ---------------------------------------------------------------------------------------------------------

    public function test_the_api_returns_the_rendered_notice_for_owners_and_managers_and_nothing_across_tenants(): void
    {
        config(['commercial_notifications.mode' => 'on']);
        $a = $this->restaurant();
        $b = $this->restaurant();
        $ownerA = $this->member($a, 'owner');
        $managerA = $this->member($a, 'manager');
        $operatorA = $this->member($a, 'operator');
        $ownerB = $this->member($b, 'owner');
        Carbon::setTestNow($this->ends->subHours(40));
        app(PaygNotificationProcessor::class)->run();

        foreach ([$ownerA, $managerA] as $user) {
            $row = $this->actingAs($user)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertOk()->json('data.0');
            $this->assertSame(TrialNoticeDetector::D2, $row['kind']);
            $this->assertSame('unfunded', $row['wallet_state']);
            $this->assertSame('Asia/Karachi', $row['timezone']);
            $this->assertStringContainsString('ends on 15 Dec 2026, 2:00 pm PKT', $row['title']);
            $this->assertStringContainsString($a->name, $row['message']);
            $this->assertStringNotContainsString($b->name, $row['message']);
            $this->assertArrayNotHasKey('recipient_snapshot', $row['facts']);
        }
        $this->actingAs($operatorA)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
        $this->actingAs($ownerB)->withHeader('X-Business-Id', $a->id)->getJson('/api/v1/billing/notifications')->assertForbidden();
    }

    // ---- D14: retention (reporting only, non-destructive) ----------------------------------------------------------------------------------------

    public function test_retention_is_400_days_reports_whole_terminal_events_only_and_deletes_nothing(): void
    {
        $this->assertSame(400, config('commercial_notifications.retention_days'));
        $this->assertSame(400, PaygNotificationRetention::days());
        $business = $this->restaurant();
        $now = CarbonImmutable::parse('2027-12-31 00:00:00', 'UTC');
        $old = fn (int $days) => $now->subDays($days);
        $eligible = $this->eventWithDeliveries($business, 'old-terminal', $old(401), [Delivery::SENT, Delivery::FAILED, Delivery::SUPPRESSED]);
        $this->eventWithDeliveries($business, 'old-pending', $old(500), [Delivery::SENT, Delivery::PENDING]);
        $this->eventWithDeliveries($business, 'old-sending', $old(450), [Delivery::SENDING]);
        $this->eventWithDeliveries($business, 'recent', $old(399), [Delivery::SENT]);
        $before = [DB::table('commercial_notification_events')->count(), DB::table('commercial_notification_deliveries')->count()];

        $report = app(PaygNotificationRetention::class)->report($now);
        $this->artisan('commercial:report-payg-notification-retention')->assertSuccessful();

        $this->assertSame([400, 1, 3, 2], [$report['retention_days'], $report['eligible_events'], $report['eligible_deliveries'], $report['blocked_by_active_delivery']]);
        $this->assertSame($before, [DB::table('commercial_notification_events')->count(), DB::table('commercial_notification_deliveries')->count()], 'reporting deletes nothing');
        $this->assertNotNull(Event::query()->find($eligible));
    }

    public function test_no_purge_exists_and_the_retention_report_is_not_scheduled(): void
    {
        $scheduled = collect(Schedule::events())->map(fn ($e) => (string) $e->command)->implode(' ');
        $this->assertStringNotContainsString('retention', $scheduled);
        $this->assertStringNotContainsString('payg-notification', str_replace('process-payg-notifications', '', $scheduled));
        $source = file_get_contents(app_path('Domain/CommercialBilling/Notifications/PaygNotificationRetention.php'));
        $this->assertDoesNotMatchRegularExpression('/->delete\(|->truncate\(|DELETE FROM/i', preg_replace('#/\*.*?\*/#s', '', $source), 'the retention class has no delete');
        $this->assertFileExists(base_path('../docs/billing/B2_NOTIFICATION_RETENTION.md'));
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------------------

    /** @param  list<string>  $statuses */
    private function eventWithDeliveries(Business $business, string $key, CarbonImmutable $createdAt, array $statuses): string
    {
        $id = (string) Str::uuid();
        DB::table('commercial_notification_events')->insert([
            'id' => $id, 'business_id' => $business->id, 'kind' => TrialNoticeDetector::D4, 'dedupe_key' => $key, 'facts' => json_encode(['trial_ends_at' => $this->ends->toIso8601String()]),
            'generation_mode' => 'on', 'occurred_at' => $createdAt, 'created_at' => $createdAt,
        ]);
        foreach ($statuses as $i => $status) {
            DB::table('commercial_notification_deliveries')->insert([
                'id' => (string) Str::uuid(), 'event_id' => $id, 'channel' => 'email', 'recipient_key' => 'user:'.$i, 'status' => $status, 'attempts' => 0, 'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
        }

        return $id;
    }

    private function restaurant(bool $template = true): Business
    {
        $business = Business::create([
            'name' => 'Policy '.uniqid(), 'slug' => 'policy-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
            'is_active' => true, 'approval_status' => 'approved',
        ]);
        $business->forceFill(['trial_started_at' => $this->ends->subDays(14), 'trial_ends_at' => $this->ends])->save();
        if ($template) {
            app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $this->ends->subDays(14), $this->ends);
        } else {
            app(BillingModeService::class)->assignToNewBusiness($business);   // PAYG without a platform price: the test sets its own
        }
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    private function member(Business $business, string $role, bool $verified = true): User
    {
        $user = User::factory()->create(['email_verified_at' => $verified ? now() : null]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    /** Verified wallet funds through the existing top-up credit path (test setup only). */
    private function fund(Business $business, int $amountMinor): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $unique = uniqid();
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$unique,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($unique), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$unique,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$unique.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $admin->id,
        ]);
        app(WalletService::class)->creditVerifiedTopUp($business->id, $topUp);
    }
}

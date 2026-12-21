<?php

namespace Tests\Feature\MonthlyPhase6\Acceptance;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeDeliveryService;
use App\Domain\CommercialBilling\Subscriptions\Notifications\SubscriptionNoticeLocale;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Mail\SubscriptionNoticeMail;
use App\Models\BusinessMember;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * Phase 6 acceptance (spec sections on lifecycle, access, notices and payment instructions), driven through the real services, the real
 * HTTP money endpoints and the real notification pipeline with every delivery switch ON and the mailer faked:
 * initial invoice -> payment -> verification -> activation -> renewal invoice -> due reminder -> grace -> expiry -> reactivation.
 * Every step must produce exactly the right notice, once, in the restaurant's language, and never change money or coverage.
 */
class MonthlyLifecycleAcceptanceTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use LifecycleFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.notices_mode' => 'on',
            'commercial_billing.notices.email_enabled' => true, 'commercial_billing.notices.approved_copy' => ['*'],
            'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local',
        ]);
        $this->setGrace(72);
        Storage::fake('local');
        Mail::fake();
        $this->configureWalletReceivingAccounts();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid());
    }

    private function pay(User $owner, $business, SubscriptionInvoice $invoice): string
    {
        $body = [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => (string) \App\Models\CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'),
            'reference' => 'TRX-'.random_int(100000, 999999), 'accepted_plan_version_id' => (string) $invoice->plan_version_id,
            'accepted_amount_minor' => (int) $invoice->amount_minor, 'proof' => $this->png(),
        ];

        return $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id, 'Idempotency-Key' => 'k-'.uniqid()])
            ->post('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', $body, ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /** @return list<string> the kinds of the notices sent so far, in order, to the customer or the platform */
    private function sentKinds(): array
    {
        return Mail::sent(SubscriptionNoticeMail::class)->map(fn (SubscriptionNoticeMail $m) => $m->prepared['subject'])->values()->all();
    }

    private function sweep(): array
    {
        return app(SubscriptionNoticeDeliveryService::class)->run(CarbonImmutable::now());
    }

    private function subjectOf(string $kind, string $locale = 'en'): string
    {
        return \App\Domain\CommercialBilling\Subscriptions\Notifications\NoticeCopyRegistry::entry($kind, $locale)['subject'];
    }

    public function test_the_whole_monthly_lifecycle_notifies_exactly_once_per_event_and_never_touches_money(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $subscription = app(SubscriptionService::class)->start($business, $this->publishedVersion(['ai_bot', 'order_placement', 'web_ordering'], [], 500000), $t0);
        $invoices = app(SubscriptionInvoiceService::class);

        // 1. Initial invoice: the owner is told, and the e-mail carries the receiving accounts the invoice was issued with.
        $invoice = $invoices->issueDue($subscription->id, $t0);
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($owner->email) && $m->prepared['subject'] === $this->subjectOf(E::INVOICE_ISSUED)
            && is_array($m->accounts) && $m->accounts !== [] && str_contains($m->render(), (string) $m->accounts[0]['label']));
        $this->assertSame(0, array_sum($this->sweep()), 'nothing is sent twice');

        // 2. Payment submitted: SuperAdmin is told to review; the owner is not.
        $payment = $this->pay($owner, $business, $invoice);
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($admin->email) && $m->prepared['subject'] === $this->subjectOf(E::PAYMENT_SUBMITTED));

        // 3. Verification activates coverage and tells the owner.
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$payment.'/verify', ['received_amount_minor' => 500000])->assertOk();
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->hasTo($owner->email) && $m->prepared['subject'] === $this->subjectOf(E::PAYMENT_VERIFIED));
        $money = [DB::table('subscription_invoices')->count(), DB::table('subscription_payments')->count(), DB::table('subscription_periods')->count()];

        // 4. Renewal invoice inside the lead window, then its due reminder.
        $leadStart = CarbonImmutable::parse('2026-03-29 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($leadStart);
        $renewal = $invoices->issueDue($subscription->id, $leadStart);
        $this->assertNotNull($renewal);
        $this->assertSame(1, $this->sweep()['sent']);
        CarbonImmutable::setTestNow(CarbonImmutable::parse($renewal->due_at)->subDays(2));
        Artisan::call('subscriptions:notify-due');
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->prepared['subject'] === $this->subjectOf(E::INVOICE_DUE_REMINDER) && is_array($m->accounts));

        // 5. Not renewed: the period ends -> grace -> expiry, each announced once.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-05 10:00:00', 'UTC'));
        Artisan::call('subscriptions:reconcile');
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->prepared['subject'] === $this->subjectOf(E::GRACE_STARTED));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-08 10:00:00', 'UTC'));
        Artisan::call('subscriptions:reconcile');
        $this->assertSame(1, $this->sweep()['sent']);
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->prepared['subject'] === $this->subjectOf(E::EXPIRED));

        // 6. Late payment of the open renewal reactivates the subscription and says so.
        $latePayment = $this->pay($owner, $business, $renewal->fresh());
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$latePayment.'/verify', ['received_amount_minor' => 500000])->assertOk();
        Artisan::call('subscriptions:reconcile');
        $this->sweep();
        $subjects = $this->sentKinds();
        $this->assertContains($this->subjectOf(E::REACTIVATED), $subjects);
        $this->assertContains($this->subjectOf(E::PAYMENT_VERIFIED), $subjects);

        // 7. The whole story: exactly these notices, each once per event (two invoices, two verifications; the second review request was already verified when swept, so it is correctly not sent), and the notices
        // themselves never created or changed a financial row (2 invoices, 2 payments, 2 periods all come from the steps above).
        $this->assertEquals([
            $this->subjectOf(E::INVOICE_ISSUED) => 2, $this->subjectOf(E::PAYMENT_SUBMITTED) => 1, $this->subjectOf(E::PAYMENT_VERIFIED) => 2,
            $this->subjectOf(E::INVOICE_DUE_REMINDER) => 1, $this->subjectOf(E::GRACE_STARTED) => 1, $this->subjectOf(E::EXPIRED) => 1, $this->subjectOf(E::REACTIVATED) => 1,
        ], array_count_values($subjects));
        $this->assertSame([2, 2, 2], [DB::table('subscription_invoices')->count(), DB::table('subscription_payments')->count(), DB::table('subscription_periods')->count()]);
        $this->assertSame(0, DB::table('commercial_notification_deliveries')->whereIn('status', ['pending', 'sending'])->count(), 'nothing is left waiting');
        foreach (Mail::sent(SubscriptionNoticeMail::class) as $mail) {
            $this->assertDoesNotMatchRegularExpression('/\b(tax|gst|fbr|ntn|vat)\b/i', $mail->prepared['subject'].' '.$mail->prepared['body']);
        }
    }

    public function test_a_first_activation_is_never_announced_as_a_reactivation(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $subscription = app(SubscriptionService::class)->start($business, $this->publishedVersion(['ai_bot'], [], 500000), $t0);
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $t0);
        $payment = $this->pay($owner, $business, $invoice);
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$payment.'/verify', ['received_amount_minor' => 500000])->assertOk();
        $this->sweep();

        $this->assertSame(0, DB::table('commercial_notification_events')->whereIn('kind', [E::GRACE_STARTED, E::REACTIVATED])->count(), 'a first payment is not a reactivation, a start is not a grace');
        $subjects = $this->sentKinds();
        $this->assertNotContains($this->subjectOf(E::REACTIVATED), $subjects);
        $this->assertContains($this->subjectOf(E::PAYMENT_VERIFIED), $subjects);
    }

    public function test_the_same_lifecycle_in_urdu_and_with_the_switches_off_sends_nothing_unexpected(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        SubscriptionNoticeLocale::set($business, 'ur');
        $subscription = app(SubscriptionService::class)->start($business, $this->publishedVersion(['ai_bot'], [], 500000), $t0);

        app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $t0);
        $this->sweep();
        Mail::assertSent(SubscriptionNoticeMail::class, fn (SubscriptionNoticeMail $m) => $m->prepared['locale'] === 'ur' && $m->prepared['subject'] === $this->subjectOf(E::INVOICE_ISSUED, 'ur'));

        // the e-mail switch off: the next notice is recorded for observation only and nothing more is sent
        config(['commercial_billing.notices.email_enabled' => false]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-05 10:00:00', 'UTC'));
        Artisan::call('subscriptions:reconcile');
        $this->assertSame(0, array_sum($this->sweep()));
        Mail::assertSent(SubscriptionNoticeMail::class, 1);
        $this->assertSame(0, DB::table('commercial_notification_events')->where('kind', E::GRACE_STARTED)->where('generation_mode', 'on')->count());
    }
}

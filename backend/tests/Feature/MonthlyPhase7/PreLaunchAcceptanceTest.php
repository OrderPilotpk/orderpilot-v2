<?php

namespace Tests\Feature\MonthlyPhase7;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\BusinessMember;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;
use Tests\Support\ConfiguresWalletReceivingAccounts;
use Tests\TestCase;

/**
 * Pre-launch acceptance with a simulated clock (no waiting a month): a scheduled DOWNGRADE changes nothing until the renewal boundary, the
 * renewal is invoiced at the NEW price, and once its payment is verified the lost modules are refused everywhere (resolver and API) while the
 * kept ones stay open. An UPGRADE scheduled the same way opens its modules only at the boundary.
 */
class PreLaunchAcceptanceTest extends TestCase
{
    use ConfiguresWalletReceivingAccounts;
    use LifecycleFixtures;
    use RefreshDatabase;

    private const PREMIUM = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'analytics', 'public_storefront', 'web_ordering'];
    private const WHATSAPP = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true, 'commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        Storage::fake('local');
        $this->configureWalletReceivingAccounts();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function allows($business, string $feature): bool
    {
        return app(EntitlementResolver::class)->allows($business->fresh(), $feature);
    }

    /** Issues the next invoice at $now, has the owner pay it and a DIFFERENT SuperAdmin verify it. Returns the invoice. */
    private function payAndVerify($subscription, $business, User $owner, User $admin, CarbonImmutable $now, bool $changedTerms = false)
    {
        CarbonImmutable::setTestNow($now);
        $invoice = app(SubscriptionInvoiceService::class)->issueDue($subscription->id, $now);
        $this->assertNotNull($invoice, 'an invoice is due at '.$now->toDateTimeString());
        $body = fn (array $more = []) => [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => (string) \App\Models\CommercialReceivingAccount::query()->where('method', 'bank_transfer')->value('id'),
            'reference' => 'TRX-'.random_int(100000, 999999), 'accepted_plan_version_id' => (string) $invoice->plan_version_id,
            'accepted_amount_minor' => (int) $invoice->amount_minor, 'proof' => UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid()),
        ] + $more;
        $post = fn (array $more = []) => $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id, 'Idempotency-Key' => 'pre-'.uniqid()])
            ->post('/api/v1/billing/subscription/invoices/'.$invoice->id.'/payments', $body($more), ['Accept' => 'application/json']);
        if ($changedTerms) {
            // A renewal at a different price is never paid silently: the owner must explicitly accept the new terms first.
            $post()->assertStatus(409)->assertJsonPath('error.code', 'SUBSCRIPTION_TERMS_CHANGED');
            $post(['terms_acknowledged' => false])->assertStatus(409);
            $this->assertSame(0, \App\Models\SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->count());
            $paymentId = $post(['terms_acknowledged' => true])->assertCreated()->json('data.id');
        } else {
            $paymentId = $post()->assertCreated()->json('data.id');
        }
        $this->actingAs($admin)->postJson('/api/v1/superadmin/subscription-billing/payments/'.$paymentId.'/verify', ['received_amount_minor' => (int) $invoice->amount_minor])->assertOk();

        return $invoice;
    }

    public function test_a_scheduled_downgrade_takes_effect_only_at_the_renewal_boundary_and_revokes_the_lost_modules_everywhere(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $premium = $this->publishedVersion(self::PREMIUM, [], 1200000, 'Premium');
        $whatsapp = $this->publishedVersion(self::WHATSAPP, [], 500000, 'WhatsApp only');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $subscription = app(SubscriptionService::class)->start($business, $premium, $t0);

        $this->payAndVerify($subscription, $business, $owner, $admin, $t0);              // first month, Premium
        $this->assertTrue($this->allows($business, 'analytics'));
        $this->assertTrue($this->allows($business, 'web_ordering'));

        // The downgrade is scheduled (30 days notice) for the renewal boundary, 2026-04-05.
        app(SubscriptionService::class)->schedulePlanChange($subscription->id, $whatsapp->id, $t0->addDays(31), 'owner asked to downgrade', (string) $admin->id, null, null, $t0->addDay());

        // Right up to the boundary nothing changes: every Premium module is still open, and the owner is still on the Premium version.
        CarbonImmutable::setTestNow($t0->addDays(20));
        $this->assertTrue($this->allows($business, 'analytics'), 'a scheduled downgrade never removes anything early');
        $this->assertTrue($this->allows($business, 'public_storefront'));

        // The renewal invoice is raised at the NEW version and price (the downgrade is what the owner consented to).
        $leadStart = CarbonImmutable::parse('2026-03-29 09:00:00', 'UTC');
        $renewal = $this->payAndVerify($subscription, $business, $owner, $admin, $leadStart, true);
        $this->assertSame('renewal', $renewal->kind);
        $this->assertSame($whatsapp->id, $renewal->plan_version_id);
        $this->assertSame(500000, (int) $renewal->amount_minor);
        $second = SubscriptionPeriod::query()->orderBy('starts_at')->get()->last();
        $this->assertSame('2026-04-05 09:00:00', $second->starts_at->utc()->toDateTimeString());

        // Still inside the paid Premium month (before 4 April 09:00 UTC + boundary): Premium modules remain open.
        CarbonImmutable::setTestNow($second->starts_at->subHour());
        $this->assertTrue($this->allows($business, 'analytics'), 'the month already paid for keeps its modules to the last second');
        $this->assertTrue($this->allows($business, 'web_ordering'));

        // From the boundary on, the WhatsApp-only plan applies: the lost modules are refused, the kept ones stay.
        CarbonImmutable::setTestNow($second->starts_at->addMinute());
        foreach (['analytics', 'public_storefront', 'web_ordering'] as $lost) {
            $this->assertFalse($this->allows($business, $lost), "$lost is revoked after the downgrade");
        }
        foreach (['ai_bot', 'order_placement', 'meta_cloud_api'] as $kept) {
            $this->assertTrue($this->allows($business, $kept), "$kept survives the downgrade");
        }

        // And at the API, not only in the resolver: a direct call to a lost module is refused with the entitlement error.
        $r = $this->actingAs($owner)->withHeaders(['X-Business-Id' => $business->id])->getJson('/api/v1/analytics/overview');
        $this->assertContains($r->status(), [402, 403], 'analytics is refused at the API after the downgrade');
    }

    public function test_a_scheduled_upgrade_opens_its_modules_only_at_the_boundary(): void
    {
        $t0 = CarbonImmutable::parse('2026-03-05 09:00:00', 'UTC');
        CarbonImmutable::setTestNow($t0);
        $whatsapp = $this->publishedVersion(self::WHATSAPP, [], 500000, 'WhatsApp only');
        $premium = $this->publishedVersion(self::PREMIUM, [], 1200000, 'Premium');
        $business = $this->monthlyBusiness(null, null, 'UTC');
        $owner = User::factory()->create(['email_verified_at' => now()]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true, 'email_verified_at' => now()]);
        $subscription = app(SubscriptionService::class)->start($business, $whatsapp, $t0);

        $this->payAndVerify($subscription, $business, $owner, $admin, $t0);
        $this->assertFalse($this->allows($business, 'analytics'));
        $this->assertFalse($this->allows($business, 'public_storefront'));

        app(SubscriptionService::class)->schedulePlanChange($subscription->id, $premium->id, $t0->addDays(31), 'owner asked to upgrade', (string) $admin->id, null, null, $t0->addDay());
        CarbonImmutable::setTestNow($t0->addDays(25));
        $this->assertFalse($this->allows($business, 'analytics'), 'a scheduled upgrade opens nothing early and charges nothing');

        $renewal = $this->payAndVerify($subscription, $business, $owner, $admin, CarbonImmutable::parse('2026-03-29 09:00:00', 'UTC'), true);
        $this->assertSame(1200000, (int) $renewal->amount_minor, 'the renewal is invoiced at the upgraded price');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-04-05 09:01:00', 'UTC'));
        $this->assertTrue($this->allows($business, 'analytics'));
        $this->assertTrue($this->allows($business, 'public_storefront'));
        $this->assertTrue($this->allows($business, 'web_ordering'));
    }
}

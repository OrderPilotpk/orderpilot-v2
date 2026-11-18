<?php

namespace Tests\Feature\Phase2;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConfiguresCommercialPricingTemplate;
use Tests\TestCase;

/**
 * Phase 2 review fix (T03): neither way a restaurant becomes approved — a SuperAdmin approving a registration, or a SuperAdmin
 * creating a restaurant with "activate immediately" — can leave an ACTIVE, APPROVED restaurant without the pricing it needs.
 * Both go through BusinessApprovalService, so they share the trial, pricing and subscription rules, the refusals, the
 * rollback and the single approval instant.
 */
class ApprovalPricingInvariantTest extends TestCase
{
    use ConfiguresCommercialPricingTemplate;
    use RefreshDatabase;

    private User $superAdmin;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->superAdmin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: bool, 2: bool}> */
    public static function paths(): array
    {
        $cases = [];
        foreach (['registration', 'direct'] as $path) {
            foreach ([true, false] as $payg) {
                foreach ([true, false] as $template) {
                    $cases["{$path}, PAYG ".($payg ? 'on' : 'off').', template '.($template ? 'configured' : 'missing')] = [$path, $payg, $template];
                }
            }
        }

        return $cases;
    }

    /** The approvals that can succeed: both paths, PAYG onboarding on (a new restaurant is never approved onto weekly billing). @return array<string, array{0: string, 1: bool}> */
    public static function pricedPaths(): array
    {
        $cases = [];
        foreach (['registration', 'direct'] as $path) {
            foreach ([true] as $payg) {
                $cases["{$path}, PAYG ".($payg ? 'on' : 'off')] = [$path, $payg];
            }
        }

        return $cases;
    }

    /**
     * Approves through $path. Returns [response, business id or null, email] — a direct creation that is refused leaves no id.
     *
     * @return array{0: TestResponse, 1: ?string, 2: string}
     */
    private function approveVia(string $path): array
    {
        $n = ++$this->seq.uniqid();
        $email = "owner{$n}@example.com";
        if ($path === 'direct') {
            $response = $this->actingAs($this->superAdmin)->postJson('/api/v1/superadmin/businesses', [
                'name' => 'Direct Owner', 'email' => $email, 'password' => 'Password123!', 'business_name' => 'Direct '.$n,
                'business_type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'activate_immediately' => true, 'plan_id' => 'business',
            ]);

            return [$response, $response->json('data.id'), $email];
        }

        $this->postJson('/api/v1/auth/signup', [
            'name' => 'Owner '.$n, 'email' => $email, 'password' => 'Password123!', 'business_name' => 'Registered '.$n,
            'business_type' => 'restaurant', 'address' => 'Plot 22, Saddar, Hyderabad', 'phone' => '+9230011'.random_int(10000, 99999),
        ])->assertStatus(201);
        $id = (string) Business::where('name', 'Registered '.$n)->value('id');

        return [$this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$id}/approve"), $id, $email];
    }

    private function assertNoActiveApprovedBusinessWithoutPricing(): void
    {
        $unpriced = Business::query()->where('approval_status', 'approved')->where('is_active', true)
            ->whereNotIn('id', BusinessBillingPricingVersion::withoutGlobalScopes()->select('business_id'))->pluck('name')->all();

        $this->assertSame([], $unpriced, 'an active approved restaurant has no pricing');
    }

    #[DataProvider('paths')]
    public function test_an_approval_never_leaves_an_active_approved_restaurant_without_pricing(string $path, bool $payg, bool $template): void
    {
        config(['commercial_billing.prepaid_enabled' => $payg]);
        if ($template) {
            $this->configureWeeklyPricingTemplate();
        }

        [$response, $id, $email] = $this->approveVia($path);

        if ($payg) {
            $response->assertStatus($path === 'direct' ? 201 : 200);
            $business = Business::findOrFail($id);
            $this->assertSame(['approved', true], [$business->approval_status, (bool) $business->is_active]);
            $this->assertSame($payg, app(BillingModeService::class)->isPrepaid($id));
            $this->assertSame(2, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->count(), 'a 0% trial version and a paid version');
            $this->assertSame(1, Subscription::where('business_id', $id)->where('status', 'trialing')->where('amount', 0)->count());
        } else {
            // PAYG onboarding off: refused whole, whatever the weekly template says. Never a weekly-billed restaurant.
            $response->assertStatus(409)->assertJsonPath('error.code', 'PAYG_ONBOARDING_UNAVAILABLE');
            if ($path === 'direct') {
                $this->assertNull($id);
                $this->assertSame(0, User::where('email', $email)->count(), 'the owner account is rolled back too');
                $this->assertSame(0, Business::withoutGlobalScopes()->count());
            } else {
                $business = Business::findOrFail($id);
                $this->assertSame(['pending', false, null, null], [$business->approval_status, (bool) $business->is_active, $business->trial_started_at, $business->trial_ends_at]);
                $this->assertFalse(Subscription::where('business_id', $id)->exists());
            }
        }

        $this->assertNoActiveApprovedBusinessWithoutPricing();
    }

    /** A failure while writing the pricing rolls everything back on both paths. */
    #[DataProvider('pricedPaths')]
    public function test_a_pricing_failure_rolls_the_whole_approval_back(string $path, bool $payg): void
    {
        config(['commercial_billing.prepaid_enabled' => $payg]);
        $this->configureWeeklyPricingTemplate();
        BusinessBillingPricingVersion::creating(function (): void {
            throw new \RuntimeException('pricing store unavailable');
        });

        [$response, $id, $email] = $this->approveVia($path);

        $response->assertStatus(409)->assertJsonPath('error.code', 'COMMERCIAL_PRICING_NOT_PROVISIONED');
        if ($path === 'direct') {
            $this->assertNull($id);
            $this->assertSame(0, User::where('email', $email)->count());
            foreach (['businesses', 'business_members', 'business_hours', 'subscriptions', 'business_billing_modes', 'business_billing_pricing_versions'] as $table) {
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
        } else {
            $business = Business::findOrFail($id);
            $this->assertSame(['pending', false, null, null], [$business->approval_status, (bool) $business->is_active, $business->trial_started_at, $business->trial_ends_at]);
            $this->assertSame(0, BusinessBillingMode::query()->where('business_id', $id)->count());
            $this->assertFalse(Subscription::where('business_id', $id)->exists());
        }
        $this->assertNoActiveApprovedBusinessWithoutPricing();
    }

    /** Both paths: PAYG gets exactly 14 days whatever the platform setting says. */
    #[DataProvider('pricedPaths')]
    public function test_the_trial_length_is_always_fourteen_days_whatever_the_platform_setting_says(string $path, bool $payg): void
    {
        config(['commercial_billing.prepaid_enabled' => $payg]);
        $this->configureWeeklyPricingTemplate();
        $this->actingAs($this->superAdmin)->postJson('/api/v1/superadmin/settings', ['defaults' => ['trialDays' => 30]])->assertOk();
        Carbon::setTestNow('2026-11-20 10:00:00');

        [$response, $id] = $this->approveVia($path);

        $response->assertSuccessful();
        $this->assertSame($payg ? '2026-12-04 10:00:00' : '2026-12-20 10:00:00', Business::findOrFail($id)->trial_ends_at->format('Y-m-d H:i:s'));
    }

    /**
     * Review item 4: one approval instant across the business trial dates, the pricing boundaries, the billing mode and the
     * compatibility subscription — on both paths. The clock has a fraction of a second; everything stores the same second.
     */
    #[DataProvider('pricedPaths')]
    public function test_one_approval_instant_is_recorded_everywhere(string $path, bool $payg): void
    {
        config(['commercial_billing.prepaid_enabled' => $payg]);
        $this->configureWeeklyPricingTemplate();
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:15:30.678901'));

        [$response, $id] = $this->approveVia($path);

        $response->assertSuccessful();
        $start = '2026-11-20 10:15:30';
        $end = '2026-12-04 10:15:30';
        $business = Business::findOrFail($id);
        $this->assertSame([$start, $end], [$business->trial_started_at->format('Y-m-d H:i:s'), $business->trial_ends_at->format('Y-m-d H:i:s')]);
        if ($path === 'registration') {
            $response->assertJsonPath('data.trial_started_at', '2026-11-20T10:15:30+00:00')->assertJsonPath('data.trial_ends_at', '2026-12-04T10:15:30+00:00');
        }

        [$trial, $paid] = BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $id)->orderBy('version')->get()->all();
        $this->assertSame([0, $start, $end], [(int) $trial->rate_basis_points, $trial->effective_from->format('Y-m-d H:i:s'), $trial->effective_until?->format('Y-m-d H:i:s')]);
        $this->assertSame([$end, null], [$paid->effective_from->format('Y-m-d H:i:s'), $paid->effective_until]);
        if ($payg) {
            $this->assertSame(PaygPricingResolver::SOURCE_TRIAL, $trial->pricing_source);
            $this->assertSame($start, Carbon::parse(BusinessBillingMode::query()->where('business_id', $id)->value('effective_from'))->format('Y-m-d H:i:s'));
        }

        $sub = Subscription::where('business_id', $id)->sole();
        $this->assertSame([$start, $end, $end], [$sub->starts_at->format('Y-m-d H:i:s'), $sub->trial_ends_at->format('Y-m-d H:i:s'), $sub->current_period_ends_at->format('Y-m-d H:i:s')]);
    }

    /**
     * Review item 3: trial-date immutability is enforced by an Eloquent `updating` event (Business::booted). It holds for every
     * write that goes through the Business model — today every write to `businesses` in app/ does (Phase 2 report §9). It does
     * NOT see writes that skip model events: query-builder/raw SQL updates of the table, saveQuietly()/updateQuietly(),
     * withoutEvents(). This test fails if application code introduces such a write, so the guard cannot be bypassed unnoticed.
     */
    public function test_no_application_code_writes_a_business_without_model_events(): void
    {
        $bypass = <<<'REGEX'
            /DB::table\(['"]businesses['"]\)[^;]*->(?:update|upsert|insert\w*)\(|Business::(?:withoutEvents|query\(\)[^;]*->update\(|where\w*\([^;]*->update\(|withoutGlobalScopes\(\)[^;]*->update\(|withTrashed\(\)[^;]*->update\()|\$business->(?:saveQuietly|updateQuietly)\(/
            REGEX;
        $offenders = collect(File::allFiles(app_path()))
            ->filter(fn ($file) => preg_match($bypass, $file->getContents()) === 1)
            ->map(fn ($file) => $file->getRelativePathname())->values()->all();

        $this->assertSame([], $offenders);
        // The pattern itself is checked, so an empty result means "none found", not "the pattern matches nothing".
        $this->assertSame(1, preg_match($bypass, <<<'PHP'
            DB::table('businesses')->where('id', $id)->update(['trial_ends_at' => $x]);
            PHP));
        $this->assertSame(1, preg_match($bypass, 'Business::query()->whereKey($id)->update([\'trial_ends_at\' => $x]);'));
        $this->assertSame(1, preg_match($bypass, '$business->saveQuietly();'));
    }

    /** Review item 5 (kept decision): an approved business is never rejected; suspension is the supported action. */
    public function test_an_approved_business_cannot_be_rejected_and_stays_approved(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        [, $id] = $this->approveVia('direct');

        $this->actingAs($this->superAdmin)->postJson("/api/v1/superadmin/businesses/{$id}/reject")
            ->assertStatus(409)->assertJsonPath('error.code', 'BUSINESS_NOT_PENDING');

        $business = Business::findOrFail($id);
        $this->assertSame(['approved', true], [$business->approval_status, (bool) $business->is_active]);
    }
}

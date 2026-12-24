<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessMember;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds disposable monthly-subscription restaurants (owner + manager, plan version with an AI daily limit, subscription,
 * invoices, payments) on a throwaway development database so the owner Billing screen can be driven against the real backend.
 * It refuses to run unless APP_ENV is exactly `local` or `testing`. It uses the real services (SubscriptionService::start,
 * SubscriptionInvoiceService::issueDue, SubscriptionPaymentService::submit/verify/reject); only the clock is moved (Carbon test now)
 * so a restaurant can be in the active, grace or expired state. It creates new rows only and never touches existing restaurants.
 */
class DevSeedMonthlySubscriptionCommand extends Command
{
    protected $signature = 'dev:seed-monthly-subscription {--password=} {--tag=e2e}';

    protected $description = 'LOCAL ONLY: seed monthly-subscription restaurants (active, grace, expired) for browser end-to-end runs (refused outside APP_ENV=local|testing)';

    public function handle(): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: 'E2e-local-'.bin2hex(random_bytes(6)));
        $tag = Str::slug((string) $this->option('tag')) ?: 'e2e';
        $this->ensureReceivingAccount();
        $admin = User::query()->where('is_superadmin', true)->first() ?? $this->makeUser('Local E2E Verifier', "verifier-{$tag}@example.test", $password, true);
        $version = $this->planVersion($tag);

        $this->line('PASSWORD='.$password);
        foreach ([
            // scenario => [months back the subscription started, extra days back, rejected attempt first, ai usage today]
            'active' => [0, 25, true, 37],
            'grace' => [1, 1, false, 5],
            'expired' => [3, 0, false, 0],
            // Phase 4 UI consistency: a restaurant whose subscription an operator cancelled (after one paid period).
            'cancelled' => [0, 10, false, 0],
        ] as $scenario => [$months, $days, $rejectFirst, $aiUsed]) {
            $business = $this->seedScenario($scenario, $tag, $password, $version, $admin, $months, $days, $rejectFirst, $aiUsed);
            if ($scenario === 'cancelled') {
                $current = BusinessSubscription::query()->where('business_id', $business->id)->firstOrFail();
                app(SubscriptionService::class)->cancelImmediately((string) $current->id, 'Seeded cancelled restaurant for the shell journey.', (string) $admin->id);
            }
        }
        $this->seedTrial($tag, $password, $version);
        $this->seedPayg($tag, $password);
        Carbon::setTestNow();

        return self::SUCCESS;
    }

    private function seedScenario(string $scenario, string $tag, string $password, SubscriptionPlanVersion $version, User $admin, int $months, int $days, bool $rejectFirst, int $aiUsed): Business
    {
        $now = CarbonImmutable::now('UTC');
        $startedAt = $now->subMonthsNoOverflow($months)->subDays($days);

        $business = Business::create([
            'name' => 'E2E '.ucfirst($scenario).' Kitchen', 'slug' => "e2e-{$tag}-{$scenario}-".Str::lower(Str::random(5)), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_MONTHLY, 'effective_from' => $now->subYears(2), 'source' => 'dev_seed']);
        $owner = $this->makeUser("Owner {$scenario}", "owner-{$scenario}-{$tag}@example.test", $password);
        $manager = $this->makeUser("Manager {$scenario}", "manager-{$scenario}-{$tag}@example.test", $password);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $subscriptions = app(SubscriptionService::class);
        $invoices = app(SubscriptionInvoiceService::class);
        $payments = app(SubscriptionPaymentService::class);
        $account = (string) CommercialReceivingAccount::query()->where('is_active', true)->value('id');

        // The first invoice and its payment, at the moment the subscription started.
        Carbon::setTestNow($startedAt);
        $subscription = $subscriptions->start($business->fresh(), $version, CarbonImmutable::now());
        $invoice = $invoices->issueDue($subscription->id, CarbonImmutable::now());
        $submit = function (SubscriptionInvoice $inv, string $reference) use ($payments, $business, $owner, $account, $version) {
            [$payment] = $payments->submit((string) $business->id, (string) $inv->id, [
                'amount_minor' => (int) $inv->amount_minor, 'receiving_account_id' => $account, 'reference' => $reference,
                'accepted_plan_version_id' => (string) $version->id, 'accepted_amount_minor' => (int) $inv->amount_minor, 'terms_acknowledged' => false,
                'idempotency_key' => 'seed-'.Str::uuid(),
            ], $this->proofFile(), (string) $owner->id);

            return $payment;
        };
        if ($rejectFirst) {
            $bad = $submit($invoice, 'BADREF-'.Str::upper(Str::random(6)));
            Carbon::setTestNow($startedAt->addHour());
            $payments->reject((string) $bad->id, 'The amount was not received in the account. Please check the transfer.', (string) $admin->id);
        }
        $payment = $submit($invoice, 'TXN-'.Str::upper(Str::random(8)));
        Carbon::setTestNow($startedAt->addHours(2));
        $payments->verify((string) $payment->id, (string) $admin->id, (int) $invoice->amount_minor);

        // Now: the renewal (or reactivation) invoice, if one is due.
        Carbon::setTestNow();
        $invoices->issueDue($subscription->id, CarbonImmutable::now());

        if ($aiUsed > 0) {
            $localDate = CarbonImmutable::now('Asia/Karachi')->toDateString();
            DB::table('ai_daily_usage_counters')->updateOrInsert(['business_id' => $business->id, 'local_date' => $localDate], ['runs' => $aiUsed, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->info("Seeded {$scenario}: owner-{$scenario}-{$tag}@example.test / manager-{$scenario}-{$tag}@example.test (business {$business->id})");

        return $business;
    }

    /** A monthly restaurant inside its free trial: the subscription exists, nothing is paid yet, the trial ends in ten days. */
    private function seedTrial(string $tag, string $password, SubscriptionPlanVersion $version): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = Business::create([
            'name' => 'E2E Trial Kitchen', 'slug' => "e2e-{$tag}-trial-".Str::lower(Str::random(5)), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
            'trial_started_at' => $now->subDays(4), 'trial_ends_at' => $now->addDays(10),
        ]);
        BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_MONTHLY, 'effective_from' => $now->subDays(4), 'source' => 'dev_seed']);
        $owner = $this->makeUser('Owner trial', "owner-trial-{$tag}@example.test", $password);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        app(SubscriptionService::class)->start($business->fresh(), $version, CarbonImmutable::now());
        $this->info("Seeded trial: owner-trial-{$tag}@example.test (business {$business->id})");
    }

    /** A pay-as-you-go restaurant (no subscription), to prove the PAYG shell is unchanged next to the monthly ones. */
    private function seedPayg(string $tag, string $password): void
    {
        $now = CarbonImmutable::now('UTC');
        $business = Business::create([
            'name' => 'E2E Payg Kitchen', 'slug' => "e2e-{$tag}-payg-".Str::lower(Str::random(5)), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
            'trial_started_at' => $now->subDays(40), 'trial_ends_at' => $now->subDays(26),
        ]);
        BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_PAYG, 'effective_from' => $now->subYears(1), 'source' => 'dev_seed']);
        $owner = $this->makeUser('Owner payg', "owner-payg-{$tag}@example.test", $password);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->info("Seeded payg: owner-payg-{$tag}@example.test (business {$business->id})");
    }

    private function makeUser(string $name, string $email, string $password, bool $superadmin = false): User
    {
        $user = User::query()->where('email', $email)->first() ?? new User;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => $password, 'is_superadmin' => $superadmin, 'email_verified_at' => now()])->save();

        return $user;
    }

    private function ensureReceivingAccount(): void
    {
        if (! CommercialReceivingAccount::query()->where('is_active', true)->exists()) {
            CommercialReceivingAccount::query()->create([
                'method' => 'bank_transfer', 'label' => 'OrderPilot bank', 'provider_name' => 'Demo Bank', 'account_title' => 'OrderPilot (Pvt) Ltd', 'account_number' => '0011-2233445566',
                'iban' => 'PK00DEMO0000000000000001', 'instructions' => 'Use the invoice number as the payment note.', 'is_active' => true, 'display_order' => 0,
            ]);
        }
    }

    private function planVersion(string $tag): SubscriptionPlanVersion
    {
        $plan = SubscriptionPlan::create(['slug' => "e2e-{$tag}-".Str::lower(Str::random(5)), 'internal_name' => 'E2E Growth', 'status' => 'published', 'visibility' => 'public', 'ever_published' => true]);

        return SubscriptionPlanVersion::create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => 'Growth', 'price_minor' => 1500000, 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['ai_bot', 'order_placement', 'web_ordering', 'analytics'], 'limits' => ['ai_daily_runs' => 100], 'status' => 'published', 'published_at' => now(),
        ]);
    }

    private function proofFile(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'proof');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid());   // a distinct screenshot per payment (QA-BILL-1)

        return new UploadedFile($path, 'proof.png', 'image/png', null, true);
    }
}

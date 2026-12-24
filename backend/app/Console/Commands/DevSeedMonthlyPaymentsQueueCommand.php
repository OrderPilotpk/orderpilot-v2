<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessMember;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds monthly restaurants for the SuperAdmin subscription-payments screens on a disposable development database. Every record
 * is made by the real services (SubscriptionService::start, SubscriptionInvoiceService::issueDue, SubscriptionPaymentService::submit/verify):
 * nothing is inserted by hand except the plan, the receiving account, the owners and the commercial-model history row, for which no
 * service is exposed before Phase 4. It refuses to run unless APP_ENV is exactly `local` or `testing`.
 *
 * Seeds three restaurants, each with an owner who submitted a bank-transfer payment for the first invoice:
 *   "<tag> Verify Me" (pending), "<tag> Reject Me" (pending), "<tag> Reverse Me" (already verified by a second SuperAdmin, ready to reverse).
 */
class DevSeedMonthlyPaymentsQueueCommand extends Command
{
    protected $signature = 'dev:seed-monthly-payments-queue {--tag=E2E} {--price=450000}';

    protected $description = 'LOCAL ONLY: seed monthly restaurants with pending/verified subscription payments for the SuperAdmin payments queue (refused outside APP_ENV=local|testing)';

    /** A real 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function handle(SubscriptionService $subscriptions, SubscriptionInvoiceService $invoices, SubscriptionPaymentService $payments): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        $tag = trim((string) $this->option('tag')) ?: 'E2E';
        $price = (int) $this->option('price');
        if (Business::withoutGlobalScopes()->where('name', 'like', $tag.' %')->exists()) {
            $this->error("Refused: restaurants tagged '{$tag}' already exist. Use a fresh database or another --tag.");

            return self::FAILURE;
        }

        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->where('is_active', true)->exists()) {
            CommercialReceivingAccount::query()->create([
                'method' => 'bank_transfer', 'label' => 'OrderPilot bank', 'provider_name' => 'Local Bank', 'account_title' => 'OrderPilot Pvt Ltd',
                'iban' => 'PK00LOCAL0000000000000001', 'is_active' => true, 'display_order' => 0,
            ]);
        }
        $accountId = (string) CommercialReceivingAccount::query()->where('method', 'bank_transfer')->where('is_active', true)->value('id');

        $plan = SubscriptionPlan::query()->create(['slug' => 'seed-'.Str::lower(Str::random(6)), 'internal_name' => $tag.' Growth', 'status' => 'published', 'visibility' => 'public', 'display_order' => 1, 'is_recommended' => false, 'ever_published' => true]);
        $version = SubscriptionPlanVersion::query()->create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => $tag.' Growth', 'description' => 'Seeded local plan', 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['order_placement', 'analytics'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
        ]);

        // A second SuperAdmin so the verified-payment fixture is verified by someone other than the owner (and other than the browser user).
        $verifier = User::query()->where('email', 'seed-verifier@example.test')->first() ?? new User;
        $verifier->forceFill(['name' => 'Seed Verifier', 'email' => 'seed-verifier@example.test', 'password' => 'E2e-local-'.bin2hex(random_bytes(6)), 'is_superadmin' => true, 'email_verified_at' => now()])->save();

        $made = [];
        foreach (['Verify Me' => false, 'Reject Me' => false, 'Reverse Me' => true] as $label => $verify) {
            $made[$label] = DB::transaction(function () use ($tag, $label, $verify, $version, $accountId, $subscriptions, $invoices, $payments, $verifier): array {
                $slug = Str::slug($tag.' '.$label).'-'.Str::lower(Str::random(4));
                $business = Business::query()->create([
                    'name' => $tag.' '.$label, 'slug' => $slug, 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
                    'is_active' => true, 'approval_status' => 'approved',
                ]);
                $owner = User::query()->create(['name' => $label.' Owner', 'email' => $slug.'@example.test', 'password' => 'E2e-local-'.bin2hex(random_bytes(6)), 'email_verified_at' => now()]);
                BusinessMember::query()->create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
                BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_MONTHLY, 'effective_from' => now()->subDay(), 'source' => 'dev_seed', 'reason' => 'local e2e fixture']);

                $subscription = $subscriptions->start($business, $version, CarbonImmutable::now());
                $invoice = $invoices->issueDue((string) $subscription->id, CarbonImmutable::now());
                if ($invoice === null) {
                    throw new \RuntimeException('No invoice was issued for '.$business->name.'.');
                }
                $path = tempnam(sys_get_temp_dir(), 'proof').'.png';
                file_put_contents($path, base64_decode(self::PNG).\Illuminate\Support\Str::uuid());   // a distinct screenshot per payment (QA-BILL-1)
                $reference = 'TRX-'.strtoupper(Str::random(8));
                [$payment] = $payments->submit((string) $business->id, (string) $invoice->id, [
                    'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => $accountId, 'reference' => $reference,
                    'accepted_plan_version_id' => (string) $invoice->plan_version_id, 'accepted_amount_minor' => (int) $invoice->amount_minor, 'idempotency_key' => 'seed-'.Str::uuid(),
                ], new UploadedFile($path, 'proof.png', 'image/png', null, true), (string) $owner->id);
                if ($verify) {
                    $payments->verify((string) $payment->id, (string) $verifier->id, (int) $invoice->amount_minor);
                }

                return ['business' => $business->name, 'business_id' => (string) $business->id, 'invoice' => $invoice->invoice_number, 'reference' => $reference, 'status' => $verify ? 'verified' : 'pending_verification'];
            });
        }

        $this->info('Seeded monthly restaurants:');
        foreach ($made as $row) {
            $this->line(sprintf('  %-22s %-20s ref %-14s %s  [%s]', $row['business'], $row['invoice'], $row['reference'], $row['status'], $row['business_id']));
        }
        $this->line('JSON: '.json_encode(array_values($made)));

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Entitlements\AddonCatalogService;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessMember;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds restaurants for the SuperAdmin "Billing model" panel on a disposable development database. The subscription is made by the
 * real SubscriptionService::start; the model history row, the covered period and the add-on purchase are inserted directly because no service
 * exposes them for a fixture. It refuses to run unless APP_ENV is exactly `local` or `testing`.
 *
 *   "<tag> Ready Payg"      PAYG, nothing blocks a switch to monthly.
 *   "<tag> Addon Payg"      PAYG with a purchased add-on that is still running (blocks the switch, with its feature and end date).
 *   "<tag> Monthly Cover"   monthly, covered for 20 more days (can be scheduled to PAYG at the end of the paid period).
 */
class DevSeedBillingModelTransitionsCommand extends Command
{
    protected $signature = 'dev:seed-billing-model-transitions {--tag=E2E} {--price=450000}';

    protected $description = 'LOCAL ONLY: seed PAYG and monthly restaurants for the SuperAdmin billing-model panel (refused outside APP_ENV=local|testing)';

    public function handle(SubscriptionService $subscriptions, AddonCatalogService $addons): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        $tag = trim((string) $this->option('tag')) ?: 'E2E';
        if (Business::withoutGlobalScopes()->where('name', 'like', $tag.' %')->exists()) {
            $this->error("Refused: restaurants tagged '{$tag}' already exist. Use a fresh database or another --tag.");

            return self::FAILURE;
        }

        $plan = SubscriptionPlan::query()->create(['slug' => 'seed-'.Str::lower(Str::random(6)), 'internal_name' => $tag.' Growth', 'status' => 'published', 'visibility' => 'public', 'display_order' => 1, 'is_recommended' => false, 'ever_published' => true]);
        $version = SubscriptionPlanVersion::query()->create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => $tag.' Growth', 'description' => 'Seeded local plan', 'price_minor' => (int) $this->option('price'), 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['order_placement', 'analytics'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
        ]);

        $admin = User::query()->where('is_superadmin', true)->orderBy('created_at')->first();
        if ($admin === null) {
            $this->error('Refused: no SuperAdmin exists. Run dev:seed-superadmin first.');

            return self::FAILURE;
        }

        $made = [];
        foreach (['Ready Payg' => 'payg', 'Addon Payg' => 'payg', 'Monthly Cover' => 'monthly_subscription'] as $label => $model) {
            $made[$label] = DB::transaction(function () use ($tag, $label, $model, $version, $subscriptions, $addons, $admin): array {
                $slug = Str::slug($tag.' '.$label).'-'.Str::lower(Str::random(4));
                $business = Business::query()->create([
                    'name' => $tag.' '.$label, 'slug' => $slug, 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
                    'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => now()->subDays(90), 'trial_ends_at' => now()->subDays(76),
                ]);
                $owner = User::query()->create(['name' => $label.' Owner', 'email' => $slug.'@example.test', 'password' => 'E2e-local-'.bin2hex(random_bytes(6)), 'email_verified_at' => now()]);
                BusinessMember::query()->create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
                BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => $model, 'effective_from' => now()->subDays(60), 'source' => 'dev_seed', 'reason' => 'local e2e fixture']);

                if ($model === 'monthly_subscription') {
                    $subscription = $subscriptions->start($business, $version, CarbonImmutable::now()->subDays(40));
                    SubscriptionPeriod::query()->create([
                        'business_id' => $business->id, 'subscription_id' => $subscription->id, 'plan_version_id' => $version->id,
                        'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20), 'source' => SubscriptionPeriod::SOURCE_COMPLIMENTARY, 'subscription_payment_id' => null, 'reason' => 'local e2e coverage',
                    ]);
                }
                if ($label === 'Addon Payg') {
                    $sku = $addons->recordVersion('table_qr', 'Table QR', ['table_ordering'], 100000, 30, 'approved', now()->subDays(40), 'LOCAL-SEED', null, (string) $admin->id);
                    BusinessAddonPurchase::query()->create(['business_id' => $business->id, 'sku' => 'table_qr', 'catalog_version_id' => $sku->id, 'kind' => 'purchase', 'amount_minor' => 100000, 'currency' => 'PKR',
                        'period_starts_at' => now()->subDays(10), 'period_ends_at' => now()->addDays(20), 'idempotency_key' => 'seed-'.Str::uuid(), 'created_at' => now()]);
                }

                return ['business' => $business->name, 'business_id' => (string) $business->id, 'model' => $model];
            });
        }

        $this->info('Seeded billing-model restaurants:');
        foreach ($made as $row) {
            $this->line(sprintf('  %-24s %-22s [%s]', $row['business'], $row['model'], $row['business_id']));
        }
        $this->line('JSON: '.json_encode(array_values($made)));

        return self::SUCCESS;
    }
}

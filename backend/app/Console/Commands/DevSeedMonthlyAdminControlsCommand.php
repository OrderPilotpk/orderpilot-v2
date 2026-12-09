<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds restaurants for the SuperAdmin subscription controls journey (docs/billing/SUBSCRIPTION_ADMIN_API.md) on a disposable
 * development database. Subscriptions and complimentary coverage are made by the real SubscriptionService; the commercial-model history rows
 * (PAYG included) are written directly because no service for them is part of this workstream. Refuses unless APP_ENV is
 * exactly `local` or `testing`.
 *
 *   "<tag> Assign Me"  monthly model, approved, NO subscription (assignment target)
 *   "<tag> Cancel Me"  monthly, covered by 2 complimentary months (cancel at period end, withdraw, immediate cancel)
 *   "<tag> Plan Me"    monthly, covered (free months, scheduled plan change and its cancellation)
 *   "<tag> Payg Shop"  PAYG (no controls are shown)
 */
class DevSeedMonthlyAdminControlsCommand extends Command
{
    protected $signature = 'dev:seed-monthly-admin-controls {--tag=CTL}';

    protected $description = 'LOCAL ONLY: seed restaurants for the SuperAdmin subscription controls screens (refused outside APP_ENV=local|testing)';

    public function handle(SubscriptionService $subscriptions): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }
        $tag = trim((string) $this->option('tag')) ?: 'CTL';
        if (Business::withoutGlobalScopes()->where('name', 'like', $tag.' %')->exists()) {
            $this->error("Refused: restaurants tagged '{$tag}' already exist. Use a fresh database or another --tag.");

            return self::FAILURE;
        }

        $growth = $this->version($tag.' Growth', 500000, 1, 'public');
        $pro = $this->version($tag.' Pro', 800000, 2, 'public');
        $actor = (string) Str::uuid();

        $made = [];
        foreach (['Assign Me' => 'none', 'Cancel Me' => 'covered', 'Plan Me' => 'covered', 'Payg Shop' => 'payg'] as $label => $kind) {
            $made[$label] = DB::transaction(function () use ($tag, $label, $kind, $growth, $subscriptions, $actor): array {
                $business = Business::query()->create([
                    'name' => $tag.' '.$label, 'slug' => Str::slug($tag.' '.$label).'-'.Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+923001234567',
                    'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
                ]);
                if ($kind === 'payg') {
                    BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_PAYG, 'effective_from' => now()->subDays(30), 'source' => 'dev_seed', 'reason' => 'local e2e fixture']);

                    return ['business' => $business->name, 'business_id' => (string) $business->id, 'kind' => 'payg'];
                }
                BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => BusinessCommercialModel::MODEL_MONTHLY, 'effective_from' => now()->subDay(), 'source' => 'dev_seed', 'reason' => 'local e2e fixture']);
                if ($kind === 'covered') {
                    $subscription = $subscriptions->start($business, $growth, CarbonImmutable::now(), $actor);
                    $subscriptions->grantComplimentary((string) $subscription->id, 2, 'Seeded coverage for the controls journey', $actor);
                }

                return ['business' => $business->name, 'business_id' => (string) $business->id, 'kind' => $kind];
            });
        }

        $this->info('Seeded restaurants for the subscription controls:');
        foreach ($made as $row) {
            $this->line(sprintf('  %-22s %-8s [%s]', $row['business'], $row['kind'], $row['business_id']));
        }
        $this->line('JSON: '.json_encode(['growth_version' => $growth->id, 'pro_version' => $pro->id, 'businesses' => array_values($made)]));

        return self::SUCCESS;
    }

    private function version(string $name, int $price, int $order, string $visibility): SubscriptionPlanVersion
    {
        $plan = SubscriptionPlan::query()->create(['slug' => 'seed-'.Str::lower(Str::random(6)), 'internal_name' => $name, 'status' => 'published', 'visibility' => $visibility, 'display_order' => $order, 'is_recommended' => false, 'ever_published' => true]);

        return SubscriptionPlanVersion::query()->create([
            'plan_id' => $plan->id, 'version' => 1, 'name' => $name, 'description' => 'Seeded local plan', 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month',
            'features' => ['order_placement', 'analytics'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
        ]);
    }
}

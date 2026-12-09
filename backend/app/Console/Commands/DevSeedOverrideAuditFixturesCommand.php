<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\BusinessCommercialModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds a disposable development database with one restaurant per (cohort x override shape) so that
 * `commercial:audit-feature-overrides` can be run against representative data (docs/billing/PHASE2_OVERRIDE_IMPACT.md).
 * Refuses unless APP_ENV is exactly `local` or `testing`. Never run against shared or production data: it creates businesses.
 */
class DevSeedOverrideAuditFixturesCommand extends Command
{
    protected $signature = 'dev:seed-override-audit-fixtures';

    protected $description = 'LOCAL ONLY: seed businesses across cohorts with representative feature_overrides shapes (refused outside APP_ENV=local|testing)';

    /** The features whose override shape matters, plus analytics (already gated before Phase 2) as a control. */
    private const FEATURES = ['web_ordering', 'menu_flyer_processing', 'knowledge_faqs', 'order_placement', 'table_ordering', 'analytics'];

    /** @return array<string, mixed> shape name => stored value (the same value is stored for every feature of the business) */
    private function shapes(): array
    {
        return [
            'enabled_false_with_reason' => ['enabled' => false, 'reason' => 'Disabled by support', 'updated_at' => '2026-10-01T00:00:00+00:00'],
            'enabled_false_no_reason' => ['enabled' => false, 'reason' => '', 'updated_at' => '2026-10-01T00:00:00+00:00'],
            'enabled_false_only' => ['enabled' => false],
            'scalar_false' => false,
            'scalar_zero' => 0,
            'scalar_string_zero' => '0',
            'enabled_int_zero' => ['enabled' => 0],
            'enabled_string_false' => ['enabled' => 'false'],
            'enabled_string_zero' => ['enabled' => '0'],
            'enabled_true_with_reason' => ['enabled' => true, 'reason' => 'Granted by support', 'updated_at' => '2026-10-01T00:00:00+00:00'],
            'enabled_true_no_reason' => ['enabled' => true, 'reason' => ''],
            'scalar_true' => true,
            'enabled_null' => ['enabled' => null, 'reason' => 'cleared'],
            'empty_array' => [],
        ];
    }

    public function handle(): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        $created = 0;
        foreach (['payg', 'legacy_weekly', 'monthly'] as $cohort) {
            foreach ($this->shapes() as $shape => $value) {
                $overrides = [];
                foreach (self::FEATURES as $feature) {
                    $overrides[$feature] = $value;
                }
                $business = Business::create([
                    'name' => "Audit {$cohort} {$shape}", 'slug' => 'audit-'.str_replace('_', '-', $cohort).'-'.str_replace('_', '-', $shape).'-'.Str::lower(Str::random(4)),
                    'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business',
                    'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['feature_overrides' => $overrides, 'audit_fixture' => ['cohort' => $cohort, 'shape' => $shape]],
                ]);
                if ($cohort !== 'legacy_weekly') {
                    BusinessCommercialModel::query()->create(['business_id' => $business->id, 'sequence' => 1, 'model' => $cohort === 'payg' ? BusinessCommercialModel::MODEL_PAYG : BusinessCommercialModel::MODEL_MONTHLY, 'effective_from' => now()->subDays(30), 'source' => 'fixture']);
                }
                $created++;
            }
        }

        // One stale key and one technical key, so every audit section has data.
        $stale = Business::create(['name' => 'Audit stale key', 'slug' => 'audit-stale-'.Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => 'Business', 'is_active' => true, 'approval_status' => 'approved', 'metadata' => ['feature_overrides' => ['web_odering' => ['enabled' => false, 'reason' => 'typo'], 'ai_kernel' => ['enabled' => true, 'reason' => 'technical']]]]);
        $created++;

        $this->info("Seeded {$created} businesses ({$stale->slug} carries the stale and technical keys). Rows in businesses: ".DB::table('businesses')->count());

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Domain\CommercialBilling\Entitlements\FeatureOverridePolicy;
use App\Models\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY report run before the Phase 2 enforcement gates reach an environment (spec §7.6 exit criterion). It changes nothing.
 * It lists the feature overrides stored in `businesses.metadata.feature_overrides` that need a human look:
 *  - stale keys: not a catalog feature and not an allowed technical key (inert today; can only be cleared from now on);
 *  - overrides that switch a feature off on a surface whose gate is NEW in Phase 2: such an override was ignored by that code path
 *    before and is honoured now. The decision is the real resolver's, not a guess from the stored shape, so odd shapes (scalar false,
 *    `enabled: 0`) are reported exactly when they do restrict, and the business's cohort and the affected surfaces are named;
 *  - switch-ons without a reason (they predate the required reason).
 * Run it on a copy of production data (or through the read-only inventory process); this command never writes.
 */
class AuditFeatureOverridesCommand extends Command
{
    protected $signature = 'commercial:audit-feature-overrides {--json : Machine-readable output}';

    protected $description = 'Read-only: report stored feature overrides that are stale, newly enforced, or missing a reason (changes nothing)';

    /**
     * Features that gained an enforcement point in Phase 2, with the surfaces that did NOT look at an override before. Features that
     * only kept an existing gate (analytics and knowledge dashboard routes, order placement capability, table order intake, voice) are
     * deliberately absent: a switch-off there restricted the same things before.
     */
    public const NEWLY_ENFORCED = [
        'web_ordering' => 'public web ordering page and new web orders',
        'menu_flyer_processing' => 'flyer upload and WhatsApp flyer sending (text menu is sent instead)',
        'knowledge_faqs' => 'assistant knowledge/FAQ search, retrieval and the knowledge indexing job (dashboard knowledge routes were already gated)',
        'order_placement' => 'assistant order checkout of a draft (the ordering capability itself was already gated)',
        'table_ordering' => 'the public menu\'s "table ordering enabled" flag (table order intake and QR sessions were already refused)',
    ];

    public function handle(BillingModeService $modes, EntitlementResolver $resolver): int
    {
        $stale = [];
        $newlyEnforced = [];
        $noReason = 0;
        $total = 0;

        DB::table('businesses')->whereNotNull('metadata')->orderBy('id')->select(['id', 'metadata'])->chunk(500, function ($rows) use (&$stale, &$newlyEnforced, &$noReason, &$total, $modes, $resolver) {
            foreach ($rows as $row) {
                $metadata = is_array($row->metadata) ? $row->metadata : json_decode((string) $row->metadata, true);
                foreach ((array) ($metadata['feature_overrides'] ?? []) as $key => $value) {
                    $total++;
                    $enabled = is_array($value) ? ($value['enabled'] ?? null) : (bool) $value;
                    $reason = is_array($value) ? trim((string) ($value['reason'] ?? '')) : '';
                    if (FeatureOverridePolicy::isStale((string) $key)) {
                        $stale[] = ['business_id' => $row->id, 'key' => (string) $key, 'enabled' => $enabled];
                    } elseif (isset(self::NEWLY_ENFORCED[$key]) && FeatureCatalog::isImplemented($key)) {
                        $business = Business::withoutGlobalScopes()->find($row->id);
                        if ($business !== null && $resolver->resolve($business, $key)->reasonCode === EntitlementResolver::REASON_ADMIN_DISABLED) {
                            $newlyEnforced[] = [
                                'business_id' => $row->id, 'key' => (string) $key, 'reason' => $reason,
                                'cohort' => $this->cohort($modes, (string) $row->id), 'stored_value' => $value, 'newly_restricted_surfaces' => self::NEWLY_ENFORCED[$key],
                            ];
                        }
                    }
                    if ($reason === '') {
                        $noReason++;
                    }
                }
            }
        });

        $report = [
            'overrides_total' => $total,
            'stale_keys' => $stale,
            'switch_offs_newly_enforced' => $newlyEnforced,
            'overrides_without_reason' => $noReason,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info("Stored feature overrides: {$total}");
        $this->line('Stale keys (inert; can only be cleared): '.count($stale));
        foreach ($stale as $s) {
            $this->line("  - business {$s['business_id']}: {$s['key']}");
        }
        $this->line('Switch-offs that a NEW Phase 2 gate will start to honour: '.count($newlyEnforced));
        foreach ($newlyEnforced as $n) {
            $this->line("  - business {$n['business_id']} [{$n['cohort']}]: {$n['key']} = ".json_encode($n['stored_value'])." (reason: ".($n['reason'] !== '' ? $n['reason'] : 'none').") now restricts: {$n['newly_restricted_surfaces']}");
        }
        $this->line("Overrides without a reason: {$noReason}");

        return self::SUCCESS;
    }

    private function cohort(BillingModeService $modes, string $businessId): string
    {
        return match (true) {
            $modes->isMonthly($businessId) => 'monthly',
            $modes->isPrepaid($businessId) => 'payg',
            default => 'legacy_weekly',
        };
    }
}

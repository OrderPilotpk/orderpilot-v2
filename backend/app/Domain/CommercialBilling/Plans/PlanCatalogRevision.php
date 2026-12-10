<?php

namespace App\Domain\CommercialBilling\Plans;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use Illuminate\Support\Facades\DB;

/**
 * The public plans revision. It is bumped inside the same transaction as every change that can alter the public output (publish,
 * archive, restore, visibility, order, recommendation), so a matching ETag can never hide a change. The ETag also carries a short
 * fingerprint of the catalog labels and limit definitions (which live in code), so a deploy that renames a feature busts caches.
 */
final class PlanCatalogRevision
{
    public function current(): int
    {
        return (int) (DB::table('subscription_catalog_revisions')->where('id', 1)->value('revision') ?? 1);
    }

    /**
     * Serialises every change that can alter the public catalog (publish, archive, restore, presentation, recommendation). Taken FIRST,
     * before the plan row, in every such mutation, so two of them can never deadlock and "at most one recommended plan" holds even when
     * different plans are changed at the same moment. Call inside the writing transaction.
     */
    public function lockCatalog(): void
    {
        DB::table('subscription_catalog_revisions')->where('id', 1)->lockForUpdate()->first();
    }

    /** Call inside the writing transaction. */
    public function bump(): int
    {
        DB::table('subscription_catalog_revisions')->where('id', 1)->update(['revision' => DB::raw('revision + 1'), 'updated_at' => now()]);

        return $this->current();
    }

    public function etag(int $revision): string
    {
        return '"'.$revision.'-'.$this->fingerprint().'"';
    }

    private function fingerprint(): string
    {
        return substr(hash('sha256', json_encode([FeatureCatalog::FEATURES, LimitCatalog::LIMITS, (bool) config('commercial_billing.monthly.plan_publication_enabled')])), 0, 8);
    }
}

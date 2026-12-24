<?php

namespace App\Domain\CommercialBilling\Plans;

use App\Domain\CommercialBilling\CommercialPlatformPolicyAuditService;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Support\Facades\DB;

/**
 * Plan management (Phase 2). Every mutation runs in one transaction that locks the plan row, writes an audit record and, when the
 * public output can change, bumps the public revision. Nothing here touches a restaurant, a subscription, a payment or an invoice.
 */
final class SubscriptionPlanService
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(
        private readonly PlanValidator $validator,
        private readonly PlanCatalogRevision $revision,
        private readonly CommercialPlatformPolicyAuditService $audit,
    ) {}

    /**
     * @param  array{slug: string, internal_name: string, visibility?: string, display_order?: int, draft?: array<string, mixed>}  $data
     */
    public function create(array $data, ?string $actorId): SubscriptionPlan
    {
        if (preg_match(self::SLUG_PATTERN, $data['slug']) !== 1 || strlen($data['slug']) > 80) {
            throw new PlanException('PLAN_SLUG_INVALID', 'The slug must be lowercase letters, digits and single hyphens.');
        }

        return DB::transaction(function () use ($data, $actorId) {
            if (SubscriptionPlan::query()->where('slug', $data['slug'])->exists()) {
                throw new PlanException('PLAN_SLUG_TAKEN', 'A plan with this slug already exists.', 409);
            }
            $plan = SubscriptionPlan::create([
                'slug' => $data['slug'], 'internal_name' => $data['internal_name'], 'status' => SubscriptionPlan::STATUS_DRAFT,
                'visibility' => $data['visibility'] ?? SubscriptionPlan::VISIBILITY_PRIVATE, 'display_order' => $data['display_order'] ?? 0,
                'is_recommended' => false, 'ever_published' => false, 'created_by' => $actorId,
            ]);
            $this->writeDraft($plan, $data['draft'] ?? [], $actorId);
            $this->audit->record('plan.created', 'Plan created', $actorId, null, ['slug' => $plan->slug, 'visibility' => $plan->visibility]);

            return $plan;
        });
    }

    /**
     * Creates or replaces the plan's single open draft version. A published version is never touched.
     *
     * @param  array<string, mixed>  $data  name, description, price_minor, features, limits, change_reason
     */
    public function saveDraft(string $planId, array $data, ?string $actorId): SubscriptionPlanVersion
    {
        return DB::transaction(function () use ($planId, $data, $actorId) {
            $plan = $this->lock($planId);
            if ($plan->status === SubscriptionPlan::STATUS_ARCHIVED) {
                throw new PlanException('PLAN_ARCHIVED', 'Restore the plan before editing it.', 409);
            }
            $draft = $this->writeDraft($plan, $data, $actorId);
            $this->audit->record('plan.draft_saved', (string) ($data['change_reason'] ?? 'Draft saved'), $actorId, null, ['plan' => $plan->slug, 'version' => $draft->version]);

            return $draft;
        });
    }

    /**
     * @param  array<string, mixed>  $data  internal_name, visibility, display_order, is_recommended (any subset)
     */
    public function updatePresentation(string $planId, array $data, string $reason, ?string $actorId): SubscriptionPlan
    {
        return DB::transaction(function () use ($planId, $data, $reason, $actorId) {
            $this->revision->lockCatalog();
            $plan = $this->lock($planId);
            $old = $plan->only(['internal_name', 'visibility', 'display_order', 'is_recommended']);

            foreach (['internal_name', 'visibility', 'display_order'] as $field) {
                if (array_key_exists($field, $data)) {
                    $plan->{$field} = $data[$field];
                }
            }
            if ($plan->visibility === SubscriptionPlan::VISIBILITY_PRIVATE || $plan->status !== SubscriptionPlan::STATUS_PUBLISHED) {
                $plan->is_recommended = false;   // only a published public plan can be recommended
            }
            if (array_key_exists('is_recommended', $data)) {
                if ($data['is_recommended']) {
                    if ($plan->status !== SubscriptionPlan::STATUS_PUBLISHED || $plan->visibility !== SubscriptionPlan::VISIBILITY_PUBLIC) {
                        throw new PlanException('PLAN_NOT_RECOMMENDABLE', 'Only a published public plan can be marked as recommended.');
                    }
                    SubscriptionPlan::query()->where('is_recommended', true)->where('id', '!=', $plan->id)->update(['is_recommended' => false]);
                    $plan->is_recommended = true;
                } else {
                    $plan->is_recommended = false;
                }
            }
            $plan->save();
            $this->revision->bump();
            $this->audit->record('plan.presentation_updated', $reason, $actorId, $old, $plan->only(['internal_name', 'visibility', 'display_order', 'is_recommended']) + ['slug' => $plan->slug]);

            return $plan;
        });
    }

    public function publish(string $planId, string $versionId, string $reason, ?string $actorId): SubscriptionPlan
    {
        // Rollout control (default OFF): drafts can be prepared, but nothing becomes public or assignable until it is switched on.
        if (! (bool) config('commercial_billing.monthly.plan_publication_enabled')) {
            throw new PlanException('PLAN_PUBLICATION_DISABLED', 'Publishing plans is switched off on this server (COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED).', 409);
        }

        return DB::transaction(function () use ($planId, $versionId, $reason, $actorId) {
            $this->revision->lockCatalog();
            $plan = $this->lock($planId);
            if ($plan->status === SubscriptionPlan::STATUS_ARCHIVED) {
                throw new PlanException('PLAN_ARCHIVED', 'Restore the plan before publishing.', 409);
            }
            $version = SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('id', $versionId)->lockForUpdate()->first();
            if ($version === null || $version->status !== SubscriptionPlanVersion::STATUS_DRAFT) {
                throw new PlanException('PLAN_VERSION_NOT_DRAFT', 'That version is not the open draft (it may already have been published).', 409);
            }
            $this->validator->assertPublishable($version);

            $previous = SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('status', SubscriptionPlanVersion::STATUS_PUBLISHED)->lockForUpdate()->first();
            $previous?->update(['status' => SubscriptionPlanVersion::STATUS_SUPERSEDED]);

            $version->update(['status' => SubscriptionPlanVersion::STATUS_PUBLISHED, 'published_at' => now(), 'published_by' => $actorId, 'change_reason' => $reason]);
            $plan->update(['status' => SubscriptionPlan::STATUS_PUBLISHED, 'current_version_id' => $version->id, 'ever_published' => true, 'archived_at' => null]);

            $revision = $this->revision->bump();
            $this->audit->record('plan.published', $reason, $actorId,
                $previous ? ['version' => $previous->version, 'price_minor' => $previous->price_minor, 'features' => $previous->features, 'limits' => $previous->limits] : null,
                ['plan' => $plan->slug, 'version' => $version->version, 'price_minor' => $version->price_minor, 'features' => $version->features, 'limits' => $version->limits, 'revision' => $revision]);

            return $plan->refresh();
        });
    }

    public function archive(string $planId, string $reason, ?string $actorId): SubscriptionPlan
    {
        return DB::transaction(function () use ($planId, $reason, $actorId) {
            $this->revision->lockCatalog();
            $plan = $this->lock($planId);
            if ($plan->status === SubscriptionPlan::STATUS_ARCHIVED) {
                return $plan;
            }
            $plan->update(['status' => SubscriptionPlan::STATUS_ARCHIVED, 'is_recommended' => false, 'archived_at' => now()]);
            $this->revision->bump();
            $this->audit->record('plan.archived', $reason, $actorId, ['status' => 'active'], ['plan' => $plan->slug, 'status' => 'archived']);

            return $plan;
        });
    }

    public function restore(string $planId, string $reason, ?string $actorId): SubscriptionPlan
    {
        return DB::transaction(function () use ($planId, $reason, $actorId) {
            $this->revision->lockCatalog();
            $plan = $this->lock($planId);
            if ($plan->status !== SubscriptionPlan::STATUS_ARCHIVED) {
                return $plan;
            }
            $plan->update(['status' => $plan->current_version_id ? SubscriptionPlan::STATUS_PUBLISHED : SubscriptionPlan::STATUS_DRAFT, 'archived_at' => null]);
            $this->revision->bump();
            $this->audit->record('plan.restored', $reason, $actorId, ['status' => 'archived'], ['plan' => $plan->slug, 'status' => $plan->status]);

            return $plan;
        });
    }

    /** Only a plan that was never published can be deleted (its draft goes with it). */
    public function delete(string $planId, ?string $actorId): void
    {
        DB::transaction(function () use ($planId, $actorId) {
            $plan = $this->lock($planId);
            if ($plan->ever_published) {
                throw new PlanException('PLAN_ALREADY_PUBLISHED', 'A plan that was published can never be deleted; archive it instead.', 409);
            }
            $slug = $plan->slug;
            SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('status', SubscriptionPlanVersion::STATUS_DRAFT)->delete();
            $plan->delete();
            $this->audit->record('plan.deleted', 'Never-published plan deleted', $actorId, ['slug' => $slug], null);
        });
    }

    private function lock(string $planId): SubscriptionPlan
    {
        $plan = SubscriptionPlan::query()->whereKey($planId)->lockForUpdate()->first();
        if ($plan === null) {
            throw new PlanException('PLAN_NOT_FOUND', 'Plan not found.', 404);
        }

        return $plan;
    }

    /** @param array<string, mixed> $data */
    private function writeDraft(SubscriptionPlan $plan, array $data, ?string $actorId): SubscriptionPlanVersion
    {
        $features = $data['features'] ?? [];
        $limits = $data['limits'] ?? [];
        if (! is_array($features) || ! is_array($limits)) {
            throw new PlanException('PLAN_FEATURE_NOT_SELECTABLE', 'Features and limits must be lists.');
        }
        $unknown = array_values(array_filter($features, fn ($key) => ! is_string($key) || ! FeatureCatalog::known($key)));
        if ($unknown !== []) {
            throw new PlanException('PLAN_FEATURE_NOT_SELECTABLE', 'Unknown feature.', 422, ['features' => $unknown]);
        }
        $unknownLimits = array_values(array_filter(array_keys($limits), fn ($key) => ! is_string($key) || ! LimitCatalog::known($key)));
        if ($unknownLimits !== []) {
            throw new PlanException('PLAN_LIMIT_INVALID', 'Unknown limit.', 422, ['limits' => $unknownLimits]);
        }

        $fields = [
            'name' => isset($data['name']) ? trim((string) $data['name']) : null,
            'description' => isset($data['description']) ? (string) $data['description'] : null,
            'price_minor' => isset($data['price_minor']) ? (int) $data['price_minor'] : null,
            'currency' => 'PKR', 'interval' => 'month',
            'features' => PlanValidator::normaliseFeatures($features), 'limits' => $limits,
            'change_reason' => isset($data['change_reason']) ? (string) $data['change_reason'] : null,
        ];

        $draft = SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->where('status', SubscriptionPlanVersion::STATUS_DRAFT)->lockForUpdate()->first();
        if ($draft !== null) {
            $draft->update($fields);

            return $draft;
        }
        $next = (int) SubscriptionPlanVersion::query()->where('plan_id', $plan->id)->max('version') + 1;

        return SubscriptionPlanVersion::create($fields + ['plan_id' => $plan->id, 'version' => $next, 'status' => SubscriptionPlanVersion::STATUS_DRAFT, 'created_by' => $actorId]);
    }
}

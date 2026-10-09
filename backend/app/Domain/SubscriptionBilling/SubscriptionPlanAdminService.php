<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Plan;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class SubscriptionPlanAdminService
{
    public const KNOWN_FEATURES = [
        'baileys_gateway',
        'meta_cloud_api',
        'ai_bot',
        'catalog_sync',
        'order_placement',
        'analytics',
        'knowledge_faqs',
        'table_ordering',
        'voice_ordering',
        'broadcast',
        'priority_support',
        'whatsapp_gateway',
        'menu_flyer_processing',
    ];

    public function __construct(
        private readonly SubscriptionPlanVersionService $versions
    ) {}

    /**
     * Create a new Plan and its initial immutable financial version atomically.
     *
     * @param array<string, mixed> $data
     */
    public function createPlan(array $data, string $actorId): Plan
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_NAME_INVALID: Plan name must be between 1 and 100 characters.');
        }

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = Str::slug($rawSlug);
        if ($slug === '' || mb_strlen($slug) > 100) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_SLUG_INVALID: A valid URL slug is required.');
        }

        if (Plan::query()->where('slug', $slug)->exists()) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_SLUG_EXISTS: A plan with this slug already exists.');
        }

        $planId = 'plan-' . $slug;
        if (Plan::query()->whereKey($planId)->exists()) {
            $planId = (string) Str::uuid();
        }

        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        if ($description !== null && mb_strlen($description) > 500) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_DESCRIPTION_INVALID: Description cannot exceed 500 characters.');
        }

        if (! is_int($data['price_minor'] ?? null) || $data['price_minor'] < 0) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_PRICE_INVALID: Price must be a non-negative integer minor-unit amount.');
        }
        $priceMinor = (int) $data['price_minor'];

        $currency = strtoupper(trim((string) ($data['currency'] ?? 'PKR')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_CURRENCY_INVALID: Currency must be a 3-letter ISO code.');
        }

        if (! is_int($data['staff_limit'] ?? null) || $data['staff_limit'] < 1) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_STAFF_LIMIT_INVALID: Staff limit must be a positive integer.');
        }
        $staffLimit = (int) $data['staff_limit'];

        $features = $this->validateFeatures($data['features'] ?? ($data['features_snapshot'] ?? []));

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_REASON_INVALID: A valid version reason between 1 and 500 characters is required.');
        }

        $isPublic = (bool) ($data['is_public'] ?? false);
        $isActive = (bool) ($data['is_active'] ?? true);
        $effectiveFrom = isset($data['effective_from']) && $data['effective_from'] !== null
            ? CarbonImmutable::parse($data['effective_from'])
            : CarbonImmutable::now();

        return DB::transaction(function () use (
            $planId,
            $name,
            $slug,
            $description,
            $currency,
            $priceMinor,
            $staffLimit,
            $features,
            $isPublic,
            $isActive,
            $effectiveFrom,
            $reason,
            $actorId
        ): Plan {
            $plan = Plan::create([
                'id' => $planId,
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'currency' => $currency,
                'price_monthly' => $priceMinor / 100,
                'max_staff_users' => $staffLimit,
                'features' => $features,
                'is_active' => $isActive,
                'is_public' => $isPublic,
            ]);

            $this->versions->create(
                $plan->id,
                [
                    'price_minor' => $priceMinor,
                    'currency' => $currency,
                    'staff_limit' => $staffLimit,
                    'features_snapshot' => $features,
                ],
                $effectiveFrom,
                $reason,
                null,
                $actorId
            );

            return $plan;
        });
    }

    /**
     * Update non-financial metadata on a Plan.
     *
     * @param array<string, mixed> $data
     */
    public function updatePlan(Plan $plan, array $data, string $actorId): Plan
    {
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $name = trim((string) $data['name']);
            if ($name === '' || mb_strlen($name) > 100) {
                throw new InvalidArgumentException('SUBSCRIPTION_PLAN_NAME_INVALID: Plan name must be between 1 and 100 characters.');
            }
            $plan->name = $name;
        }

        if (array_key_exists('description', $data)) {
            $desc = $data['description'] !== null ? trim((string) $data['description']) : null;
            if ($desc !== null && mb_strlen($desc) > 500) {
                throw new InvalidArgumentException('SUBSCRIPTION_PLAN_DESCRIPTION_INVALID: Description cannot exceed 500 characters.');
            }
            $plan->description = $desc;
        }

        if (array_key_exists('is_public', $data) && $data['is_public'] !== null) {
            $plan->is_public = (bool) $data['is_public'];
        }

        if (array_key_exists('is_active', $data) && $data['is_active'] !== null) {
            $plan->is_active = (bool) $data['is_active'];
        }

        $plan->save();

        return $plan;
    }

    /**
     * Create a new financial/feature version for a Plan, superseding earlier terms.
     *
     * @param array<string, mixed> $data
     */
    public function createVersion(Plan $plan, array $data, string $actorId): SubscriptionPlanVersion
    {
        if (! is_int($data['price_minor'] ?? null) || $data['price_minor'] < 0) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_PRICE_INVALID: Price must be a non-negative integer minor-unit amount.');
        }
        $priceMinor = (int) $data['price_minor'];

        $currency = strtoupper(trim((string) ($data['currency'] ?? $plan->currency ?? 'PKR')));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_CURRENCY_INVALID: Currency must be a 3-letter ISO code.');
        }

        if (! is_int($data['staff_limit'] ?? null) || $data['staff_limit'] < 1) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_STAFF_LIMIT_INVALID: Staff limit must be a positive integer.');
        }
        $staffLimit = (int) $data['staff_limit'];

        $features = $this->validateFeatures($data['features'] ?? ($data['features_snapshot'] ?? []));

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_REASON_INVALID: A valid version reason between 1 and 500 characters is required.');
        }

        $effectiveFrom = isset($data['effective_from']) && $data['effective_from'] !== null
            ? CarbonImmutable::parse($data['effective_from'])
            : CarbonImmutable::now();

        return DB::transaction(function () use (
            $plan,
            $priceMinor,
            $currency,
            $staffLimit,
            $features,
            $effectiveFrom,
            $reason,
            $actorId
        ): SubscriptionPlanVersion {
            $version = $this->versions->supersedeOpenEnded(
                $plan->id,
                [
                    'price_minor' => $priceMinor,
                    'currency' => $currency,
                    'staff_limit' => $staffLimit,
                    'features_snapshot' => $features,
                ],
                $effectiveFrom,
                $reason,
                $actorId
            );

            // Update cached plan attributes
            $plan->update([
                'price_monthly' => $priceMinor / 100,
                'max_staff_users' => $staffLimit,
                'features' => $features,
            ]);

            return $version;
        });
    }

    public function publish(Plan $plan, string $actorId): Plan
    {
        $plan->update([
            'is_public' => true,
            'is_active' => true,
        ]);

        return $plan;
    }

    public function unpublish(Plan $plan, string $actorId): Plan
    {
        $plan->update([
            'is_public' => false,
        ]);

        return $plan;
    }

    public function archive(Plan $plan, string $actorId): Plan
    {
        $plan->update([
            'is_active' => false,
            'is_public' => false,
        ]);

        return $plan;
    }

    /**
     * Validate strict boolean feature flags with known keys only.
     *
     * @return array<string, bool>
     */
    public function validateFeatures(mixed $features): array
    {
        if (! is_array($features)) {
            throw new InvalidArgumentException('SUBSCRIPTION_PLAN_FEATURES_INVALID: Features must be a key-value dictionary.');
        }

        $validated = [];
        foreach ($features as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::KNOWN_FEATURES, true)) {
                throw new InvalidArgumentException("SUBSCRIPTION_PLAN_FEATURES_INVALID: Unknown feature key '{$key}'.");
            }

            if (! is_bool($value)) {
                throw new InvalidArgumentException("SUBSCRIPTION_PLAN_FEATURES_INVALID: Feature '{$key}' must be a strict boolean (true/false).");
            }

            $validated[$key] = $value;
        }

        return $validated;
    }
}

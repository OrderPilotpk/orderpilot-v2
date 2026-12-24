<?php

namespace App\Console\Commands;

use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LOCAL ONLY. Prepares a disposable development database for the monthly-onboarding browser journey: one PUBLISHED, PUBLIC plan
 * (so the sign-up page has something to offer) and, with --verify-email, marks one sign-up's e-mail as verified (a local stand-in for
 * clicking the link in the e-mail). Refuses unless APP_ENV is exactly `local` or `testing`. Creates or reuses its own plan by slug and
 * touches no other row. The rollout controls are NOT set here: the local, git-ignored .env turns them on.
 */
class DevSeedMonthlyOnboardingCommand extends Command
{
    protected $signature = 'dev:seed-monthly-onboarding {--slug=e2e-starter} {--price=1250000} {--verify-email=}';

    protected $description = 'LOCAL ONLY: publish one public monthly plan and optionally verify a sign-up e-mail for browser end-to-end runs (refused outside APP_ENV=local|testing)';

    public function handle(): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        if ($email = strtolower(trim((string) $this->option('verify-email')))) {
            $updated = User::query()->whereRaw('LOWER(email) = ?', [$email])->update(['email_verified_at' => now(), 'email_verification_required' => false]);
            $this->info($updated === 1 ? "Verified {$email}" : "No user {$email}");

            return $updated === 1 ? self::SUCCESS : self::FAILURE;
        }

        $slug = trim((string) $this->option('slug')) ?: 'e2e-starter';
        DB::transaction(function () use ($slug): void {
            $plan = SubscriptionPlan::query()->where('slug', $slug)->first() ?? SubscriptionPlan::create([
                'slug' => $slug, 'internal_name' => 'E2E Starter', 'status' => 'published', 'visibility' => 'public', 'ever_published' => true, 'display_order' => 1, 'is_recommended' => true,
            ]);
            if ($plan->current_version_id === null) {
                $version = SubscriptionPlanVersion::create([
                    'plan_id' => $plan->id, 'version' => 1, 'name' => 'Starter', 'description' => 'WhatsApp ordering for one restaurant.', 'price_minor' => (int) $this->option('price'),
                    'currency' => 'PKR', 'interval' => 'month', 'features' => ['ai_bot', 'order_placement', 'web_ordering'], 'limits' => [], 'status' => 'published', 'published_at' => now(),
                ]);
                $plan->update(['current_version_id' => $version->id]);
            }
        });
        // The public catalogue revision drives the plans ETag; bump it so a cached empty list is not reused.
        app(\App\Domain\CommercialBilling\Plans\PlanCatalogRevision::class)->bump();
        $this->info("Published public plan '{$slug}'.");

        return self::SUCCESS;
    }
}

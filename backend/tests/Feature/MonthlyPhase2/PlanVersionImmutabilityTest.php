<?php

namespace Tests\Feature\MonthlyPhase2;

use App\Domain\CommercialBilling\Plans\PlanException;
use App\Domain\CommercialBilling\Plans\SubscriptionPlanService;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A published plan version is immutable on every write path: model events, bulk Eloquent updates, the query builder, raw SQL, upserts,
 * events switched off and deletes. Only the one-way published -> superseded step is allowed.
 */
class PlanVersionImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private SubscriptionPlanService $plans;

    private SubscriptionPlan $plan;

    private SubscriptionPlanVersion $published;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
        $this->plans = app(SubscriptionPlanService::class);
        $this->plan = $this->plans->create(['slug' => 'immutable', 'internal_name' => 'Immutable', 'visibility' => 'public', 'draft' => ['name' => 'Immutable', 'price_minor' => 100000, 'features' => [], 'limits' => []]], null);
        $draft = SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->sole();
        $this->plans->publish($this->plan->id, $draft->id, 'Release', null);
        $this->published = $draft->refresh();
    }

    private function refused(callable $write, string $why): void
    {
        try {
            $write();
        } catch (QueryException|PlanException $e) {
            $this->assertStringContainsString('immutable', strtolower($e instanceof PlanException ? $e->errorCode : $e->getMessage()), $why);
            $this->published->refresh();
            $this->assertSame(100000, $this->published->price_minor, $why.': the stored price is unchanged');

            return;
        }
        $this->fail("{$why}: the write was accepted");
    }

    public function test_every_write_path_to_a_published_version_is_refused(): void
    {
        $id = $this->published->id;
        $this->refused(fn () => $this->published->update(['price_minor' => 1]), 'model update of the price');
        $this->refused(function () {
            $this->published->features = ['ai_bot'];
            $this->published->save();
        }, 'model update of the features');
        $this->refused(fn () => SubscriptionPlanVersion::query()->whereKey($id)->update(['price_minor' => 1]), 'bulk Eloquent update');
        $this->refused(fn () => SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->update(['name' => 'Renamed']), 'bulk update of the name');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $id)->update(['price_minor' => 1]), 'query-builder update of the price');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $id)->update(['limits' => '{"ai_daily_runs":1}']), 'query-builder update of the limits');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $id)->update(['published_at' => now()->subYear()]), 'rewriting the publication time');
        $this->refused(fn () => DB::update('update subscription_plan_versions set price_minor = ? where id = ?', [1, $id]), 'raw update');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $id)->update(['status' => 'draft']), 'reopening a published version');
        $this->refused(fn () => SubscriptionPlanVersion::withoutEvents(fn () => SubscriptionPlanVersion::query()->whereKey($id)->update(['price_minor' => 1])), 'update with model events switched off');
        $this->refused(fn () => $this->published->delete(), 'model delete');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $id)->delete(), 'query-builder delete');
        $this->refused(fn () => DB::delete('delete from subscription_plan_versions where plan_id = ?', [$this->plan->id]), 'raw delete');
        $this->refused(fn () => SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->delete(), 'bulk delete');
    }

    public function test_the_only_allowed_change_is_superseding_and_a_superseded_version_is_frozen(): void
    {
        $this->plans->saveDraft($this->plan->id, ['name' => 'Immutable v2', 'price_minor' => 200000, 'features' => [], 'limits' => []], null);
        $draft = SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->where('status', 'draft')->sole();
        $this->plans->publish($this->plan->id, $draft->id, 'Second release', null);

        $old = SubscriptionPlanVersion::query()->whereKey($this->published->id)->sole();
        $this->assertSame('superseded', $old->status);
        $this->assertSame(100000, $old->price_minor);

        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $old->id)->update(['status' => 'published']), 'republishing a superseded version');
        $this->refused(fn () => DB::table('subscription_plan_versions')->where('id', $old->id)->update(['change_reason' => 'edited']), 'editing a superseded version');
    }

    public function test_a_published_plan_cannot_be_deleted_or_lose_its_slug_on_any_path(): void
    {
        foreach ([
            fn () => DB::table('subscription_plans')->where('id', $this->plan->id)->delete(),
            fn () => DB::delete('delete from subscription_plans where id = ?', [$this->plan->id]),
            fn () => SubscriptionPlan::query()->whereKey($this->plan->id)->delete(),
            fn () => DB::table('subscription_plans')->where('id', $this->plan->id)->update(['slug' => 'other']),
            fn () => DB::table('subscription_plans')->where('id', $this->plan->id)->update(['ever_published' => false]),
        ] as $i => $write) {
            try {
                $write();
                $this->fail("write #{$i} was accepted");
            } catch (QueryException|PlanException $e) {
                $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
            }
        }
        $this->assertSame('immutable', SubscriptionPlan::query()->whereKey($this->plan->id)->value('slug'));
    }

    public function test_drafts_stay_editable_and_deletable_and_one_draft_per_plan_is_enforced(): void
    {
        $this->plans->saveDraft($this->plan->id, ['name' => 'Next', 'price_minor' => 1, 'features' => [], 'limits' => []], null);
        $this->plans->saveDraft($this->plan->id, ['name' => 'Next edited', 'price_minor' => 2, 'features' => [], 'limits' => []], null);
        $draft = SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->where('status', 'draft')->sole();
        $this->assertSame('Next edited', $draft->name);

        try {
            DB::table('subscription_plan_versions')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'plan_id' => $this->plan->id, 'version' => 99, 'status' => 'draft',
                'features' => '[]', 'limits' => '[]', 'currency' => 'PKR', 'interval' => 'month', 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('a second draft was accepted');
        } catch (QueryException $e) {
            $this->assertTrue(true);
        }

        $draft->delete();
        $this->assertSame(1, SubscriptionPlanVersion::query()->where('plan_id', $this->plan->id)->count());
    }

    public function test_two_published_versions_of_one_plan_cannot_exist(): void
    {
        $this->expectException(QueryException::class);
        DB::table('subscription_plan_versions')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'plan_id' => $this->plan->id, 'version' => 2, 'status' => 'published',
            'features' => '[]', 'limits' => '[]', 'currency' => 'PKR', 'interval' => 'month', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_rolling_back_the_plan_tables_is_refused_while_published_versions_exist(): void
    {
        $migration = require database_path('migrations/2026_12_10_000001_create_subscription_plans_tables.php');
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }
}

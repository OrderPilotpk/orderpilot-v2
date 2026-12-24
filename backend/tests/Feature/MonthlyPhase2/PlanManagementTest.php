<?php

namespace Tests\Feature\MonthlyPhase2;

use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Plan management and the Plan Builder API: lifecycle, validation, visibility, recommendation and audit. */
class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/superadmin/commercial-billing';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_publication_is_off_by_default_nothing_is_public_and_drafts_still_work(): void
    {
        $this->assertFalse((bool) (require base_path('config/commercial_billing.php'))['monthly']['plan_publication_enabled'], 'the shipped default is off');
        $plan = $this->makePlan('gated');
        $etagOn = $this->getJson('/api/v1/public/subscription-plans')->headers->get('ETag');

        config(['commercial_billing.monthly.plan_publication_enabled' => false]);
        $this->publish($plan)->assertStatus(409)->assertJsonPath('error.code', 'PLAN_PUBLICATION_DISABLED');
        $this->assertSame('draft', SubscriptionPlan::query()->whereKey($plan['id'])->value('status'));
        $this->actingAs($this->admin)->getJson(self::BASE.'/plan-catalog')->assertJsonPath('data.publication_enabled', false);
        $this->getJson('/api/v1/public/subscription-plans')->assertOk()->assertJsonPath('data.plans', []);
        $this->assertNotSame($etagOn, $this->getJson('/api/v1/public/subscription-plans')->headers->get('ETag'), 'switching the control moves the ETag');

        // Anything published while it was on is hidden again when it goes off.
        config(['commercial_billing.monthly.plan_publication_enabled' => true]);
        $this->publish($plan)->assertOk();
        config(['commercial_billing.monthly.plan_publication_enabled' => false]);
        $this->getJson('/api/v1/public/subscription-plans')->assertJsonPath('data.plans', []);
    }

    /** @return array<string, mixed> */
    private function draft(array $over = []): array
    {
        return array_merge(['name' => 'Plan A', 'description' => 'For testing', 'price_minor' => 250000, 'features' => [], 'limits' => []], $over);
    }

    private function makePlan(string $slug = 'plan-a', array $draft = [], string $visibility = 'public'): array
    {
        $r = $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', [
            'slug' => $slug, 'internal_name' => 'Internal '.$slug, 'visibility' => $visibility, 'display_order' => 1, 'draft' => $this->draft($draft),
        ])->assertCreated();

        return $r->json('data');
    }

    private function publish(array $plan, string $reason = 'Initial release'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans/'.$plan['id'].'/publish', ['version_id' => $plan['draft_version']['id'], 'reason' => $reason]);
    }

    public function test_the_catalog_endpoint_is_the_only_source_of_features_and_requires_superadmin(): void
    {
        $this->getJson(self::BASE.'/plan-catalog')->assertUnauthorized();
        $owner = User::factory()->create(['is_superadmin' => false]);
        $this->actingAs($owner)->getJson(self::BASE.'/plan-catalog')->assertForbidden();

        $r = $this->actingAs($this->admin)->getJson(self::BASE.'/plan-catalog')->assertOk();
        $this->assertSame(FeatureCatalog::keys(), array_column($r->json('data.features'), 'key'));
        $this->assertSame('PKR', $r->json('data.currency'));
        foreach ($r->json('data.features') as $f) {
            $this->assertContains($f['class'], FeatureCatalog::CLASSES);
            $this->assertSame(FeatureCatalog::isPlanSelectable($f['key']), $f['plan_selectable']);
        }
    }

    public function test_create_save_publish_and_a_new_version_supersedes_the_old_one(): void
    {
        $plan = $this->makePlan();
        $this->assertSame('draft', $plan['status']);
        $this->assertNull($plan['subscribers']);
        $this->assertSame(1, $plan['draft_version']['version']);

        $published = $this->publish($plan)->assertOk()->json('data');
        $this->assertSame('published', $published['status']);
        $this->assertSame(1, $published['current_version']['version']);
        $this->assertNull($published['draft_version']);

        // A commercial edit creates a NEW draft; the published version stays exactly as it was.
        $this->actingAs($this->admin)->putJson(self::BASE.'/subscription-plans/'.$plan['id'].'/draft', $this->draft(['name' => 'Plan A v2', 'price_minor' => 300000, 'change_reason' => 'Price rise']))->assertOk()
            ->assertJsonPath('data.current_version.price_minor', 250000)->assertJsonPath('data.draft_version.price_minor', 300000)->assertJsonPath('data.draft_version.version', 2);
        $plan2 = $this->actingAs($this->admin)->getJson(self::BASE.'/subscription-plans/'.$plan['id'])->json('data');
        $this->publish($plan2, 'Price change')->assertOk()->assertJsonPath('data.current_version.version', 2);

        $versions = SubscriptionPlanVersion::query()->where('plan_id', $plan['id'])->orderBy('version')->get();
        $this->assertSame(['superseded', 'published'], $versions->pluck('status')->all());
        $this->assertSame(250000, $versions[0]->price_minor, 'the superseded version keeps its own price');
        $this->assertSame(2, CommercialPlatformPolicyAudit::query()->where('action', 'plan.published')->count());
    }

    public function test_publish_rules_price_name_selectability_and_limits(): void
    {
        $this->publish($this->makePlan('p1', ['price_minor' => 0]))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_PRICE_INVALID');
        $this->publish($this->makePlan('p2', ['name' => '']))->assertStatus(422)->assertJsonPath('error.code', 'PLAN_NAME_REQUIRED');

        // Opt-in, mandatory-as-choice excluded, unavailable and unreleased features are never plan choices.
        $r = $this->publish($this->makePlan('p3', ['features' => ['broadcast', 'baileys_gateway']]))->assertStatus(422);
        $r->assertJsonPath('error.code', 'PLAN_FEATURE_NOT_SELECTABLE');
        $this->assertEqualsCanonicalizing(['broadcast', 'baileys_gateway'], $r->json('error.details.features'));

        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', ['slug' => 'p4', 'internal_name' => 'x', 'draft' => $this->draft(['features' => ['not_a_feature']])])
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_FEATURE_NOT_SELECTABLE');
        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', ['slug' => 'p5', 'internal_name' => 'x', 'draft' => $this->draft(['limits' => ['made_up' => 5]])])
            ->assertStatus(422)->assertJsonPath('error.code', 'PLAN_LIMIT_INVALID');
        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', ['slug' => 'Bad Slug', 'internal_name' => 'x'])->assertStatus(422)->assertJsonPath('error.code', 'PLAN_SLUG_INVALID');
    }

    public function test_dependencies_are_validated_at_publish_and_a_complete_plan_publishes_and_is_listed(): void
    {
        $r = $this->publish($this->makePlan('deps', ['features' => ['knowledge_faqs', 'order_placement']]))->assertStatus(422);
        $r->assertJsonPath('error.code', 'PLAN_FEATURE_DEPENDENCY_MISSING');
        $this->assertEqualsCanonicalizing(
            [['feature' => 'knowledge_faqs', 'requires' => ['ai_bot']], ['feature' => 'order_placement', 'requires' => ['ai_bot']]],
            $r->json('error.details.missing'),
        );

        $ok = $this->makePlan('deps-ok', ['features' => ['order_placement', 'knowledge_faqs', 'ai_bot', 'meta_cloud_api', 'whatsapp_gateway', 'web_ordering', 'public_storefront']]);
        $this->publish($ok)->assertOk();
        $listed = collect($this->getJson('/api/v1/public/subscription-plans')->json('data.plans.0.features'))->pluck('key')->all();
        foreach (['ai_bot', 'knowledge_faqs', 'order_placement', 'web_ordering', 'catalog_sync', 'meta_cloud_api'] as $key) {
            $this->assertContains($key, $listed);
        }
        foreach (['voice_ordering', 'baileys_gateway', 'broadcast', 'table_ordering', 'analytics'] as $key) {
            $this->assertNotContains($key, $listed, "{$key} is not advertised for this plan");
        }
    }

    public function test_always_included_features_are_normalised_out_of_the_stored_draft(): void
    {
        $plan = $this->makePlan('norm', ['features' => ['catalog_sync', 'voice_ordering']]);
        $this->assertSame([], $plan['draft_version']['features'], 'mandatory and included features are never stored as choices');
    }

    public function test_a_second_publish_of_the_same_draft_is_refused(): void
    {
        $plan = $this->makePlan('twice');
        $this->publish($plan)->assertOk();
        $this->publish($plan)->assertStatus(409)->assertJsonPath('error.code', 'PLAN_VERSION_NOT_DRAFT');
        $this->assertSame(1, SubscriptionPlanVersion::query()->where('plan_id', $plan['id'])->where('status', 'published')->count());
    }

    public function test_slug_is_unique_and_frozen_after_first_publish(): void
    {
        $plan = $this->makePlan('frozen');
        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans', ['slug' => 'frozen', 'internal_name' => 'dup'])->assertStatus(409)->assertJsonPath('error.code', 'PLAN_SLUG_TAKEN');
        $this->publish($plan)->assertOk();

        $this->expectException(QueryException::class);
        DB::table('subscription_plans')->where('id', $plan['id'])->update(['slug' => 'renamed']);
    }

    public function test_only_a_never_published_plan_can_be_deleted(): void
    {
        $never = $this->makePlan('never');
        $this->actingAs($this->admin)->deleteJson(self::BASE.'/subscription-plans/'.$never['id'])->assertOk();
        $this->assertDatabaseMissing('subscription_plans', ['id' => $never['id']]);
        $this->assertDatabaseMissing('subscription_plan_versions', ['plan_id' => $never['id']]);

        $live = $this->makePlan('live');
        $this->publish($live)->assertOk();
        $this->actingAs($this->admin)->deleteJson(self::BASE.'/subscription-plans/'.$live['id'])->assertStatus(409)->assertJsonPath('error.code', 'PLAN_ALREADY_PUBLISHED');
        $this->assertDatabaseHas('subscription_plans', ['id' => $live['id']]);
    }

    public function test_archive_hides_the_plan_publicly_and_restore_brings_it_back(): void
    {
        $plan = $this->makePlan('arch');
        $this->publish($plan)->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/public/subscription-plans')->json('data.plans'));

        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans/'.$plan['id'].'/archive', ['reason' => 'Retired'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->assertCount(0, $this->getJson('/api/v1/public/subscription-plans')->json('data.plans'));
        $this->actingAs($this->admin)->putJson(self::BASE.'/subscription-plans/'.$plan['id'].'/draft', $this->draft())->assertStatus(409)->assertJsonPath('error.code', 'PLAN_ARCHIVED');
        $this->assertSame('published', SubscriptionPlanVersion::query()->where('plan_id', $plan['id'])->value('status'), 'archiving never touches versions');

        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans/'.$plan['id'].'/restore', ['reason' => 'Back on sale'])->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertCount(1, $this->getJson('/api/v1/public/subscription-plans')->json('data.plans'));
    }

    public function test_public_api_lists_only_published_public_plans_with_catalog_labels_and_no_internal_fields(): void
    {
        $pub = $this->makePlan('pub', ['name' => 'Public one']);
        $this->publish($pub)->assertOk();
        $priv = $this->makePlan('priv', ['name' => 'Private one'], 'private');
        $this->publish($priv)->assertOk();
        $this->makePlan('unpublished', ['name' => 'Draft only']);   // draft, public visibility

        $r = $this->getJson('/api/v1/public/subscription-plans')->assertOk();
        $plans = $r->json('data.plans');
        $this->assertSame(['pub'], array_column($plans, 'slug'));
        $this->assertSame(['slug', 'version', 'name', 'description', 'price', 'features', 'limits', 'is_recommended', 'display_order'], array_keys($plans[0]));
        $this->assertSame(['amount_minor' => 250000, 'currency' => 'PKR', 'interval' => 'month'], $plans[0]['price']);
        foreach ($plans[0]['features'] as $f) {
            $this->assertSame(FeatureCatalog::FEATURES[$f['key']]['name'], $f['label']);
            $this->assertNotSame(FeatureCatalog::CLASS_UNAVAILABLE, FeatureCatalog::featureClass($f['key']));
            $this->assertNotSame(FeatureCatalog::CLASS_OPT_IN, FeatureCatalog::featureClass($f['key']));
        }
        $this->assertStringNotContainsString('Internal', $r->getContent());
        $this->assertStringNotContainsString('subscribers', $r->getContent());
        $r->assertHeader('Cache-Control', 'max-age=300, public');
    }

    public function test_etag_changes_on_every_public_change_and_a_match_returns_304(): void
    {
        $first = $this->getJson('/api/v1/public/subscription-plans')->assertOk();
        $etag0 = $first->headers->get('ETag');
        $this->assertNotEmpty($etag0);
        $this->getJson('/api/v1/public/subscription-plans', ['If-None-Match' => $etag0])->assertStatus(304);

        $plan = $this->makePlan('etag');
        $this->assertSame($etag0, $this->getJson('/api/v1/public/subscription-plans')->headers->get('ETag'), 'a draft changes nothing public');
        $this->publish($plan)->assertOk();
        $etag1 = $this->getJson('/api/v1/public/subscription-plans')->headers->get('ETag');
        $this->assertNotSame($etag0, $etag1);
        $this->getJson('/api/v1/public/subscription-plans', ['If-None-Match' => $etag0])->assertOk();
        $this->getJson('/api/v1/public/subscription-plans', ['If-None-Match' => $etag1])->assertStatus(304);

        $patch = fn (array $body) => $this->actingAs($this->admin)->patchJson(self::BASE.'/subscription-plans/'.$plan['id'], $body + ['reason' => 'Presentation change'])->assertOk();
        $seen = [$etag1];
        foreach ([['display_order' => 5], ['visibility' => 'private'], ['visibility' => 'public'], ['is_recommended' => true]] as $change) {
            $patch($change);
            $etag = $this->getJson('/api/v1/public/subscription-plans')->headers->get('ETag');
            $this->assertNotContains($etag, $seen, 'every public change moves the ETag: '.json_encode($change));
            $seen[] = $etag;
        }
    }

    public function test_recommended_is_exclusive_and_cleared_when_the_plan_stops_qualifying(): void
    {
        $a = $this->makePlan('rec-a');
        $b = $this->makePlan('rec-b');
        $this->publish($a)->assertOk();
        $this->publish($b)->assertOk();
        $rec = fn (array $p, bool $on) => $this->actingAs($this->admin)->patchJson(self::BASE.'/subscription-plans/'.$p['id'], ['is_recommended' => $on, 'reason' => 'Marketing'])->assertOk();

        $rec($a, true);
        $rec($b, true);
        $this->assertSame(['rec-b'], SubscriptionPlan::query()->where('is_recommended', true)->pluck('slug')->all());

        $this->actingAs($this->admin)->patchJson(self::BASE.'/subscription-plans/'.$b['id'], ['visibility' => 'private', 'reason' => 'Make private'])->assertOk()->assertJsonPath('data.is_recommended', false);
        $this->assertSame(0, SubscriptionPlan::query()->where('is_recommended', true)->count());

        $draftOnly = $this->makePlan('rec-draft');
        $this->actingAs($this->admin)->patchJson(self::BASE.'/subscription-plans/'.$draftOnly['id'], ['is_recommended' => true, 'reason' => 'Try'])->assertStatus(422)->assertJsonPath('error.code', 'PLAN_NOT_RECOMMENDABLE');

        $this->expectException(QueryException::class);   // the database allows at most one recommended plan, whatever the application does
        DB::table('subscription_plans')->whereIn('id', [$a['id'], $b['id']])->update(['is_recommended' => true]);
    }

    public function test_a_reason_is_required_for_every_state_change_and_is_audited(): void
    {
        $plan = $this->makePlan('audited');
        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans/'.$plan['id'].'/publish', ['version_id' => $plan['draft_version']['id']])->assertStatus(422);
        $this->publish($plan, 'Launch the audited plan')->assertOk();
        $this->actingAs($this->admin)->patchJson(self::BASE.'/subscription-plans/'.$plan['id'], ['display_order' => 3])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(self::BASE.'/subscription-plans/'.$plan['id'].'/archive', [])->assertStatus(422);

        $audit = CommercialPlatformPolicyAudit::query()->where('action', 'plan.published')->sole();
        $this->assertSame('Launch the audited plan', $audit->reason);
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('audited', $audit->new_values['plan']);
    }

    public function test_plans_do_not_touch_any_restaurant_billing_state(): void
    {
        $before = [DB::table('business_commercial_models')->count(), DB::table('plans')->count(), DB::table('business_wallets')->count()];
        $plan = $this->makePlan('isolated');
        $this->publish($plan)->assertOk();
        $this->assertSame($before, [DB::table('business_commercial_models')->count(), DB::table('plans')->count(), DB::table('business_wallets')->count()]);
    }
}

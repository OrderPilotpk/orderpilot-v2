<?php

namespace Tests\Feature\MonthlyPhase2;

use App\Models\Business;
use App\Models\CommercialAuditRecord;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\MonthlyPhase1\MonthlyFixtures;
use Tests\TestCase;

/** Override hardening (spec §7.6): validated keys, required reasons, immutable audit, PAYG compatibility, read-only audit command. */
class FeatureOverrideHardeningTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    private User $admin;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->business = $this->makeBusiness();
        $this->markPrepaid($this->business);
    }

    private function override(array $body)
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/superadmin/businesses/'.$this->business->id.'/features', $body);
    }

    public function test_an_unknown_key_is_refused_and_nothing_is_stored_or_audited(): void
    {
        $this->override(['feature_key' => 'web_orderng', 'admin_override' => false, 'reason' => 'typo'])->assertStatus(422)->assertJsonPath('error.code', 'FEATURE_NOT_OVERRIDABLE');
        $this->assertArrayNotHasKey('feature_overrides', (array) $this->business->fresh()->metadata);
        $this->assertSame(0, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $this->business->id)->count());
    }

    public function test_catalog_features_and_the_technical_keys_are_allowed(): void
    {
        foreach (['web_ordering', 'analytics', 'ai_kernel', 'ai_efficient_model'] as $key) {
            $this->override(['feature_key' => $key, 'admin_override' => true, 'reason' => 'Support request'])->assertOk()->assertJsonPath('data.override', true);
        }
    }

    public function test_a_reason_is_required_to_set_and_the_decision_must_be_explicit(): void
    {
        $this->override(['feature_key' => 'analytics', 'admin_override' => false])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR')->assertJsonStructure(['error' => ['details' => ['reason']]]);
        $this->override(['feature_key' => 'analytics', 'admin_override' => false, 'reason' => 'x'])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_ERROR')->assertJsonStructure(['error' => ['details' => ['reason']]]);
        $this->override(['feature_key' => 'analytics', 'reason' => 'forgot the decision'])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['admin_override']]]);
        $this->assertArrayNotHasKey('feature_overrides', (array) $this->business->fresh()->metadata);
    }

    public function test_every_change_is_audited_with_actor_reason_and_old_and_new_values(): void
    {
        $this->override(['feature_key' => 'analytics', 'admin_override' => false, 'reason' => 'Abuse of reports'])->assertOk();
        $this->override(['feature_key' => 'analytics', 'admin_override' => true, 'reason' => 'Appeal accepted'])->assertOk();
        $this->override(['feature_key' => 'analytics', 'admin_override' => null])->assertOk();

        $records = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $this->business->id)->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(3, $records);
        $byReason = $records->keyBy('reason');
        $this->assertSame('feature_override.set', $byReason['Abuse of reports']->action);
        $this->assertNull($byReason['Abuse of reports']->old_values);
        $this->assertFalse($byReason['Abuse of reports']->new_values['enabled']);
        $this->assertFalse($byReason['Appeal accepted']->old_values['enabled']);
        $this->assertTrue($byReason['Appeal accepted']->new_values['enabled']);
        $this->assertSame('feature_override.cleared', $byReason['Override cleared']->action);
        $this->assertNull($byReason['Override cleared']->new_values);
        $this->assertSame((string) $this->admin->id, $records->first()->actor_id);
        $this->assertSame('analytics', $records->first()->reference);
    }

    public function test_audit_records_cannot_be_changed_on_any_write_path(): void
    {
        $this->override(['feature_key' => 'analytics', 'admin_override' => false, 'reason' => 'Keep forever'])->assertOk();
        $record = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $this->business->id)->sole();

        foreach ([
            fn () => $record->update(['reason' => 'rewritten']),
            fn () => CommercialAuditRecord::withoutGlobalScopes()->whereKey($record->id)->update(['reason' => 'rewritten']),
            fn () => DB::table('commercial_audit_records')->where('id', $record->id)->update(['reason' => 'rewritten']),
            fn () => DB::update('update commercial_audit_records set reason = ? where id = ?', ['rewritten', $record->id]),
            fn () => CommercialAuditRecord::withoutEvents(fn () => CommercialAuditRecord::withoutGlobalScopes()->whereKey($record->id)->update(['reason' => 'rewritten'])),
        ] as $i => $write) {
            try {
                $write();
                $this->fail("audit update path #{$i} was accepted");
            } catch (QueryException|\LogicException $e) {
                $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
            }
        }
        $this->assertSame('Keep forever', DB::table('commercial_audit_records')->where('id', $record->id)->value('reason'));
    }

    public function test_a_stale_stored_key_can_be_cleared_but_never_written(): void
    {
        $this->business->update(['metadata' => ['feature_overrides' => ['legacy_typo' => ['enabled' => false, 'reason' => 'old', 'updated_at' => now()->toIso8601String()]]]]);

        $this->override(['feature_key' => 'legacy_typo', 'admin_override' => true, 'reason' => 'try to write'])->assertStatus(422);
        $this->override(['feature_key' => 'legacy_typo', 'admin_override' => null])->assertOk();
        $this->assertArrayNotHasKey('legacy_typo', (array) ($this->business->fresh()->metadata['feature_overrides'] ?? []));
    }

    public function test_payg_semantics_are_unchanged_a_switch_off_denies_and_force_on_grants_nothing_extra(): void
    {
        $this->override(['feature_key' => 'analytics', 'admin_override' => false, 'reason' => 'Support case'])->assertOk();
        $this->assertFalse($this->business->fresh()->hasFeature('analytics'));
        $this->override(['feature_key' => 'analytics', 'admin_override' => null])->assertOk();
        $this->assertTrue($this->business->fresh()->hasFeature('analytics'));
        $this->override(['feature_key' => 'broadcast', 'admin_override' => true, 'reason' => 'Trial marketing'])->assertOk();
        $this->assertFalse($this->business->fresh()->hasFeature('broadcast'), 'an unavailable feature is never enabled by an override');
    }

    public function test_the_audit_command_is_read_only_and_reports_stale_newly_enforced_and_reasonless_overrides(): void
    {
        $other = $this->makeBusiness();
        $this->business->update(['metadata' => ['feature_overrides' => [
            'legacy_typo' => ['enabled' => false, 'reason' => 'old', 'updated_at' => 'x'],
            'web_ordering' => ['enabled' => false, 'reason' => '', 'updated_at' => 'x'],
            'analytics' => true,
        ]]]);
        $other->update(['metadata' => ['feature_overrides' => ['ai_kernel' => ['enabled' => true, 'reason' => 'ok', 'updated_at' => 'x']]]]);
        $before = DB::table('businesses')->orderBy('id')->pluck('metadata', 'id')->all();

        Artisan::call('commercial:audit-feature-overrides', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(4, $report['overrides_total']);
        $this->assertSame([['business_id' => $this->business->id, 'key' => 'legacy_typo', 'enabled' => false]], $report['stale_keys']);
        $this->assertCount(1, $report['switch_offs_newly_enforced']);
        $this->assertSame(['business_id' => $this->business->id, 'key' => 'web_ordering', 'reason' => ''], array_intersect_key($report['switch_offs_newly_enforced'][0], array_flip(['business_id', 'key', 'reason'])));
        $this->assertContains($report['switch_offs_newly_enforced'][0]['cohort'], ['monthly', 'payg', 'legacy_weekly']);
        $this->assertStringContainsString('web ordering', $report['switch_offs_newly_enforced'][0]['newly_restricted_surfaces']);
        $this->assertSame(2, $report['overrides_without_reason']);
        $this->assertSame($before, DB::table('businesses')->orderBy('id')->pluck('metadata', 'id')->all(), 'the command writes nothing');
    }

    public function test_the_config_report_lists_every_monthly_control_off_by_default(): void
    {
        $report = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/prepaid/config')->assertOk()->json('data');
        $items = collect($report['items'])->keyBy('key');
        foreach (['COMMERCIAL_MONTHLY_ONBOARDING_ENABLED', 'COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED', 'COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED', 'COMMERCIAL_MONTHLY_SERVICING_ENABLED'] as $key) {
            $this->assertSame('off', $items[$key]['state'], $key);
        }
        $this->assertSame('off', $items['COMMERCIAL_MONTHLY_NOTICES_MODE']['state']);
        $this->assertArrayHasKey('plan_selectable_features', $report['facts']);
        $this->assertSame(0, $report['facts']['subscription_plans_published']);
    }
}

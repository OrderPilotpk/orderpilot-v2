<?php

namespace Tests\Feature;

use App\Models\CommercialPlatformPolicyAudit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialPlatformPolicyAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertUnauthorized();
    }

    public function test_normal_tenant_or_regular_user_gets_forbidden(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);

        $this->actingAs($user)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertForbidden();
    }

    public function test_superadmin_can_list_empty_platform_setup_audit_history(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertOk();

        $response->assertJsonPath('data', []);
        $response->assertJsonPath('meta.total', 0);
        $response->assertJsonPath('meta.current_page', 1);
    }

    public function test_superadmin_can_list_policy_update_and_receiving_account_audits_newest_first(): void
    {
        $admin = User::factory()->create([
            'is_superadmin' => true,
            'name' => 'Super Admin Person',
            'email' => 'superadmin@example.com',
        ]);

        // 1. Policy update
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Configure initial baseline rate and terms',
                'default_rate_basis_points' => 300,
                'default_billable_sources' => ['whatsapp_ai', 'web'],
                'default_eligible_components' => ['items'],
                'default_discount_treatment' => 'after_discount',
                'payment_terms_days' => 10,
            ])
            ->assertOk();

        // Advance time slightly
        Carbon::setTestNow(now()->addMinutes(5));

        // 2. Receiving account creation
        $resCreate = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Add primary Meezan bank account',
                'method' => 'bank_transfer',
                'label' => 'Meezan Bank Ops',
                'provider_name' => 'Meezan Bank',
                'account_title' => 'OrderPilot Pvt Ltd',
                'account_number' => '0102030405',
                'iban' => 'PK36MEZN0001020304050607',
                'display_order' => 1,
            ])
            ->assertCreated();

        $accountId = $resCreate->json('data.id');

        Carbon::setTestNow(now()->addMinutes(10));

        // 3. Receiving account update (deactivation)
        $this->actingAs($admin)
            ->patchJson("/api/v1/superadmin/commercial-billing/setup/receiving-accounts/{$accountId}", [
                'reason' => 'Temporary deactivation for maintenance',
                'is_active' => false,
            ])
            ->assertOk();

        // Fetch setup audit
        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertOk();

        $data = $response->json('data');
        $this->assertCount(3, $data);

        // Newest first check:
        // Index 0: deactivation
        $this->assertSame('receiving_account_deactivated', $data[0]['action']);
        $this->assertSame('Temporary deactivation for maintenance', $data[0]['reason']);
        $this->assertSame($admin->id, $data[0]['actor_id']);
        $this->assertSame('Super Admin Person', $data[0]['actor']['name']);
        $this->assertSame('superadmin@example.com', $data[0]['actor']['email']);
        $this->assertFalse($data[0]['after']['is_active']);
        $this->assertTrue($data[0]['before']['is_active']);

        // Index 1: creation
        $this->assertSame('receiving_account_created', $data[1]['action']);
        $this->assertSame('Add primary Meezan bank account', $data[1]['reason']);
        $this->assertNull($data[1]['before']);
        $this->assertSame('bank_transfer', $data[1]['after']['method']);
        $this->assertSame('Meezan Bank', $data[1]['after']['provider_name']);

        // Index 2: policy update
        $this->assertSame('policy_updated', $data[2]['action']);
        $this->assertSame('Configure initial baseline rate and terms', $data[2]['reason']);
        $this->assertSame(300, $data[2]['after']['default_rate_basis_points']);
        $this->assertSame(10, $data[2]['after']['payment_terms_days']);
    }

    public function test_deleted_or_null_actor_resolves_to_null_actor(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $temporaryUser = User::factory()->create([
            'name' => 'Temporary Operator',
            'email' => 'operator@example.com',
        ]);
        $tempUserId = $temporaryUser->id;

        CommercialPlatformPolicyAudit::create([
            'id' => (string) Str::uuid(),
            'action' => 'policy_updated',
            'reason' => 'Audited before user was removed',
            'actor_id' => $tempUserId,
            'old_values' => ['payment_terms_days' => 7],
            'new_values' => ['payment_terms_days' => 14],
            'created_at' => now()->subHour(),
        ]);

        // Null actor entry (system/unattributed)
        CommercialPlatformPolicyAudit::create([
            'id' => (string) Str::uuid(),
            'action' => 'policy_updated',
            'reason' => 'System default initialization',
            'actor_id' => null,
            'old_values' => null,
            'new_values' => ['pdf_generation_enabled' => false],
            'created_at' => now()->subMinutes(30),
        ]);

        // Delete the temporary user
        $temporaryUser->delete();

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertOk();

        $data = $response->json('data');
        $this->assertCount(2, $data);

        // System entry (null actor_id)
        $this->assertSame('System default initialization', $data[0]['reason']);
        $this->assertNull($data[0]['actor_id']);
        $this->assertNull($data[0]['actor']);

        // Deleted user entry (actor_id set before deletion, null after FK cascade or missing)
        $this->assertSame('Audited before user was removed', $data[1]['reason']);
        $this->assertNull($data[1]['actor']);
    }

    public function test_pagination_and_per_page_limits(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        for ($i = 1; $i <= 15; $i++) {
            CommercialPlatformPolicyAudit::create([
                'id' => (string) Str::uuid(),
                'action' => 'policy_updated',
                'reason' => "Audit entry #{$i}",
                'actor_id' => $admin->id,
                'old_values' => ['payment_terms_days' => $i],
                'new_values' => ['payment_terms_days' => $i + 1],
                'created_at' => now()->subMinutes(20 - $i),
            ]);
        }

        $resPage1 = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit?per_page=5&page=1')
            ->assertOk();

        $this->assertCount(5, $resPage1->json('data'));
        $this->assertSame(15, $resPage1->json('meta.total'));
        $this->assertSame(1, $resPage1->json('meta.current_page'));
        $this->assertSame(3, $resPage1->json('meta.last_page'));
        $this->assertSame(5, $resPage1->json('meta.per_page'));
        // Newest entry is #15
        $this->assertSame('Audit entry #15', $resPage1->json('data.0.reason'));

        $resPage2 = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit?per_page=5&page=2')
            ->assertOk();

        $this->assertCount(5, $resPage2->json('data'));
        $this->assertSame(2, $resPage2->json('meta.current_page'));
        $this->assertSame('Audit entry #10', $resPage2->json('data.0.reason'));
    }

    public function test_response_payload_does_not_contain_secret_or_unrelated_credentials(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Add bank destination',
                'method' => 'bank_transfer',
                'label' => 'Standard Chartered Ops',
                'provider_name' => 'Standard Chartered',
                'account_title' => 'OrderPilot Main Account',
                'account_number' => '1234567890',
                'iban' => 'PK36SCBL0000001234567890',
            ])
            ->assertCreated();

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/audit')
            ->assertOk();

        $entry = $response->json('data.0');

        $this->assertArrayHasKey('id', $entry);
        $this->assertArrayHasKey('action', $entry);
        $this->assertArrayHasKey('reason', $entry);
        $this->assertArrayHasKey('actor_id', $entry);
        $this->assertArrayHasKey('actor', $entry);
        $this->assertArrayHasKey('before', $entry);
        $this->assertArrayHasKey('after', $entry);
        $this->assertArrayHasKey('created_at', $entry);

        // Ensure no sensitive or leaked fields
        $jsonString = json_encode($entry);
        $this->assertStringNotContainsString('password', $jsonString);
        $this->assertStringNotContainsString('api_key', $jsonString);
        $this->assertStringNotContainsString('secret', $jsonString);
        $this->assertStringNotContainsString('token', $jsonString);
        $this->assertStringNotContainsString('mpin', $jsonString);
        $this->assertStringNotContainsString('otp', $jsonString);
    }
}

<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialReceivingAccountService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\CommercialReceivingAccount;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialReceivingAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_get_returns_empty_list_initially(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts')
            ->assertOk();

        $response->assertJsonPath('data', []);
    }

    public function test_superadmin_can_create_valid_bank_destination(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Adding primary Meezan bank receiving account',
                'method' => 'bank_transfer',
                'label' => 'Meezan Corporate Account',
                'provider_name' => 'Meezan Bank',
                'account_title' => 'OrderPilot Technologies Pvt Ltd',
                'account_number' => '01020304050607',
                'iban' => 'PK64MEZN0001020304050607',
                'instructions' => 'Please include statement COM reference in description.',
                'display_order' => 1,
            ])
            ->assertStatus(201);

        $response->assertJsonPath('data.method', 'bank_transfer');
        $response->assertJsonPath('data.provider_name', 'Meezan Bank');
        $response->assertJsonPath('data.account_title', 'OrderPilot Technologies Pvt Ltd');
        $response->assertJsonPath('data.is_active', true);
        $response->assertJsonPath('data.display_order', 1);

        $this->assertDatabaseHas('commercial_receiving_accounts', [
            'method' => 'bank_transfer',
            'provider_name' => 'Meezan Bank',
            'account_title' => 'OrderPilot Technologies Pvt Ltd',
            'is_active' => true,
        ]);

        $audit = CommercialPlatformPolicyAudit::latest('created_at')->first();
        $this->assertNotNull($audit);
        $this->assertSame('receiving_account_created', $audit->action);
        $this->assertSame('Adding primary Meezan bank receiving account', $audit->reason);
        $this->assertSame('OrderPilot Technologies Pvt Ltd', $audit->new_values['account_title']);
    }

    public function test_superadmin_can_create_valid_raast_destination(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Adding instant Raast receiving alias',
                'method' => 'raast',
                'label' => 'OrderPilot Raast Direct',
                'account_title' => 'OrderPilot Tech',
                'raast_id' => '03001234567',
                'instructions' => 'Instant Raast P2M/P2P settlement',
            ])
            ->assertStatus(201);

        $response->assertJsonPath('data.method', 'raast');
        $response->assertJsonPath('data.raast_id', '03001234567');
        $response->assertJsonPath('data.is_active', true);
    }

    public function test_superadmin_can_create_valid_wallet_destinations(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Easypaisa
        $res1 = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Adding Easypaisa merchant wallet',
                'method' => 'easypaisa',
                'label' => 'OrderPilot Easypaisa',
                'provider_name' => 'Easypaisa',
                'account_title' => 'OrderPilot Technologies',
                'account_number' => '03451122334',
            ])
            ->assertStatus(201);

        $res1->assertJsonPath('data.method', 'easypaisa');
        $res1->assertJsonPath('data.account_number', '03451122334');

        // JazzCash
        $res2 = $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Adding JazzCash corporate wallet',
                'method' => 'jazzcash',
                'label' => 'OrderPilot JazzCash',
                'provider_name' => 'JazzCash',
                'account_title' => 'OrderPilot Technologies',
                'account_number' => '03019988776',
            ])
            ->assertStatus(201);

        $res2->assertJsonPath('data.method', 'jazzcash');
        $res2->assertJsonPath('data.account_number', '03019988776');
    }

    public function test_method_specific_validation_rejects_unusable_destinations(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Invalid method
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Testing crypto method',
                'method' => 'crypto',
                'label' => 'Crypto Wallet',
                'account_title' => 'OrderPilot',
            ])
            ->assertStatus(422);

        // Bank without provider_name
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Testing bank without provider',
                'method' => 'bank_transfer',
                'label' => 'Bank Destination',
                'account_title' => 'OrderPilot',
                'account_number' => '12345678',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_PROVIDER_REQUIRED: Provider/Bank name is required for bank transfer.');

        // Bank without account_number and without IBAN
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Testing bank without identifiers',
                'method' => 'bank_transfer',
                'label' => 'Bank Destination',
                'provider_name' => 'Habib Bank',
                'account_title' => 'OrderPilot',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_BANK_DETAILS_REQUIRED: Bank transfer receiving accounts require either an account number or IBAN.');

        // Raast without raast_id
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Testing raast without raast_id',
                'method' => 'raast',
                'label' => 'Raast Destination',
                'account_title' => 'OrderPilot',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_RAAST_ID_REQUIRED: Raast receiving accounts require a valid Raast ID.');

        // Wallet without account_number
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'reason' => 'Testing wallet without number',
                'method' => 'easypaisa',
                'label' => 'Easypaisa Destination',
                'account_title' => 'OrderPilot',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_WALLET_NUMBER_REQUIRED: Wallet receiving accounts require a mobile/wallet account number.');
    }

    public function test_reason_is_required_for_create_and_update(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Missing reason on create
        $this->actingAs($admin)
            ->postJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts', [
                'method' => 'raast',
                'label' => 'Raast Account',
                'account_title' => 'OrderPilot',
                'raast_id' => '03001234567',
            ])
            ->assertStatus(422);

        // Create valid account
        $account = app(CommercialReceivingAccountService::class)->create([
            'method' => 'raast',
            'label' => 'Raast Account',
            'account_title' => 'OrderPilot',
            'raast_id' => '03001234567',
        ], 'Initial creation', $admin->id);

        // Missing reason on patch
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$account->id, [
                'label' => 'Updated Raast Label',
            ])
            ->assertStatus(422);
    }

    public function test_update_and_deactivation_are_audited_with_correct_actions(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $account = app(CommercialReceivingAccountService::class)->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Faysal Bank',
            'label' => 'Faysal Corporate',
            'account_title' => 'OrderPilot Tech',
            'account_number' => '11223344',
        ], 'Account onboarding', $admin->id);

        // Update details
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$account->id, [
                'reason' => 'Updated account title to formal company title',
                'account_title' => 'OrderPilot Technologies (Private) Limited',
            ])
            ->assertOk();

        $audit1 = CommercialPlatformPolicyAudit::where('reason', 'Updated account title to formal company title')->first();
        $this->assertNotNull($audit1);
        $this->assertSame('receiving_account_updated', $audit1->action);
        $this->assertSame('Updated account title to formal company title', $audit1->reason);
        $this->assertSame('OrderPilot Tech', $audit1->old_values['account_title']);
        $this->assertSame('OrderPilot Technologies (Private) Limited', $audit1->new_values['account_title']);

        // Deactivate account
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$account->id, [
                'reason' => 'Branch closed, deactivating account',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $audit2 = CommercialPlatformPolicyAudit::where('reason', 'Branch closed, deactivating account')->first();
        $this->assertNotNull($audit2);
        $this->assertSame('receiving_account_deactivated', $audit2->action);
        $this->assertTrue($audit2->old_values['is_active']);
        $this->assertFalse($audit2->new_values['is_active']);

        // Reactivate account
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$account->id, [
                'reason' => 'Account re-opened, reactivating',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $audit3 = CommercialPlatformPolicyAudit::where('reason', 'Account re-opened, reactivating')->first();
        $this->assertNotNull($audit3);
        $this->assertSame('receiving_account_reactivated', $audit3->action);
        $this->assertFalse($audit3->old_values['is_active']);
        $this->assertTrue($audit3->new_values['is_active']);
    }

    public function test_multiple_active_accounts_supported_with_deterministic_ordering(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $service = app(CommercialReceivingAccountService::class);

        $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Bank Alfalah',
            'label' => 'Second Priority Bank',
            'account_title' => 'OrderPilot',
            'account_number' => '2222',
            'display_order' => 10,
        ], 'Setup 2nd', $admin->id);

        $service->create([
            'method' => 'raast',
            'label' => 'Top Priority Raast',
            'account_title' => 'OrderPilot',
            'raast_id' => '03001111111',
            'display_order' => 1,
        ], 'Setup 1st', $admin->id);

        $service->create([
            'method' => 'easypaisa',
            'label' => 'Inactive Account',
            'account_title' => 'OrderPilot',
            'account_number' => '03450000000',
            'is_active' => false,
            'display_order' => 0,
        ], 'Setup inactive', $admin->id);

        // Admin sees all 3, ordered by display_order ASC
        $adminRes = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts')
            ->assertOk();

        $this->assertCount(3, $adminRes->json('data'));
        $this->assertSame('Inactive Account', $adminRes->json('data.0.label'));
        $this->assertSame('Top Priority Raast', $adminRes->json('data.1.label'));
        $this->assertSame('Second Priority Bank', $adminRes->json('data.2.label'));
    }

    public function test_tenant_owner_and_manager_can_read_only_active_accounts(): void
    {
        $business = Business::create([
            'name' => 'Receiving Test Cafe',
            'slug' => 'rec-test-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);

        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);

        $service = app(CommercialReceivingAccountService::class);
        $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Meezan Bank',
            'label' => 'Meezan Bank',
            'account_title' => 'OrderPilot Tech',
            'account_number' => '123456789',
            'iban' => 'PK64MEZN0000123456789',
            'instructions' => 'Use invoice number as reference',
            'is_active' => true,
            'display_order' => 1,
        ], 'Setup active');

        $service->create([
            'method' => 'raast',
            'label' => 'Old Raast',
            'account_title' => 'OrderPilot Tech',
            'raast_id' => '03009999999',
            'is_active' => false,
            'display_order' => 2,
        ], 'Setup inactive');

        // Owner can read active accounts
        $ownerRes = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/receiving-accounts')
            ->assertOk();

        $this->assertCount(1, $ownerRes->json('data'));
        $ownerRes->assertJsonPath('data.0.method', 'bank_transfer');
        $ownerRes->assertJsonPath('data.0.label', 'Meezan Bank');
        $ownerRes->assertJsonPath('data.0.account_title', 'OrderPilot Tech');
        $ownerRes->assertJsonPath('data.0.account_number', '123456789');
        $ownerRes->assertJsonPath('data.0.iban', 'PK64MEZN0000123456789');
        $ownerRes->assertJsonPath('data.0.instructions', 'Use invoice number as reference');

        // Verify inactive fields and platform metadata are not leaked to tenant
        $this->assertArrayNotHasKey('is_active', $ownerRes->json('data.0'));
        $this->assertArrayNotHasKey('created_at', $ownerRes->json('data.0'));
        $this->assertArrayNotHasKey('updated_at', $ownerRes->json('data.0'));

        // Manager can read active accounts
        $this->actingAs($manager)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/receiving-accounts')
            ->assertOk();

        // Operator is forbidden
        $this->actingAs($operator)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/receiving-accounts')
            ->assertForbidden();

        // Tenant cannot mutate receiving accounts
        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/receiving-accounts', ['label' => 'Fake'])
            ->assertStatus(405);
    }

    public function test_statement_finalization_snapshots_active_destinations_immutably(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Snapshot Test Cafe',
            'slug' => 'snap-test-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 300,
            'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        $service = app(CommercialReceivingAccountService::class);
        $activeAccount = $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Meezan Bank',
            'label' => 'Meezan Corporate',
            'account_title' => 'OrderPilot Ltd',
            'account_number' => '1122334455',
            'is_active' => true,
            'display_order' => 1,
        ], 'Active bank');

        $service->create([
            'method' => 'easypaisa',
            'label' => 'Inactive Wallet',
            'account_title' => 'OrderPilot Ltd',
            'account_number' => '03450000000',
            'is_active' => false,
            'display_order' => 2,
        ], 'Inactive wallet');

        $statements = app(CommercialStatementService::class);
        $start = Carbon::parse('2026-10-05 00:00:00');
        $end = Carbon::parse('2026-10-12 00:00:00');

        // Statement draft before finalization has null snapshot
        $draft = $statements->generateDraft($business->id, $start, $end);
        $this->assertNull($draft->receiving_accounts_snapshot);

        // Finalize statement
        $finalized = $statements->finalize($draft);
        $this->assertNotNull($finalized->receiving_accounts_snapshot);
        $this->assertCount(1, $finalized->receiving_accounts_snapshot);
        $this->assertSame('bank_transfer', $finalized->receiving_accounts_snapshot[0]['method']);
        $this->assertSame('1122334455', $finalized->receiving_accounts_snapshot[0]['account_number']);
        $this->assertArrayNotHasKey('is_active', $finalized->receiving_accounts_snapshot[0]);

        // Now modify the active account (change account_number and deactivate it)
        $service->update($activeAccount, [
            'account_number' => '9999999999',
            'is_active' => false,
        ], 'Decommissioning old account', $admin->id);

        // Verify statement snapshot is strictly immutable and retains historical snapshot
        $fresh = BusinessBillingStatement::find($finalized->id);
        $this->assertNotNull($fresh->receiving_accounts_snapshot);
        $this->assertSame('1122334455', $fresh->receiving_accounts_snapshot[0]['account_number']);

        // Verify read API exposes the historical snapshot for finalized statement
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $detailRes = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$finalized->id)
            ->assertOk();

        $detailRes->assertJsonPath('data.receiving_accounts_snapshot.0.account_number', '1122334455');
    }

    public function test_finalization_with_zero_configured_destinations_snapshots_empty_array(): void
    {
        $business = Business::create([
            'name' => 'Empty Destination Cafe',
            'slug' => 'empty-dest-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 300,
            'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        CommercialReceivingAccount::query()->delete();

        $statements = app(CommercialStatementService::class);
        $draft = $statements->generateDraft($business->id, Carbon::parse('2026-10-05'), Carbon::parse('2026-10-12'));
        $finalized = $statements->finalize($draft);

        $this->assertSame([], $finalized->receiving_accounts_snapshot);
    }

    public function test_historical_null_statement_snapshot_remains_null(): void
    {
        $business = Business::create([
            'name' => 'Legacy Statement Cafe',
            'slug' => 'legacy-snap-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);

        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Create historical finalized statement with receiving_accounts_snapshot = null
        $historicalStatement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'COM-HIST-0001',
            'period_start' => '2026-09-01 00:00:00',
            'period_end' => '2026-09-08 00:00:00',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
            'currency' => 'PKR',
            'gross_fee_minor' => 1000,
            'final_payable_minor' => 1000,
            'outstanding_minor' => 1000,
            'receiving_accounts_snapshot' => null,
            'finalized_at' => '2026-09-08 01:00:00',
            'due_at' => '2026-09-15 01:00:00',
        ]);

        $res = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$historicalStatement->id)
            ->assertOk();

        // Must remain null, never backfilled
        $res->assertJsonPath('data.receiving_accounts_snapshot', null);
    }

    public function test_method_switch_from_bank_transfer_to_raast_with_valid_raast_id_clears_old_bank_identifiers(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $service = app(CommercialReceivingAccountService::class);

        $bankAccount = $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Standard Chartered',
            'label' => 'SCB Settlement Account',
            'account_title' => 'OrderPilot Tech',
            'account_number' => '987654321',
            'iban' => 'PK36SCBL0000009876543210',
        ], 'Initial SCB setup', $admin->id);

        // Switch to Raast with valid raast_id
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$bankAccount->id, [
                'reason' => 'Migrating settlement destination to Raast direct',
                'method' => 'raast',
                'raast_id' => '03007654321',
            ])
            ->assertOk()
            ->assertJsonPath('data.method', 'raast')
            ->assertJsonPath('data.raast_id', '03007654321')
            ->assertJsonPath('data.account_number', null)
            ->assertJsonPath('data.iban', null);

        $fresh = CommercialReceivingAccount::find($bankAccount->id);
        $this->assertSame('raast', $fresh->method);
        $this->assertSame('03007654321', $fresh->raast_id);
        $this->assertNull($fresh->account_number);
        $this->assertNull($fresh->iban);
    }

    public function test_method_switch_from_bank_transfer_to_raast_without_raast_id_fails_and_keeps_row_unchanged(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $service = app(CommercialReceivingAccountService::class);

        $bankAccount = $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Habib Metropolitan',
            'label' => 'Habib Metro',
            'account_title' => 'OrderPilot Tech',
            'account_number' => '55443322',
            'iban' => 'PK12HABB0000005544332211',
        ], 'Initial Habib setup', $admin->id);

        // Attempt switch to Raast without supplying raast_id
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$bankAccount->id, [
                'reason' => 'Invalid switch to Raast without id',
                'method' => 'raast',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_RAAST_ID_REQUIRED: Raast receiving accounts require a valid Raast ID.');

        $fresh = CommercialReceivingAccount::find($bankAccount->id);
        $this->assertSame('bank_transfer', $fresh->method);
        $this->assertSame('55443322', $fresh->account_number);
        $this->assertSame('PK12HABB0000005544332211', $fresh->iban);
    }

    public function test_clearing_last_bank_identifier_on_bank_transfer_fails_and_keeps_row_unchanged(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $service = app(CommercialReceivingAccountService::class);

        // Bank account with only account_number and no IBAN
        $bankAccount = $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Bank of Punjab',
            'label' => 'BOP Account',
            'account_title' => 'OrderPilot Tech',
            'account_number' => '12345678',
            'iban' => null,
        ], 'Initial BOP setup', $admin->id);

        // Attempt clearing account_number to null (leaving both account_number and iban null)
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$bankAccount->id, [
                'reason' => 'Attempting to clear sole identifier',
                'account_number' => null,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_RECEIVING_ACCOUNT_BANK_DETAILS_REQUIRED: Bank transfer receiving accounts require either an account number or IBAN.');

        $fresh = CommercialReceivingAccount::find($bankAccount->id);
        $this->assertSame('12345678', $fresh->account_number);
    }

    public function test_method_switch_from_raast_to_easypaisa_with_valid_account_number_clears_raast_id(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $service = app(CommercialReceivingAccountService::class);

        $raastAccount = $service->create([
            'method' => 'raast',
            'label' => 'Primary Raast',
            'account_title' => 'OrderPilot Tech',
            'raast_id' => '03001234567',
        ], 'Raast setup', $admin->id);

        // Switch to Easypaisa with valid account_number
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/receiving-accounts/'.$raastAccount->id, [
                'reason' => 'Switching from Raast to Easypaisa wallet',
                'method' => 'easypaisa',
                'account_number' => '03459876543',
                'provider_name' => 'Easypaisa',
            ])
            ->assertOk()
            ->assertJsonPath('data.method', 'easypaisa')
            ->assertJsonPath('data.account_number', '03459876543')
            ->assertJsonPath('data.raast_id', null)
            ->assertJsonPath('data.iban', null);

        $fresh = CommercialReceivingAccount::find($raastAccount->id);
        $this->assertSame('easypaisa', $fresh->method);
        $this->assertSame('03459876543', $fresh->account_number);
        $this->assertNull($fresh->raast_id);
    }

    public function test_statement_snapshot_regression_after_method_switch_preserves_old_snapshot(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Switch Regression Cafe',
            'slug' => 'switch-reg-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 300,
            'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        $service = app(CommercialReceivingAccountService::class);
        $account = $service->create([
            'method' => 'bank_transfer',
            'provider_name' => 'Allied Bank',
            'label' => 'ABL Settlement',
            'account_title' => 'OrderPilot Technologies',
            'account_number' => '111122223333',
            'iban' => 'PK99ABPA0000111122223333',
            'display_order' => 0,
        ], 'ABL setup', $admin->id);

        $statements = app(CommercialStatementService::class);

        // Statement 1: Finalized under original bank_transfer configuration
        $start1 = Carbon::parse('2026-10-05 00:00:00');
        $end1 = Carbon::parse('2026-10-12 00:00:00');
        $draft1 = $statements->generateDraft($business->id, $start1, $end1);
        $finalized1 = $statements->finalize($draft1);

        $this->assertSame('bank_transfer', $finalized1->receiving_accounts_snapshot[0]['method']);
        $this->assertSame('111122223333', $finalized1->receiving_accounts_snapshot[0]['account_number']);

        // Switch the account to Raast
        $service->update($account, [
            'method' => 'raast',
            'raast_id' => '03009988776',
            'label' => 'Raast Settlement',
        ], 'Migrated to Raast', $admin->id);

        // Statement 2: Finalized under new Raast configuration
        $start2 = Carbon::parse('2026-10-12 00:00:00');
        $end2 = Carbon::parse('2026-10-19 00:00:00');
        $draft2 = $statements->generateDraft($business->id, $start2, $end2);
        $finalized2 = $statements->finalize($draft2);

        // Statement 2 must have normalized Raast snapshot with null bank identifiers
        $this->assertSame('raast', $finalized2->receiving_accounts_snapshot[0]['method']);
        $this->assertSame('03009988776', $finalized2->receiving_accounts_snapshot[0]['raast_id']);
        $this->assertNull($finalized2->receiving_accounts_snapshot[0]['account_number']);
        $this->assertNull($finalized2->receiving_accounts_snapshot[0]['iban']);

        // Statement 1 must remain permanently immutable with its original bank_transfer snapshot
        $fresh1 = BusinessBillingStatement::find($finalized1->id);
        $this->assertSame('bank_transfer', $fresh1->receiving_accounts_snapshot[0]['method']);
        $this->assertSame('111122223333', $fresh1->receiving_accounts_snapshot[0]['account_number']);
        $this->assertSame('PK99ABPA0000111122223333', $fresh1->receiving_accounts_snapshot[0]['iban']);
    }
}

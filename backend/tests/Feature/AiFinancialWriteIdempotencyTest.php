<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Api\AiBillingApiService;
use App\Domain\AI\Statements\BillingStatementException;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiStatementCollection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiFinancialWriteIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_prepaid_allocation_with_same_reference_is_idempotent(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Idempotent Cafe', 'slug' => 'idempotent-cafe', 'type' => 'restaurant']);
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'prepaid',
            'currency' => 'PKR',
        ]);

        $api = app(AiBillingApiService::class);
        $accounts = app(BusinessAiBillingAccountService::class);

        // First submission: Rs 5,000 top up with reference TXN-PREPAID-001
        $entry1 = $api->addBudget($business, 5000, BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP, 'First top-up', 'TXN-PREPAID-001', 'super_admin', $user->id);
        $this->assertEquals(500000, $entry1->amount_minor);

        $snapshot1 = $accounts->snapshot($business->id);
        $this->assertEquals('5000.000000000000', $snapshot1['allocated_budget']);

        // Duplicate submission with same reference TXN-PREPAID-001 (e.g. network retry / double click)
        $entry2 = $api->addBudget($business, 5000, BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP, 'First top-up retry', 'TXN-PREPAID-001', 'super_admin', $user->id);
        $this->assertEquals($entry1->id, $entry2->id);

        $snapshot2 = $accounts->snapshot($business->id);
        // Balance must remain exactly 5000, NOT doubled to 10000
        $this->assertEquals('5000.000000000000', $snapshot2['allocated_budget']);
        $this->assertEquals(1, BusinessAiBudgetEntry::where('business_id', $business->id)->count());

        // Legitimate second transaction with DIFFERENT reference TXN-PREPAID-002
        $entry3 = $api->addBudget($business, 3000, BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP, 'Second legitimate top-up', 'TXN-PREPAID-002', 'super_admin', $user->id);
        $this->assertNotEquals($entry1->id, $entry3->id);

        $snapshot3 = $accounts->snapshot($business->id);
        $this->assertEquals('8000.000000000000', $snapshot3['allocated_budget']);
        $this->assertEquals(2, BusinessAiBudgetEntry::where('business_id', $business->id)->count());
    }

    public function test_statement_collection_recording_with_same_reference_is_idempotent(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Idempotent Diner', 'slug' => 'idempotent-diner', 'type' => 'restaurant']);
        $statement = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-IDEM-001',
            'billing_type' => 'managed_postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(),
            'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessAiBillingStatement::COLLECTION_UNPAID,
            'provider_cost_pkr' => 100.0,
            'managed_service_fee_pkr' => 10.0,
            'billable_ai_total_pkr' => 110.0,
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 11000, // Rs 110.00
            'outstanding_amount_minor' => 11000,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'diagnostics' => [],
            'finalized_at' => now()->subDays(5),
        ]);

        $collections = app(BusinessAiStatementCollectionService::class);

        // First collection: Rs 50.00 (5000 minor) with reference TXN-COLLECT-001
        $res1 = $collections->recordCollection($statement->id, 5000, 'bank_transfer', 'TXN-COLLECT-001', 'First payment', 'super_admin', $user->id);
        $this->assertEquals(5000, $res1->settled_amount_minor);
        $this->assertEquals(6000, $res1->outstanding_amount_minor);
        $this->assertEquals(BusinessAiBillingStatement::COLLECTION_PARTIALLY_PAID, $res1->collection_status);
        $this->assertEquals(1, BusinessAiStatementCollection::where('billing_statement_id', $statement->id)->count());

        // Repeated collection with same reference TXN-COLLECT-001 (e.g. browser retry)
        $res2 = $collections->recordCollection($statement->id, 5000, 'bank_transfer', 'TXN-COLLECT-001', 'First payment retry', 'super_admin', $user->id);
        // Outstanding must remain 6000, settled remains 5000
        $this->assertEquals(5000, $res2->settled_amount_minor);
        $this->assertEquals(6000, $res2->outstanding_amount_minor);
        $this->assertEquals(1, BusinessAiStatementCollection::where('billing_statement_id', $statement->id)->count());

        // Legitimate second collection with DIFFERENT reference TXN-COLLECT-002: Rs 60.00 (6000 minor)
        $res3 = $collections->recordCollection($statement->id, 6000, 'bank_transfer', 'TXN-COLLECT-002', 'Final payment', 'super_admin', $user->id);
        $this->assertEquals(11000, $res3->settled_amount_minor);
        $this->assertEquals(0, $res3->outstanding_amount_minor);
        $this->assertEquals(BusinessAiBillingStatement::COLLECTION_PAID, $res3->collection_status);
        $this->assertEquals(2, BusinessAiStatementCollection::where('billing_statement_id', $statement->id)->count());
    }

    public function test_reversal_void_waiver_and_finalization_are_safe_on_repeated_calls(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Idempotent Grill', 'slug' => 'idempotent-grill', 'type' => 'restaurant']);
        $statement = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-SAFE-001',
            'billing_type' => 'managed_postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(),
            'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessAiBillingStatement::COLLECTION_UNPAID,
            'provider_cost_pkr' => 50.0,
            'managed_service_fee_pkr' => 5.0,
            'billable_ai_total_pkr' => 55.0,
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 5500,
            'outstanding_amount_minor' => 5500,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'diagnostics' => [],
            'finalized_at' => now()->subDays(2),
        ]);

        $statements = app(BusinessAiBillingStatementService::class);
        $collections = app(BusinessAiStatementCollectionService::class);

        // 1. Finalize on already finalized statement is idempotent and safe
        $finResult = $statements->finalize($statement);
        $this->assertEquals(BusinessAiBillingStatement::STATUS_FINALIZED, $finResult->statement_status);

        // Record a collection
        $stmtAfterCollect = $collections->recordCollection($statement->id, 5500, 'cash', 'TXN-SAFE-COLLECT-01', 'Paid in full', 'super_admin', $user->id);
        $this->assertEquals(BusinessAiBillingStatement::COLLECTION_PAID, $stmtAfterCollect->collection_status);
        $collectionRecord = BusinessAiStatementCollection::where('billing_statement_id', $statement->id)->first();

        // 2. Reverse collection: First call succeeds
        $stmtAfterRev1 = $collections->reverseCollection($collectionRecord->id, 'Disputed charge');
        $this->assertEquals(BusinessAiBillingStatement::COLLECTION_UNPAID, $stmtAfterRev1->collection_status);
        $this->assertEquals(5500, $stmtAfterRev1->outstanding_amount_minor);

        // Repeated reverse call throws domain exception without double reversal
        $this->expectException(BillingStatementException::class);
        $collections->reverseCollection($collectionRecord->id, 'Disputed charge again');
    }

    public function test_waiver_and_void_state_transitions_are_safe_on_repeated_calls(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Idempotent Bakery', 'slug' => 'idempotent-bakery', 'type' => 'restaurant']);
        
        // Test Waiver Idempotency / Single-Application
        $statementForWaive = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-WAIVE-001',
            'billing_type' => 'managed_postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(),
            'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessAiBillingStatement::COLLECTION_UNPAID,
            'provider_cost_pkr' => 20.0,
            'managed_service_fee_pkr' => 2.0,
            'billable_ai_total_pkr' => 22.0,
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 2200,
            'outstanding_amount_minor' => 2200,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'diagnostics' => [],
            'finalized_at' => now()->subDays(2),
        ]);

        $collections = app(BusinessAiStatementCollectionService::class);
        $waived1 = $collections->waiveOutstanding($statementForWaive->id, 'Customer courtesy credit', 'super_admin', $user->id);
        $this->assertEquals(BusinessAiBillingStatement::COLLECTION_WAIVED, $waived1->collection_status);
        $this->assertEquals(0, $waived1->outstanding_amount_minor);

        // Repeated waive throws domain exception safely
        try {
            $collections->waiveOutstanding($statementForWaive->id, 'Try waive again', 'super_admin', $user->id);
            $this->fail('Expected BillingStatementException on second waive call');
        } catch (BillingStatementException $e) {
            $this->assertStringContainsString('no outstanding receivable', $e->getMessage());
        }

        // Test Void Idempotency
        $statementForVoid = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-VOID-001',
            'billing_type' => 'managed_postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(),
            'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessAiBillingStatement::COLLECTION_UNPAID,
            'provider_cost_pkr' => 10.0,
            'managed_service_fee_pkr' => 1.0,
            'billable_ai_total_pkr' => 11.0,
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 1100,
            'outstanding_amount_minor' => 1100,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'diagnostics' => [],
            'finalized_at' => now()->subDays(2),
        ]);

        $voided1 = $collections->voidStatement($statementForVoid->id, 'Billing calculation error', 'super_admin', $user->id);
        $this->assertEquals(BusinessAiBillingStatement::STATUS_VOID, $voided1->statement_status);

        // Repeated void call returns existing void statement safely
        $voided2 = $collections->voidStatement($statementForVoid->id, 'Billing calculation error retry', 'super_admin', $user->id);
        $this->assertEquals(BusinessAiBillingStatement::STATUS_VOID, $voided2->statement_status);
        $this->assertEquals($voided1->id, $voided2->id);
    }

    public function test_api_endpoints_require_mandatory_reference_and_reject_missing_keys(): void
    {
        $superAdmin = User::factory()->create(['is_superadmin' => true]);
        $token = $superAdmin->createToken('admin')->plainTextToken;
        $business = Business::create(['name' => 'Validation Diner', 'slug' => 'val-diner', 'type' => 'restaurant']);
        BusinessAiBillingSetting::create([
            'business_id' => $business->id,
            'billing_type' => 'postpaid',
            'currency' => 'PKR',
        ]);

        $statement = BusinessAiBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-VAL-001',
            'billing_type' => 'managed_postpaid',
            'statement_type' => 'postpaid_statement',
            'currency' => 'PKR',
            'period_start' => now()->subMonth()->startOfMonth(),
            'period_end' => now()->subMonth()->endOfMonth(),
            'statement_status' => BusinessAiBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessAiBillingStatement::COLLECTION_UNPAID,
            'provider_cost_pkr' => 10.0,
            'managed_service_fee_pkr' => 1.0,
            'billable_ai_total_pkr' => 11.0,
            'settled_amount_minor' => 0,
            'final_payable_amount_minor' => 1100,
            'outstanding_amount_minor' => 1100,
            'usage_summary' => [],
            'financial_snapshot' => [],
            'diagnostics' => [],
            'finalized_at' => now()->subDays(2),
        ]);

        // 1. Budget entry without reference is rejected with 422
        $resBudgetMissing = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/ai/budget-entries", [
                'amount' => 1000,
                'entry_type' => 'top_up',
            ]);
        $resBudgetMissing->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.reference.0', 'The reference field is required.');

        // 2. Collection without reference is rejected with 422
        $resCollectMissing = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/ai/statements/{$statement->id}/collections", [
                'amount_minor' => 500,
                'payment_method' => 'cash',
            ]);
        $resCollectMissing->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.reference.0', 'The reference field is required.');

        // 3. Collection with valid reference succeeds
        $resCollectValid = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/ai/statements/{$statement->id}/collections", [
                'amount_minor' => 500,
                'payment_method' => 'cash',
                'reference' => 'TXN-API-COLLECT-001',
            ]);
        $resCollectValid->assertStatus(200);

        // 4. Duplicate collection with SAME reference succeeds idempotently without double-reducing
        $resCollectDuplicate = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/ai/statements/{$statement->id}/collections", [
                'amount_minor' => 500,
                'payment_method' => 'cash',
                'reference' => 'TXN-API-COLLECT-001',
            ]);
        $resCollectDuplicate->assertStatus(200);
        $this->assertEquals(500, $resCollectDuplicate->json('data.settled_amount.display_minor'));
        $this->assertEquals(600, $resCollectDuplicate->json('data.outstanding_amount.display_minor'));
    }
}

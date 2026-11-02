<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialPaymentApiTest extends TestCase
{
    use RefreshDatabase;

    private int $periodOffset = 1;

    public function test_owner_and_manager_can_submit_and_read_pending_payments_without_settlement(): void
    {
        [$owner, $business] = $this->businessWithMember('owner');
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $statement = $this->finalizedStatement($business, 1000);
        $payload = ['amount_minor' => 400, 'currency' => 'PKR', 'payment_method' => 'raast', 'external_reference' => 'RAAST-100'];

        $ownerPayment = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/payments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', CommercialPayment::STATUS_PENDING)
            ->assertJsonPath('data.submitted_by_id', $owner->id)
            ->json('data.id');
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/billing/payments', array_merge($payload, ['external_reference' => 'RAAST-200']))
            ->assertCreated()
            ->assertJsonPath('data.submitted_by_id', $manager->id);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/payments')->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/payments/'.$ownerPayment)->assertOk()->assertJsonPath('data.external_reference', 'RAAST-100');
        $this->assertSame(1000, $statement->fresh()->outstanding_minor);
        $this->assertDatabaseCount('commercial_payment_allocations', 0);
    }

    public function test_tenant_submission_is_idempotent_scoped_and_operator_cannot_use_payment_endpoints(): void
    {
        [$ownerA, $businessA] = $this->businessWithMember('tenant-a');
        [, $businessB] = $this->businessWithMember('tenant-b');
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $businessA->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);
        $payload = ['amount_minor' => 300, 'currency' => 'PKR', 'payment_method' => 'easypaisa', 'idempotency_key' => 'tenant-retry'];

        $first = $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->postJson('/api/v1/billing/payments', $payload)->assertCreated();
        $again = $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->postJson('/api/v1/billing/payments', $payload)->assertCreated();
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertDatabaseCount('commercial_payments', 1);

        $paymentB = app(CommercialPaymentService::class)->submit($businessB->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'cash'], 'owner-b');
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/payments/'.$paymentB->id)->assertNotFound();
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/payments')->assertForbidden();
        $this->actingAs($operator)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/payments')->assertForbidden();
    }

    public function test_tenant_cannot_verify_reject_or_reverse_payments(): void
    {
        [$owner, $business] = $this->businessWithMember('tenant-actions');
        $payment = app(CommercialPaymentService::class)->submit($business->id, ['amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'cash'], $owner->id);

        foreach (['verify', 'reject', 'reverse'] as $action) {
            $this->actingAs($owner)->postJson("/api/v1/superadmin/commercial-billing/payments/{$payment->id}/{$action}", ['reason' => 'Not allowed'])->assertForbidden();
        }
        $this->assertSame(CommercialPayment::STATUS_PENDING, $payment->fresh()->status);
    }

    public function test_superadmin_can_filter_inspect_verify_reject_and_reverse_payments(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        [, $business] = $this->businessWithMember('admin-actions');
        $statement = $this->finalizedStatement($business, 1000);
        $service = app(CommercialPaymentService::class);
        $verifiedPayment = $service->submit($business->id, ['amount_minor' => 400, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'BANK-FILTER'], 'owner-1');
        $rejectedPayment = $service->submit($business->id, ['amount_minor' => 200, 'currency' => 'PKR', 'payment_method' => 'jazzcash', 'external_reference' => 'JAZZ-REJECT'], 'owner-1');

        CommercialPaymentProof::create([
            'commercial_payment_id' => $verifiedPayment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/proofs/'.$verifiedPayment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $verifiedPayment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => 'owner-1',
        ]);

        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/payments?business_id='.$business->id.'&status=pending_verification&payment_method=bank_transfer&search=BANK-FILTER')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.business.id', $business->id);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/payments/'.$verifiedPayment->id)
            ->assertOk()->assertJsonPath('data.external_reference', 'BANK-FILTER');

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$verifiedPayment->id.'/verify', [
            'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 400]],
        ])->assertOk()->assertJsonPath('data.status', CommercialPayment::STATUS_VERIFIED)
            ->assertJsonPath('data.allocations.0.statement_id', $statement->id)
            ->assertJsonPath('data.verified_by_id', $admin->id);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/statements/'.$statement->id)
            ->assertOk()->assertJsonPath('data.payment_allocations.0.payment_id', $verifiedPayment->id);

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$rejectedPayment->id.'/reject', ['reason' => 'Not received'])
            ->assertOk()->assertJsonPath('data.status', CommercialPayment::STATUS_REJECTED)->assertJsonPath('data.rejection_reason', 'Not received');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$rejectedPayment->id.'/verify', [
            'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 200]],
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$verifiedPayment->id.'/reverse', ['reason' => 'Wrong account match'])
            ->assertOk()->assertJsonPath('data.status', CommercialPayment::STATUS_REVERSED);
        $this->assertSame(1000, $statement->fresh()->outstanding_minor);
    }

    public function test_superadmin_domain_conflicts_and_missing_reasons_return_validation_errors(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        [, $business] = $this->businessWithMember('admin-validation');
        $statement = $this->finalizedStatement($business, 200);
        $payment = app(CommercialPaymentService::class)->submit($business->id, ['amount_minor' => 300, 'currency' => 'PKR', 'payment_method' => 'other'], 'owner-1');

        CommercialPaymentProof::create([
            'commercial_payment_id' => $payment->id,
            'business_id' => $business->id,
            'storage_disk' => 'local',
            'file_path' => 'private/proofs/'.$payment->id.'.pdf',
            'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf',
            'file_size_bytes' => 1024,
            'sha256' => hash('sha256', $payment->id),
            'uploaded_at' => now(),
            'uploaded_by_type' => 'user',
            'uploaded_by_id' => 'owner-1',
        ]);

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$payment->id.'/verify', [
            'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 300]],
        ])->assertStatus(422)->assertJsonPath('message', 'COMMERCIAL_PAYMENT_OVERALLOCATION: Allocation exceeds statement outstanding amount.');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$payment->id.'/reject', [])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$payment->id.'/reverse', [])->assertStatus(422);
    }

    public function test_direct_api_verification_rejects_pending_payment_without_proof(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        [, $business] = $this->businessWithMember('proof-guard');
        $statement = $this->finalizedStatement($business, 500);
        $payment = app(CommercialPaymentService::class)->submit($business->id, [
            'amount_minor' => 500,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], 'owner-1');

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$payment->id.'/verify', [
            'allocations' => [['statement_id' => $statement->id, 'amount_minor' => 500]],
        ])->assertStatus(422)
          ->assertJsonPath('message', 'COMMERCIAL_PAYMENT_PROOF_REQUIRED: Manual payment verification requires immutable payment proof evidence.');
    }

    private function businessWithMember(string $suffix): array
    {
        $business = Business::create([
            'name' => 'Payment API '.$suffix.' '.uniqid(),
            'slug' => 'payment-api-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function finalizedStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        $end = now()->subDays($this->periodOffset++ * 3)->startOfDay();
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $end->copy()->subDay(), $end, 'admin-setup');
        app(CommercialAdjustmentService::class)->add($business->id, [
            'business_billing_statement_id' => $statement->id,
            'amount_minor' => $amountMinor,
            'adjustment_type' => 'correction',
            'currency' => $business->currency,
            'reason' => 'Payment API fixture',
        ]);

        return app(CommercialStatementService::class)->finalize($statement, 'admin-setup', 'Test close');
    }
}

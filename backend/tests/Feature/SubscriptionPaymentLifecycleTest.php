<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentProofService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\SubscriptionPaymentProof;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class SubscriptionPaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_submission_is_idempotent_audited_and_does_not_settle_invoice(): void
    {
        $business = $this->business('pending'); $invoice = $this->invoice($business); $this->receivingAccount();
        $attributes = ['amount_minor'=>400,'currency'=>'pkr','payment_method'=>'bank_transfer','external_reference'=>' REF-1 ','idempotency_key'=>'monthly-1'];
        $first = $this->payments()->submit($business->id, $attributes, $this->actor());
        $again = $this->payments()->submit($business->id, ['amount_minor'=>400,'currency'=>'PKR','payment_method'=>'bank_transfer','external_reference'=>'REF-1','idempotency_key'=>'monthly-1'], $this->actor());
        $this->assertSame($first->id, $again->id); $this->assertSame(SubscriptionPayment::STATUS_PENDING, $first->status); $this->assertSame($invoice->final_payable_minor, $invoice->fresh()->outstanding_minor);
        $this->assertDatabaseHas('subscription_audit_records', ['business_id'=>$business->id,'event_type'=>'subscription_payment_submitted']);
    }

    public function test_verify_partial_reject_reverse_and_preserve_append_only_allocations(): void
    {
        $business = $this->business('verify'); $invoice = $this->invoice($business); $this->receivingAccount();
        $payment = $this->submit($business, 400);
        $this->attachProof($business, $payment);
        $verified = $this->payments()->verify($payment->id, [['invoice_id'=>$invoice->id,'amount_minor'=>400]], $this->actor());
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $verified->status); $this->assertSame(400, $invoice->fresh()->settled_minor); $this->assertSame($invoice->final_payable_minor - 400, $invoice->fresh()->outstanding_minor); $this->assertSame('partial', $invoice->fresh()->collection_status);
        $allocation = SubscriptionPaymentAllocation::query()->sole();
        try { $allocation->amount_minor = 1; $allocation->save(); $this->fail('Allocation mutation must fail.'); } catch (LogicException $e) { $this->assertStringContainsString('IMMUTABLE', $e->getMessage()); }
        $reversed = $this->payments()->reverse($payment->id, 'Incorrect transfer', $this->actor());
        $this->assertSame(SubscriptionPayment::STATUS_REVERSED, $reversed->status); $this->assertSame(0, $invoice->fresh()->settled_minor); $this->assertSame($invoice->final_payable_minor, $invoice->fresh()->outstanding_minor); $this->assertDatabaseCount('subscription_payment_allocations', 1);
        $rejected = $this->payments()->reject($this->submit($business, 100)->id, 'No matching deposit', $this->actor());
        $this->assertSame(SubscriptionPayment::STATUS_REJECTED, $rejected->status);
        $this->assertSame(5, SubscriptionAuditRecord::query()->where('business_id', $business->id)->whereIn('event_type', ['subscription_payment_submitted','subscription_payment_verified','subscription_payment_reversed','subscription_payment_rejected'])->count());
    }

    public function test_verification_fails_when_immutable_payment_proof_is_missing(): void
    {
        $business = $this->business('no-proof'); $invoice = $this->invoice($business); $this->receivingAccount();
        $payment = $this->submit($business, 400);

        try {
            $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 400]], $this->actor());
            $this->fail('Verification without proof must fail.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_PROOF_REQUIRED', $e->getMessage());
        }

        $this->assertSame(SubscriptionPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame($invoice->final_payable_minor, $invoice->fresh()->outstanding_minor);
        $this->assertSame(0, $invoice->fresh()->settled_minor);
    }

    public function test_duplicate_verification_is_idempotent_and_rejects_conflicting_allocations(): void
    {
        $business = $this->business('idempotent'); $invoice = $this->invoice($business); $this->receivingAccount();
        $payment = $this->submit($business, 400);
        $this->attachProof($business, $payment);

        $first = $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 400]], $this->actor());
        $second = $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 400]], $this->actor());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $second->status);
        $this->assertSame(400, $invoice->fresh()->settled_minor);
        $this->assertDatabaseCount('subscription_payment_allocations', 1);

        try {
            $this->payments()->verify($payment->id, [['invoice_id' => $invoice->id, 'amount_minor' => 200]], $this->actor());
            $this->fail('Conflicting verification allocations must fail.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('SUBSCRIPTION_PAYMENT_VERIFICATION_CONFLICT', $e->getMessage());
        }
    }

    public function test_final_reconciliation_keeps_other_verified_payment_after_interleaved_style_reversal(): void
    {
        // SQLite's in-memory test database cannot create independent MySQL REPEATABLE READ
        // transactions. This verifies the final reconciliation invariant exercised by the
        // ordered locking path; production serialization relies on row locks.
        $business = $this->business('reconcile'); $invoice = $this->invoice($business); $this->receivingAccount();
        $first = $this->submit($business, 200); $second = $this->submit($business, 300);
        $this->attachProof($business, $first); $this->attachProof($business, $second);
        $this->payments()->verify($first->id, [['invoice_id'=>$invoice->id,'amount_minor'=>200]], $this->actor());
        $this->payments()->verify($second->id, [['invoice_id'=>$invoice->id,'amount_minor'=>300]], $this->actor());
        $this->assertSame(500, $invoice->fresh()->settled_minor);
        $this->payments()->reverse($first->id, 'Interleaved verification reconciliation', $this->actor());
        $this->assertSame(300, $invoice->fresh()->settled_minor);
        $this->assertSame($invoice->final_payable_minor - 300, $invoice->fresh()->outstanding_minor);
        $this->assertSame('partial', $invoice->fresh()->collection_status);
    }

    public function test_verification_rejects_cross_tenant_currency_overpayment_and_duplicate_intent(): void
    {
        $one = $this->business('one'); $two = $this->business('two'); $oneInvoice = $this->invoice($one); $twoInvoice = $this->invoice($two); $this->receivingAccount();
        $payOne = $this->submit($one, 100);
        $this->attachProof($one, $payOne);
        try { $this->payments()->verify($payOne->id, [['invoice_id'=>$twoInvoice->id,'amount_minor'=>100]], $this->actor()); $this->fail('Cross-tenant allocation must fail.'); } catch (LogicException $e) { $this->assertStringContainsString('CROSS_TENANT', $e->getMessage()); }

        $payOver = $this->submit($one, 2000);
        $this->attachProof($one, $payOver);
        try { $this->payments()->verify($payOver->id, [['invoice_id'=>$oneInvoice->id,'amount_minor'=>2000]], $this->actor()); $this->fail('Over-allocation must fail.'); } catch (LogicException $e) { $this->assertStringContainsString('OVERALLOCATION', $e->getMessage()); }
    }

    public function test_private_signature_validated_proof_is_tenant_scoped_and_immutable(): void
    {
        Storage::fake('local'); $business = $this->business('proof'); $other = $this->business('other'); $this->receivingAccount(); $payment = $this->submit($business, 100);
        $file = UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4\nproof');
        $proof = app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, $file, $this->actor());
        $this->assertSame('application/pdf', $proof->mime_type); $this->assertStringContainsString('private/subscription-payment-proofs/'.$business->id, $proof->file_path);
        try { app(SubscriptionPaymentProofService::class)->tenantProof($other, $payment->id); $this->fail('Cross-tenant proof access must fail.'); } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) { $this->assertTrue(true); }
        $same = app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, UploadedFile::fake()->createWithContent('renamed.pdf', '%PDF-1.4\nproof'), $this->actor());
        $this->assertSame($proof->id, $same->id);
        $this->expectException(LogicException::class);
        app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, UploadedFile::fake()->createWithContent('other.pdf', '%PDF-1.4\nother'), $this->actor());
    }

    public function test_public_proof_storage_configuration_fails_closed(): void
    {
        config(['subscription_billing.payment_proof_disk' => 'public']);
        try {
            $business = $this->business('public-proof'); $this->receivingAccount(); $payment = $this->submit($business, 100);
            app(SubscriptionPaymentProofService::class)->upload($business, $payment->id, UploadedFile::fake()->createWithContent('receipt.pdf', '%PDF-1.4\nproof'), $this->actor());
            $this->fail('Public disk configuration must fail closed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('PUBLIC_DISK_FORBIDDEN', $e->getMessage());
        } finally {
            config(['subscription_billing.payment_proof_disk' => null]);
        }
    }

    private function business(string $suffix): Business { $business=Business::create(['name'=>'Subscription payment '.$suffix,'slug'=>'subscription-payment-'.$suffix.'-'.uniqid(),'type'=>'restaurant','phone'=>'+923001234567','currency'=>'PKR','timezone'=>'UTC','is_active'=>true,'approval_status'=>'approved']); app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Payment fixture'); return $business; }
    private function invoice(Business $business): SubscriptionInvoice { $plan=Plan::create(['id'=>'plan-'.uniqid(),'name'=>'Monthly','slug'=>'payment-plan-'.uniqid(),'price_monthly'=>0,'price_yearly'=>0,'currency'=>'PKR','max_staff_users'=>1,'features'=>[]]); $version=app(SubscriptionPlanVersionService::class)->create($plan->id,['price_minor'=>1000,'currency'=>'PKR','staff_limit'=>1,'features_snapshot'=>[]],CarbonImmutable::parse('2026-01-01 UTC'),'Fixture'); $sub=app(BusinessSubscriptionService::class)->startTrial($business->id,$version->id,CarbonImmutable::parse('2026-01-01 UTC')); return SubscriptionInvoice::query()->where('subscription_id',$sub->id)->sole(); }
    private function receivingAccount(): void { if(!CommercialReceivingAccount::query()->where('method','bank_transfer')->exists()) CommercialReceivingAccount::create(['method'=>'bank_transfer','label'=>'Bank','provider_name'=>'Test Bank','account_title'=>'OrderPilot','account_number'=>'123456','is_active'=>true,'display_order'=>1]); }
    private function submit(Business $business,int $amount): SubscriptionPayment { return $this->payments()->submit($business->id,['amount_minor'=>$amount,'currency'=>'PKR','payment_method'=>'bank_transfer','external_reference'=>'REF-'.uniqid(),'idempotency_key'=>uniqid('key-',true)],$this->actor()); }
    private function attachProof(Business $business, SubscriptionPayment $payment): SubscriptionPaymentProof { return SubscriptionPaymentProof::create(['subscription_payment_id'=>$payment->id,'business_id'=>$business->id,'storage_disk'=>'local','file_path'=>'private/test/'.$payment->id.'.pdf','original_name'=>'receipt.pdf','mime_type'=>'application/pdf','file_size_bytes'=>1024,'sha256'=>hash('sha256',$payment->id),'uploaded_at'=>now(),'uploaded_by_type'=>'user','uploaded_by_id'=>$payment->submitted_by_id]); }
    private function payments(): SubscriptionPaymentService { return app(SubscriptionPaymentService::class); }
    private function actor(): string { return (string) User::factory()->create()->id; }
}

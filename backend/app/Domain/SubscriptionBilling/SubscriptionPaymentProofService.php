<?php

namespace App\Domain\SubscriptionBilling;

use App\Models\Business;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use LogicException;

final class SubscriptionPaymentProofService
{
    public function __construct(private readonly SubscriptionAuditService $audit, private readonly SubscriptionPaymentProofStorageService $storage) {}
    public function upload(Business $business,string $paymentId,UploadedFile $file,string $actorId): SubscriptionPaymentProof { $prepared=$this->storage->prepare($file); $stored=null; try { return DB::transaction(function()use($business,$paymentId,$file,$actorId,$prepared,&$stored){ $payment=SubscriptionPayment::query()->where('business_id',$business->id)->lockForUpdate()->findOrFail($paymentId); if($payment->status!==SubscriptionPayment::STATUS_PENDING) throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_NOT_PENDING: Proof may only be uploaded while verification is pending.'); $existing=SubscriptionPaymentProof::query()->where('subscription_payment_id',$payment->id)->first(); if($existing)return $this->same($existing,$prepared['sha256']); $stored=$this->storage->store($prepared,$business->id,$payment->id); $proof=SubscriptionPaymentProof::create(['subscription_payment_id'=>$payment->id,'business_id'=>$business->id,'storage_disk'=>$stored['storage_disk'],'file_path'=>$stored['file_path'],'original_name'=>$prepared['original_name'],'mime_type'=>$prepared['mime_type'],'file_size_bytes'=>$prepared['file_size_bytes'],'sha256'=>$prepared['sha256'],'uploaded_at'=>now(),'uploaded_by_type'=>'user','uploaded_by_id'=>$actorId]); $this->audit->record($business->id,null,'subscription_payment_proof_uploaded',$actorId,null,['payment_id'=>$payment->id,'proof_id'=>$proof->id,'mime_type'=>$proof->mime_type]); return $proof; }); } catch(QueryException $e) { if($stored)$this->storage->deleteIfExists($stored['storage_disk'],$stored['file_path']); $existing=SubscriptionPaymentProof::query()->where('subscription_payment_id',$paymentId)->first(); if($existing)return $this->same($existing,$prepared['sha256']); throw $e; } catch(\Throwable $e) { if($stored)$this->storage->deleteIfExists($stored['storage_disk'],$stored['file_path']); throw $e; } }
    public function tenantProof(Business $business,string $paymentId): SubscriptionPaymentProof { return SubscriptionPaymentProof::query()->where('business_id',$business->id)->where('subscription_payment_id',$paymentId)->firstOrFail(); }
    public function adminProof(string $paymentId): SubscriptionPaymentProof { return SubscriptionPaymentProof::query()->where('subscription_payment_id',$paymentId)->firstOrFail(); }
    private function same(SubscriptionPaymentProof $proof,string $sha): SubscriptionPaymentProof { if(!hash_equals($proof->sha256,$sha))throw new LogicException('SUBSCRIPTION_PAYMENT_PROOF_ALREADY_EXISTS: This payment already has immutable proof evidence.'); return $proof; }
}

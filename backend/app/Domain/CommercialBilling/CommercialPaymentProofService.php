<?php

namespace App\Domain\CommercialBilling;

use App\Models\Business;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentProof;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class CommercialPaymentProofService
{
    public function __construct(
        private readonly CommercialAuditService $audit,
        private readonly CommercialPaymentProofStorageService $storage,
    ) {}

    public function upload(Business $business, string $paymentId, UploadedFile $file, string $actorId): CommercialPaymentProof
    {
        $prepared = $this->storage->prepare($file);
        $stored = null;

        try {
            return DB::transaction(function () use ($business, $paymentId, $actorId, $prepared, &$stored): CommercialPaymentProof {
                $payment = CommercialPayment::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->lockForUpdate()
                    ->findOrFail($paymentId);
                if ($payment->status !== CommercialPayment::STATUS_PENDING) {
                    throw new CommercialAccountingException('COMMERCIAL_PAYMENT_PROOF_NOT_PENDING: Proofs can only be uploaded while payment verification is pending.');
                }

                $existing = CommercialPaymentProof::withoutGlobalScopes()
                    ->where('commercial_payment_id', $payment->id)
                    ->first();
                if ($existing) {
                    return $this->sameProofOrFail($existing, $prepared['sha256']);
                }

                $stored = $this->storage->store($prepared, $business->id, $payment->id);
                $proof = CommercialPaymentProof::withoutGlobalScopes()->create([
                    'commercial_payment_id' => $payment->id,
                    'business_id' => $business->id,
                    'storage_disk' => $stored['storage_disk'],
                    'file_path' => $stored['file_path'],
                    'original_name' => $prepared['original_name'],
                    'mime_type' => $prepared['mime_type'],
                    'file_size_bytes' => $prepared['file_size_bytes'],
                    'sha256' => $prepared['sha256'],
                    'uploaded_at' => now(),
                    'uploaded_by_type' => 'user',
                    'uploaded_by_id' => $actorId,
                ]);
                $this->audit->record(
                    $business->id,
                    'payment_proof_uploaded',
                    $proof,
                    'user',
                    $actorId,
                    null,
                    null,
                    null,
                    ['payment_id' => $payment->id, 'mime_type' => $proof->mime_type, 'file_size_bytes' => $proof->file_size_bytes],
                );

                return $proof;
            });
        } catch (QueryException $exception) {
            if ($stored !== null) {
                $this->storage->deleteIfExists($stored['storage_disk'], $stored['file_path']);
            }
            $existing = CommercialPaymentProof::withoutGlobalScopes()
                ->where('commercial_payment_id', $paymentId)
                ->first();
            if ($existing) {
                return $this->sameProofOrFail($existing, $prepared['sha256']);
            }

            throw $exception;
        } catch (\Throwable $exception) {
            if ($stored !== null) {
                $this->storage->deleteIfExists($stored['storage_disk'], $stored['file_path']);
            }

            throw $exception;
        }
    }

    public function tenantProof(Business $business, string $paymentId): CommercialPaymentProof
    {
        return CommercialPaymentProof::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('commercial_payment_id', $paymentId)
            ->firstOrFail();
    }

    public function adminProof(string $paymentId): CommercialPaymentProof
    {
        return CommercialPaymentProof::withoutGlobalScopes()
            ->where('commercial_payment_id', $paymentId)
            ->firstOrFail();
    }

    /** @param array{sha256: string} $prepared */
    private function sameProofOrFail(CommercialPaymentProof $proof, string $sha256): CommercialPaymentProof
    {
        if (! hash_equals($proof->sha256, $sha256)) {
            throw new CommercialAccountingException('COMMERCIAL_PAYMENT_PROOF_ALREADY_EXISTS: This payment already has immutable proof evidence.');
        }

        return $proof;
    }
}

<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialPaymentProofService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\CommercialPaymentProof;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class CommercialPaymentProofTest extends TestCase
{
    use RefreshDatabase;

    private int $periodOffset = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
    }

    public function test_owner_and_manager_can_upload_private_pending_payment_proofs_without_settlement(): void
    {
        [$owner, $business] = $this->businessWithMember('owner');
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $statement = $this->finalizedStatement($business, 1000);
        $ownerPayment = $this->payment($business, 400);
        $managerPayment = $this->payment($business, 200);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/billing/payments/'.$ownerPayment->id.'/proof', ['file' => $this->file('proof.jpg', $this->jpeg())])
            ->assertCreated()
            ->assertJsonPath('data.mime_type', 'image/jpeg')
            ->assertJsonMissing(['storage_disk', 'file_path']);
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/billing/payments/'.$managerPayment->id.'/proof', ['file' => $this->file('proof.png', $this->png())])
            ->assertCreated()
            ->assertJsonPath('data.mime_type', 'image/png');

        $proof = CommercialPaymentProof::withoutGlobalScopes()->where('commercial_payment_id', $ownerPayment->id)->firstOrFail();
        Storage::disk('local')->assertExists($proof->file_path);
        $this->assertStringStartsWith('private/commercial-payment-proofs/'.$business->id.'/'.$ownerPayment->id.'/', $proof->file_path);
        $this->assertSame(CommercialPayment::STATUS_PENDING, $ownerPayment->fresh()->status);
        $this->assertSame(1000, $statement->fresh()->outstanding_minor);
        $this->assertSame(0, $statement->fresh()->settled_minor);
        $this->assertSame(0, CommercialPaymentAllocation::withoutGlobalScopes()->count());
    }

    public function test_allowed_signatures_are_accepted_and_invalid_files_are_rejected(): void
    {
        [, $business] = $this->businessWithMember('signature');
        foreach ([
            ['jpg', $this->jpeg(), 'image/jpeg'],
            ['png', $this->png(), 'image/png'],
            ['webp', $this->webp(), 'image/webp'],
            ['pdf', $this->pdf(), 'application/pdf'],
        ] as [$extension, $bytes, $mime]) {
            $proof = $this->proofs()->upload($business, $this->payment($business, 100)->id, $this->file('evidence.'.$extension, $bytes), 'owner-1');
            $this->assertSame($mime, $proof->mime_type);
        }

        foreach ([
            $this->file('malformed.jpg', "\xFF\xD8\xFF\xE0not-a-jpeg"),
            $this->file('malformed.png', "\x89PNG\r\n\x1a\nnot-a-png"),
            $this->file('malformed.webp', 'RIFF'.pack('V', 20).'WEBPnot-a-webp'),
        ] as $malformedImage) {
            try {
                $this->proofs()->upload($business, $this->payment($business, 100)->id, $malformedImage, 'owner-1');
                $this->fail('Malformed image content should be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('INVALID_TYPE', $exception->getMessage());
            }
        }

        foreach ([
            $this->file('script.jpg', '<?php echo "not an image";'),
            $this->file('empty.pdf', ''),
            $this->file('spoofed.jpg', 'not-a-jpeg'),
        ] as $invalidFile) {
            try {
                $this->proofs()->upload($business, $this->payment($business, 100)->id, $invalidFile, 'owner-1');
                $this->fail('Invalid proof content should be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('COMMERCIAL_PAYMENT_PROOF_', $exception->getMessage());
            }
        }

        $oversized = $this->file('large.pdf', '%PDF-'.str_repeat('A', 10 * 1024 * 1024));
        $this->expectException(InvalidArgumentException::class);
        $this->proofs()->upload($business, $this->payment($business, 100)->id, $oversized, 'owner-1');
    }

    public function test_proof_read_models_and_private_retrieval_are_tenant_scoped(): void
    {
        [$owner, $business] = $this->businessWithMember('private');
        [$otherOwner, $otherBusiness] = $this->businessWithMember('other');
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $payment = $this->payment($business, 100);
        $this->upload($owner, $business, $payment, $this->file('proof.pdf', $this->pdf()));

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/payments/'.$payment->id)
            ->assertOk()
            ->assertJsonPath('data.has_proof', true)
            ->assertJsonPath('data.proof.mime_type', 'application/pdf')
            ->assertJsonMissing(['storage_disk', 'file_path']);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/payments/'.$payment->id.'/proof')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($admin)->get('/api/v1/superadmin/commercial-billing/payments/'.$payment->id.'/proof')->assertOk();

        $this->actingAs($operator)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/billing/payments/'.$payment->id.'/proof', ['file' => $this->file('other.jpg', $this->jpeg())])
            ->assertForbidden();
        $this->actingAs($operator)->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/payments/'.$payment->id.'/proof')->assertForbidden();
        $this->actingAs($otherOwner)->withHeader('X-Business-Id', $otherBusiness->id)
            ->get('/api/v1/billing/payments/'.$payment->id.'/proof')->assertNotFound();

        $proof = CommercialPaymentProof::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->firstOrFail();
        Storage::disk('local')->delete($proof->file_path);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/payments/'.$payment->id.'/proof')->assertNotFound();
        $this->assertSame(CommercialPayment::STATUS_PENDING, $payment->fresh()->status);
    }

    public function test_proof_is_idempotent_append_only_and_audited_once(): void
    {
        [$owner, $business] = $this->businessWithMember('idempotent');
        $payment = $this->payment($business, 100);
        $first = $this->upload($owner, $business, $payment, $this->file('first.jpg', $this->jpeg()));
        $same = $this->upload($owner, $business, $payment, $this->file('renamed.jpg', $this->jpeg()));

        $this->assertSame($first, $same);
        $this->assertSame(1, CommercialPaymentProof::withoutGlobalScopes()->where('commercial_payment_id', $payment->id)->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('action', 'payment_proof_uploaded')->count());
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/billing/payments/'.$payment->id.'/proof', ['file' => $this->file('different.png', $this->png())])
            ->assertStatus(422)
            ->assertJsonPath('message', 'COMMERCIAL_PAYMENT_PROOF_ALREADY_EXISTS: This payment already has immutable proof evidence.');

        $proof = CommercialPaymentProof::withoutGlobalScopes()->findOrFail($first);
        $this->assertProofImmutable(function () use ($proof): void {
            $proof->mime_type = 'image/png';
            $proof->save();
        });
        $this->assertProofImmutable(fn () => $proof->delete());
    }

    public function test_proofs_remain_retrievable_after_verification_or_rejection_but_cannot_be_replaced(): void
    {
        [$owner, $business] = $this->businessWithMember('states');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $statement = $this->finalizedStatement($business, 300);
        $verified = $this->payment($business, 200);
        $rejected = $this->payment($business, 100);
        $this->upload($owner, $business, $verified, $this->file('verified.jpg', $this->jpeg()));
        $this->upload($owner, $business, $rejected, $this->file('rejected.jpg', $this->jpeg()));

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$verified->id.'/verify', ['allocations' => [['statement_id' => $statement->id, 'amount_minor' => 200]]])->assertOk();
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$rejected->id.'/reject', ['reason' => 'No matching transfer'])->assertOk();
        foreach ([$verified, $rejected] as $payment) {
            $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
                ->get('/api/v1/billing/payments/'.$payment->id.'/proof')->assertOk();
            $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
                ->post('/api/v1/billing/payments/'.$payment->id.'/proof', ['file' => $this->file('replacement.jpg', $this->jpeg())])
                ->assertStatus(422);
        }
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/payments/'.$verified->id.'/reverse', ['reason' => 'Verification correction'])->assertOk();
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/payments/'.$verified->id.'/proof')->assertOk();
    }

    public function test_proof_storage_falls_back_to_private_default_and_explicit_disk_overrides_it(): void
    {
        [, $business] = $this->businessWithMember('disk-resolution');
        Storage::fake('s3');
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 's3']);

        $defaultPayment = $this->payment($business, 100);
        $defaultProof = $this->proofs()->upload($business, $defaultPayment->id, $this->file('default.jpg', $this->jpeg()), 'owner-1');
        Storage::disk('s3')->assertExists($defaultProof->file_path);
        Storage::disk('local')->assertMissing($defaultProof->file_path);
        $this->assertSame('s3', $defaultProof->storage_disk);

        config(['commercial_billing.payment_proof_disk' => 'local']);
        $explicitPayment = $this->payment($business, 100);
        $explicitProof = $this->proofs()->upload($business, $explicitPayment->id, $this->file('explicit.png', $this->png()), 'owner-1');
        Storage::disk('local')->assertExists($explicitProof->file_path);
        Storage::disk('s3')->assertMissing($explicitProof->file_path);
        $this->assertSame('local', $explicitProof->storage_disk);
    }

    public function test_default_or_explicit_public_disk_configuration_fails_before_proof_is_stored(): void
    {
        [, $business] = $this->businessWithMember('public-disk');
        config(['commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'public']);

        $this->assertPublicDiskRejected($business);
        config(['commercial_billing.payment_proof_disk' => 'public']);

        $this->assertPublicDiskRejected($business);
        $this->assertDatabaseCount('commercial_payment_proofs', 0);
    }

    private function assertPublicDiskRejected(Business $business): void
    {
        try {
            $this->proofs()->upload($business, $this->payment($business, 100)->id, $this->file('proof.jpg', $this->jpeg()), 'owner-1');
            $this->fail('Public storage disk must be refused for commercial proof evidence.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('PUBLIC_DISK_FORBIDDEN', $exception->getMessage());
        }
    }

    private function businessWithMember(string $suffix): array
    {
        $business = Business::create(['name' => 'Payment Proof '.$suffix.' '.uniqid(), 'slug' => 'payment-proof-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $this->provisionPayPerOrderContract($business);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function payment(Business $business, int $amountMinor): CommercialPayment
    {
        return app(CommercialPaymentService::class)->submit($business->id, ['amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'PROOF-'.uniqid()], 'owner-1');
    }

    private function finalizedStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        $end = now()->subDays($this->periodOffset++ * 3)->startOfDay();
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $end->copy()->subDay(), $end, 'admin-setup');
        app(CommercialAdjustmentService::class)->add($business->id, ['business_billing_statement_id' => $statement->id, 'amount_minor' => $amountMinor, 'adjustment_type' => 'correction', 'currency' => 'PKR', 'reason' => 'Payment proof fixture']);

        return app(CommercialStatementService::class)->finalize($statement, 'admin-setup', 'Test close');
    }

    private function upload(User $user, Business $business, CommercialPayment $payment, UploadedFile $file): string
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id)
            ->post('/api/v1/billing/payments/'.$payment->id.'/proof', ['file' => $file])
            ->assertCreated()
            ->json('data.id');
    }

    private function proofs(): CommercialPaymentProofService
    {
        return app(CommercialPaymentProofService::class);
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function jpeg(): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAH/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAEFAqf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/Aaf/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/Aaf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAY/Ap//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/IV//2gAMAwEAAgADAAAAEP/EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQMBAT8QH//EABQRAQAAAAAAAAAAAAAAAAAAABD/2gAIAQIBAT8QH//EABQQAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEAAT8QH//Z', true) ?: '';
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL9xQAAAABJRU5ErkJggg==', true) ?: '';
    }

    private function webp(): string
    {
        return base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/vuUAAA=', true) ?: '';
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";
    }

    private function assertProofImmutable(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected proof mutation to fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('PROOF_IMMUTABLE', $exception->getMessage());
        }
    }
}

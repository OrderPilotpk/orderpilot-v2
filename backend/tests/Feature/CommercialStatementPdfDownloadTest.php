<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementPdfService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Jobs\GenerateCommercialStatementPdf;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\CommercialStatementDocument;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommercialStatementPdfDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_owner_can_download_own_ready_pdf(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/statements/'.$statement->id.'/pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment; filename="orderpilot-weekly-bill-', (string) $response->headers->get('Content-Disposition'));
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_manager_can_download_own_ready_pdf(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $response = $this->actingAs($manager)
            ->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/statements/'.$statement->id.'/pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_operator_is_forbidden_from_downloading_pdf(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();
        $operator = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $operator->id, 'role' => 'operator', 'is_active' => true]);

        $this->actingAs($operator)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertForbidden();
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();

        $this->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertUnauthorized();
    }

    public function test_tenant_a_cannot_download_tenant_b_pdf(): void
    {
        [$ownerA, $businessA, $statementA] = $this->createFinalizedStatementWithPdf('Business A');
        [$ownerB, $businessB, $statementB] = $this->createFinalizedStatementWithPdf('Business B');

        // Tenant A requesting Tenant B statement under Tenant A context -> 404 unavailable
        $this->actingAs($ownerA)
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson('/api/v1/billing/statements/'.$statementB->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');

        // Tenant A trying to impersonate Tenant B context -> 403 Forbidden
        $this->actingAs($ownerA)
            ->withHeader('X-Business-Id', $businessB->id)
            ->getJson('/api/v1/billing/statements/'.$statementB->id.'/pdf')
            ->assertForbidden();
    }

    public function test_tenant_a_cannot_infer_tenant_b_document_through_nested_route(): void
    {
        [$ownerA, $businessA] = $this->createFinalizedStatementWithPdf('Business A');
        [$ownerB, $businessB, $statementB] = $this->createFinalizedStatementWithPdf('Business B');

        $fakeStatementId = '00000000-0000-0000-0000-000000000000';

        $nonExistentResponse = $this->actingAs($ownerA)
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson('/api/v1/billing/statements/'.$fakeStatementId.'/pdf')
            ->assertNotFound();

        $crossTenantResponse = $this->actingAs($ownerA)
            ->withHeader('X-Business-Id', $businessA->id)
            ->getJson('/api/v1/billing/statements/'.$statementB->id.'/pdf')
            ->assertNotFound();

        $this->assertSame(
            $nonExistentResponse->json('error.code'),
            $crossTenantResponse->json('error.code')
        );
        $this->assertSame(
            $nonExistentResponse->json('error.message'),
            $crossTenantResponse->json('error.message')
        );
    }

    public function test_superadmin_can_download_ready_pdf(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        $response = $this->actingAs($admin)
            ->get('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/statements/'.$statement->id.'/pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_normal_tenant_cannot_call_superadmin_route(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();

        $this->actingAs($owner)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/statements/'.$statement->id.'/pdf')
            ->assertForbidden();
    }

    public function test_superadmin_mismatched_business_statement_route_cannot_return_file(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        [$ownerA, $businessA, $statementA] = $this->createFinalizedStatementWithPdf('Business A');
        [$ownerB, $businessB, $statementB] = $this->createFinalizedStatementWithPdf('Business B');

        // Mismatched: route is business A, but statement is statement B
        $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/businesses/'.$businessA->id.'/statements/'.$statementB->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_file_response_headers_and_signature(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/statements/'.$statement->id.'/pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $contentDisposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment;', $contentDisposition);
        $this->assertStringContainsString('filename="orderpilot-weekly-bill-', $contentDisposition);
        $this->assertStringEndsWith('.pdf"', $contentDisposition);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);

        $bytes = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(strlen($bytes), (int) $response->headers->get('Content-Length'));
    }

    public function test_queued_document_not_downloadable(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();
        $document->update(['status' => CommercialStatementDocument::STATUS_QUEUED]);

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_generating_document_not_downloadable(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();
        $document->update(['status' => CommercialStatementDocument::STATUS_GENERATING]);

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_failed_document_not_downloadable(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();
        $document->update([
            'status' => CommercialStatementDocument::STATUS_FAILED,
            'last_error' => 'Some sanitized error',
        ]);

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_missing_document_not_downloadable(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();
        $document->delete();

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_open_statement_cannot_download_pdf(): void
    {
        [$owner, $business] = $this->businessWithMember('open-bill');
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN, $statement->statement_status);

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');
    }

    public function test_checksum_mismatch_returns_unavailable_and_triggers_safe_regeneration(): void
    {
        Queue::fake();
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        // Tamper with the file contents on disk while keeping %PDF- signature
        Storage::disk($document->storage_disk)->put($document->storage_path, '%PDF-1.4-tampered-content');

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');

        // Document should be transitioned to queued for self-healing
        $this->assertSame(CommercialStatementDocument::STATUS_QUEUED, $document->fresh()->status);
        $this->assertSame(1, CommercialStatementDocument::count());

        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($document): bool {
            return $job->documentId === $document->id;
        });
    }

    public function test_invalid_pdf_signature_returns_unavailable_and_triggers_safe_regeneration(): void
    {
        Queue::fake();
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        // Write non-PDF bytes
        Storage::disk($document->storage_disk)->put($document->storage_path, 'NOT_A_VALID_PDF_FILE');

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');

        $this->assertSame(CommercialStatementDocument::STATUS_QUEUED, $document->fresh()->status);
        $this->assertSame(1, CommercialStatementDocument::count());

        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($document): bool {
            return $job->documentId === $document->id;
        });
    }

    public function test_ready_metadata_with_missing_object_returns_unavailable_and_triggers_regeneration(): void
    {
        Queue::fake();
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        // Delete backing file from disk
        Storage::disk($document->storage_disk)->delete($document->storage_path);

        $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id.'/pdf')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'COMMERCIAL_STATEMENT_PDF_UNAVAILABLE');

        $this->assertSame(CommercialStatementDocument::STATUS_QUEUED, $document->fresh()->status);
        $this->assertSame(1, CommercialStatementDocument::count());

        Queue::assertPushed(GenerateCommercialStatementPdf::class, function ($job) use ($document): bool {
            return $job->documentId === $document->id;
        });
    }

    public function test_ready_pdf_remains_downloadable_after_platform_toggle_disabled(): void
    {
        [$owner, $business, $statement, $document] = $this->createFinalizedStatementWithPdf();

        // Disable platform PDF toggle
        CommercialBillingPlatformSetting::updateOrCreate(
            ['id' => CommercialBillingPlatformSetting::SINGLETON_ID],
            ['pdf_generation_enabled' => false]
        );

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->get('/api/v1/billing/statements/'.$statement->id.'/pdf');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_statement_metadata_does_not_expose_storage_internals(): void
    {
        [$owner, $business, $statement] = $this->createFinalizedStatementWithPdf();

        $response = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/statements/'.$statement->id)
            ->assertOk();

        $response->assertJsonPath('data.pdf.status', 'ready');
        $response->assertJsonPath('data.pdf.available', true);
        $this->assertNotNull($response->json('data.pdf.generated_at'));

        $rawJson = json_encode($response->json(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('storage_disk', $rawJson);
        $this->assertStringNotContainsString('storage_path', $rawJson);
        $this->assertStringNotContainsString('content_sha256', $rawJson);
        $this->assertStringNotContainsString('last_error', $rawJson);
    }

    /**
     * Helper to create a business, pricing, finalized statement, and READY generated PDF document.
     *
     * @return array{0: User, 1: Business, 2: BusinessBillingStatement, 3: CommercialStatementDocument}
     */
    private function createFinalizedStatementWithPdf(string $businessName = 'Download Test Restaurant'): array
    {
        $this->enablePdfToggle();

        [$owner, $business] = $this->businessWithMember($businessName);
        $this->createPricing($business, 1000, Carbon::parse('2026-09-01'));
        $start = Carbon::parse('2026-09-28 00:00:00 UTC');
        $end = Carbon::parse('2026-10-05 00:00:00 UTC');
        $this->createChargedOrder($business, $start->copy()->addHour(), 10000);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end);
        $finalized = app(CommercialStatementService::class)->finalize($statement);

        $document = CommercialStatementDocument::where('business_billing_statement_id', $finalized->id)->sole();

        // Generate the PDF synchronously to make it READY
        $readyDoc = app(CommercialStatementPdfService::class)->generate($document->id);

        return [$owner, $business, $finalized, $readyDoc];
    }

    private function businessWithMember(string $name): array
    {
        $business = Business::create([
            'name' => $name,
            'slug' => 'download-test-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));
        $owner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        return [$owner, $business];
    }

    private function createPricing(Business $business, int $rateBps, Carbon $effectiveFrom): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => $rateBps,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => $effectiveFrom,
        ]);
    }

    private function createChargedOrder(Business $business, Carbon $completedAt, int $totalMinor): void
    {
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Download Customer',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);
        $totalDecimal = number_format($totalMinor / 100, 2, '.', '');
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => $totalDecimal,
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => $totalDecimal,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $completedAt->copy()->subHour(),
            'completed_at' => $completedAt,
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Meal',
            'unit_price' => $totalDecimal,
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => $totalDecimal,
        ]);
        app(CommercialOrderBillingService::class)->process($order->id);
    }

    private function enablePdfToggle(): void
    {
        CommercialBillingPlatformSetting::updateOrCreate(
            ['id' => CommercialBillingPlatformSetting::SINGLETON_ID],
            ['pdf_generation_enabled' => true]
        );
    }
}
